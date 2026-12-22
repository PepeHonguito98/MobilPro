<?php

/**
 * Etapa 22 — Responsabilidades, jerarquías, tipos de equipo y fallas, ficha comercial del
 * cliente y devoluciones guiadas (saldo, reintegro, cambio).
 */

use App\Models\ArticuloInventario;
use App\Models\Cliente;
use App\Models\ClienteMovimiento;
use App\Models\Dispositivo;
use App\Models\Falla;
use App\Models\GarantiaProveedor;
use App\Models\Marca;
use App\Models\OrdenCambio;
use App\Models\OrdenSolicitud;
use App\Models\TipoEquipo;
use App\Models\User;
use App\Models\Venta;
use App\Models\VentaDevolucion;
use App\Models\VentaDevolucionDetalle;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Demo\ModoDemo;
use App\Support\Demo\PreparadorDemo;
use App\Support\Demo\ReinicioDemo;
use App\Support\Finanzas\Contabilidad;
use App\Support\Permisos\Jerarquia;
use App\Support\Ventas\Devoluciones;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador');
    $this->socio = e17Usuario('socio', ['name' => 'Socia']);
    $this->vendedor = e17Usuario('vendedor');
    $this->tecnico = e17Usuario('tecnico', ['name' => 'Técnico Uno']);
    $this->asistente = e17Usuario('asistente');
});

function e22Modelo(string $modelo): Dispositivo
{
    return Dispositivo::create(['marca_id' => Marca::obtenerOCrear('Samsung')->id, 'modelo' => $modelo, 'clave' => Dispositivo::claveDe('Samsung', $modelo)]);
}

// ------------------------------------------------------------------ B. Jerarquías

test('niveles centralizados y ajuste individual con validación de seguridad', function () {
    expect(Jerarquia::NIVELES)->toBe(['admin_programador' => 100, 'socio' => 80, 'vendedor' => 50, 'asistente' => 40, 'tecnico' => 30])
        ->and(Jerarquia::nivel($this->socio))->toBe(80)->and(Jerarquia::nivel($this->tecnico))->toBe(30);

    // Sin motivo no se ajusta; nadie se ajusta a sí mismo.
    $this->actingAs($this->admin)->put(route('panel.usuarios.nivel', $this->tecnico), ['nivel' => 45, 'motivo' => ''])->assertSessionHasErrors('motivo');
    $this->actingAs($this->admin)->put(route('panel.usuarios.nivel', $this->admin), ['nivel' => 90, 'motivo' => 'Prueba de seguridad'])->assertSessionHasErrors('nivel');
    $this->actingAs($this->admin)->put(route('panel.usuarios.nivel', $this->tecnico), ['nivel' => 45, 'motivo' => 'Encargado de taller'])->assertSessionHasNoErrors();
    Jerarquia::olvidar();
    expect(Jerarquia::nivel($this->tecnico->fresh()))->toBe(45);
    // Volver al nivel del rol.
    $this->actingAs($this->admin)->put(route('panel.usuarios.nivel', $this->tecnico), ['nivel' => null, 'motivo' => 'Vuelve al rol'])->assertSessionHasNoErrors();
    Jerarquia::olvidar();
    expect(Jerarquia::nivel($this->tecnico->fresh()))->toBe(30);
    // Sin usuarios.administrar: 403.
    auth()->forgetGuards();
    $this->actingAs($this->socio)->put(route('panel.usuarios.nivel', $this->tecnico), ['nivel' => 45, 'motivo' => 'No corresponde'])->assertForbidden();
});

