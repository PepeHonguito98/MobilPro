<?php

/**
 * Pedido del taller (diciembre de 2026): pausar, traspasar y liberar órdenes, técnico que cotiza y cierra, riesgo de
 * apagado, cliente informado, fondo de módulos, faltantes y eliminación de artículos.
 */

use App\Models\ArticuloInventario;
use App\Models\Faltante;
use App\Models\InventarioMovimiento;
use App\Models\OrdenAsignacion;
use App\Models\OrdenNota;
use App\Models\OrdenPausa;
use App\Models\OrdenReparacion;
use App\Models\OrdenRepuesto;
use App\Models\Proveedor;
use App\Models\User;
use App\Support\Esquema\MejorasOrdenes;
use App\Support\Finanzas\Costos;
use App\Support\Ordenes\TableroTaller;
use App\Support\Tesoreria\Cuentas;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador', ['name' => 'Programador']);
    $this->socio = e17Usuario('socio', ['name' => 'Socio Uno']);
    $this->vendedor = e17Usuario('vendedor', ['name' => 'Vendedora Uno']);
    $this->tecnico = e17Usuario('tecnico', ['name' => 'Técnico Uno']);
    $this->tecnico2 = e17Usuario('tecnico', ['name' => 'Técnico Dos']);
    $this->asistente = e17Usuario('asistente', ['name' => 'Asistente Uno']);
});

function mjComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

function mjPost(User $u, string $ruta, OrdenReparacion $o, array $datos = []): mixed
{
    return mjComo($u)->post(route($ruta, $o), $datos);
}

/** Orden tomada por el técnico uno. */
function mjTomada(array $cambios = []): OrdenReparacion
{
    $o = e17Orden(test()->vendedor, $cambios);
    mjPost(test()->tecnico, 'panel.ordenes.tomar', $o)->assertSessionHasNoErrors();

    return $o->fresh();
}

function mjArticulo(array $datos = []): ArticuloInventario
{
    return ArticuloInventario::create($datos + ['marca' => 'SAMSUNG', 'modelo' => 'A13', 'precio_venta' => 25000, 'stock' => 5, 'activo' => true]);
}

function mjUsar(OrdenReparacion $o, ArticuloInventario $a, int $cantidad = 1): OrdenRepuesto
{
    mjPost(test()->admin, 'panel.ordenes.repuestos.store', $o, ['articulo_inventario_id' => $a->id, 'cantidad' => $cantidad])->assertSessionHasNoErrors();

    return $o->repuestos()->reorder()->latest('id')->firstOrFail();
}

/** Con qué se aparta la plata de los módulos: de una cuenta en pesos a otra. */
function mjPlata(): array
{
    $cuenta = fn (string $nombre) => Cuentas::crearCuenta(['nombre' => $nombre, 'tipo' => 'banco'], test()->admin)->id;

    return ['origen' => 'cuenta', 'cuenta_origen_id' => $cuenta('Banco Uno'), 'cuenta_destino_id' => $cuenta('Banco Módulos')];
}

// ------------------------------------------------------------------ Pausar y retomar

test('una orden sin presupuesto aprobado se pausa con su motivo: conserva estado y técnico, para el reloj y pasa a «En espera»', function () {
    $o = mjTomada(['precio_modalidad' => 'cotizar']);
    $estado = $o->estado;
    expect(DB::table('orden_tiempos')->where('orden_id', $o->id)->whereNull('fin')->count())->toBe(1);

    mjPost($this->tecnico, 'panel.ordenes.pausar', $o, ['motivo' => 'desbloqueo', 'detalle' => 'Falta el PIN'])->assertSessionHasNoErrors();

    $tarjeta = TableroTaller::tarjeta($o->fresh(), $this->tecnico);
    expect($o->fresh()->only(['estado', 'tecnico_id']))->toBe(['estado' => $estado, 'tecnico_id' => $this->tecnico->id])
        ->and(DB::table('orden_tiempos')->where('orden_id', $o->id)->whereNull('fin')->count())->toBe(0)
        ->and(collect(mjComo($this->tecnico)->get(route('panel.tablero'))->viewData('page')['props']['sectores']['espera'])->pluck('id')->all())->toBe([$o->id])
        ->and($tarjeta['pausa'])->toMatchArray(['motivo' => 'desbloqueo', 'detalle' => 'Falta el PIN']);

    // Dos pausas a la vez, no.
    mjPost($this->tecnico, 'panel.ordenes.pausar', $o, ['motivo' => 'otro'])->assertSessionHasErrors('motivo');

    mjPost($this->tecnico, 'panel.ordenes.retomar', $o)->assertSessionHasNoErrors();
    expect(OrdenPausa::query()->sole()->fin)->not->toBeNull()
        ->and(DB::table('orden_tiempos')->where('orden_id', $o->id)->whereNull('fin')->count())->toBe(1)
        ->and(TableroTaller::tarjeta($o->fresh(), $this->tecnico)['pausa'])->toBeNull();
});

