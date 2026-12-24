<?php

/**
 * Herramientas de Clini en el chat: consultan con los permisos de quien le habla, no muestran datos de clientes sin la
 * marca «Tiene datos de clientes», y los cambios son propuestas que nada cambian hasta que esa persona confirma.
 */

use App\Ai\Agents\Clini as AgenteClini;
use App\Ai\Tools\Clini\BuscarArticulos;
use App\Ai\Tools\Clini\BuscarClientes;
use App\Ai\Tools\Clini\BuscarEquipos;
use App\Ai\Tools\Clini\BuscarModelos;
use App\Ai\Tools\Clini\BuscarOrdenes;
use App\Ai\Tools\Clini\BuscarVentas;
use App\Ai\Tools\Clini\ConsultarCompras;
use App\Ai\Tools\Clini\ConsultarDinero;
use App\Ai\Tools\Clini\ConsultarGarantiasProveedor;
use App\Ai\Tools\Clini\ConsultarPedidosImportador;
use App\Ai\Tools\Clini\ConsultarPreciosReparacion;
use App\Ai\Tools\Clini\ConsultarProveedores;
use App\Ai\Tools\Clini\ConsultarRecuentos;
use App\Ai\Tools\Clini\ConsultarRentabilidad;
use App\Ai\Tools\Clini\CuentaCorrienteCliente;
use App\Ai\Tools\Clini\DatosParaCotizar;
use App\Ai\Tools\Clini\InformePeriodo;
use App\Ai\Tools\Clini\ProponerAjusteStock;
use App\Ai\Tools\Clini\ProponerCorregirClientes;
use App\Ai\Tools\Clini\ProponerCotizacion;
use App\Ai\Tools\Clini\ProponerEditarCampos;
use App\Ai\Tools\Clini\ProponerEstadoOrden;
use App\Ai\Tools\Clini\ProponerGasto;
use App\Ai\Tools\Clini\ProponerListaCompras;
use App\Ai\Tools\Clini\ProponerOrdenNueva;
use App\Ai\Tools\Clini\ProponerPreciosReparacion;
use App\Ai\Tools\Clini\ProponerUnirArticulos;
use App\Ai\Tools\Clini\ResumenVentas;
use App\Models\ArticuloInventario;
use App\Models\Cliente;
use App\Models\CliniPropuesta;
use App\Models\Dispositivo;
use App\Models\EquipoVenta;
use App\Models\Faltante;
use App\Models\Gasto;
use App\Models\GastoCategoria;
use App\Models\InventarioMovimiento;
use App\Models\Marca;
use App\Models\OrdenReparacion;
use App\Models\Proveedor;
use App\Models\TipoTrabajo;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Clini\Chat;
use App\Support\Clini\Propuestas;
use App\Support\Compras\OrdenesCompra;
use App\Support\Compras\PedidosImportador;
use App\Support\Inventario\GarantiasProveedor;
use App\Support\Inventario\Recuentos;
use App\Support\Ordenes\PreciosReparacion;
use App\Support\Tesoreria\Cuentas;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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

test('cotizar con Clini: junta los datos con los repuestos compatibles y su precio de venta, y la cotización queda en borrador al confirmar', function () {
    $o = e17Orden();
    $this->modulo->dispositivos()->attach($o->dispositivo_id, ['principal' => true]);

    $datos = chUsar(DatosParaCotizar::class, ['orden' => $o->numero]);
    expect($datos)->toContain($o->numero)->toContain('No carga')->toContain("id {$this->modulo->id}")->toContain('stock 4')->toContain('precio de venta $25000.00');
    // El asistente no ve precios del inventario ni importes; con el técnico sale el precio de venta, nunca el costo.
    expect(chUsar(DatosParaCotizar::class, ['orden' => $o->numero], e17Usuario('asistente')))->toContain('stock 4')->not->toContain('$');

    expect(chUsar(ProponerCotizacion::class, ['orden' => $o->numero, 'lineas' => [['tipo' => 'repuesto', 'descripcion' => 'Módulo A13 Incell', 'precio_unitario' => 'mucho']]]))
        ->toContain('No se pudo');
    expect(chUsar(ProponerCotizacion::class, ['orden' => $o->numero, 'lineas' => [
        ['tipo' => 'repuesto', 'descripcion' => 'Módulo A13 Incell', 'precio_unitario' => '25000'],
        ['tipo' => 'mano_obra', 'descripcion' => 'Cambio de módulo', 'cantidad' => '1', 'precio_unitario' => '15000'],
    ]]))->toContain('Propuesta creada');
    $p = CliniPropuesta::query()->sole();
    expect($p->resumen)->toContain('Total $40000.00')->and($o->cotizaciones()->count())->toBe(0);

    $this->actingAs($this->socio)->postJson(route('panel.clini.chat.propuestas.confirmar', $p))->assertOk()->assertJsonPath('propuesta.estado', 'confirmada');
    $c = $o->cotizaciones()->sole();
    expect($c->estado)->toBe('borrador')->and(Dinero::normalizar((string) $c->getRawOriginal('total')))->toBe('40000.00')->and($c->detalles()->count())->toBe(2)
        // Cotizar no mueve stock.
        ->and($this->modulo->fresh()->stock)->toBe(4)
        // Con una cotización sin respuesta no propone otra.
        ->and(chUsar(ProponerCotizacion::class, ['orden' => $o->numero, 'lineas' => [['tipo' => 'otro', 'descripcion' => 'x', 'precio_unitario' => '1']]]))->toContain('ya tiene una cotización');
});

