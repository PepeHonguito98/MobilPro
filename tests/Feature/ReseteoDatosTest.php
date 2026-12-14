<?php

/**
 * Reseteo selectivo de datos (Administración → Reseteo de datos).
 *
 * En los tests la base operativa es la SQLite de pruebas, que el reseteo trata como «real»
 * (no hay modo simulación activo): por eso cada test que ejecuta un reseteo enciende
 * reseteo.permitir_base_real, y un test aparte comprueba que sin esa protección está bloqueado.
 */

use App\Models\ArticuloInventario;
use App\Models\Auditoria;
use App\Models\Cliente;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Models\UsuarioRol;
use App\Models\Venta;
use App\Support\Finanzas\Contabilidad;
use App\Support\Reseteo\ReseteoDatos;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->programador = e17Usuario('admin_programador');
});

/** Venta con cobro en efectivo (genera detalle, pago, caja, cuenta corriente y stock). */
function rsVenta(User $u, ?Cliente $cliente, ArticuloInventario $a, int $cantidad): Venta
{
    auth()->forgetGuards();
    test()->actingAs($u)->post(route('panel.ventas.store'), [
        'cliente_id' => $cliente?->id,
        'lineas' => [['tipo' => 'articulo', 'id' => $a->id, 'cantidad' => $cantidad]],
        'pagos' => [['medio' => 'efectivo', 'importe' => (string) (10000 * $cantidad)]],
        'descuento' => '0',
    ])->assertSessionHasNoErrors();

    return Venta::latest('id')->firstOrFail();
}

/** Escenario con una venta, una orden con seña, un cliente sin operaciones y un ingreso de caja ajeno. */
function rsEscenario(User $u): array
{
    $articulo = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A10', 'precio_venta' => 10000, 'stock' => 10, 'activo' => true, 'calidad' => 'INCELL', 'costo' => 4000]);
    $cliente = Cliente::create(['nombre' => 'Laura', 'apellido' => 'Gómez']);
    $venta = rsVenta($u, $cliente, $articulo, 3);
    $orden = e17Orden($u, ['pago_inicial_importe' => '5000', 'pago_inicial_medio' => 'efectivo']);
    Cliente::create(['nombre' => 'Sin', 'apellido' => 'Operaciones']);
    // Movimiento de caja que no viene de clientes, órdenes ni ventas: nunca se borra.
    $ajeno = DB::table('caja_movimientos')->insertGetId([
        'fecha' => now(), 'tipo' => 'ingreso', 'sentido' => 1, 'importe' => 777, 'medio' => DB::table('caja_movimientos')->value('medio'),
        'concepto' => 'Ingreso ajeno', 'user_id' => $u->id, 'created_at' => now(), 'updated_at' => now(),
    ]);
    Contabilidad::sincronizar($u);

    return compact('articulo', 'cliente', 'venta', 'orden', 'ajeno');
}

function rsResetear(User $u, array $conjuntos, array $cambios = [])
{
    auth()->forgetGuards();
    test()->actingAs($u)->get(route('panel.reseteo.index'))->assertOk();
    $token = session('reseteo_datos_token');

    return test()->actingAs($u)->post(route('panel.reseteo.ejecutar'), array_merge([
        'conjuntos' => $conjuntos,
        'confirmacion' => ReseteoDatos::PALABRA,
        'base' => ReseteoDatos::entorno()['base'],
        'token' => $token,
    ], $cambios));
}

// ------------------------------------------------------------------ Acceso

test('solo admin_programador ve la pantalla y puede ejecutar; los demás roles reciben 403', function (?string $rol) {
    $otro = e17Usuario($rol);

    $this->actingAs($otro)->get(route('panel.reseteo.index'))->assertForbidden();
    $this->actingAs($otro)->post(route('panel.reseteo.ejecutar'), ['conjuntos' => ['ventas'], 'confirmacion' => 'RESETEAR', 'base' => 'x', 'token' => 'x'])->assertForbidden();
})->with(['socio' => ['socio'], 'vendedor' => ['vendedor'], 'técnico' => ['tecnico'], 'asistente' => ['asistente'], 'sin rol (registro público)' => [null]]);

test('sin sesión manda al login', function () {
    $this->get(route('panel.reseteo.index'))->assertRedirect(route('login'));
    $this->post(route('panel.reseteo.ejecutar'))->assertRedirect(route('login'));
});

test('la vista de otro rol no le quita el acceso al programador', function () {
    $this->actingAs($this->programador)->withSession(['vista_previa_rol' => 'vendedor'])
        ->get(route('panel.reseteo.index'))->assertOk();
});