test('se asigna a nivel igual o inferior; el socio supervisa, asigna y repara', function () {
    $o = e17Orden($this->admin);
    // El vendedor (50) no asigna al socio (80); el socio (80) sí asigna al técnico (30).
    $this->actingAs($this->vendedor)->patch(route('panel.ordenes.datos', $o), ['tecnico_id' => $this->socio->id])->assertSessionHasErrors('tecnico_id');
    auth()->forgetGuards();
    $this->actingAs($this->socio)->patch(route('panel.ordenes.datos', $o), ['tecnico_id' => $this->tecnico->id, 'motivo' => 'Le toca'])->assertSessionHasNoErrors();
    expect($o->fresh()->tecnico_id)->toBe($this->tecnico->id)
        ->and($this->socio->can('ordenes.supervisar'))->toBeTrue()
        ->and($this->socio->can('solicitudes.resolver'))->toBeTrue()
        ->and($this->socio->can('ventas.crear'))->toBeFalse();
    // Al vendedor solo se le ofrecen personas de su nivel o inferior (el asistente también toma órdenes).
    auth()->forgetGuards();
    $this->actingAs($this->vendedor)->get(route('panel.ordenes.show', $o))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('opciones.tecnicos', fn ($t) => collect($t)->pluck('valor')->sort()->values()->all()
            === collect([$this->tecnico->id, $this->asistente->id])->map(fn ($id) => (string) $id)->sort()->values()->all()));
});

test('ejemplo obligatorio: el socio fija el modelo, asigna al técnico y el cambio del técnico queda como solicitud por cualquier ruta', function () {
    $o = e17Orden($this->vendedor);
    $d2 = e22Modelo('Galaxy A23');
    $d3 = e22Modelo('Galaxy A33');

    // 1. El socio cambia el modelo (nivel 80 > vendedor 50): directo y con historial.
    $this->actingAs($this->socio)->patch(route('panel.ordenes.dispositivo', $o), ['dispositivo_id' => $d2->id, 'motivo' => 'Era otro modelo'])->assertSessionHasNoErrors();
    expect($o->fresh()->dispositivo_id)->toBe($d2->id)
        ->and(OrdenCambio::where('orden_id', $o->id)->where('campo', 'dispositivo_id')->where('user_id', $this->socio->id)->exists())->toBeTrue();

    // 2. Lo asigna al técnico.
    $this->actingAs($this->socio)->patch(route('panel.ordenes.datos', $o), ['tecnico_id' => $this->tecnico->id])->assertSessionHasNoErrors();

    // 3. El técnico lo cambia: queda como solicitud, el modelo no cambia.
    auth()->forgetGuards();
    $this->actingAs($this->tecnico)->patch(route('panel.ordenes.dispositivo', $o), ['dispositivo_id' => $d3->id, 'motivo' => 'La placa dice A33'])->assertSessionHasNoErrors();
    $s = OrdenSolicitud::where('orden_id', $o->id)->where('ambito', 'dato')->sole();
    expect($o->fresh()->dispositivo_id)->toBe($d2->id)
        ->and([$s->campo, $s->estado, $s->user_id, (int) $s->autor_original_id, (int) $s->autor_original_nivel, (int) $s->solicitante_nivel])
        ->toBe(['dispositivo_id', 'pendiente', $this->tecnico->id, $this->socio->id, 80, 30]);

    // 4. Ninguna otra ruta lo elude: corrección del equipo, dato protegido directo.
    $this->actingAs($this->tecnico)->put(route('panel.ordenes.equipo.modificar', $o), ['dispositivo_id' => $d3->id, 'motivo' => 'Otra vez el modelo']);
    $this->actingAs($this->tecnico)->patch(route('panel.ordenes.dato-protegido', $o), ['campo' => 'dispositivo_id', 'valor' => $d3->id, 'motivo' => 'Por esta otra vía']);
    expect($o->fresh()->dispositivo_id)->toBe($d2->id)
        ->and(OrdenSolicitud::where('orden_id', $o->id)->where('ambito', 'dato')->where('estado', 'pendiente')->count())->toBe(1);

    // 5. El técnico no resuelve su propia solicitud; el socio sí.
    $this->actingAs($this->tecnico)->post(route('panel.solicitudes.resolver', $s), ['decision' => 'aprobar'])->assertSessionHasErrors('decision');
    auth()->forgetGuards();
    $this->actingAs($this->socio)->post(route('panel.solicitudes.resolver', $s), ['decision' => 'aprobar', 'respuesta' => 'Confirmado'])->assertSessionHasNoErrors();
    expect($o->fresh()->dispositivo_id)->toBe($d3->id)->and($s->fresh()->estado)->toBe('aprobada');

    // La bandeja lo muestra con dato original, autor, nivel, solicitante y resolución.
    $this->actingAs($this->socio)->get(route('panel.solicitudes', ['estado' => 'todas']))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('Solicitudes/Index')->where('solicitudes.data.0.autor_nivel', 80)->where('solicitudes.data.0.solicitante_nivel', 30));
});

