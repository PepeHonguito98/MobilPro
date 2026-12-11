<?php

/**
 * Etapa 17A — Correcciones de seguridad e integridad operativa: excepciones con permiso
 * propio, técnicos asignables, libro de caja con medios de pago (pagos combinados),
 * indicadores económicos separados, ruta "/" y rutas heredadas de CashTrackr.
 */

use App\Models\Actividad;
use App\Models\ArticuloInventario;
use App\Models\CajaMovimiento;
use App\Models\Cliente;
use App\Models\ClienteMovimiento;
use App\Models\MedioPago;
use App\Models\OrdenAsignacion;
use App\Models\OrdenCotizacion;
use App\Models\OrdenEstadoHistorial;
use App\Models\Venta;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Finanzas\Caja;
use App\Support\Finanzas\HistoricoCaja;
use App\Support\Finanzas\Indicadores;
use App\Support\Ordenes\Cotizaciones;
use App\Support\Ordenes\Tecnicos;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador');
    $this->vendedor = e17Usuario('vendedor');
    $this->tecnico = e17Usuario('tecnico', ['name' => 'Técnico Uno']);
});

// ------------------------------------------------------------------ A. Excepciones

test('solo quien tiene ordenes.excepciones salta requisitos; queda en el historial y en el centro de operaciones', function () {
    $o = e17Orden($this->admin);
    // El técnico trabaja órdenes pero no puede usar excepciones (aunque arme el pedido a mano).
    auth()->forgetGuards();
    $this->actingAs($this->tecnico)->post(route('panel.ordenes.estado', $o), ['estado' => 'en_reparacion', 'excepcion' => true, 'observacion' => 'Lo apuro porque sí'])
        ->assertSessionHasErrors('excepcion');
    expect($o->fresh()->estado)->toBe('recibido');

    auth()->forgetGuards();
    $this->actingAs($this->admin)->post(route('panel.ordenes.estado', $o), ['estado' => 'en_reparacion', 'excepcion' => true, 'observacion' => 'Corrección: ya estaba aprobado por teléfono'])
        ->assertSessionHasNoErrors();
    $h = OrdenEstadoHistorial::where('orden_id', $o->id)->latest('id')->first();
    expect($o->fresh()->estado)->toBe('en_reparacion')
        ->and([$h->estado_anterior, $h->estado_nuevo, $h->user_id, (bool) $h->excepcion, $h->observacion])
        ->toBe(['recibido', 'en_reparacion', $this->admin->id, true, 'Corrección: ya estaba aprobado por teléfono'])
        ->and(Actividad::where('accion', 'excepcion')->where('sujeto_id', $o->id)->exists())->toBeTrue();

    // Ningún rol del negocio trae el permiso.
    foreach (['socio', 'vendedor', 'tecnico', 'asistente'] as $rol) {
        expect(e17Usuario($rol)->can('ordenes.excepciones'))->toBeFalse($rol);
    }
});

// ------------------------------------------------------------------ B. Técnicos