test('la pantalla muestra el entorno, los conjuntos con sus cantidades y lo que se conserva', function () {
    rsEscenario($this->programador);

    $this->actingAs($this->programador)->get(route('panel.reseteo.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('Reseteo/Index')
            ->where('entorno.tipo', 'real')
            ->where('entorno.permitido', false)
            ->where('palabra', 'RESETEAR')
            ->has('conjuntos', 3)
            ->where('conjuntos.0.clave', 'ventas')
            ->where('conjuntos.2.arrastra', ['ventas', 'ordenes'])
            ->has('conserva')
            ->has('token'));
});

test('el reseteo no figura en el menú lateral (pedido del negocio): solo se llega por su dirección, protegida en el servidor', function () {
    $nav = file_get_contents(resource_path('js/layouts/admin/navigation.tsx'));
    $sidebar = file_get_contents(resource_path('js/layouts/admin/Sidebar.tsx'));

    expect($nav)->not->toContain('panel.reseteo.index')
        ->and($sidebar)->toContain('item.soloRol === rol');
});

// ------------------------------------------------------------------ Protecciones

test('sobre la base real está bloqueado si no se habilitó explícitamente: no borra nada', function () {
    rsEscenario($this->programador);

    rsResetear($this->programador, ['clientes'])->assertRedirect(route('panel.reseteo.index'))->assertSessionHas('error');

    expect(Venta::count())->toBe(1)->and(OrdenReparacion::count())->toBe(1)->and(Cliente::count())->toBe(2)
        ->and(Auditoria::query()->where('accion', 'datos.reseteo')->count())->toBe(0);
});

test('exige la palabra de seguridad exacta, la base que se vio y un token de un solo uso', function () {
    config(['reseteo.permitir_base_real' => true]);
    rsEscenario($this->programador);

    rsResetear($this->programador, ['ventas'], ['confirmacion' => 'resetear'])->assertSessionHasErrors('confirmacion');
    rsResetear($this->programador, ['ventas'], ['base' => 'otra_base'])->assertSessionHasErrors('base');
    rsResetear($this->programador, ['ventas'], ['conjuntos' => ['usuarios']])->assertSessionHasErrors('conjuntos.0');
    expect(Venta::count())->toBe(1);

    // Doble envío: el segundo POST con el mismo token no hace nada.
    $this->actingAs($this->programador)->get(route('panel.reseteo.index'));
    $token = session('reseteo_datos_token');
    $datos = ['conjuntos' => ['ventas'], 'confirmacion' => 'RESETEAR', 'base' => ReseteoDatos::entorno()['base'], 'token' => $token];
    $this->actingAs($this->programador)->post(route('panel.reseteo.ejecutar'), $datos)->assertSessionHas('success');
    $this->actingAs($this->programador)->post(route('panel.reseteo.ejecutar'), $datos)->assertSessionHasErrors('token');
    expect(Auditoria::query()->where('accion', 'datos.reseteo')->count())->toBe(1);
});

test('con otro reseteo en curso (candado tomado) no hace nada', function () {
    config(['reseteo.permitir_base_real' => true]);
    rsEscenario($this->programador);
    $candado = Cache::lock('reseteo-datos', 60);
    $candado->get();

    rsResetear($this->programador, ['ventas'])->assertSessionHas('error', 'Ya hay un reseteo en curso. Esperá a que termine.');
    expect(Venta::count())->toBe(1);
    $candado->release();
});

test('no borra asientos de un período contable cerrado: avisa y no toca nada', function () {
    config(['reseteo.permitir_base_real' => true]);
    rsEscenario($this->programador);
    $periodo = DB::table('asientos')->where('origen_clave', 'like', 'venta:%')->value('periodo');
    DB::table('periodos_contables')->insert(['periodo' => $periodo, 'estado' => 'cerrado', 'cerrado_at' => now(), 'cerrado_por' => $this->programador->id, 'created_at' => now(), 'updated_at' => now()]);

    rsResetear($this->programador, ['ventas'])->assertSessionHas('error', fn ($e) => str_contains($e, 'períodos contables cerrados'));
    expect(Venta::count())->toBe(1)->and(DB::table('venta_pagos')->count())->toBe(1);
});

// ------------------------------------------------------------------ Conjuntos

test('ventas: borra ventas y todo lo que generaron, devuelve el stock y no toca órdenes, clientes ni lo ajeno', function () {
    config(['reseteo.permitir_base_real' => true]);
    $e = rsEscenario($this->programador);
    expect($e['articulo']->fresh()->stock)->toBe(7);
    $usuarios = User::count();
    $roles = UsuarioRol::count();

    rsResetear($this->programador, ['ventas'])->assertSessionHas('success');

    foreach (['ventas', 'venta_detalles', 'venta_pagos'] as $t) {
        expect(DB::table($t)->count())->toBe(0, $t);
    }
    expect(DB::table('cliente_movimientos')->where('origen_type', 'venta')->count())->toBe(0)
        ->and(DB::table('caja_movimientos')->where('origen_type', 'venta')->count())->toBe(0)
        ->and(DB::table('inventario_movimientos')->where('origen_type', 'venta')->count())->toBe(0)
        ->and(DB::table('asientos')->where('origen_clave', 'like', '%venta:%')->count())->toBe(0)
        ->and($e['articulo']->fresh()->stock)->toBe(10)
        ->and(DB::table('numeradores')->where('clave', 'VT')->exists())->toBeFalse()
        // Lo demás queda.
        ->and(OrdenReparacion::count())->toBe(1)
        ->and(DB::table('orden_pagos')->count())->toBe(1)
        ->and(DB::table('cliente_movimientos')->where('origen_type', 'orden')->count())->toBeGreaterThan(0)
        ->and(Cliente::count())->toBe(2)
        ->and(DB::table('caja_movimientos')->where('id', $e['ajeno'])->exists())->toBeTrue()
        ->and(User::count())->toBe($usuarios)
        ->and(UsuarioRol::count())->toBe($roles)
        ->and(ArticuloInventario::count())->toBe(1);

    $audit = Auditoria::query()->where('accion', 'datos.reseteo')->sole();
    expect($audit->actor_id)->toBe($this->programador->id)
        ->and($audit->despues['conjuntos'])->toBe(['ventas'])
        ->and($audit->despues['borrados']['ventas'])->toBe(1);

    // La protección de los historiales inmutables vuelve a estar activa después del reseteo.
    expect(fn () => DB::table('cliente_movimientos')->delete())->toThrow(QueryException::class);
    expect(fn () => DB::table('inventario_movimientos')->delete())->toThrow(QueryException::class);

    // La numeración vuelve a empezar.
    expect(rsVenta($this->programador, null, $e['articulo'], 1)->numero)->toBe('VT-000001');
});

test('órdenes: borra las órdenes con sus tablas hijas, su seña y su caja; las ventas y los clientes quedan', function () {
    config(['reseteo.permitir_base_real' => true]);
    $e = rsEscenario($this->programador);
    expect(DB::table('orden_pagos')->count())->toBe(1);

    rsResetear($this->programador, ['ordenes'])->assertSessionHas('success');

    foreach (['ordenes_reparacion', 'orden_pagos', 'orden_estados_historial', 'orden_accesorios'] as $t) {
        expect(DB::table($t)->count())->toBe(0, $t);
    }
    expect(DB::table('cliente_movimientos')->where('origen_type', 'orden')->count())->toBe(0)
        ->and(DB::table('caja_movimientos')->where('origen_type', 'orden')->count())->toBe(0)
        ->and(Venta::count())->toBe(1)
        ->and(DB::table('venta_pagos')->count())->toBe(1)
        ->and(Cliente::count())->toBe(2)
        ->and(DB::table('caja_movimientos')->where('id', $e['ajeno'])->exists())->toBeTrue();
});

test('clientes: incluye órdenes y ventas, borra toda la cuenta corriente y conserva usuarios, roles, catálogo y lo ajeno', function () {
    config(['reseteo.permitir_base_real' => true]);
    $e = rsEscenario($this->programador);
    $usuarios = User::count();

    rsResetear($this->programador, ['clientes'])->assertSessionHas('success');

    foreach (['clientes', 'cliente_contactos', 'cliente_movimientos', 'ventas', 'ordenes_reparacion'] as $t) {
        expect(DB::table($t)->count())->toBe(0, $t);
    }
    expect(DB::table('caja_movimientos')->pluck('id')->all())->toBe([$e['ajeno']])
        ->and(User::count())->toBe($usuarios)
        ->and(UsuarioRol::query()->where('user_id', $this->programador->id)->value('rol'))->toBe('admin_programador')
        ->and(ArticuloInventario::count())->toBe(1)
        ->and(DB::table('dispositivos')->count())->toBeGreaterThan(0)
        ->and(Auditoria::query()->where('accion', 'datos.reseteo')->sole()->despues['conjuntos'])->toBe(['ventas', 'ordenes', 'clientes']);
});

test('el servicio también rechaza a quien no es admin_programador (no depende de la ruta)', function () {
    config(['reseteo.permitir_base_real' => true]);
    rsEscenario($this->programador);

    expect(fn () => ReseteoDatos::ejecutar(['ventas'], e17Usuario('socio')))->toThrow(RuntimeException::class);
    expect(Venta::count())->toBe(1);
});