test('Clini propone cambiar el stock mínimo y otros campos; al confirmar se aplican, y no si alguien lo cambió en el medio', function () {
    expect(chUsar(ProponerEditarCampos::class, ['entidad' => 'articulo', 'id' => (string) $this->modulo->id, 'cambios' => [
        ['campo' => 'stock_minimo', 'valor' => '3'], ['campo' => 'color', 'valor' => 'azul'], ['campo' => 'precio_venta', 'valor' => '27500'],
    ], 'motivo' => 'se vende mucho']))->toContain('Propuesta creada');
    $p = CliniPropuesta::query()->sole();
    expect($p->resumen)->toContain('Stock mínimo de «1» a «3»')->toContain('Precio de venta de $25000.00 a $27500.00')
        ->and($this->modulo->fresh()->stock_minimo)->toBe(1);

    $this->actingAs($this->socio)->postJson(route('panel.clini.chat.propuestas.confirmar', $p))->assertOk()->assertJsonPath('propuesta.estado', 'confirmada');
    $a = $this->modulo->fresh();
    expect($a->stock_minimo)->toBe(3)->and($a->color)->toBe('Azul')->and(Dinero::normalizar((string) $a->getRawOriginal('precio_venta')))->toBe('27500.00')
        ->and($a->stock)->toBe(4);

    // Si el valor cambió desde la propuesta, no se aplica.
    chUsar(ProponerEditarCampos::class, ['entidad' => 'articulo', 'id' => (string) $a->id, 'cambios' => [['campo' => 'stock_minimo', 'valor' => '5']]]);
    $vieja = CliniPropuesta::query()->where('estado', 'pendiente')->sole();
    $a->forceFill(['stock_minimo' => 2])->save();
    $this->actingAs($this->socio)->postJson(route('panel.clini.chat.propuestas.confirmar', $vieja))->assertOk()->assertJsonPath('propuesta.estado', 'fallida');
    expect($a->fresh()->stock_minimo)->toBe(2);
});

test('editar campos: el stock, campos fuera de la lista, valores inválidos y sin permiso no se proponen', function () {
    $id = (string) $this->modulo->id;
    expect(chUsar(ProponerEditarCampos::class, ['entidad' => 'articulo', 'id' => $id, 'cambios' => [['campo' => 'stock', 'valor' => '9']]]))->toContain('proponer_ajuste_stock')
        ->and(chUsar(ProponerEditarCampos::class, ['entidad' => 'articulo', 'id' => $id, 'cambios' => [['campo' => 'numero', 'valor' => '9']]]))->toContain('no se puede cambiar')
        ->and(chUsar(ProponerEditarCampos::class, ['entidad' => 'articulo', 'id' => $id, 'cambios' => [['campo' => 'stock_minimo', 'valor' => '-2']]]))->toContain('Stock mínimo')
        ->and(chUsar(ProponerEditarCampos::class, ['entidad' => 'articulo', 'id' => $id, 'cambios' => [['campo' => 'stock_minimo', 'valor' => '1']]]))->toContain('No hay nada para cambiar')
        // El socio no edita el inventario.
        ->and(chUsar(ProponerEditarCampos::class, ['entidad' => 'articulo', 'id' => $id, 'cambios' => [['campo' => 'stock_minimo', 'valor' => '2']]], e17Usuario('socio')))->toContain('no tiene permiso')
        // Los datos de clientes, solo en una conversación marcada.
        ->and(chUsar(ProponerEditarCampos::class, ['entidad' => 'cliente', 'id' => '1', 'cambios' => [['campo' => 'nombre', 'valor' => 'Ana']]]))->toContain('Tiene datos de clientes');
    expect(CliniPropuesta::query()->count())->toBe(0);

    // Sin la capacidad de la entidad no se confirma, aunque la propuesta sea propia.
    $socia = e17Usuario('socio');
    $p = Propuestas::crear(Chat::nueva($socia), $socia, 'editar_campos', ['entidad' => 'articulo', 'id' => $this->modulo->id,
        'cambios' => [['campo' => 'stock_minimo', 'anterior' => '1', 'nuevo' => '6']], 'motivo' => null], 'x');
    $this->actingAs($socia)->postJson(route('panel.clini.chat.propuestas.confirmar', $p))->assertStatus(422);
    expect($this->modulo->fresh()->stock_minimo)->toBe(1);
});