test('entre usuarios del mismo nivel se colabora con historial; los participantes se registran solos', function () {
    $o = e17Orden($this->vendedor);
    $otro = e17Usuario('vendedor', ['name' => 'Otro vendedor']);
    $this->actingAs($otro)->patch(route('panel.ordenes.dato-protegido', $o), ['campo' => 'color', 'valor' => 'Negro', 'motivo' => 'Corrección'])->assertSessionHasNoErrors();
    expect($o->fresh()->color)->toBe('Negro')->and(OrdenCambio::where('orden_id', $o->id)->where('campo', 'color')->count())->toBe(1);

    $this->actingAs($otro)->post(route('panel.ordenes.notas', $o), ['texto' => 'El cliente pasa el viernes'])->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->get(route('panel.ordenes.show', $o))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->has('orden.etapa22.participantes.personas', 2)->has('orden.etapa22.notas', 1));
});

test('tablero e inicio: a mi cargo, sin asignar, de otros e intervención', function () {
    $o = e17Orden($this->admin);
    $this->actingAs($this->admin)->get(route('panel.ordenes.index', ['cargo' => 'sin_asignar']))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('filtros.cargo', 'sin_asignar')->has('cargos'));
    $this->actingAs($this->socio)->patch(route('panel.ordenes.datos', $o), ['tecnico_id' => $this->tecnico->id]);
    auth()->forgetGuards();
    $this->actingAs($this->tecnico)->get(route('panel.tablero', ['vista' => 'mias']))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('a_cargo', 1));
    $this->actingAs($this->tecnico)->get(route('panel'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('panel.bloques.a_cargo.cantidad', 1));
})->skip(fn () => ! Route::has('panel.tablero'), 'sin tablero');

// ------------------------------------------------------------------ C. Tipos de equipo y fallas

test('tipos de equipo y fallas administrables; varias fallas por orden con historial; los desactivados se siguen viendo', function () {
    $tablet = TipoEquipo::where('clave', 'tablet')->sole();
    expect(TipoEquipo::count())->toBe(7)->and($tablet->identificacion)->toBe('imei')
        ->and(TipoEquipo::where('clave', 'consola')->value('identificacion'))->toBe('serie');

    $this->actingAs($this->admin)->post(route('panel.ajustes.equipos.store'), ['nombre' => 'Parlante', 'identificacion' => 'serie'])->assertSessionHasNoErrors();
    $parlante = TipoEquipo::where('clave', 'parlante')->sole();
    $this->actingAs($this->admin)->post(route('panel.ajustes.fallas.store', $parlante), ['nombre' => 'No suena'])->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->post(route('panel.ajustes.fallas.store', $parlante), ['nombre' => 'no suena'])->assertSessionHasErrors('nombre');
    $this->actingAs($this->vendedor)->post(route('panel.ajustes.equipos.store'), ['nombre' => 'Dron', 'identificacion' => 'serie'])->assertForbidden();

    // Orden de tablet con dos fallas del catálogo y el texto del cliente intacto.
    $f = Falla::where('tipo_equipo_id', $tablet->id)->orderBy('orden')->limit(2)->pluck('id')->all();
    $o = e17Orden($this->admin, ['tipo_dispositivo' => 'tablet', 'dispositivo_id' => null, 'equipo_no_catalogado' => 'iPad 9', 'fallas' => $f, 'falla_declarada' => 'Se cayó y no prende']);
    expect(DB::table('orden_fallas')->where('orden_id', $o->id)->count())->toBe(2)->and($o->falla_declarada)->toBe('Se cayó y no prende');

    // Cambiar fallas: historial; fallas de otro tipo no se aceptan.
    $otra = Falla::where('tipo_equipo_id', '!=', $tablet->id)->value('id');
    $this->actingAs($this->admin)->put(route('panel.ordenes.fallas', $o), ['fallas' => [$otra]])->assertSessionHasErrors();
    $this->actingAs($this->admin)->put(route('panel.ordenes.fallas', $o), ['fallas' => [$f[0]]])->assertSessionHasNoErrors();
    expect(OrdenCambio::where('orden_id', $o->id)->where('campo', 'fallas')->count())->toBe(1);

    // Desactivar el tipo: deja de ofrecerse, la orden vieja lo sigue mostrando.
    $this->actingAs($this->admin)->put(route('panel.ajustes.equipos.update', $tablet), ['nombre' => 'Tablet', 'identificacion' => 'imei', 'activo' => false, 'orden' => 20])->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->get(route('panel.ordenes.show', $o))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('orden.unidad.tipo', 'Tablet'));
    $this->actingAs($this->admin)->post(route('panel.ordenes.store'), e17Recepcion([
        'cliente_id' => Cliente::first()->id, 'tipo_dispositivo' => 'tablet', 'equipo_no_catalogado' => 'iPad', 'estado_encendido' => 'enciende',
        'porta_sim' => 'no', 'chip_memoria' => 'no', 'funda' => 'no', 'desbloqueo' => 'no_informado', 'categoria_cliente' => 'minorista',
        'fecha_ingreso' => now(CuentaCorriente::ZONA)->subMinutes(5)->format('Y-m-d\TH:i'), 'falla_declarada' => 'No carga',
    ]))->assertSessionHasErrors('tipo_dispositivo');
});

