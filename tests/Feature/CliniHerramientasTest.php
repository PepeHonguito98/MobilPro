<?php

/**
 * Herramientas de Clini en el chat: consultan con los permisos de quien le habla, no muestran datos de clientes sin la
 * marca «Tiene datos de clientes», y los cambios son propuestas que nada cambian hasta que esa persona confirma.
 */

use App\Ai\Agents\Clini as AgenteClini;
use App\Ai\Tools\Clini\BuscarArticulos;
use App\Ai\Tools\Clini\BuscarClientes;
use App\Ai\Tools\Clini\BuscarOrdenes;
use App\Ai\Tools\Clini\ProponerAjusteStock;
use App\Ai\Tools\Clini\ProponerCorregirClientes;
use App\Ai\Tools\Clini\ProponerEstadoOrden;
use App\Ai\Tools\Clini\ProponerOrdenNueva;
use App\Ai\Tools\Clini\ProponerUnirArticulos;
use App\Ai\Tools\Clini\ResumenVentas;
use App\Models\ArticuloInventario;
use App\Models\Cliente;
use App\Models\CliniPropuesta;
use App\Models\InventarioMovimiento;
use App\Models\OrdenReparacion;
use App\Support\Clini\Chat;
use App\Support\Clini\Propuestas;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Tools\Request;

beforeEach(function () {
    $this->sinRolImplicito();
    Cache::flush();
    // Con Clini hablan el Programador y los socios; los socios no editan inventario ni clientes (ver la última prueba).
    $this->socio = e17Usuario('admin_programador', ['name' => 'Ana']);
    $this->conv = Chat::nueva($this->socio);
    $this->modulo = ArticuloInventario::create(['categoria' => 'modulo', 'marca' => 'Samsung', 'modelo' => 'A13 Incell', 'calidad' => 'Incell',
        'precio_venta' => 25000, 'stock' => 4, 'stock_minimo' => 1, 'en_camino' => 0, 'activo' => true]);
});

function chUsar(string $clase, array $datos, $u = null, bool $privado = false, $conv = null): string
{
    return (string) (new $clase($u ?? test()->socio, $privado, $conv ?? test()->conv))->handle(new Request($datos));
}

test('buscar artículos usa el buscador del inventario y respeta quién puede ver precios', function () {
    $r = chUsar(BuscarArticulos::class, ['buscar' => 'a13']);
    expect($r)->toContain("id {$this->modulo->id}")->toContain('stock 4')->toContain('precio $25.000');

    // El técnico ve stock y precio de venta, no el costo; el asistente no consulta el inventario.
    expect(chUsar(BuscarArticulos::class, ['buscar' => 'a13'], e17Usuario('tecnico')))->toContain('stock 4')->toContain('precio')->not->toContain('costo');
    expect(chUsar(BuscarArticulos::class, ['buscar' => 'iphone']))->toBe('No hay artículos que coincidan.');
    // Sin permiso de inventario, no consulta nada.
    expect(chUsar(BuscarArticulos::class, ['buscar' => 'a13'], e17Usuario('asistente')))->toContain('no tiene permiso');
});

test('las órdenes no muestran el cliente sin la marca de datos de clientes; buscar clientes la exige', function () {
    $o = e17Orden();
    $sin = chUsar(BuscarOrdenes::class, []);
    expect($sin)->toContain($o->numero)->toContain('No carga')->not->toContain('Laura')->toContain('Sin nombres de clientes');
    expect(chUsar(BuscarOrdenes::class, [], privado: true))->toContain('cliente Laura Gómez');
    expect(chUsar(BuscarOrdenes::class, ['contar' => true]))->toContain('Pendiente: 1');
    // Sin la marca, buscar por el nombre del cliente no encuentra nada (ni lo filtra).
    expect(chUsar(BuscarOrdenes::class, ['buscar' => 'Laura']))->toBe('No hay órdenes con esos filtros.');

    expect(chUsar(BuscarClientes::class, ['buscar' => 'Laura']))->toContain('Tiene datos de clientes')->not->toContain('Gómez');
    expect(chUsar(BuscarClientes::class, ['buscar' => 'Laura'], privado: true))->toContain('apellido «Gómez»');
});