test('solo un técnico activo recibe órdenes: el servidor rechaza vendedores, socios y cuentas desactivadas', function () {
    $o = e17Orden($this->admin);
    $socio = e17Usuario('socio');
    $inactivo = e17Usuario('tecnico', ['activo' => false]);

    foreach ([$this->vendedor, $socio, $inactivo, $this->admin] as $u) {
        auth()->forgetGuards();
        $this->actingAs($this->vendedor)->patch(route('panel.ordenes.datos', $o), ['tecnico_id' => $u->id])->assertSessionHasErrors('tecnico_id');
    }
    expect($o->fresh()->tecnico_id)->toBeNull();

    auth()->forgetGuards();
    $this->actingAs($this->vendedor)->patch(route('panel.ordenes.datos', $o), ['tecnico_id' => $this->tecnico->id, 'motivo' => 'Es su especialidad'])->assertSessionHasNoErrors();
    $a = OrdenAsignacion::sole();
    expect($o->fresh()->tecnico_id)->toBe($this->tecnico->id)
        ->and([$a->accion, $a->tecnico_id, $a->user_id, $a->motivo])->toBe(['asignar', $this->tecnico->id, $this->vendedor->id, 'Es su especialidad']);

    // Al recibir una orden tampoco se puede asignar a quien no es técnico.
    [$cliente] = e17Base();
    auth()->forgetGuards();
    $this->actingAs($this->vendedor)->post(route('panel.ordenes.store'), [
        'cliente_id' => $cliente->id, 'tipo_dispositivo' => 'celular', 'equipo_no_catalogado' => 'Moto X', 'estado_encendido' => 'enciende',
        'porta_sim' => 'no', 'chip_memoria' => 'no', 'funda' => 'no', 'desbloqueo' => 'no_informado', 'categoria_cliente' => 'minorista',
        'fecha_ingreso' => now(CuentaCorriente::ZONA)->subHour()->format('Y-m-d\TH:i'), 'falla_declarada' => 'No carga', 'tecnico_id' => $socio->id,
    ])->assertSessionHasErrors('tecnico_id');

    // La ficha ofrece solo técnicos activos.
    auth()->forgetGuards();
    $this->actingAs($this->vendedor)->get(route('panel.ordenes.show', $o))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('opciones.tecnicos', [['valor' => (string) $this->tecnico->id, 'texto' => 'Técnico Uno']])
            ->where('orden.tecnico_valido', true)->has('orden.asignaciones', 1));
});

test('el técnico no asigna órdenes y quien diagnostica sin ser técnico no queda asignado', function () {
    $o = e17Orden($this->admin);
    expect(e17Estado($this->tecnico, 'patch', route('panel.ordenes.datos', $o), ['tecnico_id' => $this->tecnico->id]))->toBe(403);

    auth()->forgetGuards();
    $this->actingAs($this->admin)->post(route('panel.ordenes.diagnostico', $o), ['diagnostico' => 'Pin de carga flojo'])->assertSessionHasNoErrors();
    expect($o->fresh()->tecnico_id)->toBeNull(); // antes quedaba asignado el admin

    auth()->forgetGuards();
    $this->actingAs($this->tecnico)->post(route('panel.ordenes.diagnostico', $o), ['diagnostico' => 'Confirmo: pin de carga'])->assertSessionHasNoErrors();
    expect($o->fresh()->tecnico_id)->toBe($this->tecnico->id)
        ->and(OrdenAsignacion::where('orden_id', $o->id)->value('accion'))->toBe('tomar');
});

test('las asignaciones históricas inválidas se informan sin modificarlas', function () {
    $o = e17Orden($this->admin);
    DB::table('ordenes_reparacion')->where('id', $o->id)->update(['tecnico_id' => $this->vendedor->id]); // como antes de 17A

    $invalidas = Tecnicos::asignacionesInvalidas();
    expect($invalidas)->toHaveCount(1)->and($invalidas[0])->toMatchArray(['id' => $o->id, 'tecnico_id' => $this->vendedor->id, 'motivo' => 'no tiene el rol Técnico']);
    $this->artisan('ordenes:tecnicos')->assertSuccessful()->expectsOutputToContain('no se modificaron');
    expect($o->fresh()->tecnico_id)->toBe($this->vendedor->id);

    // La ficha la marca y la conserva en la lista para no perderla al editar la fecha.
    auth()->forgetGuards();
    $this->actingAs($this->vendedor)->get(route('panel.ordenes.show', $o))->assertInertia(fn (Assert $p) => $p->where('orden.tecnico_valido', false));
    auth()->forgetGuards();
    $this->actingAs($this->vendedor)->patch(route('panel.ordenes.datos', $o), ['tecnico_id' => $this->vendedor->id, 'fecha_estimada' => now()->addDay()->format('Y-m-d')])
        ->assertSessionHasNoErrors();
    expect($o->fresh()->tecnico_id)->toBe($this->vendedor->id);
});

