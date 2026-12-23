<?php

/**
 * Clini, etapa 1: lee mercadería de un texto o un PDF, arma un borrador y una persona lo confirma. La IA siempre va
 * simulada: ninguna prueba llama al servicio.
 */

use App\Ai\Agents\LectorCargas;
use App\Models\ArticuloInventario;
use App\Models\AvatarIntervencion;
use App\Models\CliniCarga;
use App\Models\Dispositivo;
use App\Models\InventarioMovimiento;
use App\Models\Marca;
use App\Models\Proveedor;
use App\Models\ProveedorMovimiento;
use App\Models\User;
use App\Support\Avatar\Intervencion;
use App\Support\Avatar\ModoAvatar;
use App\Support\Avatar\Proveedores;
use App\Support\Clientes\Dinero;
use App\Support\Clini\Lectura;
use App\Support\Esquema\Clini;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Costos;
use App\Support\Finanzas\Invariantes;
use App\Support\Finanzas\Tesoreria;
use App\Support\Inventario\Stock;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->sinRolImplicito();
    ModoAvatar::olvidar();
    Contabilidad::olvidarCuentas();
    Storage::fake('local');
    LectorCargas::fake()->preventStrayPrompts();
    $this->admin = e17Usuario('admin_programador', ['name' => 'Programador']);
    $this->socio = e17Usuario('socio', ['name' => 'Ana']);
    $this->samsung = Marca::firstOrCreate(['nombre' => 'SAMSUNG']);
    $this->a15 = clArticulo('Galaxy A15', ['calidad' => 'OLED', 'stock' => 2]);
    $this->a155g = clArticulo('Galaxy A15 5G', ['calidad' => 'OLED', 'stock' => 4]);
    $this->proveedor = Proveedor::create(['nombre' => 'BYTE', 'activo' => true]);
});

afterEach(fn () => Clini::olvidar());

function clComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

/** Artículo con su modelo principal del catálogo. */
function clArticulo(string $modelo, array $datos = []): ArticuloInventario
{
    $marca = test()->samsung;
    $d = Dispositivo::query()->where('marca_id', $marca->id)->where('modelo', $modelo)->first()
        ?? Dispositivo::create(['marca_id' => $marca->id, 'modelo' => $modelo]);
    $a = ArticuloInventario::create($datos + ['marca_id' => $marca->id, 'categoria' => 'modulo', 'precio_venta' => 30000, 'stock' => 0, 'activo' => true]);
    $a->guardarCompatibilidades($d->id, []);

    return $a->fresh();
}

function clPdf(): UploadedFile
{
    return UploadedFile::fake()->createWithContent('lista.pdf', "%PDF-1.4\n%%EOF");
}

/** Movimientos de stock desde que empezó la prueba (cargar un artículo con stock también deja el suyo). */
function clMovimientos(): Collection
{
    return InventarioMovimiento::query()->where('tipo', '!=', 'ajuste_manual')->get();
}

/** Renglón como lo devuelve la IA. */
function clLeido(array $cambios = []): array
{
    return $cambios + ['texto' => '10 mod A15 oled 12.000', 'marca' => 'Samsung', 'modelo' => 'A15', 'nombre' => null, 'categoria' => 'modulo', 'calidad' => 'OLED',
        'con_marco' => null, 'color' => null, 'cantidad' => 10, 'costo' => '12000', 'moneda' => 'ARS'];
}

function clSimular(array $renglones, array $cabecera = []): void
{
    LectorCargas::fake([$cabecera + ['proveedor' => 'Byte', 'comprobante' => 'R-15', 'renglones' => $renglones]])->preventStrayPrompts();
}

function clCargar(array $renglones, ?User $u = null): CliniCarga
{
    clSimular($renglones);
    clComo($u ?? test()->socio)->post(route('panel.clini.store'), ['texto' => '10 mod A15 oled 12.000'])->assertSessionHasNoErrors();

    return CliniCarga::query()->latest('id')->firstOrFail();
}