test('ventas: sin el historial completo solo resume el día', function () {
    expect(chUsar(ResumenVentas::class, ['desde' => '2026-01-01', 'hasta' => '2026-01-31']))->toContain('No hay ventas entre el 2026-01-01 y el 2026-01-31');
    $vendedor = e17Usuario('vendedor');
    if (! $vendedor->can('ventas.historial')) {
        expect(chUsar(ResumenVentas::class, ['desde' => '2026-01-01'], $vendedor))->toContain('solo puede ver las ventas de hoy');
    }
});

test('un ajuste de stock es una propuesta: nada cambia hasta confirmar, y se aplica con un movimiento', function () {
    expect(chUsar(ProponerAjusteStock::class, ['articulo_id' => $this->modulo->id, 'stock_nuevo' => 7, 'motivo' => 'recuento']))->toContain('Propuesta creada');
    $p = CliniPropuesta::query()->sole();
    expect($p->estado)->toBe('pendiente')->and($p->resumen)->toContain('de 4 a 7')->and($this->modulo->fresh()->stock)->toBe(4);

    // Otra persona no la ve ni la confirma.
    $this->actingAs(e17Usuario('socio'))->postJson(route('panel.clini.chat.propuestas.confirmar', $p))->assertNotFound();

    $this->actingAs($this->socio)->postJson(route('panel.clini.chat.propuestas.confirmar', $p))->assertOk()->assertJsonPath('propuesta.estado', 'confirmada');
    expect($this->modulo->fresh()->stock)->toBe(7);
    $m = InventarioMovimiento::query()->latest('id')->first();
    expect($m->tipo)->toBe('ajuste_manual')->and($m->cantidad)->toBe(3)->and($m->observaciones)->toBe('Clini: recuento')->and($m->user_id)->toBe($this->socio->id);
    // Dos veces no.
    $this->actingAs($this->socio)->postJson(route('panel.clini.chat.propuestas.confirmar', $p))->assertJsonValidationErrors(['propuesta']);
    expect($this->modulo->fresh()->stock)->toBe(7);
});

test('si el stock cambió desde la propuesta no se aplica; descartar no cambia nada', function () {
    chUsar(ProponerAjusteStock::class, ['articulo_id' => $this->modulo->id, 'stock_nuevo' => 2, 'motivo' => 'rotos']);
    chUsar(ProponerAjusteStock::class, ['articulo_id' => $this->modulo->id, 'stock_nuevo' => 1, 'motivo' => 'otro']);
    [$p1, $p2] = CliniPropuesta::query()->orderBy('id')->get();
    $this->modulo->update(['stock' => 5]);

    $r = $this->actingAs($this->socio)->postJson(route('panel.clini.chat.propuestas.confirmar', $p1))->assertOk();
    expect($r->json('propuesta.estado'))->toBe('fallida')->and($r->json('propuesta.resultado'))->toContain('era 4, ahora 5')
        ->and($this->modulo->fresh()->stock)->toBe(5);

    $this->actingAs($this->socio)->postJson(route('panel.clini.chat.propuestas.descartar', $p2))->assertOk()->assertJsonPath('propuesta.estado', 'descartada');
    expect($this->modulo->fresh()->stock)->toBe(5);
});

test('sin permiso de editar el inventario la herramienta no se ofrece y la propuesta no se confirma', function () {
    $vendedor = e17Usuario('vendedor');
    expect($vendedor->can('inventario.editar'))->toBeFalse();
    $nombres = collect((new AgenteClini([], false, $vendedor, $this->conv))->tools())->map(fn ($h) => $h->name())->all();
    expect($nombres)->not->toContain('proponer_ajuste_stock')->toContain('buscar_articulos');
    expect(chUsar(ProponerAjusteStock::class, ['articulo_id' => $this->modulo->id, 'stock_nuevo' => 1], $vendedor))->toContain('no tiene permiso');

    $p = Propuestas::crear($this->conv, $vendedor, 'ajuste_stock', ['articulo_id' => $this->modulo->id, 'stock_anterior' => 4, 'stock_nuevo' => 1, 'motivo' => 'x'], 'x');
    expect(fn () => Propuestas::confirmar($p, $vendedor))->toThrow(ValidationException::class);
    expect($this->modulo->fresh()->stock)->toBe(4)->and($p->fresh()->estado)->toBe('pendiente');
});