// ------------------------------------------------------------------ D. Devoluciones y saldo

function e22Venta(User $u, ?Cliente $cliente, array $lineas, array $pagos): Venta
{
    auth()->forgetGuards();
    test()->actingAs($u)->post(route('panel.ventas.store'), ['cliente_id' => $cliente?->id, 'lineas' => $lineas, 'pagos' => $pagos, 'descuento' => '0'])->assertSessionHasNoErrors();

    return Venta::latest('id')->firstOrFail();
}

function e22Linea(ArticuloInventario $a, int $cantidad = 1): array
{
    return ['tipo' => 'articulo', 'id' => $a->id, 'cantidad' => $cantidad];
}

test('devolución con saldo a favor, estados por ítem, idempotencia y uso del saldo en una compra futura sin descontar dos veces', function () {
    $a = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A10', 'precio_venta' => 10000, 'stock' => 10, 'activo' => true, 'calidad' => 'INCELL', 'costo' => 4000]);
    $cliente = Cliente::create(['nombre' => 'Laura', 'apellido' => 'Gómez']);
    $v = e22Venta($this->admin, $cliente, [e22Linea($a, 3)], [['medio' => 'efectivo', 'importe' => '30000']]);
    $d = $v->detalles()->sole();

    $datos = ['token' => 'tok-saldo-0001', 'motivo' => 'No era el modelo', 'modalidad' => 'saldo', 'items' => [
        ['detalle_id' => $d->id, 'cantidad' => 1, 'destino' => 'stock'],
    ]];
    $this->actingAs($this->admin)->post(route('panel.ventas.devoluciones', $v), $datos)->assertSessionHasNoErrors();
    // Mismo token: no se repite nada.
    $this->actingAs($this->admin)->post(route('panel.ventas.devoluciones', $v), $datos)->assertSessionHasNoErrors();
    expect(VentaDevolucion::count())->toBe(1)->and($a->fresh()->stock)->toBe(8)
        ->and(CuentaCorriente::saldo($cliente->id))->toBe('10000.00');

    // Ítems en revisión técnica y rechazados: sin stock; el rechazado no suma ni cuenta como devuelto.
    $this->actingAs($this->admin)->post(route('panel.ventas.devoluciones', $v), ['token' => 'tok-saldo-0002', 'motivo' => 'Falla', 'modalidad' => 'saldo', 'items' => [
        ['detalle_id' => $d->id, 'cantidad' => 1, 'destino' => 'tecnica'],
    ]])->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->post(route('panel.ventas.devoluciones', $v), ['token' => 'tok-saldo-0003', 'motivo' => 'Golpeado', 'modalidad' => 'saldo', 'items' => [
        ['detalle_id' => $d->id, 'cantidad' => 1, 'destino' => 'rechazado'],
    ]])->assertSessionHasNoErrors();
    expect($a->fresh()->stock)->toBe(8)->and($d->fresh()->cantidad_devuelta)->toBe(2)
        ->and(CuentaCorriente::saldo($cliente->id))->toBe('20000.00')
        ->and(VentaDevolucion::latest('id')->first()->estado)->toBe('rechazada');

    // Resolver el ítem en revisión: vuelve al stock.
    $item = VentaDevolucionDetalle::where('estado', 'revision_tecnica')->sole();
    $this->actingAs($this->admin)->put(route('panel.ventas.devoluciones.resolver', [$v, $item]), ['resultado' => 'stock', 'resolucion' => 'Funciona bien'])->assertSessionHasNoErrors();
    expect($a->fresh()->stock)->toBe(9)->and($item->fresh()->estado)->toBe('aceptado');
    $this->actingAs($this->admin)->put(route('panel.ventas.devoluciones.resolver', [$v, $item]), ['resultado' => 'stock', 'resolucion' => 'Otra vez'])->assertSessionHasErrors('resultado');

    // Usar el saldo (20.000) en una compra de 10.000: queda 10.000; no se puede usar de más.
    $v2 = e22Venta($this->admin, $cliente, [e22Linea($a, 1)], [['medio' => 'saldo', 'importe' => '10000']]);
    expect($v2->estado)->toBe('pagada')->and(CuentaCorriente::saldo($cliente->id))->toBe('10000.00')
        ->and(ClienteMovimiento::where('tipo', 'aplicacion')->count())->toBe(2)
        ->and(Devoluciones::saldoDisponible($cliente->id))->toBe('10000.00');
    auth()->forgetGuards();
    $this->actingAs($this->admin)->post(route('panel.ventas.store'), ['cliente_id' => $cliente->id, 'lineas' => [e22Linea($a, 2)], 'pagos' => [['medio' => 'saldo', 'importe' => '20000']], 'descuento' => '0'])
        ->assertSessionHasErrors('pagos');
    // Sin cliente no hay saldo.
    $this->actingAs($this->admin)->post(route('panel.ventas.store'), ['lineas' => [e22Linea($a, 1)], 'pagos' => [['medio' => 'saldo', 'importe' => '10000']], 'descuento' => '0'])
        ->assertSessionHasErrors('pagos');

    // Anular la venta pagada con saldo devuelve el saldo (los dos movimientos del par se revierten) y no toca la caja.
    $caja = DB::table('caja_movimientos')->count();
    $this->actingAs($this->admin)->post(route('panel.ventas.anular', $v2), ['motivo' => 'Se arrepintió', 'vuelve_al_stock' => true])->assertSessionHasNoErrors();
    expect(CuentaCorriente::saldo($cliente->id))->toBe('20000.00')->and(DB::table('caja_movimientos')->count())->toBe($caja);
});

