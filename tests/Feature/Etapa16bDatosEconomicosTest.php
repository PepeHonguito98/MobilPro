<?php

/**
 * Etapa 16B — Parte A: protección de información económica.
 *
 * Técnico y asistente no reciben precios de inventario ni importes de órdenes (precio
 * informado, presupuestos, pagos, saldos, importes de entrega): Laravel los quita antes de
 * armar la respuesta (Inertia o JSON). Socio, vendedor y admin los siguen recibiendo.
 * Los importes de prueba son números fáciles de rastrear en la respuesta completa.
 */

use App\Models\ArticuloInventario;
use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\EquipoVenta;
use App\Models\Marca;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Models\UsuarioRol;
use App\Support\Clientes\CuentaCorriente;
use Illuminate\Testing\TestResponse;
use Illuminate\View\View;
use Inertia\Testing\AssertableInertia as Assert;

/** Importes que no pueden aparecer en ninguna respuesta para técnico y asistente. */
const E16B_RASTROS = ['25321', '25.321', '643210', '643.210', '31234', '31.234', '15555', '15.555', '47777', '47.777', '12345', '12.345', '35432', '35.432'];

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e16bUsuario('admin_programador');
    expect($this->admin->id)->toBe(1);
    $this->socio = e16bUsuario('socio');
    $this->vendedor = e16bUsuario('vendedor');
    $this->tecnico = e16bUsuario('tecnico');
    $this->asistente = e16bUsuario('asistente');

    $this->cliente = Cliente::create(['nombre' => 'Laura', 'apellido' => 'Gómez']);
    $marca = Marca::obtenerOCrear('Samsung');
    $this->dispositivo = Dispositivo::create(['marca_id' => $marca->id, 'modelo' => 'Galaxy A13', 'clave' => Dispositivo::claveDe('Samsung', 'Galaxy A13')]);
    $this->articulo = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A13', 'precio_venta' => 25321, 'stock' => 5, 'activo' => true, 'calidad' => 'OLED']);
    $this->equipo = EquipoVenta::create(['dispositivo_id' => $this->dispositivo->id, 'condicion' => 'usado', 'almacenamiento_gb' => 64, 'precio_venta' => 643210, 'stock' => 1]);
});

function e16bUsuario(string $rol): User
{
    $u = User::factory()->create();
    UsuarioRol::create(['user_id' => $u->id, 'rol' => $rol]);

    return $u->fresh();
}

function e16bComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

function e16bDatosOrden(array $cambios = []): array
{
    return e17Recepcion(array_merge([
        'cliente_id' => test()->cliente->id,
        'dispositivo_id' => test()->dispositivo->id,
        'tipo_dispositivo' => 'celular',
        'estado_encendido' => 'enciende', 'porta_sim' => 'no', 'chip_memoria' => 'no', 'funda' => 'no',
        'desbloqueo' => 'no_informado',
        'categoria_cliente' => 'minorista', // etapa 16B: obligatoria
        'fecha_ingreso' => now(CuentaCorriente::ZONA)->subHour()->format('Y-m-d\TH:i'),
        'falla_declarada' => 'No carga',
    ], $cambios));
}

/**
 * Orden completa armada por el admin: precio informado, autorización previa, cotización
 * aprobada, una seña y la entrega registrada por el asistente (que no ve importes).
 */