test('pausa y retoma su técnico o quien gestiona órdenes; otro técnico y el que no ve la orden, no', function () {
    $o = mjTomada();
    mjPost($this->tecnico2, 'panel.ordenes.pausar', $o, ['motivo' => 'otro'])->assertSessionHasErrors('orden');
    mjPost(e17Usuario(null), 'panel.ordenes.pausar', $o, ['motivo' => 'otro'])->assertForbidden();
    expect(OrdenPausa::count())->toBe(0);

    mjPost($this->vendedor, 'panel.ordenes.pausar', $o, ['motivo' => 'cliente'])->assertSessionHasNoErrors();
    mjPost($this->tecnico2, 'panel.ordenes.retomar', $o)->assertSessionHasErrors('orden');
    expect(OrdenPausa::query()->sole()->fin)->toBeNull();
});

test('espera de repuesto: exige el material y lo anota en Faltantes con la orden y el proveedor preferido', function () {
    $o = mjTomada(['precio_modalidad' => 'cotizar']);
    $proveedor = Proveedor::create(['nombre' => 'Distribuidora Sur', 'activo' => true]);
    $a = mjArticulo(['stock' => 0]);
    $a->proveedores()->attach($proveedor->id, ['preferido' => true]);

    mjPost($this->tecnico, 'panel.ordenes.pausar', $o, ['motivo' => 'repuesto'])->assertSessionHasErrors('material');
    mjPost($this->tecnico, 'panel.ordenes.pausar', $o, ['motivo' => 'repuesto', 'material' => 'Módulo A13', 'cantidad' => 2, 'articulo_inventario_id' => $a->id])
        ->assertSessionHasNoErrors();

    expect(Faltante::query()->sole()->only(['orden_id', 'articulo_inventario_id', 'proveedor_id', 'cantidad', 'estado']))
        ->toBe(['orden_id' => $o->id, 'articulo_inventario_id' => $a->id, 'proveedor_id' => $proveedor->id, 'cantidad' => 2, 'estado' => 'pendiente'])
        ->and(OrdenPausa::query()->sole()->motivo)->toBe('repuesto');
});

test('con la reparación aprobada, esperar un repuesto usa el estado «Esperando repuesto» y se retoma igual', function () {
    $o = mjTomada(['precio_modalidad' => 'cotizar']);
    e17CotizarYAprobar($o, $this->admin);
    mjPost($this->tecnico, 'panel.ordenes.pausar', $o, ['motivo' => 'repuesto', 'material' => 'Flex de carga'])->assertSessionHasNoErrors();
    expect($o->fresh()->estado)->toBe('esperando_repuesto')->and(OrdenPausa::count())->toBe(0)->and(Faltante::query()->sole()->descripcion)->toBe('Flex de carga');

    mjPost($this->tecnico, 'panel.ordenes.retomar', $o)->assertSessionHasNoErrors();
    expect($o->fresh()->estado)->toBe('en_reparacion');
});