test('unir repetidos propone quedarse con el precio más alto y lo aplica al confirmar', function () {
    $copia = ArticuloInventario::create(['categoria' => 'modulo', 'marca' => 'Samsung', 'modelo' => 'A13 Incell', 'calidad' => 'Incell',
        'precio_venta' => 27000, 'stock' => 2, 'stock_minimo' => 0, 'en_camino' => 0, 'activo' => true]);
    [, $a13] = e17Base();
    $this->modulo->dispositivos()->attach($a13->id, ['principal' => true]);
    $copia->dispositivos()->attach($a13->id, ['principal' => true]);
    expect(chUsar(ProponerUnirArticulos::class, ['queda_id' => $this->modulo->id, 'copia_id' => $copia->id]))->toContain('Propuesta creada');
    $p = CliniPropuesta::query()->sole();
    expect($p->resumen)->toContain('stock 6')->toContain('$27.000')->and(ArticuloInventario::query()->count())->toBe(2);

    $this->actingAs($this->socio)->postJson(route('panel.clini.chat.propuestas.confirmar', $p))->assertOk()->assertJsonPath('propuesta.estado', 'confirmada');
    $queda = $this->modulo->fresh();
    expect($queda->stock)->toBe(6)->and((float) $queda->precio_venta)->toBe(27000.0);
});

test('corregir clientes: solo con datos de clientes, muestra antes y después y se aplica al confirmar', function () {
    $c = Cliente::create(['nombre' => 'JUAN', 'apellido' => 'PEREZ']);
    $tel = $c->contactos()->create(['tipo' => 'telefono', 'valor' => '1155551234', 'principal' => true]);
    $cambios = ['cambios' => [['cliente_id' => $c->id, 'nombre' => 'Juan', 'apellido' => 'Perez', 'contactos' => [['id' => $tel->id, 'valor' => '11 5555-1234']]]]];

    expect(chUsar(ProponerCorregirClientes::class, $cambios))->toContain('Tiene datos de clientes');
    expect(CliniPropuesta::query()->count())->toBe(0);

    expect(chUsar(ProponerCorregirClientes::class, $cambios, privado: true))->toContain('Propuesta creada');
    $p = CliniPropuesta::query()->sole();
    expect($p->resumen)->toContain('nombre «JUAN» → «Juan»')->toContain('«1155551234» → «11 5555-1234»')->and($c->fresh()->nombre)->toBe('JUAN');

    $this->actingAs($this->socio)->postJson(route('panel.clini.chat.propuestas.confirmar', $p))->assertOk()->assertJsonPath('propuesta.estado', 'confirmada');
    expect($c->fresh()->only(['nombre', 'apellido']))->toBe(['nombre' => 'Juan', 'apellido' => 'Perez'])->and($tel->fresh()->valor)->toBe('11 5555-1234');
});

test('si el servicio falla a mitad de camino, lo que propuso se descarta y queda solo lo del que respondió', function () {
    config([
        'ai.providers.gemini.key' => 'prueba', 'ai.providers.groq.key' => 'prueba',
        'clini.chat.cadena' => [
            ['nombre' => 'Gemini', 'servicio' => 'gemini', 'modelo' => 'uno', 'entrena' => true, 'imagenes' => false, 'pdf' => false],
            ['nombre' => 'Groq', 'servicio' => 'groq', 'modelo' => 'dos', 'entrena' => true, 'imagenes' => false, 'pdf' => false],
        ],
    ]);
    $modulo = $this->modulo;
    AgenteClini::fake(function ($prompt, $adjuntos, $proveedor, string $modelo) use ($modulo) {
        // Simula que el servicio usó la herramienta antes de responder (o de fallar).
        chUsar(ProponerAjusteStock::class, ['articulo_id' => $modulo->id, 'stock_nuevo' => $modelo === 'uno' ? 9 : 8, 'motivo' => $modelo]);
        if ($modelo === 'uno') {
            throw RateLimitedException::forProvider('gemini');
        }

        return 'Te propuse dejarlo en 8.';
    });

    $r = $this->actingAs($this->socio)->postJson(route('panel.clini.chat.enviar'), ['conversacion_id' => $this->conv->id, 'texto' => 'Contá 8 del A13'])->assertOk();
    expect(CliniPropuesta::query()->pluck('datos')->pluck('stock_nuevo')->all())->toBe([8])
        ->and($r->json('mensajes.1.propuestas.0.resumen'))->toContain('de 4 a 8');
    // Al volver a abrir el chat, la propuesta sigue en su mensaje.
    $this->actingAs($this->socio)->getJson(route('panel.clini.chat.estado'))->assertJsonPath('mensajes.1.propuestas.0.estado', 'pendiente');
});