/** Los renglones del borrador como los manda la pantalla. */
function clFilas(CliniCarga $c, array $cambios = []): array
{
    return $c->renglones()->get()->map(fn ($r) => $cambios + ['id' => $r->id, 'articulo_id' => $r->articulo_inventario_id, 'cantidad' => $r->cantidad, 'costo' => $r->costo === null ? null : (string) $r->costo])->all();
}

function clConfirmar(CliniCarga $c, array $datos, ?User $u = null): mixed
{
    return clComo($u ?? test()->socio)->post(route('panel.clini.confirmar', $c), $datos + ['renglones' => clFilas($c)]);
}

// ------------------------------------------------------------------ Lectura

test('un texto arma el borrador sin mover el stock y avisa en el Inicio a quien lo cargó', function () {
    $c = clCargar([clLeido()]);
    $r = $c->renglones()->sole();

    expect($c->estado)->toBe('borrador')->and($c->proveedor_id)->toBe($this->proveedor->id)->and($c->comprobante_leido)->toBe('R-15')
        ->and($r->coincidencia)->toBe('encontrado')->and($r->articulo_inventario_id)->toBe($this->a15->id)->and($r->cantidad)->toBe(10)
        ->and($this->a15->fresh()->stock)->toBe(2)->and(clMovimientos())->toBeEmpty()->and(ProveedorMovimiento::count())->toBe(0);
    // No se le manda el inventario: solo el texto escrito.
    LectorCargas::assertPrompted(fn ($p) => $p->contains('10 mod A15 oled 12.000') && ! $p->contains('30000'));
    clComo($this->socio)->get(route('panel'))->assertInertia(fn ($p) => $p->where('clini_sin_confirmar', [$c->id]));
    clComo($this->admin)->get(route('panel'))->assertInertia(fn ($p) => $p->where('clini_sin_confirmar', []));
    clComo($this->socio)->get(route('panel.clini.show', $c))->assertOk()->assertInertia(fn ($p) => $p->where('carga.renglones.0.articulo.id', $this->a15->id));
});

test('lo que la IA devuelve mal queda vacío y el costo en dólares no se toma como pesos', function () {
    $c = clCargar([clLeido(['cantidad' => -3, 'costo' => '12.000', 'calidad' => 'PREMIUM', 'categoria' => 'nave']), clLeido(['cantidad' => null, 'costo' => '9.50', 'moneda' => 'USD'])]);
    [$a, $b] = $c->renglones()->get()->all();

    expect($a->cantidad)->toBeNull()->and($a->costo)->toBeNull()->and($a->leido['calidad'])->toBeNull()->and($a->leido['categoria'])->toBeNull()
        ->and($b->cantidad)->toBeNull()->and($b->costo)->toBeNull()->and($b->leido['costo'])->toBe('9.50');
    clComo($this->socio)->get(route('panel.clini.show', $c))->assertInertia(fn ($p) => $p->where('carga.renglones.1.leido.en_dolares', '9.50'));
});

test('si la IA falla o no encuentra productos no se guarda la carga ni el PDF, y la lectura se cuenta', function (Closure|array $respuesta) {
    LectorCargas::fake($respuesta instanceof Closure ? $respuesta : [$respuesta]);
    clComo($this->socio)->post(route('panel.clini.store'), ['archivo' => clPdf()])->assertSessionHasErrors('texto');

    expect(CliniCarga::count())->toBe(0)->and(Storage::disk('local')->allFiles())->toBe([])->and(DB::table('clini_usos')->count())->toBe(1);
})->with([
    'servicio caído' => [fn () => fn () => throw new RuntimeException('sin conexión')],
    'respuesta sin renglones' => [['proveedor' => null, 'comprobante' => null]],
    'lista vacía' => [['proveedor' => null, 'comprobante' => null, 'renglones' => []]],
]);