test('editar campos de proveedor por su nombre y la fecha estimada de una orden por su número', function () {
    $prov = Proveedor::create(['nombre' => 'CASA DEL CELU', 'activo' => true]);
    expect(chUsar(ProponerEditarCampos::class, ['entidad' => 'proveedor', 'id' => 'casa del celu', 'cambios' => [['campo' => 'nombre', 'valor' => 'casa del celular']]]))
        ->toContain('Propuesta creada');
    $o = e17Orden();
    expect(chUsar(ProponerEditarCampos::class, ['entidad' => 'orden', 'id' => $o->numero, 'cambios' => [['campo' => 'fecha_estimada', 'valor' => '2027-02-10 18:30']]]))
        ->toContain('Propuesta creada');
    foreach (CliniPropuesta::query()->orderBy('id')->get() as $p) {
        $this->actingAs($this->socio)->postJson(route('panel.clini.chat.propuestas.confirmar', $p))->assertOk()->assertJsonPath('propuesta.estado', 'confirmada');
    }
    expect($prov->fresh()->nombre)->toBe('CASA DEL CELULAR')
        ->and($o->fresh()->fecha_estimada->format('Y-m-d H:i'))->toBe('2027-02-10 18:30');
});

test('precios de reparación: Clini consulta la lista y propone la mano de obra general y la de algunos modelos', function () {
    $tipo = TipoTrabajo::query()->where('nombre', 'Cambio de módulo')->sole();
    $marca = Marca::obtenerOCrear('SAMSUNG');
    $s24 = Dispositivo::create(['marca_id' => $marca->id, 'modelo' => 'Galaxy S24 Ultra', 'clave' => Dispositivo::claveDe('SAMSUNG', 'Galaxy S24 Ultra')]);
    Dispositivo::create(['marca_id' => $marca->id, 'modelo' => 'Galaxy A05', 'clave' => Dispositivo::claveDe('SAMSUNG', 'Galaxy A05')]);
    PreciosReparacion::guardar($tipo->id, null, 'mayorista', '40000', $this->socio);

    // Recorre el catálogo de una marca y ve la lista con los ids.
    expect(chUsar(BuscarModelos::class, ['marca' => 'samsung', 'limite' => 1]))->toContain('Modelos (1 de 2')->toContain('Galaxy A05');
    expect(chUsar(ConsultarPreciosReparacion::class, ['tipo' => 'módulo']))->toContain("tipo {$tipo->id} «Cambio de módulo»")
        ->toContain('total minorista sin precio, mayorista $ 40.000,00')->toContain('M.O. minorista sin precio');

    expect(chUsar(ProponerPreciosReparacion::class, ['renglones' => [
        ['tipo_trabajo' => 'módulo', 'categoria' => 'mayorista', 'concepto' => 'mano_obra', 'precio' => '8000'],
        ['tipo_trabajo' => (string) $tipo->id, 'modelo' => $s24->id, 'categoria' => 'mayorista', 'concepto' => 'mano_obra', 'precio' => '15000'],
    ], 'motivo' => 'S24 Ultra: pantalla curva, elegido por Clini']))->toContain('Propuesta creada');
    $p = CliniPropuesta::query()->sole();
    expect($p->resumen)->toContain('Cambio de módulo · general · Mayorista · mano de obra: sin precio → $ 8.000,00')
        ->toContain('SAMSUNG Galaxy S24 Ultra')->toContain('Motivo: S24 Ultra')
        ->and(PreciosReparacion::actual($tipo->id, null, 'mayorista', 'mano_obra'))->toBeNull();

    $this->actingAs($this->socio)->postJson(route('panel.clini.chat.propuestas.confirmar', $p))->assertOk()->assertJsonPath('propuesta.estado', 'confirmada');
    expect(PreciosReparacion::actual($tipo->id, null, 'mayorista', 'mano_obra'))->toBe('8000.00')
        ->and(PreciosReparacion::actual($tipo->id, $s24->id, 'mayorista', 'mano_obra'))->toBe('15000.00')
        ->and(PreciosReparacion::actual($tipo->id, null, 'mayorista'))->toBe('40000.00');

    // Los mismos precios no generan propuesta; si la lista cambió en el medio, no se aplica.
    expect(chUsar(ProponerPreciosReparacion::class, ['renglones' => [['tipo_trabajo' => 'módulo', 'categoria' => 'mayorista', 'concepto' => 'mano_obra', 'precio' => '8000']]]))
        ->toContain('No hay nada para cambiar');
    chUsar(ProponerPreciosReparacion::class, ['renglones' => [['tipo_trabajo' => 'módulo', 'categoria' => 'mayorista', 'concepto' => 'mano_obra', 'precio' => '9000']]]);
    $vieja = CliniPropuesta::query()->where('estado', 'pendiente')->sole();
    PreciosReparacion::guardar($tipo->id, null, 'mayorista', '8500', $this->socio, 'mano_obra');
    $this->actingAs($this->socio)->postJson(route('panel.clini.chat.propuestas.confirmar', $vieja))->assertOk()->assertJsonPath('propuesta.estado', 'fallida');
    expect(PreciosReparacion::actual($tipo->id, null, 'mayorista', 'mano_obra'))->toBe('8500.00');
});