test('reintegro con cliente: solo lo pagado de más sale de la caja; lo demás cancela deuda', function () {
    $a = ArticuloInventario::create(['marca' => 'MOTO', 'modelo' => 'G20', 'precio_venta' => 10000, 'stock' => 10, 'activo' => true, 'calidad' => 'OLED']);
    $cliente = Cliente::create(['nombre' => 'Ana', 'apellido' => 'Paz']);
    // Venta de 20.000 con 15.000 pagados (debe 5.000). Devuelve uno (10.000): 5.000 cancelan deuda, 5.000 se reintegran.
    $v = e22Venta($this->admin, $cliente, [e22Linea($a, 2)], [['medio' => 'efectivo', 'importe' => '15000']]);
    $this->actingAs($this->admin)->post(route('panel.ventas.devoluciones', $v), ['token' => 'tok-reint-0001', 'motivo' => 'Duplicado', 'modalidad' => 'reintegro', 'medio' => 'efectivo',
        'items' => [['detalle_id' => $v->detalles()->sole()->id, 'cantidad' => 1, 'destino' => 'stock']]])->assertSessionHasNoErrors();
    expect(DB::table('caja_movimientos')->where('tipo', 'reintegro_venta')->sum('importe'))->toEqual(5000)
        ->and(CuentaCorriente::saldo($cliente->id))->toBe('0.00')
        ->and($v->fresh()->estado)->toBe('pagada');
});