test('hay un límite de lecturas por persona y por día', function () {
    config(['clini.lecturas_por_dia' => 1]);
    clCargar([clLeido()]);
    clComo($this->socio)->post(route('panel.clini.store'), ['texto' => 'otra lista'])->assertSessionHasErrors('texto');
    expect(CliniCarga::count())->toBe(1);
    clCargar([clLeido()], $this->admin); // el de otra persona no se toca
    $this->travel(1)->days();
    clCargar([clLeido()]);
});

test('se pide un texto o un PDF de hasta 2 MB', function (string $caso) {
    $datos = match ($caso) {
        'nada' => [],
        'otro tipo de archivo' => ['archivo' => UploadedFile::fake()->create('lista.exe', 10, 'application/octet-stream')],
        'muy pesado' => ['archivo' => UploadedFile::fake()->create('lista.pdf', 2049, 'application/pdf')],
    };
    clComo($this->socio)->post(route('panel.clini.store'), $datos)->assertSessionHasErrors();
    LectorCargas::assertNeverPrompted();
})->with(['nada', 'otro tipo de archivo', 'muy pesado']);

test('más renglones que el tope: entran los primeros y se avisa', function () {
    config(['clini.renglones' => 2]);
    $c = clCargar([clLeido(), clLeido(), clLeido()]);
    expect($c->renglones()->count())->toBe(2)->and($c->aviso)->toContain('faltan los últimos 1');
});

test('el gasto de cada lectura se estima con los precios configurados', function () {
    config(['clini.precios' => ['x' => ['0.10', '0.50']]]);
    expect(Lectura::costo('x', 10000, 4000))->toBe('0.003000')->and(Lectura::costo('otro', 10000, 4000))->toBe('0.000000');
});

test('si la clave llegó a su límite de gasto, lo dice', function () {
    LectorCargas::fake(fn () => throw new RequestException(new ClientResponse(new Psr7Response(403, [], '{"error":{"message":"Key limit exceeded"}}'))));
    clComo($this->socio)->post(route('panel.clini.store'), ['texto' => 'lista'])->assertSessionHasErrors(['texto' => 'El servicio de IA rechazó la clave: no tiene saldo o llegó a su límite de gasto. No se cargó nada; avisale al Programador.']);
});

// ------------------------------------------------------------------ Coincidencias

test('cada renglón queda encontrado, dudoso o nuevo', function (array $leido, string $coincidencia, array $candidatos) {
    clArticulo('Galaxy A10', ['calidad' => 'OLED', 'con_marco' => true]);
    clArticulo('Galaxy A10', ['calidad' => 'INCELL']);
    ArticuloInventario::create(['categoria' => 'insumo', 'modelo' => 'Estaño 0,5 mm', 'precio_venta' => 100, 'stock' => 1, 'activo' => true]);
    ArticuloInventario::query()->whereKey($this->a155g->id)->update(['activo' => $leido['activo_5g'] ?? true]);
    $r = clCargar([clLeido(array_diff_key($leido, ['activo_5g' => 1]))])->renglones()->sole();

    $nombres = ArticuloInventario::query()->whereIn('id', $r->candidatos)->orderBy('id')->get()->map(fn ($a) => Stock::nombre($a))->all();
    expect($r->coincidencia)->toBe($coincidencia)->and($nombres)->toBe($candidatos)
        ->and($r->articulo_inventario_id !== null)->toBe($coincidencia === 'encontrado');
})->with([
    'el mismo' => [['modelo' => 'Galaxy a15'], 'encontrado', ['SAMSUNG Galaxy A15 OLED']],
    'A15 no es A15 5G' => [['modelo' => 'A15 5G'], 'encontrado', ['SAMSUNG Galaxy A15 5G OLED']],
    'A15 5G dado de baja no cae en A15' => [['modelo' => 'A15 5G', 'activo_5g' => false], 'nuevo', []],
    'sin calidad escrita' => [['calidad' => null], 'dudoso', ['SAMSUNG Galaxy A15 OLED']],
    'sin marca' => [['marca' => null], 'dudoso', ['SAMSUNG Galaxy A15 OLED']],
    'falta saber el marco' => [['modelo' => 'A10'], 'dudoso', ['SAMSUNG Galaxy A10 OLED C/M']],
    'con marco' => [['modelo' => 'A10', 'con_marco' => true], 'encontrado', ['SAMSUNG Galaxy A10 OLED C/M']],
    'varios posibles' => [['modelo' => 'A10', 'calidad' => null], 'dudoso', ['SAMSUNG Galaxy A10 OLED C/M', 'SAMSUNG Galaxy A10 INCELL']],
    'otra calidad es nuevo, con sugerencia' => [['calidad' => 'ORIGINAL'], 'nuevo', ['SAMSUNG Galaxy A15 OLED']],
    'otra categoría' => [['categoria' => 'bateria', 'calidad' => null], 'nuevo', []],
    'insumo por su nombre' => [['modelo' => null, 'marca' => null, 'nombre' => 'ESTAÑO 0,5 MM', 'categoria' => 'insumo', 'calidad' => null], 'encontrado', ['Insumo Estaño 0,5 mm']],
    'insumo de otra medida' => [['modelo' => null, 'marca' => null, 'nombre' => 'Estaño 0,3 mm', 'categoria' => 'insumo', 'calidad' => null], 'nuevo', []],
]);