test('la pausa se cierra sola al llegar el PIN, la respuesta del cliente o al terminar la orden', function () {
    $pin = mjTomada();
    mjPost($this->tecnico, 'panel.ordenes.pausar', $pin, ['motivo' => 'desbloqueo'])->assertSessionHasNoErrors();
    mjPost($this->tecnico, 'panel.ordenes.credencial.store', $pin, ['metodo' => 'pin', 'credencial_valor' => '482915', 'credencial_consentimiento' => true])->assertSessionHasNoErrors();

    $cliente = mjTomada(['precio_modalidad' => 'cotizar']);
    mjPost($this->tecnico, 'panel.ordenes.diagnostico-precio', $cliente, ['diagnostico' => 'Batería inflada', 'precio' => '20000'])->assertSessionHasNoErrors();
    mjPost($this->tecnico, 'panel.ordenes.pausar', $cliente, ['motivo' => 'cliente'])->assertSessionHasNoErrors();
    mjPost($this->tecnico, 'panel.ordenes.aprobar', $cliente, ['medio' => 'telefono'])->assertSessionHasNoErrors();

    $fin = mjTomada(['precio_modalidad' => 'fijo', 'precio_desde' => '45000']);
    mjPost($this->tecnico, 'panel.ordenes.pausar', $fin, ['motivo' => 'otro'])->assertSessionHasNoErrors();
    mjPost($this->tecnico, 'panel.ordenes.cerrar', $fin, ['resultado' => 'ok', 'trabajo' => 'Cambio de pin'])->assertSessionHasNoErrors();

    expect($fin->fresh()->estado)->toBe('listo_para_retirar')
        ->and(OrdenPausa::query()->count())->toBe(3)->and(OrdenPausa::query()->whereNull('fin')->count())->toBe(0);
});

// ------------------------------------------------------------------ El técnico cotiza y cierra

test('el técnico cotiza, registra la aceptación y cierra; sin precio aceptado no cierra; no cobra ni entrega', function () {
    $o = mjTomada(['precio_modalidad' => 'cotizar']);
    mjPost($this->tecnico, 'panel.ordenes.cerrar', $o, ['resultado' => 'ok', 'trabajo' => 'Cambio de batería']);
    expect($o->fresh()->estado)->not->toBe('listo_para_retirar');

    mjPost($this->tecnico, 'panel.ordenes.diagnostico-precio', $o, ['diagnostico' => 'Batería inflada', 'precio' => '20000'])->assertSessionHasNoErrors();
    mjPost($this->tecnico, 'panel.ordenes.aprobar', $o, ['medio' => 'telefono'])->assertSessionHasNoErrors();
    mjPost($this->tecnico, 'panel.ordenes.cerrar', $o, ['resultado' => 'ok', 'trabajo' => 'Cambio de batería'])->assertSessionHasNoErrors();
    expect($o->fresh()->estado)->toBe('listo_para_retirar');

    mjPost($this->tecnico, 'panel.ordenes.pagos', $o, ['tipo' => 'sena', 'importe' => '100', 'medio' => 'efectivo'])->assertForbidden();
    mjPost($this->tecnico, 'panel.ordenes.entrega', $o, ['retirado_por' => 'Laura', 'conformidad' => true])->assertForbidden();
});

// ------------------------------------------------------------------ Traspasar y liberar

test('el técnico pasa su orden a otro: simple o con el trabajo realizado, que queda en las notas y en el historial', function () {
    $o = mjTomada();
    mjPost($this->tecnico, 'panel.ordenes.traspasar', $o, ['tecnico_id' => $this->tecnico2->id, 'con_trabajo' => true, 'trabajo' => ''])->assertSessionHasErrors('trabajo');
    mjPost($this->tecnico, 'panel.ordenes.traspasar', $o, ['tecnico_id' => $this->tecnico2->id, 'con_trabajo' => true, 'trabajo' => 'Limpieza de placa'])->assertSessionHasNoErrors();

    $h = OrdenAsignacion::query()->where('orden_id', $o->id)->latest('id')->first();
    expect($o->fresh()->tecnico_id)->toBe($this->tecnico2->id)
        ->and($h->accion)->toBe('traspasar')->and($h->motivo)->toContain('Limpieza de placa')
        ->and(OrdenNota::query()->where('orden_id', $o->id)->latest('id')->value('texto'))->toContain('Limpieza de placa');

    // Ya no es suya; y a alguien de un nivel mayor no se la puede pasar.
    mjPost($this->tecnico, 'panel.ordenes.traspasar', $o, ['tecnico_id' => $this->tecnico->id])->assertSessionHasErrors('tecnico_id');
    mjPost($this->tecnico2, 'panel.ordenes.traspasar', $o, ['tecnico_id' => $this->vendedor->id])->assertSessionHasErrors('tecnico_id');
    expect($o->fresh()->tecnico_id)->toBe($this->tecnico2->id);
});