test('precios de reparación: renglones inválidos no se proponen y sin permiso de valores no se usa', function () {
    $renglon = ['tipo_trabajo' => 'módulo', 'categoria' => 'mayorista', 'concepto' => 'mano_obra', 'precio' => '8000'];
    expect(chUsar(ProponerPreciosReparacion::class, ['renglones' => [['tipo_trabajo' => 'teletransporte'] + $renglon]]))->toContain('Renglón 1')->toContain('No encontré el tipo de trabajo')
        ->and(chUsar(ProponerPreciosReparacion::class, ['renglones' => [['precio' => '8.000,00,1'] + $renglon]]))->toContain('no es un importe válido')
        ->and(chUsar(ProponerPreciosReparacion::class, ['renglones' => [['modelo' => 999999] + $renglon]]))->toContain('no está en el catálogo')
        ->and(chUsar(ProponerPreciosReparacion::class, ['renglones' => [['categoria' => 'vip'] + $renglon]]))->toContain('minorista o mayorista')
        ->and(CliniPropuesta::query()->count())->toBe(0);

    $tecnico = e17Usuario('tecnico');
    expect(chUsar(ConsultarPreciosReparacion::class, [], $tecnico))->toContain('no tiene permiso')
        ->and(chUsar(ProponerPreciosReparacion::class, ['renglones' => [$renglon]], $tecnico))->toContain('no tiene permiso');
});

test('proveedores: Clini ve la lista con filtros y la ficha con contactos y artículos; el precio del proveedor solo con permiso', function () {
    $casa = Proveedor::create(['nombre' => 'CASA DEL CELULAR', 'activo' => true, 'categoria' => 'local', 'localidad' => 'Godoy Cruz', 'direccion' => 'San Martín 100']);
    $casa->contactos()->create(['tipo' => 'whatsapp', 'valor' => '+5492615550001', 'principal' => true]);
    Proveedor::create(['nombre' => 'IMPORTADORA SUR', 'activo' => true, 'categoria' => 'importador']);
    Proveedor::create(['nombre' => 'CERRADO', 'activo' => false]);
    $casa->articulos()->attach($this->modulo->id, ['preferido' => true]);

    $lista = chUsar(ConsultarProveedores::class, []);
    expect($lista)->toContain("id {$casa->id}: CASA DEL CELULAR")->toContain('Godoy Cruz')->toContain('1 artículos')->not->toContain('CERRADO')
        ->and(chUsar(ConsultarProveedores::class, ['categoria' => 'importador']))->toContain('IMPORTADORA SUR')->not->toContain('CASA DEL CELULAR')
        ->and(chUsar(ConsultarProveedores::class, ['inactivos' => true]))->toContain('CERRADO (inactivo)');

    $ficha = chUsar(ConsultarProveedores::class, ['proveedor' => 'casa del']);
    expect($ficha)->toContain('Proveedor id '.$casa->id)->toContain('San Martín 100 (Godoy Cruz)')->toContain('+5492615550001')
        ->toContain("id {$this->modulo->id}: ")->toContain('preferido');
    expect(chUsar(ConsultarProveedores::class, ['proveedor' => 'nadie']))->toContain('No encontré')
        ->and(chUsar(ConsultarProveedores::class, [], e17Usuario('asistente')))->toContain('no tiene permiso');
});