test('un socio consulta con Clini, pero no confirma cambios de stock ni de clientes (no tiene esos permisos)', function () {
    $socio = e17Usuario('socio');
    $conv = Chat::nueva($socio, true);
    $nombres = collect((new AgenteClini([], true, $socio, $conv))->tools())->map(fn ($h) => $h->name())->all();
    expect($nombres)->toContain('buscar_articulos', 'buscar_ordenes', 'resumen_ventas', 'deudas_proveedores', 'buscar_clientes', 'armar_carga')
        ->not->toContain('proponer_ajuste_stock', 'proponer_unir_articulos', 'proponer_corregir_clientes');
});

test('orden nueva: se valida con el formulario de recepción, pide lo que falta y al confirmar se crea como siempre', function () {
    [$cliente, $a13] = e17Base();
    // Sin la falla no propone: pide el dato.
    expect(chUsar(ProponerOrdenNueva::class, ['cliente_id' => $cliente->id, 'dispositivo_id' => $a13->id], privado: true))->toContain('Falta o no sirve');
    // Sin la marca de datos de clientes, no.
    expect(chUsar(ProponerOrdenNueva::class, ['cliente_id' => $cliente->id, 'dispositivo_id' => $a13->id, 'falla_declarada' => 'No carga']))->toContain('Tiene datos de clientes');

    expect(chUsar(ProponerOrdenNueva::class, ['cliente_id' => $cliente->id, 'dispositivo_id' => $a13->id, 'falla_declarada' => 'No carga',
        'credencial_valor' => '1234'], privado: true))->toContain('Propuesta creada');
    $p = CliniPropuesta::query()->sole();
    expect($p->resumen)->toContain('Laura Gómez')->toContain('Galaxy A13')->toContain('a cotizar')->and($p->datos)->not->toHaveKey('credencial_valor')
        ->and(OrdenReparacion::query()->count())->toBe(0);

    $r = $this->actingAs($this->socio)->postJson(route('panel.clini.chat.propuestas.confirmar', $p))->assertOk();
    $o = OrdenReparacion::query()->sole();
    expect($r->json('propuesta.estado'))->toBe('confirmada')->and($r->json('propuesta.resultado'))->toContain($o->numero)
        ->and($o->falla_declarada)->toBe('No carga')->and($o->estado)->toBe('recibido')->and($o->estado_encendido)->toBe('no_probado')
        ->and($o->precio_modalidad)->toBeNull();
});

test('cambio de estado: solo a los estados que permite la ficha, y no se aplica si la orden cambió', function () {
    $o = e17Orden();
    expect(chUsar(ProponerEstadoOrden::class, ['orden' => $o->numero, 'estado' => 'entregado']))->toContain('no puede pasar a «Entregado»');
    expect(chUsar(ProponerEstadoOrden::class, ['orden' => $o->numero, 'estado' => 'en_diagnostico', 'observacion' => 'arranco']))->toContain('Propuesta creada');
    $p = CliniPropuesta::query()->sole();
    expect($o->fresh()->estado)->toBe('recibido');

    $this->actingAs($this->socio)->postJson(route('panel.clini.chat.propuestas.confirmar', $p))->assertOk()->assertJsonPath('propuesta.estado', 'confirmada');
    expect($o->fresh()->estado)->toBe('en_diagnostico');

    // Otra propuesta sobre el estado viejo ya no se aplica.
    $vieja = Propuestas::crear($this->conv, $this->socio, 'estado_orden', ['orden_id' => $o->id, 'estado_anterior' => 'recibido', 'estado' => 'cancelado', 'observacion' => null], 'x');
    $this->actingAs($this->socio)->postJson(route('panel.clini.chat.propuestas.confirmar', $vieja))->assertOk()->assertJsonPath('propuesta.estado', 'fallida');
    expect($o->fresh()->estado)->toBe('en_diagnostico');
});