test('libera el técnico que la tiene y quien asigna órdenes (vendedor); otro técnico no', function () {
    $o = mjTomada();
    mjPost($this->tecnico2, 'panel.ordenes.liberar', $o)->assertSessionHasErrors('orden');
    expect($o->fresh()->tecnico_id)->toBe($this->tecnico->id);

    mjPost($this->vendedor, 'panel.ordenes.liberar', $o)->assertSessionHasNoErrors();
    expect($o->fresh()->tecnico_id)->toBeNull();
});

// ------------------------------------------------------------------ Riesgo de apagado y cliente informado

test('«Acepta riesgos de apagado» se carga al recibir, sale en el comprobante y se corrige con su historial', function () {
    $o = e17Orden($this->vendedor, ['acepta_riesgo_apagado' => true]);
    expect($o->fresh()->acepta_riesgo_apagado)->toBeTrue()->and(e17Orden($this->vendedor)->fresh()->acepta_riesgo_apagado)->toBeFalse();
    mjComo($this->vendedor)->get(route('panel.ordenes.comprobante', [$o, 'recepcion']))
        ->assertInertia(fn ($p) => $p->where('orden.acepta_riesgo_apagado', true));

    mjComo($this->asistente)->patch(route('panel.ordenes.riesgo-apagado', $o), ['acepta' => false]);
    mjComo($this->tecnico)->patch(route('panel.ordenes.riesgo-apagado', $o), ['acepta' => false])->assertSessionHasNoErrors();
    expect($o->fresh()->acepta_riesgo_apagado)->toBeFalse()
        ->and(DB::table('orden_cambios')->where('orden_id', $o->id)->where('campo', 'acepta_riesgo_apagado')->exists())->toBeTrue();
});

test('«Cliente informado» solo en órdenes terminadas: guarda quién, se quita y se borra si la orden vuelve al taller', function () {
    $o = mjTomada(['precio_modalidad' => 'fijo', 'precio_desde' => '45000']);
    $marcar = fn (bool $si) => mjComo($this->vendedor)->patch(route('panel.ordenes.cliente-informado', $o), ['informado' => $si]);
    $marcar(true)->assertSessionHasErrors('orden');

    mjPost($this->tecnico, 'panel.ordenes.cerrar', $o, ['resultado' => 'ok', 'trabajo' => 'Cambio de pin'])->assertSessionHasNoErrors();
    $marcar(true)->assertSessionHasNoErrors();
    expect(TableroTaller::tarjeta($o->fresh(), $this->vendedor)['cliente_informado']['usuario'])->toBe('Vendedora Uno');
    $marcar(false)->assertSessionHasNoErrors();
    expect($o->fresh()->cliente_informado_at)->toBeNull();

    $marcar(true);
    mjPost($this->admin, 'panel.ordenes.estado', $o, ['estado' => 'en_reparacion', 'motivo' => 'Falló la prueba'])->assertSessionHasNoErrors();
    expect($o->fresh()->estado)->toBe('en_reparacion')->and($o->fresh()->cliente_informado_at)->toBeNull();
});

// ------------------------------------------------------------------ Costo y fondo de módulos

test('el repuesto del inventario suma a la orden su precio de venta al usarlo, aunque después cambie, y sin costo cargado', function () {
    $o = mjTomada();
    $a = mjArticulo();
    mjUsar($o, $a, 2);
    $a->update(['precio_venta' => 99000]);

    expect(Costos::margenOrden($o->id)['costo'])->toBe('50000.00')->and($a->fresh()->stock)->toBe(3);
});