test('cambio transaccional: devolución + venta nueva; diferencia cobrada o reintegrada', function () {
    $a = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A10', 'precio_venta' => 10000, 'stock' => 10, 'activo' => true, 'calidad' => 'INCELL']);
    $caro = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'S20', 'precio_venta' => 25000, 'stock' => 5, 'activo' => true, 'calidad' => 'OLED']);
    $barato = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'J2', 'precio_venta' => 4000, 'stock' => 5, 'activo' => true, 'calidad' => 'INCELL']);

    // Sin cliente, producto más caro: el crédito (10.000) paga parte y se cobra la diferencia (15.000).
    $v = e22Venta($this->admin, null, [e22Linea($a)], [['medio' => 'efectivo', 'importe' => '10000']]);
    $this->actingAs($this->admin)->post(route('panel.ventas.devoluciones', $v), ['token' => 'tok-camb-0001', 'motivo' => 'Quiere otro', 'modalidad' => 'cambio',
        'items' => [['detalle_id' => $v->detalles()->sole()->id, 'cantidad' => 1, 'destino' => 'stock']],
        'cambio' => ['lineas' => [e22Linea($caro)], 'pagos' => [['medio' => 'efectivo', 'importe' => '15000']]]])->assertSessionHasNoErrors();
    $dev = VentaDevolucion::sole();
    $nueva = Venta::find($dev->venta_cambio_id);
    expect($nueva->estado)->toBe('pagada')->and($nueva->pagos()->pluck('importe', 'medio')->map(fn ($x) => (string) $x)->all())->toEqual(['cambio' => '10000.00', 'efectivo' => '15000.00'])
        ->and($a->fresh()->stock)->toBe(10)->and($caro->fresh()->stock)->toBe(4)
        ->and(DB::table('caja_movimientos')->where('tipo', 'reintegro_venta')->count())->toBe(0);
    // La venta del cambio sin cliente no se anula (se deshace con una devolución).
    $this->actingAs($this->admin)->post(route('panel.ventas.anular', $nueva), ['motivo' => 'Prueba de anulación', 'vuelve_al_stock' => true])->assertSessionHasErrors('motivo');

    // Con cliente, producto más barato: la diferencia (6.000) queda como saldo a favor.
    $cliente = Cliente::create(['nombre' => 'Mario', 'apellido' => 'Díaz']);
    $v3 = e22Venta($this->admin, $cliente, [e22Linea($a)], [['medio' => 'efectivo', 'importe' => '10000']]);
    $this->actingAs($this->admin)->post(route('panel.ventas.devoluciones', $v3), ['token' => 'tok-camb-0002', 'motivo' => 'Quiere otro', 'modalidad' => 'cambio',
        'items' => [['detalle_id' => $v3->detalles()->sole()->id, 'cantidad' => 1, 'destino' => 'stock']],
        'cambio' => ['lineas' => [e22Linea($barato)], 'excedente' => 'saldo']])->assertSessionHasNoErrors();
    expect(CuentaCorriente::saldo($cliente->id))->toBe('6000.00')
        ->and(Venta::latest('id')->first()->estado)->toBe('pagada');

    // Si algo falla (sin stock), no queda nada: ni devolución ni venta.
    $antes = [VentaDevolucion::count(), Venta::count()];
    $this->actingAs($this->admin)->post(route('panel.ventas.devoluciones', $v3), ['token' => 'tok-camb-0003', 'motivo' => 'Otro', 'modalidad' => 'cambio',
        'items' => [['detalle_id' => $v3->detalles()->sole()->id, 'cantidad' => 0, 'destino' => 'stock']],
        'cambio' => ['lineas' => [e22Linea($barato, 50)]]])->assertSessionHasErrors();
    expect([VentaDevolucion::count(), Venta::count()])->toBe($antes);

    // El vendedor no tiene ventas.devolver (permiso actual, sin límites inventados).
    $this->actingAs($this->vendedor)->post(route('panel.ventas.devoluciones', $v3), ['token' => 'tok-camb-0004', 'motivo' => 'x', 'modalidad' => 'saldo', 'items' => []])->assertForbidden();
});