// ------------------------------------------------------------------ C y D. Caja, medios e indicadores

test('un pago combinado de orden queda en la caja por medio, todo o nada', function () {
    $o = e17Orden($this->admin);
    e17CotizarYAprobar($o, $this->admin, '30000');

    // Un medio inválido en la segunda línea: no se registra ninguna.
    auth()->forgetGuards();
    $this->actingAs($this->vendedor)->post(route('panel.ordenes.pagos', $o), ['pagos' => [['importe' => '10000', 'medio' => 'efectivo'], ['importe' => '5000', 'medio' => 'cripto']]])
        ->assertSessionHasErrors('pagos.1.medio');
    expect(CajaMovimiento::count())->toBe(0);

    auth()->forgetGuards();
    $this->actingAs($this->vendedor)->post(route('panel.ordenes.pagos', $o), ['pagos' => [['importe' => '10000', 'medio' => 'efectivo'], ['importe' => '15000,50', 'medio' => 'transferencia']]])
        ->assertSessionHasNoErrors();
    $caja = CajaMovimiento::orderBy('id')->get();
    expect($caja->map(fn ($c) => [$c->tipo, $c->medio, $c->getRawOriginal('importe'), $c->sentido, $c->user_id])->all())->toEqual([
        ['cobro_orden', 'efectivo', '10000.00', 1, $this->vendedor->id], ['cobro_orden', 'transferencia', '15000.50', 1, $this->vendedor->id],
    ])->and($caja->pluck('operacion')->unique())->toHaveCount(1)->and($caja[0]->operacion)->not->toBeNull()
        ->and(ClienteMovimiento::where('origen_type', 'orden')->whereIn('tipo', ['pago', 'credito'])->count())->toBe(2)
        ->and(CuentaCorriente::totalesDeOrigen($o)['pendiente'])->toBe('4999.50');

    // Un medio configurado por el negocio se acepta; uno desactivado, no.
    MedioPago::create(['clave' => 'mercadopago', 'nombre' => 'Mercado Pago', 'orden' => 9]);
    auth()->forgetGuards();
    $this->actingAs($this->vendedor)->post(route('panel.ordenes.pagos', $o), ['importe' => '1000', 'medio' => 'mercadopago'])->assertSessionHasNoErrors();
    MedioPago::where('clave', 'mercadopago')->update(['activo' => false]);
    auth()->forgetGuards();
    $this->actingAs($this->vendedor)->post(route('panel.ordenes.pagos', $o), ['importe' => '1000', 'medio' => 'mercadopago'])->assertSessionHasErrors('medio');
    expect(CajaMovimiento::where('medio', 'mercadopago')->count())->toBe(1);
});