test('fondo de módulos: usar → apartar → reponer con lo pagado, el saldo y deshacer', function () {
    $o = mjTomada();
    $r = mjUsar($o, mjArticulo());
    // Cuenta todo repuesto del inventario, no solo los módulos (decisión del propietario, diciembre de 2026).
    mjUsar($o, mjArticulo(['categoria' => 'bateria', 'precio_venta' => 8000]));
    $fondo = fn (string $s = 'por_apartar') => mjComo($this->socio)->get(route('panel.modulos', ['situacion' => $s]))->assertOk()->viewData('page')['props']['fondo'];
    expect($fondo()['filas'])->toHaveCount(2)->and($fondo()['totales']['por_apartar'])->toBe(['cantidad' => 2, 'importe' => '33000.00'])->and($fondo()['fondo'])->toBe('0.00');

    $plata = mjPlata();
    mjComo($this->socio)->post(route('panel.modulos.apartar'), ['ids' => [$r->id]] + $plata)->assertSessionHasNoErrors();
    expect($fondo('apartado')['fondo'])->toBe('25000.00')->and($fondo()['filas'])->toHaveCount(1); // queda la batería
    // Dos veces, no.
    mjComo($this->socio)->post(route('panel.modulos.apartar'), ['ids' => [$r->id]] + $plata)->assertSessionHasErrors('ids');

    mjComo($this->socio)->post(route('panel.modulos.reponer'), ['pagos' => [['id' => $r->id, 'importe' => '18.000']]])->assertSessionHasNoErrors();
    expect($fondo('repuesto')['fondo'])->toBe('7000.00')->and($fondo('repuesto')['filas'][0]['pagado'])->toBe('18000.00');

    mjComo($this->socio)->post(route('panel.modulos.deshacer'), ['ids' => [$r->id], 'situacion' => 'repuesto'])->assertSessionHasNoErrors();
    mjComo($this->socio)->post(route('panel.modulos.deshacer'), ['ids' => [$r->id], 'situacion' => 'apartado'])->assertSessionHasNoErrors();
    expect($fondo()['totales']['por_apartar']['cantidad'])->toBe(2)->and($fondo()['fondo'])->toBe('0.00')
        // Apartar mueve la plata entre las cuentas y deshacerlo la trae de vuelta (decisión de diciembre de 2026); reponer no mueve nada.
        ->and(DB::table('caja_movimientos')->pluck('tipo')->unique()->all())->toBe(['transferencia'])->and(DB::table('caja_movimientos')->count())->toBe(4)
        ->and(Cuentas::saldo($plata['cuenta_origen_id']))->toBe('0.00')->and(Cuentas::saldo($plata['cuenta_destino_id']))->toBe('0.00');
});

test('un módulo devuelto deja de contar; si su plata ya estaba apartada queda para revisar', function () {
    $o = mjTomada();
    $a = mjArticulo();
    $apartado = mjUsar($o, $a);
    $libre = mjUsar($o, $a);
    mjComo($this->socio)->post(route('panel.modulos.apartar'), ['ids' => [$apartado->id]] + mjPlata())->assertSessionHasNoErrors();
    foreach ([$apartado, $libre] as $r) {
        mjComo($this->admin)->post(route('panel.ordenes.repuestos.devolver', [$o, $r]), [])->assertSessionHasNoErrors();
    }

    $t = mjComo($this->socio)->get(route('panel.modulos'))->viewData('page')['props']['fondo']['totales'];
    expect(array_map(fn ($x) => $x['cantidad'], $t))->toBe(['por_apartar' => 0, 'apartado' => 0, 'repuesto' => 0, 'revisar' => 1]);
});

test('módulos, faltantes y eliminación exigen su permiso', function () {
    $r = mjUsar(mjTomada(), $a = mjArticulo());
    $f = Faltante::create(['descripcion' => 'Pegamento', 'cantidad' => 1, 'estado' => 'pendiente', 'user_id' => $this->admin->id]);
    foreach ([$this->vendedor, $this->tecnico, $this->asistente] as $u) {
        mjComo($u)->get(route('panel.modulos'))->assertForbidden();
        mjComo($u)->post(route('panel.modulos.apartar'), ['ids' => [$r->id]])->assertForbidden();
        mjComo($u)->get(route('panel.inventario.eliminar', $a))->assertForbidden();
        mjComo($u)->delete(route('panel.inventario.destroy', $a))->assertForbidden();
    }
    mjComo($this->asistente)->get(route('panel.faltantes'))->assertForbidden();
    // El técnico ve y anota; pedir, recibir y borrar, no.
    mjComo($this->tecnico)->get(route('panel.faltantes'))->assertOk();
    mjComo($this->tecnico)->post(route('panel.faltantes.store'), ['descripcion' => 'Estaño', 'cantidad' => 1])->assertSessionHasNoErrors();
    mjComo($this->tecnico)->post(route('panel.faltantes.marcar'), ['ids' => [$f->id], 'estado' => 'pedido'])->assertForbidden();
    mjComo($this->tecnico)->delete(route('panel.faltantes.destroy', $f))->assertForbidden();
    expect($f->fresh()->estado)->toBe('pendiente')->and($a->fresh()->activo)->toBeTrue();
});