test('costo devuelto: la devolución asienta solo lo que vuelve al stock y lo revisado al resolverse', function () {
    $a = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A10', 'precio_venta' => 10000, 'stock' => 10, 'activo' => true, 'calidad' => 'INCELL']);
    $cliente = Cliente::create(['nombre' => 'Laura', 'apellido' => 'Gómez']);
    $v = e22Venta($this->admin, $cliente, [e22Linea($a, 2)], [['medio' => 'efectivo', 'importe' => '20000']]);
    $d = $v->detalles()->sole();
    DB::table('venta_detalles')->where('id', $d->id)->update(['costo_unitario' => 4000]);
    $this->actingAs($this->admin)->post(route('panel.ventas.devoluciones', $v), ['token' => 'tok-cmv-00002', 'motivo' => 'Falla', 'modalidad' => 'saldo', 'items' => [
        ['detalle_id' => $d->id, 'cantidad' => 1, 'destino' => 'revision'],
    ]])->assertSessionHasNoErrors();
    $dev = VentaDevolucion::sole();
    Contabilidad::sincronizar($this->admin);
    $costo = fn (string $clave) => (string) DB::table('asientos as a')->join('asiento_lineas as l', 'l.asiento_id', '=', 'a.id')->where('a.origen_clave', $clave)->sum('l.debe');
    expect(DB::table('asientos')->where('origen_clave', "cmv_devolucion:{$dev->id}")->exists())->toBeFalse();

    $item = VentaDevolucionDetalle::sole();
    $this->actingAs($this->admin)->put(route('panel.ventas.devoluciones.resolver', [$v, $item]), ['resultado' => 'stock', 'resolucion' => 'Anda bien'])->assertSessionHasNoErrors();
    Contabilidad::sincronizar($this->admin);
    expect((float) $costo("cmv_devolucion_detalle:{$item->id}"))->toBe(4000.0);
})->skip(fn () => ! method_exists(Contabilidad::class, 'sincronizar'), 'sin contabilidad');

// ------------------------------------------------------------------ D. Ficha del cliente

test('ficha del cliente: pestañas según permisos', function () {
    $cliente = Cliente::create(['nombre' => 'Laura', 'apellido' => 'Gómez']);
    foreach ([$this->admin, $this->socio, $this->vendedor, $this->asistente, $this->tecnico] as $u) {
        auth()->forgetGuards();
        $r = $this->actingAs($u)->get(route('panel.clientes.show', $cliente));
        if (! $u->can('clientes.ver')) {
            $r->assertForbidden();

            continue;
        }
        $r->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('historial.compras', fn ($v) => $u->can('ventas.ver') ? $v !== null : $v === null)
            ->where('historial.ordenes', fn ($v) => $u->can('ordenes.ver') ? $v !== null : $v === null)
            ->where('historial.devoluciones', fn ($v) => $u->can('ventas.ver') ? $v !== null : $v === null));
    }
});

