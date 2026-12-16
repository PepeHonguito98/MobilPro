<?php

/**
 * La DEMO funciona igual que la base real: misma estructura, misma configuración e inventario copiados y las mismas
 * pantallas. Solo son ficticios los clientes y las operaciones.
 */

use App\Models\ArticuloFoto;
use App\Models\ArticuloInventario;
use App\Models\CajaMovimiento;
use App\Models\CuentaFinanciera;
use App\Models\Dispositivo;
use App\Models\Marca;
use App\Models\Proveedor;
use App\Models\User;
use App\Support\Demo\ComparacionDemo;
use App\Support\Demo\ModoDemo;
use App\Support\Demo\PreparadorDemo;
use App\Support\Demo\ReinicioDemo;
use App\Support\Esquema\ArticuloFotos;
use App\Support\Finanzas\Contabilidad;
use App\Support\Inventario\FotosArticulo;
use App\Support\Tesoreria\CuentaDesconocida;
use App\Support\Tesoreria\Cuentas;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

beforeEach(function () {
    $this->sinRolImplicito();
    config(['simulacion.personas' => false, 'simulacion.habilitada' => false]); // como en el local (phpunit.xml lo enciende)
    Storage::fake('local');
    ArticuloFotos::olvidar();
    Contabilidad::olvidarCuentas();
    $this->admin = e17Usuario('admin_programador');

    // Configuración como la de la base real: cuentas del sistema ya creadas, cuenta en divisa, proveedor con moneda y gasto, foto.
    CuentaDesconocida::crear($this->admin, 'transferencia');
    CuentaDesconocida::crear($this->admin, 'efectivo');
    $divisa = DB::table('divisas')->insertGetId(['codigo' => 'USDT', 'nombre' => 'Tether', 'activa' => true, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('divisa_cotizaciones')->insert(['divisa_id' => $divisa, 'valor' => 1500, 'vigente_desde' => now()->toDateString(),
        'registrada_por' => $this->admin->id, 'created_at' => now(), 'updated_at' => now()]);
    $this->banco = Cuentas::crearCuenta(['nombre' => 'Banco propio', 'tipo' => 'banco', 'alias' => 'alias.verdadero', 'cbu' => str_repeat('1', 22),
        'titular' => 'Titular Verdadero', 'identificador' => '123'], $this->admin);
    $this->proveedor = Proveedor::create(['nombre' => 'Proveedor Real', 'activo' => true, 'moneda' => 'USDT']);
    DB::table('proveedor_gastos')->insert(['proveedor_id' => $this->proveedor->id, 'nombre' => 'Envío', 'porcentaje' => 5, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('socios')->insert(['nombre' => 'Socia', 'activo' => true, 'created_at' => now(), 'updated_at' => now()]);

    $marca = Marca::obtenerOCrear('SAMSUNG');
    $d = Dispositivo::create(['marca_id' => $marca->id, 'modelo' => 'Galaxy A13', 'clave' => Dispositivo::claveDe('SAMSUNG', 'Galaxy A13')]);
    $this->articulo = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'Galaxy A13', 'marca_id' => $marca->id, 'precio_venta' => 20000,
        'stock' => 60, 'activo' => true, 'calidad' => 'OLED']);
    DB::table('articulo_dispositivo')->insert(['articulo_inventario_id' => $this->articulo->id, 'dispositivo_id' => $d->id, 'principal' => true,
        'created_at' => now(), 'updated_at' => now()]);
    $this->ruta = "inventario/{$this->articulo->id}/foto.png";
    Storage::disk('local')->put($this->ruta, 'imagen');
    ArticuloFoto::create(['articulo_inventario_id' => $this->articulo->id, 'ruta' => $this->ruta, 'nombre_original' => 'foto.png', 'mime' => 'image/png',
        'tamano' => 6, 'orden' => 1, 'principal' => true, 'user_id' => $this->admin->id]);
});

afterEach(fn () => ArticuloFotos::olvidar());

function dirEnDemo(User $u): User
{
    $u->forceFill(['preferencias' => ['simulacion' => true]])->save();

    return $u->fresh();
}

test('la demo copia la configuración y el inventario de la real, sin los datos bancarios', function () {
    PreparadorDemo::preparar();

    $demo = DB::connection('demo');
    foreach (['entidades_financieras', 'cuentas_contables', 'medio_cuenta', 'divisas', 'divisa_cotizaciones', 'proveedor_gastos', 'socios', 'tipos_equipo', 'fallas',
        'alicuotas', 'articulo_fotos', 'articulos_inventario', 'proveedores'] as $tabla) {
        expect($demo->table($tabla)->orderBy('id')->pluck('id')->all())->toBe(DB::table($tabla)->orderBy('id')->pluck('id')->all(), $tabla);
    }
    expect($demo->table('cuentas_financieras')->orderBy('id')->pluck('cuenta_contable_id', 'nombre')->all())
        ->toBe(DB::table('cuentas_financieras')->orderBy('id')->pluck('cuenta_contable_id', 'nombre')->all());
    $banco = $demo->table('cuentas_financieras')->where('nombre', 'Banco propio')->first();
    expect([$banco->alias, $banco->cbu, $banco->titular, $banco->identificador])->toBe([null, null, null, null])
        ->and($this->banco->fresh()->alias)->toBe('alias.verdadero');
});

test('con las cuentas del sistema ya creadas, la demo se carga y se reinicia dos veces igual', function () {
    PreparadorDemo::preparar();
    $this->artisan('demo:cargar')->assertSuccessful();
    $estado = fn () => ModoDemo::usar(fn () => [
        'cuentas' => CuentaFinanciera::query()->orderBy('id')->pluck('nombre')->all(),
        'sin_cuenta' => CajaMovimiento::query()->whereIn('medio', ['efectivo', 'transferencia'])->whereNull('cuenta_financiera_id')->count(),
        'ventas' => DB::table('ventas')->count(), 'divisas' => DB::table('divisas')->count(), 'fallas' => DB::table('fallas')->count(),
    ]);
    $antes = $estado();
    expect($antes['cuentas'])->toBe(CuentaFinanciera::query()->orderBy('id')->pluck('nombre')->all())
        ->and($antes['sin_cuenta'])->toBe(0)->and($antes['ventas'])->toBe(20);

    ReinicioDemo::restaurar();
    expect($estado())->toBe($antes);
    ReinicioDemo::restaurar();
    expect($estado())->toBe($antes);
});

test('quitar una foto en la demo no borra el archivo de la real', function () {
    PreparadorDemo::preparar();
    Storage::disk('local')->assertExists('demo/'.$this->ruta);

    ModoDemo::usar(function () {
        $foto = ArticuloFoto::query()->sole();
        expect($foto->ruta)->toBe('demo/'.$this->ruta);
        FotosArticulo::quitar(ArticuloInventario::query()->findOrFail($foto->articulo_inventario_id), $foto->id, $this->admin);
    });

    Storage::disk('local')->assertMissing('demo/'.$this->ruta);
    Storage::disk('local')->assertExists($this->ruta);
    expect(ArticuloFoto::count())->toBe(1);
});

test('una foto real cuyo archivo falta no se copia', function () {
    Storage::disk('local')->delete($this->ruta);
    PreparadorDemo::preparar();
    expect(DB::connection('demo')->table('articulo_fotos')->count())->toBe(0);
});

test('en DEMO se eligen las cuentas que se ven y no cambia la elección de PRODUCCIÓN', function () {
    PreparadorDemo::preparar();
    $this->actingAs(dirEnDemo($this->admin))->put(route('panel.finanzas.cuentas.seleccion'), ['ocultas' => [$this->banco->id]])
        ->assertSessionHasNoErrors()->assertSessionMissing('error');
    expect($this->admin->fresh()->preferencias['cuentas_ocultas'])->toBe(['demo' => [$this->banco->id]]);
});

test('toda tabla está clasificada: se copia, es propia de la demo o se conserva', function () {
    expect(ComparacionDemo::sinClasificar())->toBe([]);
});

test('demo:verificar falla si faltan migraciones, columnas o datos de la real', function () {
    PreparadorDemo::preparar();
    $this->artisan('demo:verificar')->assertSuccessful();

    DB::table('proveedores')->insert(['nombre' => 'Proveedor Nuevo', 'activo' => true, 'created_at' => now(), 'updated_at' => now()]);
    $this->artisan('demo:verificar')->expectsOutputToContain('proveedores')->assertFailed();
    DB::table('proveedores')->where('nombre', 'Proveedor Nuevo')->delete();

    Schema::connection('demo')->table('proveedor_gastos', fn ($t) => $t->dropColumn('orden'));
    $this->artisan('demo:verificar')->expectsOutputToContain('proveedor_gastos.orden')->assertFailed();

    DB::connection('demo')->table('migrations')->where('migration', '2026_12_29_220000_articulo_fotos')->delete();
    $this->artisan('demo:verificar')->expectsOutputToContain('2026_12_29_220000_articulo_fotos')->assertFailed();
    $this->actingAs($this->admin)->get(route('panel.ajustes.preferencias'))
        ->assertInertia(fn ($p) => $p->where('modo_simulacion.migraciones_pendientes', 1));
});

test('todas las pantallas del panel abren en DEMO con los mismos datos disponibles que en PRODUCCIÓN', function () {
    PreparadorDemo::preparar();
    $rutas = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($r) => in_array('GET', $r->methods(), true) && str_starts_with($r->uri(), 'panel') && ! str_contains($r->uri(), '{')
            && ! str_starts_with($r->uri(), 'panel/simulacion'))
        ->map(fn ($r) => '/'.$r->uri())->push('/panel/inventario?por_pagina=100', '/panel/inventario/'.$this->articulo->id.'/editar',
            '/panel/finanzas/proveedores/'.$this->proveedor->id)->values();
    expect($rutas->count())->toBeGreaterThan(50);

    // Forma de la respuesta: estado, componente y, por dato, si viene vacío por falta de una función (null) o disponible.
    $forma = function (string $url): array {
        $r = $this->get($url);
        $pagina = $r->baseResponse instanceof Response && $r->original instanceof View ? ($r->original->getData()['page'] ?? null) : null;
        $datos = $pagina['props'] ?? [];
        unset($datos['simulacion'], $datos['entorno'], $datos['csrf_token'], $datos['reloj'], $datos['auth'], $datos['modo_simulacion']);
        unset($datos['planilla']); // las planillas de clientes se envían solo desde la real

        return ['estado' => $r->status(), 'componente' => $pagina['component'] ?? null, 'datos' => array_map(fn ($v) => $v === null ? 'no disponible' : get_debug_type($v), $datos)];
    };

    $leer = fn (User $u) => $rutas->mapWithKeys(function ($url) use ($forma, $u) {
        auth()->forgetGuards();
        $this->actingAs($u->fresh());

        return [$url => $forma($url)];
    })->all();

    $real = $leer($this->admin);
    $demo = $leer(dirEnDemo($this->admin));
    foreach ($real as $url => $esperado) {
        expect($demo[$url])->toBe($esperado, $url);
    }
});