// ------------------------------------------------------------------ Faltantes

test('faltantes: sugiere los que llegaron al mínimo y pedir o recibir no mueve stock', function () {
    $bajo = mjArticulo(['stock' => 1, 'stock_minimo' => 4]);
    mjArticulo(['stock' => 9, 'stock_minimo' => 4]);
    mjArticulo(['stock' => 0, 'stock_minimo' => 0]); // sin mínimo cargado no se sugiere
    $ver = fn () => mjComo($this->vendedor)->get(route('panel.faltantes'))->viewData('page')['props'];
    expect($ver()['sugeridos'])->toHaveCount(1)->and($ver()['sugeridos'][0])->toMatchArray(['articulo_id' => $bajo->id, 'cantidad' => 3]);

    mjComo($this->vendedor)->post(route('panel.faltantes.store'), ['articulo_inventario_id' => $bajo->id, 'cantidad' => 3])->assertSessionHasNoErrors();
    expect($ver()['sugeridos'])->toBe([])->and($ver()['abiertos'])->toHaveCount(1);

    $f = Faltante::query()->sole();
    $movimientos = InventarioMovimiento::count();
    foreach (['pedido', 'recibido'] as $estado) {
        mjComo($this->vendedor)->post(route('panel.faltantes.marcar'), ['ids' => [$f->id], 'estado' => $estado])->assertSessionHasNoErrors();
    }
    expect($f->fresh()->estado)->toBe('recibido')->and($ver()['cerrados'])->toHaveCount(1)
        ->and($bajo->fresh()->stock)->toBe(1)->and(InventarioMovimiento::count())->toBe($movimientos);
});

test('faltantes por proveedor: cada proveedor trae su WhatsApp y los sugeridos dicen de qué proveedor son', function () {
    $conWa = Proveedor::create(['nombre' => 'REPUESTOS NORTE', 'activo' => true]);
    $conWa->contactos()->create(['tipo' => 'whatsapp', 'valor' => '+5492616350112', 'principal' => true]);
    $soloFijo = Proveedor::create(['nombre' => 'CASA FIJA', 'activo' => true]);
    $soloFijo->contactos()->create(['tipo' => 'telefono', 'valor' => '+542614234567', 'principal' => true]);
    $bajo = mjArticulo(['stock' => 0, 'stock_minimo' => 2]);
    DB::table('articulo_proveedor')->insert(['articulo_inventario_id' => $bajo->id, 'proveedor_id' => $conWa->id, 'preferido' => true,
        'created_at' => now(), 'updated_at' => now()]);

    $props = mjComo($this->vendedor)->get(route('panel.faltantes', ['proveedor' => $conWa->id]))->assertOk()->viewData('page')['props'];
    $proveedores = collect($props['proveedores'])->keyBy('id');

    // Un fijo no sirve para WhatsApp.
    expect($proveedores[$conWa->id]['whatsapp'])->toBe('5492616350112')
        ->and($proveedores[$soloFijo->id]['whatsapp'])->toBeNull()
        ->and($props['sugeridos'][0])->toMatchArray(['articulo_id' => $bajo->id, 'proveedor_id' => $conWa->id, 'proveedor' => 'REPUESTOS NORTE']);
});

// ------------------------------------------------------------------ Eliminar artículos

test('un artículo duplicado sin uso se borra de verdad', function () {
    $a = mjArticulo(['stock' => 0]);
    mjComo($this->socio)->getJson(route('panel.inventario.eliminar', $a))->assertOk()->assertJsonPath('se_borra', true);
    mjComo($this->socio)->delete(route('panel.inventario.destroy', $a))->assertSessionHasNoErrors();
    expect(ArticuloInventario::query()->find($a->id))->toBeNull();
});