// ------------------------------------------------------------------ Confirmar

test('confirmar como compra: stock, costo, deuda y asientos; una sola vez', function () {
    $c = clCargar([clLeido(), clLeido(['modelo' => 'A15 5G', 'cantidad' => 3, 'costo' => '20000.50'])]);
    $datos = ['destino' => 'compra', 'proveedor_id' => $this->proveedor->id, 'comprobante_tipo' => 'remito', 'comprobante_numero' => 'R-15'];
    clConfirmar($c, $datos)->assertSessionHasNoErrors();

    expect($this->a15->fresh()->stock)->toBe(12)->and($this->a155g->fresh()->stock)->toBe(7)
        ->and(Costos::actual('articulo', $this->a15->id))->toBe('12000.00')
        ->and((float) $this->a15->fresh()->precio_venta)->toBe(30000.0)
        ->and(Tesoreria::saldoProveedor($this->proveedor->id)['deuda'])->toBe('180001.50')
        ->and($c->fresh()->estado)->toBe('confirmada')->and($c->fresh()->compra_id)->toBe(ProveedorMovimiento::query()->sole()->id);

    clConfirmar($c, $datos)->assertSessionHasErrors('renglones');
    expect($this->a15->fresh()->stock)->toBe(12)->and(ProveedorMovimiento::count())->toBe(1);
    Contabilidad::sincronizar();
    expect(Invariantes::balance()['estado'])->toBe('ok')->and(Stock::diferencias())->toBe([]);
});

test('confirmar como solo ingreso suma unidades, sin deuda ni cambio de costo', function () {
    $c = clCargar([clLeido(['costo' => null])]);
    clConfirmar($c, ['destino' => 'ingreso'])->assertSessionHasNoErrors();

    $m = clMovimientos()->sole();
    expect($this->a15->fresh()->stock)->toBe(12)->and($m->tipo)->toBe('ingreso_mercaderia')->and($m->origen_type)->toBe('clini_carga')->and($m->user_id)->toBe($this->socio->id)
        ->and(ProveedorMovimiento::count())->toBe(0)->and(Costos::actual('articulo', $this->a15->id))->toBeNull();
});

test('con algo sin resolver no se confirma nada', function (array $leido, array $datos, string $campo) {
    $c = clCargar([clLeido(), clLeido($leido)]);
    clConfirmar($c, array_map(fn ($v) => $v instanceof Closure ? $v() : $v, $datos))->assertSessionHasErrors($campo);
    expect($c->fresh()->estado)->toBe('borrador')->and($this->a15->fresh()->stock)->toBe(2)->and(clMovimientos())->toBeEmpty()->and(ProveedorMovimiento::count())->toBe(0);
})->with([
    'artículo' => [['modelo' => 'S99'], ['destino' => 'ingreso'], 'renglones.1.articulo_id'],
    'cantidad' => [['cantidad' => null], ['destino' => 'ingreso'], 'renglones.1.cantidad'],
    'costo de una compra' => [['costo' => null], ['destino' => 'compra', 'proveedor_id' => fn () => test()->proveedor->id], 'renglones.1.costo'],
    'proveedor' => [[], ['destino' => 'compra'], 'proveedor_id'],
    'destino' => [[], [], 'destino'],
]);