test('lista de compras: Clini la consulta, propone anotar y al confirmar entra como desde la pantalla; las OC con su detalle', function () {
    $casa = Proveedor::create(['nombre' => 'CASA DEL CELULAR', 'activo' => true, 'categoria' => 'local']);
    Proveedor::create(['nombre' => 'IMPORTADORA SUR', 'activo' => true, 'categoria' => 'importador']);
    $o = e17Orden();
    expect(chUsar(ConsultarCompras::class, []))->toBe('La lista de compras está vacía.');

    // Renglones inválidos no se proponen.
    expect(chUsar(ProponerListaCompras::class, ['renglones' => [['descripcion' => 'Glass', 'cantidad' => 2, 'proveedor' => 'importadora']]]))->toContain('es importador')
        ->and(chUsar(ProponerListaCompras::class, ['renglones' => [['articulo' => 999999, 'cantidad' => 1]]]))->toContain('No hay un artículo')
        ->and(chUsar(ProponerListaCompras::class, ['renglones' => [['descripcion' => 'Glass', 'cantidad' => 0]]]))->toContain('de 1 a 1000')
        ->and(CliniPropuesta::query()->count())->toBe(0);

    expect(chUsar(ProponerListaCompras::class, ['renglones' => [
        ['articulo' => $this->modulo->id, 'cantidad' => 2, 'proveedor' => 'casa del', 'orden' => $o->numero],
        ['descripcion' => 'Pegamento B7000', 'cantidad' => 3, 'nota' => 'el chico'],
    ]]))->toContain('Propuesta creada');
    $p = CliniPropuesta::query()->sole();
    expect($p->resumen)->toContain('2 × ')->toContain("CASA DEL CELULAR · para la orden {$o->numero}")->toContain('3 × Pegamento B7000 · sin proveedor · para el stock')
        ->and(Faltante::query()->count())->toBe(0);

    $this->actingAs($this->socio)->postJson(route('panel.clini.chat.propuestas.confirmar', $p))->assertOk()->assertJsonPath('propuesta.estado', 'confirmada');
    $abierta = OrdenesCompra::abierta();
    expect($abierta)->toHaveCount(2)
        ->and($abierta[0]->orden_id)->toBe($o->id)->and($abierta[0]->proveedor_id)->toBe($casa->id)->and($abierta[0]->articulo_inventario_id)->toBe($this->modulo->id);

    $lista = chUsar(ConsultarCompras::class, []);
    expect($lista)->toContain('Lista de compras (2 renglones)')->toContain("para la orden {$o->numero}")->toContain('3 × Pegamento B7000 · sin proveedor · para el stock');

    // La orden de compra en curso y su detalle.
    $oc = OrdenesCompra::ponerEnCurso(['tomada_por' => $this->socio->id], $this->socio);
    expect(chUsar(ConsultarCompras::class, ['ver' => 'ordenes']))->toContain("{$oc->numero} · En curso · Ana")->toContain('2 renglones')
        ->and(chUsar(ConsultarCompras::class, ['numero' => (string) (int) substr($oc->numero, 3)]))->toContain('3 × Pegamento B7000')->toContain('pendiente')
        ->and(chUsar(ConsultarCompras::class, ['numero' => 'OC-999999']))->toContain('No encontré')
        ->and(chUsar(ConsultarCompras::class, [], e17Usuario('tecnico')))->toContain('no tiene permiso');
});