test('un artículo con uso queda de baja, su stock sale con un movimiento y su historial se conserva', function () {
    $a = mjArticulo();
    $o = mjTomada(['precio_modalidad' => 'fijo', 'precio_desde' => '45000']);
    mjUsar($o, $a);

    // Con una orden sin entregar que lo usa, primero hay que resolver la orden.
    mjComo($this->socio)->delete(route('panel.inventario.destroy', $a))->assertSessionHasErrors('articulo');
    expect($a->fresh()->activo)->toBeTrue()->and($a->fresh()->stock)->toBe(4);

    $o->forceFill(['estado' => 'entregado'])->save();
    mjComo($this->socio)->getJson(route('panel.inventario.eliminar', $a))->assertJsonPath('se_borra', false)->assertJsonPath('stock', 4);
    mjComo($this->socio)->delete(route('panel.inventario.destroy', $a))->assertSessionHasNoErrors();
    expect($a->fresh()->activo)->toBeFalse()->and($a->fresh()->stock)->toBe(0)
        ->and(InventarioMovimiento::query()->where('inventariable_id', $a->id)->latest('id')->first()->only(['tipo', 'cantidad']))->toBe(['tipo' => 'ajuste_manual', 'cantidad' => -4])
        ->and($o->repuestos()->count())->toBe(1);
});

// ------------------------------------------------------------------ Base sin la migración

test('sin la migración aplicada, las órdenes y el inventario siguen funcionando como antes', function () {
    (require database_path('migrations/2026_12_30_100000_mejoras_ordenes.php'))->down();
    MejorasOrdenes::olvidar();
    $o = mjTomada(['precio_modalidad' => 'fijo', 'precio_desde' => '45000']);
    mjUsar($o, mjArticulo());

    foreach ([route('panel'), route('panel.tablero'), route('panel.ordenes.index'), route('panel.ordenes.show', $o), route('panel.ordenes.create'),
        route('panel.ordenes.comprobante', [$o, 'recepcion']), route('panel.inventario'), route('panel.faltantes'), route('panel.modulos'), route('panel.finanzas.costos')] as $url) {
        mjComo($this->admin)->get($url)->assertOk();
    }
    mjPost($this->tecnico, 'panel.ordenes.cerrar', $o, ['resultado' => 'ok', 'trabajo' => 'Cambio de pin'])->assertSessionHasNoErrors();
    expect($o->fresh()->estado)->toBe('listo_para_retirar');
    mjPost($this->admin, 'panel.ordenes.pausar', $o, ['motivo' => 'otro'])->assertSessionHasErrors();
    MejorasOrdenes::olvidar();
});

// ------------------------------------------------------------------ Mis órdenes en el Panel de inicio

test('«Mis órdenes» del inicio separa las tomadas de las asignadas y aparta las pausadas y las listas', function () {
    $tomada = mjTomada();
    $pausada = mjTomada();
    mjPost($this->tecnico, 'panel.ordenes.pausar', $pausada, ['motivo' => 'desbloqueo'])->assertSessionHasNoErrors();
    $asignada = e17Orden($this->vendedor);
    mjComo($this->socio)->patch(route('panel.ordenes.datos', $asignada), ['tecnico_id' => $this->tecnico->id])->assertSessionHasNoErrors();
    $lista = mjTomada();
    OrdenReparacion::whereKey($lista->id)->update(['estado' => 'listo_para_retirar']);
    $ajena = e17Orden($this->vendedor);
    mjPost($this->tecnico2, 'panel.ordenes.tomar', $ajena)->assertSessionHasNoErrors();

    $mis = TableroTaller::misPendientes($this->tecnico->fresh());
    $origen = collect($mis['pendientes'])->pluck('origen', 'id');

    expect($origen->all())->toEqual([$tomada->id => 'tomar', $asignada->id => 'asignar'])
        ->and(array_column($mis['en_pausa'], 'id'))->toBe([$pausada->id])
        ->and(array_column($mis['listas'], 'id'))->toBe([$lista->id])
        ->and($mis['cantidades'])->toMatchArray(['tomadas' => 1, 'asignadas' => 1, 'todas' => 2, 'en_pausa' => 1, 'listas' => 1]);

    mjComo($this->tecnico)->get(route('panel'))->assertOk()
        ->assertInertia(fn ($p) => $p->where('panel.bloques.a_cargo.mis.cantidades.tomadas', 1)->has('panel.bloques.a_cargo.mis.en_pausa', 1));
    // Quien no toma órdenes (vendedor) sigue viendo el bloque de siempre.
    mjComo($this->vendedor)->get(route('panel'))->assertOk()
        ->assertInertia(fn ($p) => $p->missing('panel.bloques.a_cargo.mis.pendientes'));
});