function e16bOrdenEntregada(): OrdenReparacion
{
    $t = test();
    e16bComo($t->admin)->post(route('panel.ordenes.store'), e16bDatosOrden([
        'precio_modalidad' => 'fijo', 'precio_desde' => '31234',
        'autorizacion_previa_importe' => '15555', 'autorizacion_previa_detalle' => 'Cambio de pin',
    ]))->assertSessionHasNoErrors();
    $o = OrdenReparacion::latest('id')->firstOrFail();

    $estado = fn (string $e) => e16bComo($t->admin)->post(route('panel.ordenes.estado', $o), ['estado' => $e])->assertSessionHasNoErrors();
    $estado('en_diagnostico');
    e16bComo($t->admin)->post(route('panel.ordenes.cotizaciones.store', $o), [
        'lineas' => [['tipo' => 'repuesto', 'descripcion' => 'Pin de carga', 'cantidad' => '1', 'precio_unitario' => '47777']],
        'descuento' => '0', 'sena' => '0', 'fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d'),
    ])->assertSessionHasNoErrors();
    $c = $o->cotizaciones()->firstOrFail();
    e16bComo($t->admin)->post(route('panel.ordenes.cotizaciones.decidir', [$o, $c]), [
        'decision' => 'aprobada', 'fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i'), 'medio' => 'whatsapp',
    ])->assertSessionHasNoErrors();
    e16bComo($t->admin)->post(route('panel.ordenes.pagos', $o), ['importe' => '12345', 'medio' => 'efectivo'])->assertSessionHasNoErrors();
    $estado('en_reparacion');
    $estado('en_control_calidad');
    // Correcciones funcionales: el técnico verifica el equipo y el control es un checklist.
    e16bComo($t->admin)->post(route('panel.ordenes.equipo.confirmar', $o))->assertSessionHasNoErrors();
    e17Checklist($o, $t->admin)->assertSessionHasNoErrors();
    $estado('listo_para_retirar');

    // El asistente entrega sin ver ni cargar importes: Laravel los calcula igual.
    e16bComo($t->asistente)->post(route('panel.ordenes.entrega', $o), [
        'retirado_por' => 'Laura Gómez', 'estado_final' => 'Funciona', 'conformidad' => true,
    ])->assertSessionHasNoErrors();

    return $o->fresh();
}

/** Respuesta completa (props de Inertia o JSON) como texto, para rastrear importes. */
function e16bTexto(TestResponse $r): string
{
    $pagina = $r->baseResponse->original instanceof View ? $r->viewData('page') : $r->json();

    return json_encode($pagina, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function e16bSinRastros(TestResponse $r, string $donde): void
{
    $texto = e16bTexto($r);
    foreach (E16B_RASTROS as $importe) {
        expect(str_contains($texto, $importe))->toBeFalse("{$donde}: aparece {$importe}");
    }
}

// ------------------------------------------------------------------ Capacidades

test('precios del inventario: socio, vendedor y admin; importes de las órdenes: también el técnico', function () {
    foreach (['admin' => [true, true], 'socio' => [true, true], 'vendedor' => [true, true], 'tecnico' => [false, true], 'asistente' => [false, false]] as $quien => [$precios, $importes]) {
        $u = $this->{$quien}->fresh();
        expect($u->can('inventario.precios'))->toBe($precios, "{$quien} inventario.precios")
            ->and($u->can('ordenes.importes'))->toBe($importes, "{$quien} ordenes.importes");
    }
});

// ------------------------------------------------------------------ Inventario y equipos

test('el técnico consulta inventario y equipos sin recibir precios, ni columna ni orden por precio', function () {
    $r = e16bComo($this->tecnico)->get(route('panel.inventario', ['orden' => 'precio', 'dir' => 'desc']))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('Inventario/Index')
            ->where('ver_precios', false)
            ->where('filtros.orden', 'marca')
            ->where('articulos.data.0.precio', null)
            ->where('articulos.data.0.stock', 5) // la información técnica y de stock se mantiene
            ->where('columnas.visibles', fn ($v) => ! collect($v)->contains('precio'))
            ->where('columnas.disponibles', fn ($d) => ! collect($d)->pluck('clave')->contains('precio')));
    e16bSinRastros($r, 'inventario técnico');

    $r = e16bComo($this->tecnico)->get(route('panel.equipos.index', ['orden' => 'precio']))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('Equipos/Index')
            ->where('ver_precios', false)
            ->where('equipos.data.0.precio', null)
            ->where('preferencias.columnas.disponibles', fn ($d) => ! collect($d)->pluck('clave')->contains('precio')));
    e16bSinRastros($r, 'equipos técnico');

    // Buscador de productos (JSON): stock sí, precio no.
    $r = e16bComo($this->tecnico)->getJson(route('panel.buscar.productos', ['q' => 'a13']))->assertOk()
        ->assertJsonPath('0.precio', null)->assertJsonPath('0.ver_precio', false);
    expect(collect($r->json())->pluck('stock')->filter()->isNotEmpty())->toBeTrue();
    e16bSinRastros($r, 'buscador técnico');
});