test('el borrador se corrige: cambia, agrega y quita renglones, y guarda', function () {
    $c = clCargar([clLeido(), clLeido(['modelo' => 'S99'])]);
    [$a] = $c->renglones()->get()->all();
    clComo($this->socio)->put(route('panel.clini.update', $c), ['renglones' => [
        ['id' => $a->id, 'articulo_id' => $this->a15->id, 'cantidad' => 4, 'costo' => '11500,50'],
        ['id' => null, 'articulo_id' => $this->a155g->id, 'cantidad' => '', 'costo' => ''],
    ]])->assertSessionHasNoErrors();

    $filas = $c->renglones()->get();
    expect($filas)->toHaveCount(2)->and($filas[0]->cantidad)->toBe(4)->and((float) $filas[0]->costo)->toBe(11500.5)->and($filas[0]->leido['cantidad'])->toBe(10)
        ->and($filas[1]->articulo_inventario_id)->toBe($this->a155g->id)->and($filas[1]->leido)->toBeNull()->and($this->a15->fresh()->stock)->toBe(2);
});

test('un renglón de otra carga no se modifica', function () {
    $ajena = clCargar([clLeido()], $this->admin);
    $mia = clCargar([clLeido()]);
    clComo($this->socio)->put(route('panel.clini.update', $mia), ['renglones' => clFilas($ajena, ['cantidad' => 99])])->assertSessionHasNoErrors();
    expect($ajena->renglones()->sole()->cantidad)->toBe(10);
});

test('un artículo nuevo creado desde Clini nace con stock 0 y entra con la carga', function () {
    $c = clCargar([clLeido(['modelo' => null, 'marca' => null, 'nombre' => 'Flux 10 ml', 'categoria' => 'insumo', 'calidad' => null])]);
    $id = clComo($this->socio)->postJson(route('panel.clini.articulos.store'), ['categoria' => 'insumo', 'nombre' => 'Flux 10 ml', 'precio_venta' => '0', 'stock' => 0, 'stock_minimo' => 0, 'en_camino' => 0, 'activo' => true])
        ->assertOk()->json('id');
    expect(ArticuloInventario::findOrFail($id)->stock)->toBe(0);
    clConfirmar($c, ['destino' => 'ingreso', 'renglones' => clFilas($c, ['articulo_id' => $id])])->assertSessionHasNoErrors();
    expect(ArticuloInventario::findOrFail($id)->stock)->toBe(10);
});