test('C. con la simulación activa, los tipos de equipo y fallas se ven y editan en la demo; la real no se toca y el reinicio los conserva', function () {
    PreparadorDemo::preparar();
    $real = DB::connection(ModoDemo::conexionReal());
    $demo = DB::connection(ModoDemo::CONEXION);
    $tiposReales = $real->table('tipos_equipo')->count();

    $this->admin->forceFill(['preferencias' => ['simulacion' => true]])->save();
    $this->actingAs($this->admin->fresh())->post(route('panel.ajustes.equipos.store'), ['nombre' => 'Drone', 'identificacion' => 'serie'])->assertSessionHasNoErrors();
    expect($demo->table('tipos_equipo')->where('nombre', 'Drone')->exists())->toBeTrue()
        ->and($real->table('tipos_equipo')->where('nombre', 'Drone')->exists())->toBeFalse();
    $idDemo = (int) $demo->table('tipos_equipo')->where('nombre', 'Drone')->value('id');
    $this->actingAs($this->admin->fresh())->post(route('panel.ajustes.fallas.store', $idDemo), ['nombre' => 'No vuela'])->assertSessionHasNoErrors();
    $falla = (int) $demo->table('fallas')->where('nombre', 'No vuela')->value('id');
    $this->actingAs($this->admin->fresh())->put(route('panel.ajustes.fallas.update', $falla), ['nombre' => 'No despega', 'activo' => true])->assertSessionHasNoErrors();
    expect($demo->table('fallas')->where('id', $falla)->value('nombre'))->toBe('No despega')
        ->and($real->table('fallas')->where('nombre', 'like', 'No %ega')->exists())->toBeFalse();
    $this->actingAs($this->admin->fresh())->get(route('panel.ajustes'))
        ->assertInertia(fn (Assert $p) => $p->where('tipos_equipo', fn ($l) => collect($l)->contains('nombre', 'Drone')));

    // Sin simulación, Ajustes vuelve a los de la real.
    $this->admin->forceFill(['preferencias' => ['simulacion' => false]])->save();
    $this->actingAs($this->admin->fresh())->get(route('panel.ajustes'))
        ->assertInertia(fn (Assert $p) => $p->where('tipos_equipo', fn ($l) => ! collect($l)->contains('nombre', 'Drone') && count($l) === $tiposReales));

    // El reinicio de la demo conserva su configuración de tipos (no se vuelven a sembrar).
    ReinicioDemo::restaurar();
    expect(DB::connection(ModoDemo::CONEXION)->table('tipos_equipo')->count())->toBeGreaterThanOrEqual($tiposReales)
        ->and($real->table('tipos_equipo')->count())->toBe($tiposReales);
});

test('B. los actores del simulador tienen nivel según su rol (Recepción = asistente, Administración = admin)', function () {
    expect(Jerarquia::nivelDeRol('recepcion'))->toBe(40)
        ->and(Jerarquia::nivelDeRol('administrador'))->toBe(100)
        ->and(Jerarquia::nivelDeRol('tecnico'))->toBe(30);
});

test('D2: un producto devuelto en revisión puede ir al proveedor por garantía, sin volver al stock', function () {
    $a = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A10', 'precio_venta' => 10000, 'stock' => 10, 'activo' => true, 'calidad' => 'INCELL']);
    $cliente = Cliente::create(['nombre' => 'Laura', 'apellido' => 'Gómez']);
    $v = e22Venta($this->admin, $cliente, [e22Linea($a, 1)], [['medio' => 'efectivo', 'importe' => '10000']]);
    $this->actingAs($this->admin)->post(route('panel.ventas.devoluciones', $v), ['token' => 'tok-gar-00001', 'motivo' => 'Falla', 'modalidad' => 'saldo', 'items' => [
        ['detalle_id' => $v->detalles()->sole()->id, 'cantidad' => 1, 'destino' => 'tecnica'],
    ]])->assertSessionHasNoErrors();
    $item = VentaDevolucionDetalle::where('estado', 'revision_tecnica')->sole();

    $this->actingAs($this->admin)->put(route('panel.ventas.devoluciones.resolver', [$v, $item]), ['resultado' => 'proveedor', 'resolucion' => 'Táctil muerto'])->assertSessionHasNoErrors();

    $g = GarantiaProveedor::sole();
    expect($item->fresh()->estado)->toBe('descartado')
        ->and($g->origen)->toBe('venta')
        ->and($g->venta_devolucion_detalle_id)->toBe($item->id)
        ->and($a->fresh()->stock)->toBe(9);
});