test('el asistente sigue sin acceso a inventario, equipos ni buscador de productos', function () {
    foreach ([route('panel.inventario'), route('panel.equipos.index'), route('panel.buscar.productos', ['q' => 'a13'])] as $url) {
        e16bComo($this->asistente)->getJson($url)->assertForbidden();
    }
});

test('socio, vendedor y admin siguen viendo los precios de inventario, equipos y buscador', function () {
    foreach (['socio', 'vendedor', 'admin'] as $quien) {
        e16bComo($this->{$quien})->get(route('panel.inventario', ['orden' => 'precio', 'dir' => 'desc']))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('ver_precios', true)->where('filtros.orden', 'precio')->where('articulos.data.0.precio', 25321)
                ->where('columnas.disponibles', fn ($d) => collect($d)->pluck('clave')->contains('precio')));
        e16bComo($this->{$quien})->get(route('panel.equipos.index'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('ver_precios', true)->where('equipos.data.0.precio', 643210));
        e16bComo($this->{$quien})->getJson(route('panel.buscar.productos', ['q' => 'a13', 'tipo' => 'articulo']))->assertOk()
            ->assertJsonPath('0.precio', '25321.00')->assertJsonPath('0.ver_precio', true);
    }
});

// ------------------------------------------------------------------ Órdenes

test('el asistente no recibe importes en listado, ficha ni comprobantes de órdenes', function () {
    $o = e16bOrdenEntregada();
    // La entrega del asistente guardó los importes correctos (la operación no cambió).
    expect($o->estado)->toBe('entregado')
        ->and($o->entrega->importe_final)->toBe('47777.00')
        ->and($o->entrega->importe_pagado)->toBe('12345.00')
        ->and($o->entrega->saldo_pendiente)->toBe('35432.00');

    foreach (['asistente'] as $quien) {
        $u = $this->{$quien};

        $r = e16bComo($u)->get(route('panel.ordenes.index', ['estado' => 'entregado']))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Ordenes/Index')->where('ver_importes', false)
                ->has('ordenes.data', 1)
                ->where('ordenes.data.0.cotizacion.total', null)
                ->where('ordenes.data.0.cotizacion.estado', fn ($e) => $e !== null) // el estado sí llega
                ->where('ordenes.data.0.pendiente', null)
                ->where('ordenes.data.0.pagado', null));
        e16bSinRastros($r, "listado {$quien}");

        $r = e16bComo($u)->get(route('panel.ordenes.show', $o))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Ordenes/Show')->where('ver_importes', false)
                ->where('orden.recepcion.precio', null)
                ->where('orden.recepcion.autorizacion_previa', null)
                ->where('orden.para_cliente.precio', null)
                ->where('orden.cotizaciones.0.total', null)
                ->where('orden.cotizaciones.0.subtotal', null)
                ->where('orden.cotizaciones.0.sena', null)
                ->where('orden.cotizaciones.0.lineas.0.precio_unitario', null)
                ->where('orden.cotizaciones.0.lineas.0.descripcion', 'Pin de carga') // el trabajo sí llega
                ->where('orden.cotizaciones.0.autorizacion.importe', null)
                ->where('orden.movimientos', [])
                ->where('orden.totales', null)
                ->where('orden.entrega.importe_final', null)
                ->where('orden.entrega.saldo_pendiente', null)
                ->where('orden.entrega.retirado_por', 'Laura Gómez'));
        e16bSinRastros($r, "ficha {$quien}");

        foreach (['recepcion', 'entrega'] as $tipo) {
            $r = e16bComo($u)->get(route('panel.ordenes.comprobante', [$o, $tipo]))->assertOk()
                ->assertInertia(fn (Assert $p) => $p->where('ver_importes', false)->where('orden.precio', null)
                    ->where('orden.presupuesto', null)->where('orden.pagado', null)->where('orden.entrega.importe_final', null));
            e16bSinRastros($r, "comprobante {$tipo} {$quien}");
        }
    }
});