test('el artículo nuevo desde Clini queda con el proveedor de la carga y el costo leído, sin convertir monedas', function () {
    $enPesos = Proveedor::create(['nombre' => 'PROV PESOS', 'activo' => true]);
    $enDolares = Proveedor::create(['nombre' => 'PROV DOLARES', 'moneda' => 'USD', 'activo' => true]);
    $alta = fn (string $nombre, array $extra) => clComo($this->socio)->postJson(route('panel.clini.articulos.store'), [
        'categoria' => 'insumo', 'nombre' => $nombre, 'precio_venta' => '0', 'stock' => 0, 'stock_minimo' => 0, 'en_camino' => 0, 'activo' => true,
    ] + $extra)->assertOk();
    $pivote = fn (int $id) => DB::table('articulo_proveedor')->where('articulo_inventario_id', $id)->first();

    // Costo en pesos con un proveedor en pesos: se guarda como su costo y queda preferido.
    $r = $alta('Flux 10 ml', ['clini_proveedor_id' => $enPesos->id, 'clini_costo' => '1250.50', 'clini_moneda' => 'ARS']);
    expect($r->json('costo_guardado'))->toBeTrue()
        ->and((int) $pivote($r->json('id'))->proveedor_id)->toBe($enPesos->id)
        ->and(Dinero::normalizar((string) $pivote($r->json('id'))->coste_usdt))->toBe('1250.50')
        ->and((bool) $pivote($r->json('id'))->preferido)->toBeTrue();

    // En dólares con un proveedor en dólares: se guarda tal cual (US$ 12).
    $r = $alta('Estaño', ['clini_proveedor_id' => $enDolares->id, 'clini_costo' => '12', 'clini_moneda' => 'USD']);
    expect($r->json('costo_guardado'))->toBeTrue()->and(Dinero::normalizar((string) $pivote($r->json('id'))->coste_usdt))->toBe('12.00');

    // En dólares con un proveedor en pesos: queda el proveedor, sin costo (nunca se convierte).
    $r = $alta('Malla', ['clini_proveedor_id' => $enPesos->id, 'clini_costo' => '12', 'clini_moneda' => 'USD']);
    expect($r->json('costo_guardado'))->toBeFalse()
        ->and((int) $pivote($r->json('id'))->proveedor_id)->toBe($enPesos->id)
        ->and($pivote($r->json('id'))->coste_usdt)->toBeNull();

    // Sin proveedor, como antes; un proveedor inactivo no se acepta.
    $r = $alta('Alcohol', []);
    expect($r->json('costo_guardado'))->toBeNull()->and($pivote($r->json('id')))->toBeNull();
    $inactivo = Proveedor::create(['nombre' => 'PROV VIEJO', 'activo' => false]);
    clComo($this->socio)->postJson(route('panel.clini.articulos.store'), ['categoria' => 'insumo', 'nombre' => 'Pinza', 'precio_venta' => '0', 'stock' => 0,
        'stock_minimo' => 0, 'en_camino' => 0, 'activo' => true, 'clini_proveedor_id' => $inactivo->id])->assertJsonValidationErrors('clini_proveedor_id');
});

test('cada renglón trae lo leído para completar el alta rápida', function () {
    $c = clCargar([clLeido(['marca' => 'SAMSUNG', 'modelo' => 'A13', 'calidad' => 'OLED', 'con_marco' => true, 'color' => 'Azul'])]);
    clComo($this->socio)->get(route('panel.clini.show', $c))->assertInertia(fn ($p) => $p
        ->where('carga.renglones.0.leido.marca', 'SAMSUNG')
        ->where('carga.renglones.0.leido.modelo', 'A13')
        ->where('carga.renglones.0.leido.calidad', 'OLED')
        ->where('carga.renglones.0.leido.con_marco', true)
        ->where('carga.renglones.0.leido.color', 'Azul'));
});

// ------------------------------------------------------------------ PDF, descartar y revertir

test('el PDF se guarda con la carga, lo abre quien la ve y se borra al descartar', function () {
    clSimular([clLeido()]);
    clComo($this->socio)->post(route('panel.clini.store'), ['archivo' => clPdf()])->assertSessionHasNoErrors();
    $c = CliniCarga::query()->sole();
    Storage::disk('local')->assertExists($c->archivo_ruta);
    LectorCargas::assertPrompted(fn ($p) => count($p->attachments) === 1);

    clComo($this->socio)->get(route('panel.clini.archivo', $c))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    clComo(e17Usuario('socio'))->get(route('panel.clini.archivo', $c))->assertForbidden();
    clComo($this->socio)->post(route('panel.clini.descartar', $c))->assertSessionHasNoErrors();
    Storage::disk('local')->assertMissing($c->archivo_ruta);
    expect($c->fresh()->estado)->toBe('descartada');
    clConfirmar($c, ['destino' => 'ingreso'])->assertSessionHasErrors('renglones');
    clComo($this->socio)->get(route('panel.clini.archivo', $c))->assertNotFound();
});