test('cobrado es dinero que entró: los saldos a favor no cuentan y devoluciones y reversiones se descuentan', function () {
    Carbon::setTestNow('2026-12-08 13:00:00'); // hora fija: la orden ingresa «hace una hora» y después de medianoche eso sería ayer
    $hoy = Carbon::now(CuentaCorriente::ZONA);
    $o = e17Orden($this->admin, ['precio_modalidad' => 'rango', 'precio_desde' => '20000', 'precio_hasta' => '40000']);
    e17CotizarYAprobar($o, $this->admin, '30000');
    $cliente = Cliente::first();

    auth()->forgetGuards();
    $this->actingAs($this->admin)->post(route('panel.ordenes.pagos', $o), ['importe' => '30000', 'medio' => 'efectivo'])->assertSessionHasNoErrors();
    // Dinero a favor cargado a mano (por ejemplo, una bonificación): no es dinero cobrado.
    CuentaCorriente::registrar($cliente, ['tipo' => 'credito', 'importe' => '5000', 'concepto' => 'Bonificación'], $this->admin);
    // Devolución de dinero de la orden: sale de la caja.
    auth()->forgetGuards();
    $this->actingAs($this->admin)->post(route('panel.ordenes.devolucion', $o), ['importe' => '2000', 'motivo' => 'Ajuste de precio', 'medio' => 'efectivo'])->assertSessionHasNoErrors();
    // Un pago manual en cuenta corriente y su reversión (error de carga): se anulan entre sí.
    $deuda = CuentaCorriente::registrar($cliente, ['tipo' => 'cargo', 'importe' => '8000', 'concepto' => 'Deuda vieja'], $this->admin);
    auth()->forgetGuards();
    $this->actingAs($this->admin)->post(route('panel.clientes.movimientos.store', $cliente), [
        'tipo' => 'pago', 'importe' => '8000', 'fecha' => $hoy->format('Y-m-d\TH:i'), 'concepto' => 'Pago deuda', 'medio' => 'transferencia',
    ])->assertSessionHasNoErrors();
    $pagoManual = ClienteMovimiento::where('concepto', 'Pago deuda')->sole();
    CuentaCorriente::revertir($cliente, $pagoManual, 'Se cargó dos veces', $this->admin);

    $e = Indicadores::periodo($hoy, $hoy);
    expect($e['cobrado'])->toBe('38000.00') // 30.000 de la orden + 8.000 del pago manual
        ->and($e['devuelto'])->toBe('2000.00')
        ->and($e['revertido'])->toBe('-8000.00')
        ->and($e['neto'])->toBe('28000.00')
        ->and(collect($e['por_medio'])->pluck('neto', 'medio')->all())->toEqual(['efectivo' => '28000.00', 'transferencia' => '0.00'])
        ->and($e['presupuestado'])->toBe(['minimo' => '20000.00', 'maximo' => '40000.00', 'ordenes' => 1])
        ->and($e['cotizado']['total'])->toBe('30000.00')->and($e['aprobado']['total'])->toBe('30000.00')
        ->and($e['realizado']['total'])->toBe('0.00'); // terminado no es lo mismo que cobrado, y todavía no se entregó
    // La reversión de la cuenta corriente revirtió también la caja, una sola vez.
    expect(CajaMovimiento::where('tipo', 'reversion')->count())->toBe(1);

    // Análisis muestra lo mismo.
    auth()->forgetGuards();
    $this->actingAs($this->admin)->get(route('panel.analisis'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('economia.neto', '28000.00')->where('economia.cobrado', '38000.00')->where('ventas.cobrado_ordenes', '28000.00'));
});

test('ventas: los cobros van a la caja; anular una venta sin cliente reintegra y una devolución sin cliente pide el medio', function () {
    $articulo = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A13', 'precio_venta' => 10000, 'stock' => 10, 'activo' => true, 'calidad' => 'OLED']);
    $vender = function () use ($articulo) {
        auth()->forgetGuards();
        $this->actingAs($this->vendedor)->post(route('panel.ventas.store'), [
            'lineas' => [['tipo' => 'articulo', 'id' => $articulo->id, 'cantidad' => 2]], 'descuento' => '0',
            'pagos' => [['medio' => 'efectivo', 'importe' => '15000.00'], ['medio' => 'tarjeta', 'importe' => '5000.00']],
        ])->assertSessionHasNoErrors();

        return Venta::latest('id')->first();
    };
    $v1 = $vender();
    expect(CajaMovimiento::where('tipo', 'cobro_venta')->count())->toBe(2)
        ->and(CajaMovimiento::where('origen_id', $v1->id)->pluck('operacion')->unique())->toHaveCount(1);

    auth()->forgetGuards();
    $this->actingAs($this->admin)->post(route('panel.ventas.anular', $v1), ['motivo' => 'Error de carga', 'vuelve_al_stock' => true])->assertSessionHasNoErrors();
    expect(CajaMovimiento::where('tipo', 'reversion')->count())->toBe(2);

    $v2 = $vender();
    $detalle = $v2->detalles()->first();
    auth()->forgetGuards();
    $this->actingAs($this->admin)->post(route('panel.ventas.devoluciones', $v2), ['motivo' => 'Falla', 'items' => [['detalle_id' => $detalle->id, 'cantidad' => 1, 'destino' => 'stock']]])
        ->assertSessionHasErrors('medio');
    auth()->forgetGuards();
    $this->actingAs($this->admin)->post(route('panel.ventas.devoluciones', $v2), ['motivo' => 'Falla', 'medio' => 'efectivo', 'items' => [['detalle_id' => $detalle->id, 'cantidad' => 1, 'destino' => 'stock']]])
        ->assertSessionHasNoErrors();
    $hoy = Carbon::now(CuentaCorriente::ZONA);
    $e = Indicadores::periodo($hoy, $hoy);
    expect(CajaMovimiento::where('tipo', 'reintegro_venta')->sole()->getRawOriginal('importe'))->toEqual('10000.00')
        ->and($e['cobrado'])->toBe('40000.00')->and($e['revertido'])->toBe('-20000.00')->and($e['devuelto'])->toBe('10000.00')
        ->and($e['neto'])->toBe('10000.00')
        ->and($e['facturado']['ventas'])->toBe('10000.00'); // venta válida 20.000 − devolución 10.000 (la anulada no cuenta)
});

test('el libro de caja no se edita ni se borra, y cada movimiento se revierte una sola vez', function () {
    $m = Caja::registrar(['tipo' => 'ingreso', 'importe' => '100', 'medio' => 'efectivo', 'concepto' => 'Prueba'], $this->admin);
    expect(fn () => $m->update(['importe' => '1']))->toThrow(LogicException::class)
        ->and(fn () => $m->delete())->toThrow(LogicException::class);
    Caja::revertir($m, 'Error', $this->admin);
    expect(fn () => Caja::revertir($m->fresh(), 'Otra vez', $this->admin))->toThrow(ValidationException::class)
        ->and($m->fresh()->estado())->toBe('revertido');
});

test('los registros anteriores pasan a la caja sin inventar medios y sin duplicarse', function () {
    $cliente = Cliente::create(['nombre' => 'Ana', 'apellido' => 'Paz']);
    $o = e17Orden($this->admin);
    $ahora = now(CuentaCorriente::ZONA)->format('Y-m-d H:i:s');
    $mov = fn (array $d) => DB::table('cliente_movimientos')->insertGetId($d + ['cliente_id' => $cliente->id, 'user_id' => $this->admin->id, 'fecha' => $ahora,
        'observaciones' => null, 'origen_type' => null, 'origen_id' => null, 'movimiento_revertido_id' => null, 'created_at' => now(), 'updated_at' => now()]);
    // Como antes de 17A: movimientos sin fila de caja.
    $pagoOrden = $mov(['tipo' => 'credito', 'importe' => 5000, 'signo' => 1, 'concepto' => "Seña {$o->numero}", 'observaciones' => 'Medio: Transferencia', 'origen_type' => 'orden', 'origen_id' => $o->id]);
    $pagoRaro = $mov(['tipo' => 'pago', 'importe' => 1000, 'signo' => 1, 'concepto' => "Pago {$o->numero}", 'observaciones' => 'pagó con lo que tenía', 'origen_type' => 'orden', 'origen_id' => $o->id]);
    $manual = $mov(['tipo' => 'pago', 'importe' => 700, 'signo' => 1, 'concepto' => 'Pago a cuenta']);
    $mov(['tipo' => 'credito', 'importe' => 900, 'signo' => 1, 'concepto' => 'Bonificación']); // no es dinero
    $mov(['tipo' => 'reversion', 'importe' => 700, 'signo' => -1, 'concepto' => 'Reversión', 'movimiento_revertido_id' => $manual]);

    expect(HistoricoCaja::importar(DB::connection())['filas'])->toBe(4)
        ->and(HistoricoCaja::importar(DB::connection())['filas'])->toBe(0); // idempotente
    $filas = CajaMovimiento::orderBy('id')->get();
    expect($filas->map(fn ($f) => [$f->tipo, $f->medio, $f->historico])->all())->toBe([
        ['cobro_orden', 'transferencia', true], ['cobro_orden', null, true], ['cobro_cuenta', null, true], ['reversion', null, true],
    ])->and($filas[3]->revierte_id)->toBe($filas[2]->id)
        ->and(ClienteMovimiento::find($pagoOrden)->observaciones)->toBe('Medio: Transferencia'); // el original no cambia
});

// ------------------------------------------------------------------ E y F. Ruta principal y CashTrackr

test('la ruta principal lleva al login sin sesión y al panel con sesión', function () {
    $this->get('/')->assertRedirect(route('login'));
    $this->actingAs($this->vendedor)->get('/')->assertRedirect(route('panel'));
});

test('las rutas heredadas de CashTrackr exigen sesión y un permiso que ningún rol del negocio tiene', function () {
    $this->get('/dashboard')->assertRedirect(route('login'));
    $this->get('/plans')->assertRedirect(route('login'));
    foreach (['vendedor', 'tecnico', 'socio', 'asistente'] as $rol) {
        $u = e17Usuario($rol);
        foreach ([['get', '/dashboard'], ['get', '/budgets/create'], ['post', '/budgets'], ['get', '/plans'], ['get', '/subscription']] as [$m, $url]) {
            expect(e17Estado($u, $m, $url))->toBe(403, "{$rol} {$url}");
        }
    }
});

// ------------------------------------------------------------------ D. Medios de pago configurables

test('los medios de pago se agregan y desactivan desde Ajustes, salvo los del sistema', function () {
    $this->actingAs($this->admin)->post(route('panel.ajustes.medios.store'), ['nombre' => 'Mercado Pago'])->assertSessionHasNoErrors();
    $mp = MedioPago::where('nombre', 'Mercado Pago')->firstOrFail();
    expect($mp->clave)->toBe('mercado_pago')->and(MedioPago::claves())->toContain('mercado_pago');

    $this->actingAs($this->admin)->put(route('panel.ajustes.medios.update', $mp), ['nombre' => 'Mercado Pago', 'activo' => false, 'orden' => 50])
        ->assertSessionHasNoErrors();
    expect(MedioPago::claves())->not->toContain('mercado_pago')->and(MedioPago::nombre('mercado_pago'))->toBe('Mercado Pago');

    $efectivo = MedioPago::where('clave', 'efectivo')->firstOrFail();
    $this->actingAs($this->admin)->put(route('panel.ajustes.medios.update', $efectivo), ['nombre' => 'Efectivo', 'activo' => false, 'orden' => 10])
        ->assertSessionHasErrors('activo');
    expect($efectivo->fresh()->activo)->toBeTrue();

    expect(e17Estado($this->vendedor, 'post', route('panel.ajustes.medios.store'), ['nombre' => 'Cripto']))->toBe(403)
        ->and(e17Estado($this->tecnico, 'put', route('panel.ajustes.medios.update', $mp), ['nombre' => 'X', 'activo' => true, 'orden' => 1]))->toBe(403);
});

test('marcar una cotización valida el estado sobre la fila y no pisa una aprobación', function () {
    $o = e17Orden($this->admin);
    $aprobada = e17CotizarYAprobar($o, $this->admin, '30000');

    // Copia desactualizada en memoria: todavía figura como borrador.
    $vieja = OrdenCotizacion::query()->findOrFail($aprobada->id);
    $vieja->setRawAttributes(['estado' => 'borrador'] + $vieja->getAttributes(), true);

    expect(fn () => Cotizaciones::marcar($vieja, 'pendiente', $this->admin))->toThrow(ValidationException::class)
        ->and($aprobada->fresh()->estado)->toBe('aprobada');
});