test('socio, vendedor, técnico y admin reciben los importes de las órdenes', function () {
    $o = e16bOrdenEntregada();
    // Control del rastreo: con permiso, los mismos importes sí aparecen en la respuesta.
    $texto = e16bTexto(e16bComo($this->socio)->get(route('panel.ordenes.show', $o)));
    foreach (['31.234', '15555', '47777', '12345', '35432'] as $importe) {
        expect(str_contains($texto, $importe))->toBeTrue("falta {$importe}");
    }

    foreach (['socio', 'vendedor', 'tecnico', 'admin'] as $quien) {
        $u = $this->{$quien};
        e16bComo($u)->get(route('panel.ordenes.index', ['estado' => 'entregado']))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('ver_importes', true)->where('ordenes.data.0.cotizacion.total', '47777.00')
                ->where('ordenes.data.0.pendiente', '35432.00')->where('ordenes.data.0.pagado', '12345.00'));
        e16bComo($u)->get(route('panel.ordenes.show', $o))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('ver_importes', true)
                ->where('orden.recepcion.precio', fn ($t) => str_contains((string) $t, '31.234'))
                ->where('orden.recepcion.autorizacion_previa.importe', '15555.00')
                ->where('orden.cotizaciones.0.total', '47777.00')
                ->where('orden.cotizaciones.0.lineas.0.precio_unitario', '47777.00')
                ->has('orden.movimientos', fn ($m) => $m->etc())
                ->where('orden.totales.pagado', '12345.00')
                ->where('orden.entrega.importe_final', '47777.00')
                ->where('orden.entrega.saldo_pendiente', '35432.00'));
        e16bComo($u)->get(route('panel.ordenes.comprobante', [$o, 'entrega']))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('ver_importes', true)->where('orden.presupuesto.total', '47777.00')
                ->where('orden.pagado', '12345.00')->where('orden.entrega.saldo_pendiente', '35432.00'));
    }
});

test('el asistente no puede cargar precio ni autorización previa al recibir una orden, pero sí recibirla sin ellos', function () {
    foreach ([
        ['precio_modalidad' => 'fijo', 'precio_desde' => '31234'],
        ['precio_modalidad' => 'maximo', 'precio_hasta' => '31234'],
        ['autorizacion_previa_importe' => '15555', 'autorizacion_previa_detalle' => 'Cambio de pin'],
    ] as $campos) {
        e16bComo($this->asistente)->post(route('panel.ordenes.store'), e16bDatosOrden($campos))
            ->assertSessionHasErrors(array_key_first($campos));
    }
    expect(OrdenReparacion::count())->toBe(0);

    // Sin importes (campos vacíos, como los manda la pantalla) la recepción funciona.
    e16bComo($this->asistente)->post(route('panel.ordenes.store'), e16bDatosOrden([
        'precio_modalidad' => '', 'precio_desde' => '', 'precio_hasta' => '', 'autorizacion_previa_importe' => '', 'autorizacion_previa_detalle' => '',
    ]))->assertSessionHasNoErrors();
    $o = OrdenReparacion::firstOrFail();
    expect($o->precio_modalidad)->toBeNull()->and($o->autorizacion_previa_importe)->toBeNull();

    // La página de alta tampoco ofrece los campos de importes.
    e16bComo($this->asistente)->get(route('panel.ordenes.create'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('Ordenes/Create')->where('ver_importes', false));
});

test('el vendedor sigue cargando precio y autorización previa al recibir una orden', function () {
    e16bComo($this->vendedor)->post(route('panel.ordenes.store'), e16bDatosOrden([
        'precio_modalidad' => 'fijo', 'precio_desde' => '31234',
        'autorizacion_previa_importe' => '15555', 'autorizacion_previa_detalle' => 'Cambio de pin',
    ]))->assertSessionHasNoErrors();
    $o = OrdenReparacion::firstOrFail();
    expect($o->precio_modalidad)->toBe('fijo')
        ->and((float) $o->getRawOriginal('precio_desde'))->toBe(31234.0)
        ->and((float) $o->getRawOriginal('autorizacion_previa_importe'))->toBe(15555.0);
});