test('revertir es del Programador y devuelve el stock y la deuda', function (array $datos) {
    $c = clCargar([clLeido()]);
    clConfirmar($c, array_map(fn ($v) => $v instanceof Closure ? $v() : $v, $datos))->assertSessionHasNoErrors();
    clComo($this->socio)->post(route('panel.clini.revertir', $c), ['motivo' => 'Se cargó dos veces'])->assertForbidden();
    clComo($this->admin)->post(route('panel.clini.revertir', $c), ['motivo' => 'Se cargó dos veces'])->assertSessionHasNoErrors();

    expect($this->a15->fresh()->stock)->toBe(2)->and($c->fresh()->estado)->toBe('revertida')->and(Tesoreria::saldoProveedor($this->proveedor->id)['deuda'])->toBe('0.00')
        ->and(Stock::diferencias())->toBe([]);
    clComo($this->admin)->post(route('panel.clini.revertir', $c), ['motivo' => 'Se cargó dos veces'])->assertSessionHasErrors('motivo');
})->with([
    'compra' => [['destino' => 'compra', 'proveedor_id' => fn () => test()->proveedor->id]],
    'ingreso' => [['destino' => 'ingreso']],
]);

test('no se revierte si las unidades ya se usaron', function () {
    $c = clCargar([clLeido()]);
    clConfirmar($c, ['destino' => 'ingreso'])->assertSessionHasNoErrors();
    DB::transaction(fn () => Stock::mover($this->a15->fresh(), -11, 'ajuste_manual', null, $this->admin));
    clComo($this->admin)->post(route('panel.clini.revertir', $c), ['motivo' => 'Se cargó dos veces'])->assertSessionHasErrors('motivo');
    expect($c->fresh()->estado)->toBe('confirmada')->and($this->a15->fresh()->stock)->toBe(1);
});

test('si la compra ya se revirtió desde Proveedores, la carga lo avisa y no saca el stock dos veces', function () {
    $c = clCargar([clLeido()]);
    clConfirmar($c, ['destino' => 'compra', 'proveedor_id' => $this->proveedor->id])->assertSessionHasNoErrors();
    clComo($this->admin)->post(route('panel.finanzas.proveedores.revertir', $c->fresh()->compra_id), ['motivo' => 'Remito equivocado'])->assertSessionHasNoErrors();
    clComo($this->socio)->get(route('panel.clini.show', $c))->assertInertia(fn ($p) => $p->where('carga.compra_revertida', true));
    clComo($this->admin)->post(route('panel.clini.revertir', $c), ['motivo' => 'Remito equivocado'])->assertSessionHasNoErrors();
    expect($this->a15->fresh()->stock)->toBe(2);
});

// ------------------------------------------------------------------ Permisos

test('la usan Programador y socios; cada socio ve solo lo suyo y el Programador, todo', function () {
    $c = clCargar([clLeido()]);
    foreach (['vendedor', 'tecnico', 'asistente'] as $rol) {
        $u = e17Usuario($rol);
        clComo($u)->get(route('panel.clini.index'))->assertForbidden();
        clComo($u)->get(route('panel.clini.show', $c))->assertForbidden();
        clComo($u)->post(route('panel.clini.store'), ['texto' => 'lista'])->assertForbidden();
        clConfirmar($c, ['destino' => 'ingreso'], $u)->assertForbidden();
        clComo($u)->postJson(route('panel.clini.articulos.store'), [])->assertForbidden();
    }
    $otro = e17Usuario('socio');
    clComo($otro)->get(route('panel.clini.index'))->assertInertia(fn ($p) => $p->has('cargas.data', 0));
    clComo($otro)->get(route('panel.clini.show', $c))->assertForbidden();
    clComo($otro)->put(route('panel.clini.update', $c), ['renglones' => []])->assertForbidden();
    clComo($otro)->post(route('panel.clini.descartar', $c))->assertForbidden();
    clConfirmar($c, ['destino' => 'ingreso'], $otro)->assertForbidden();
    expect($c->fresh()->estado)->toBe('borrador')->and($c->renglones()->count())->toBe(1);
    clComo($this->admin)->get(route('panel.clini.index'))->assertInertia(fn ($p) => $p->has('cargas.data', 1));
    clComo($this->admin)->get(route('panel.clini.show', $c))->assertOk();

    // Fuera de Clini, el socio sigue igual.
    clComo($this->socio)->post(route('panel.inventario.store'), [])->assertForbidden();
    clComo($this->socio)->post(route('panel.finanzas.proveedores.store', $this->proveedor), [])->assertForbidden();
});