/** Venta en la hora del local (como la guarda RegistroVentas), con un renglón. */
function chVenta(string $numero, string $fecha, string $total, string $estado = 'pagada', ?int $clienteId = null, string $producto = 'Funda A13'): int
{
    $id = DB::table('ventas')->insertGetId(['numero' => $numero, 'fecha' => $fecha, 'cliente_id' => $clienteId, 'user_id' => test()->socio->id,
        'subtotal' => $total, 'total' => $total, 'estado' => $estado, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('venta_detalles')->insert(['venta_id' => $id, 'producto_tipo' => 'articulo', 'producto_id' => 1, 'descripcion' => $producto,
        'cantidad' => 2, 'precio_unitario' => bcdiv($total, '2', 2), 'subtotal' => $total]);
    DB::table('venta_pagos')->insert(['venta_id' => $id, 'medio' => 'efectivo', 'importe' => $total, 'user_id' => test()->socio->id, 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

test('ventas: Clini busca por fecha, cliente y producto, muestra el detalle, y sin el historial completo solo hoy y pendientes', function () {
    $cliente = Cliente::create(['nombre' => 'Laura', 'apellido' => 'Gómez', 'categoria' => 'minorista']);
    $hoy = now(CuentaCorriente::ZONA)->format('Y-m-d');
    chVenta('VT-000101', $hoy.' 10:30:00', '20000.00', 'pagada', $cliente->id);
    chVenta('VT-000050', '2026-11-02 18:00:00', '9000.00', 'pagada', null, 'Cargador');
    chVenta('VT-000040', '2026-10-01 12:00:00', '5000.00', 'pendiente');

    expect(chUsar(BuscarVentas::class, ['desde' => '2026-11-01', 'hasta' => '2026-11-30']))->toContain('VT-000050 · 02/11/2026 18:00')->not->toContain('VT-000101')
        ->and(chUsar(BuscarVentas::class, ['producto' => 'cargad']))->toContain('VT-000050')->not->toContain('VT-000040')
        ->and(chUsar(BuscarVentas::class, ['cliente' => $cliente->id]))->toContain('VT-000101')->toContain("cliente id {$cliente->id}")->not->toContain('Laura');
    // Con la marca de datos de clientes sale el nombre.
    expect(chUsar(BuscarVentas::class, ['cliente' => $cliente->id], null, true))->toContain('cliente Laura Gómez');

    $detalle = chUsar(BuscarVentas::class, ['numero' => '101']);
    expect($detalle)->toContain('VT-000101 · '.now(CuentaCorriente::ZONA)->format('d/m/Y').' 10:30')->toContain('2 × Funda A13 a $ 10.000,00 = $ 20.000,00')
        ->toContain('Pagos: Efectivo $ 20.000,00')->toContain('total $ 20.000,00');
    expect(chUsar(BuscarVentas::class, ['numero' => 'VT-999999']))->toContain('No encontré');

    // El vendedor (sin historial completo) ve la de hoy y la pendiente, no la vieja pagada.
    $vendedor = e17Usuario('vendedor');
    expect(chUsar(BuscarVentas::class, [], $vendedor))->toContain('VT-000101')->toContain('VT-000040')->not->toContain('VT-000050')
        ->and(chUsar(BuscarVentas::class, ['numero' => '50'], $vendedor))->toContain('solo puede ver las ventas de hoy')
        ->and(chUsar(BuscarVentas::class, [], e17Usuario('tecnico')))->toContain('no tiene permiso');
});

test('cuenta corriente: saldo y movimientos de un cliente, deudores y a favor; solo con datos de clientes', function () {
    $beto = Cliente::create(['nombre' => 'Beto', 'apellido' => 'Paz', 'categoria' => 'mayorista']);
    $carla = Cliente::create(['nombre' => 'Carla', 'apellido' => 'Ruiz', 'categoria' => 'minorista']);
    CuentaCorriente::registrar($beto, ['tipo' => 'cargo', 'importe' => '5000', 'concepto' => 'Cargo'], $this->socio);
    CuentaCorriente::registrar($beto, ['tipo' => 'pago', 'importe' => '2000', 'concepto' => 'Pago parcial'], $this->socio);
    CuentaCorriente::registrar($carla, ['tipo' => 'credito', 'importe' => '3000', 'concepto' => 'A favor'], $this->socio);

    expect(chUsar(CuentaCorrienteCliente::class, ['cliente' => $beto->id]))->toContain('Tiene datos de clientes');

    $cuenta = chUsar(CuentaCorrienteCliente::class, ['cliente' => $beto->id], null, true);
    expect($cuenta)->toContain('Beto Paz · Con deuda de $ 3.000,00 · 2 movimientos')->toContain('Pago parcial · saldo -$ 3.000,00')->toContain('Cargo · saldo -$ 5.000,00');
    expect(chUsar(CuentaCorrienteCliente::class, ['listar' => 'deudores'], null, true))->toContain("id {$beto->id}: Beto Paz · Mayorista · $ 3.000,00")->not->toContain('Carla')
        ->and(chUsar(CuentaCorrienteCliente::class, ['listar' => 'a_favor'], null, true))->toContain('Carla Ruiz')->not->toContain('Beto')
        ->and(chUsar(CuentaCorrienteCliente::class, ['cliente' => 999999], null, true))->toContain('No hay un cliente')
        ->and(chUsar(CuentaCorrienteCliente::class, ['listar' => 'deudores'], e17Usuario('tecnico'), true))->toContain('no tiene permiso');
});

test('resumen de ventas: usa la hora del local (una venta de las 22 cuenta en su día, no en el siguiente)', function () {
    chVenta('VT-000201', '2026-11-10 22:30:00', '1000.00');
    chVenta('VT-000202', '2026-11-11 01:30:00', '2000.00');

    expect(chUsar(ResumenVentas::class, ['desde' => '2026-11-10', 'hasta' => '2026-11-10']))->toContain('Ventas del 2026-11-10 al 2026-11-10: 1, total $1.000')
        ->toContain('- 10/11: 1 ventas');
    expect(chUsar(ResumenVentas::class, ['desde' => '2026-11-11', 'hasta' => '2026-11-11']))->toContain(': 1, total $2.000')->toContain('- 11/11: 1 ventas');
});

test('dinero: Clini ve las cuentas y los gastos; propone un gasto que al confirmar sale de la cuenta como desde Gastos', function () {
    $categoria = GastoCategoria::query()->where('activo', true)->orderBy('id')->firstOrFail();
    Cuentas::crearCuenta(['nombre' => 'Banco Prueba', 'tipo' => 'banco'], $this->socio);
    $cuenta = collect(Cuentas::paraPago())->firstWhere('moneda', 'ARS');
    expect($cuenta)->not->toBeNull();
    $saldoAntes = Cuentas::saldo((int) $cuenta['valor']);

    expect(chUsar(ConsultarDinero::class, []))->toContain('Caja de hoy: sin abrir')->toContain("id {$cuenta['valor']}: ")->toContain('Total en pesos');

    // Datos que faltan o no existen no se proponen.
    expect(chUsar(ProponerGasto::class, ['categoria' => 'viajes a la luna', 'descripcion' => 'Algo', 'importe' => '100', 'cuenta' => $cuenta['valor']]))->toContain('No encontré')
        ->and(chUsar(ProponerGasto::class, ['categoria' => (string) $categoria->id, 'descripcion' => 'Algo', 'importe' => '0', 'cuenta' => $cuenta['valor']]))->toContain('mayor que cero')
        ->and(chUsar(ProponerGasto::class, ['categoria' => (string) $categoria->id, 'descripcion' => 'Algo', 'importe' => '100', 'cuenta' => '']))->toContain('Falta la cuenta')
        ->and(CliniPropuesta::query()->count())->toBe(0);

    expect(chUsar(ProponerGasto::class, ['categoria' => $categoria->nombre, 'descripcion' => 'Artículos de limpieza', 'importe' => '12500,50', 'cuenta' => $cuenta['valor'], 'comprobante' => 'B-0001']))
        ->toContain('Propuesta creada');
    $p = CliniPropuesta::query()->sole();
    expect($p->resumen)->toContain("Registrar un gasto de {$categoria->nombre}: Artículos de limpieza · $ 12.500,50")->toContain('comprobante B-0001')
        ->and(Gasto::query()->count())->toBe(0);

    $this->actingAs($this->socio)->postJson(route('panel.clini.chat.propuestas.confirmar', $p))->assertOk()->assertJsonPath('propuesta.estado', 'confirmada');
    $g = Gasto::query()->sole();
    expect(Dinero::normalizar((string) $g->getRawOriginal('importe')))->toBe('12500.50')->and($g->caja_movimiento_id)->not->toBeNull()
        ->and($g->comprobante_numero)->toBe('B-0001')
        ->and(Cuentas::saldo((int) $cuenta['valor']))->toBe(Dinero::restar($saldoAntes, '12500.50'));

    expect(chUsar(ConsultarDinero::class, ['ver' => 'gastos']))->toContain('total $ 12.500,50')->toContain("{$categoria->nombre}: 1 gastos")->toContain('Artículos de limpieza')
        ->and(chUsar(ConsultarDinero::class, [], e17Usuario('tecnico')))->toContain('no tiene permiso')
        ->and(chUsar(ProponerGasto::class, ['categoria' => '1'], e17Usuario('vendedor')))->toContain('no tiene permiso');
});

test('taller: equipos a la venta, garantías al proveedor, recuentos y pedidos a importadores', function () {
    // Equipos: el técnico ve el stock; el precio, solo quien ve precios.
    $marca = Marca::obtenerOCrear('APPLE');
    $iphone = Dispositivo::create(['marca_id' => $marca->id, 'modelo' => 'iPhone 13', 'clave' => Dispositivo::claveDe('APPLE', 'iPhone 13')]);
    $e = EquipoVenta::create(['dispositivo_id' => $iphone->id, 'condicion' => 'usado', 'almacenamiento_gb' => 128, 'bateria_porcentaje' => 88, 'precio_venta' => 450000, 'stock' => 1]);
    expect(chUsar(BuscarEquipos::class, ['buscar' => 'iphone 13']))->toContain("id {$e->id}: APPLE iPhone 13 · usado · 128 GB · batería 88 % · stock 1 · precio $ 450.000,00")
        ->and(chUsar(BuscarEquipos::class, ['condicion' => 'nuevo']))->toBe('No hay equipos a la venta que coincidan.')
        ->and(chUsar(BuscarEquipos::class, [], e17Usuario('asistente')))->not->toContain('precio');

    // Garantía apartada para devolver.
    $casa = Proveedor::create(['nombre' => 'CASA DEL CELULAR', 'activo' => true]);
    GarantiasProveedor::desdeInventario(['articulo_inventario_id' => $this->modulo->id, 'cantidad' => 1, 'proveedor_id' => $casa->id, 'motivo' => 'Sin imagen'], $this->socio);
    expect(chUsar(ConsultarGarantiasProveedor::class, []))->toContain('Para devolver al proveedor (1)')->toContain('CASA DEL CELULAR')->toContain('falla: Sin imagen')
        ->and(chUsar(ConsultarGarantiasProveedor::class, ['proveedor' => 'otro']))->toContain('No hay garantías');

    // Recuento abierto con una diferencia.
    expect(chUsar(ConsultarRecuentos::class, []))->toContain('No hay ningún recuento abierto');
    $r = Recuentos::abrir(Recuentos::GENERAL, $this->socio);
    Recuentos::contar($r, $this->modulo->fresh(), 1, $this->socio);
    expect(chUsar(ConsultarRecuentos::class, []))->toContain('Recuento de todo el inventario abierto')->toContain('1 con diferencia')
        ->toContain("(id {$this->modulo->id}): sistema 3, contado 1 (-2)");

    // Pedido a un importador esperando mercadería.
    $imp = Proveedor::create(['nombre' => 'IMPORTADORA SUR', 'activo' => true, 'categoria' => 'importador']);
    $pedido = PedidosImportador::crear(['proveedor_id' => $imp->id, 'items' => [['descripcion' => 'Módulo A13 OLED', 'cantidad' => 10, 'costo' => '15']]], $this->socio);
    expect(chUsar(ConsultarPedidosImportador::class, []))->toContain("Pedido n.º {$pedido->id} · IMPORTADORA SUR")->toContain('Módulo A13 OLED: pedidas 10, llegaron 0, faltan 10 · costo 15.00')
        ->and(chUsar(ConsultarPedidosImportador::class, ['pedido' => 999999]))->toBe('No hay un pedido con ese número.')
        ->and(chUsar(ConsultarPedidosImportador::class, [], e17Usuario('tecnico')))->toContain('no tiene permiso');
});

test('análisis: informe del período y rentabilidad, con los cálculos de Análisis y según los permisos', function () {
    $hoy = now(CuentaCorriente::ZONA)->format('Y-m-d');
    chVenta('1', $hoy.' 12:00:00', '10000');
    chVenta('2', $hoy.' 13:00:00', '5000', 'anulada');

    $informe = chUsar(InformePeriodo::class, ['desde' => $hoy, 'hasta' => $hoy]);
    expect($informe)->toContain('Facturado: $ 10.000,00 (ventas $ 10.000,00 en 1 ventas')->toContain('Margen de ventas: ingreso $ 10.000,00')
        ->and(chUsar(InformePeriodo::class, ['desde' => $hoy, 'hasta' => '2000-01-01']))->toBe('La fecha final es anterior a la inicial.')
        ->and(chUsar(InformePeriodo::class, [], e17Usuario('asistente')))->toContain('no tiene permiso');

    $rent = chUsar(ConsultarRentabilidad::class, ['desde' => $hoy, 'hasta' => $hoy]);
    expect($rent)->toContain('No hubo reparaciones entregadas.')->toContain('Ventas por vendedor')
        ->and(chUsar(ConsultarRentabilidad::class, [], e17Usuario('tecnico')))->toContain('no tiene permiso');
});