// ------------------------------------------------------------------ MODO AVATAR

test('MODO AVATAR: corregir reabre la carga revirtiendo lo que movió, y eliminar la borra con su PDF', function () {
    clSimular([clLeido()]);
    clComo($this->socio)->post(route('panel.clini.store'), ['archivo' => clPdf()])->assertSessionHasNoErrors();
    $c = CliniCarga::query()->sole();
    clConfirmar($c, ['destino' => 'ingreso'])->assertSessionHasNoErrors();
    $reabrir = fn (User $u) => clComo($u)->post(route('panel.avatar.clini.reabrir', $c), ['motivo' => 'Eran cuatro unidades']);
    $eliminar = fn (User $u) => clComo($u)->post(route('panel.avatar.clini.eliminar', $c), ['motivo' => 'Carga repetida']);
    $reabrir($this->admin)->assertForbidden(); // apagado
    $eliminar($this->admin)->assertForbidden();
    $this->admin->forceFill(['preferencias' => ['avatar' => true]])->save();
    ModoAvatar::olvidar();
    $reabrir($this->socio)->assertForbidden();
    $eliminar($this->socio)->assertForbidden();

    $reabrir($this->admin)->assertSessionHasNoErrors();
    expect($c->fresh()->estado)->toBe('borrador')->and($this->a15->fresh()->stock)->toBe(2);
    clConfirmar($c, ['destino' => 'ingreso', 'renglones' => clFilas($c, ['cantidad' => 4])])->assertSessionHasNoErrors();
    expect($this->a15->fresh()->stock)->toBe(6);

    $eliminar($this->admin)->assertSessionHasNoErrors();
    expect($this->a15->fresh()->stock)->toBe(2)->and(CliniCarga::count())->toBe(0)->and(DB::table('clini_renglones')->count())->toBe(0)->and(Stock::diferencias())->toBe([])
        ->and(AvatarIntervencion::query()->orderBy('id')->pluck('operacion')->all())->toBe(['clini_reabrir', 'clini_eliminar']);
    Storage::disk('local')->assertMissing($c->archivo_ruta);
    clComo($this->admin)->get(route('panel.avatar.index'))->assertOk();
});

test('MODO AVATAR: al eliminar un proveedor, el borrador que lo tenía queda sin proveedor', function () {
    $c = clCargar([clLeido()]);
    $this->admin->forceFill(['preferencias' => ['avatar' => true]])->save();
    ModoAvatar::olvidar();
    Proveedores::eliminar($this->proveedor, new Intervencion($this->admin, 'Proveedor repetido'));
    expect($c->fresh()->proveedor_id)->toBeNull()->and($c->fresh()->proveedor_leido)->toBe('Byte');
});

// ------------------------------------------------------------------ Base sin la migración

test('sin la migración, la sección avisa y el resto funciona', function () {
    (require database_path('migrations/2027_01_02_100000_clini_cargas.php'))->down();
    Clini::olvidar();
    clComo($this->socio)->get(route('panel.clini.index'))->assertOk()->assertInertia(fn ($p) => $p->where('disponible', false));
    clComo($this->socio)->post(route('panel.clini.store'), ['texto' => 'lista'])->assertSessionHasErrors('migracion');
    clComo($this->socio)->get(route('panel'))->assertOk();
    LectorCargas::assertNeverPrompted();
});
