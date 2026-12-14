<?php

/**
 * Correcciones funcionales del sistema — pruebas 1 a 35.
 *
 * Pagos y señas (1–5), clasificación minorista/mayorista (6–8), catálogo 4G/5G (9–10),
 * precio y recepción (11–13), teléfonos y WhatsApp (14–15), PIN (16), tomar órdenes
 * (17–19), reloj automático (20–23), verificación del equipo (24–25), control de calidad
 * (26–29), acciones finales y cotización (30–32), confirmaciones transaccionales (33),
 * aislamiento y base sin actualizar (34) y compatibilidad con el simulador R0–R2 (35).
 *
 * Corre sobre SQLite en memoria (phpunit.xml): no toca PostgreSQL.
 */

use App\Models\ArticuloInventario;
use App\Models\CajaMovimiento;
use App\Models\Cliente;
use App\Models\ClienteCategoriaCambio;
use App\Models\ClienteContacto;
use App\Models\ClienteMovimiento;
use App\Models\Dispositivo;
use App\Models\DispositivoCodigo;
use App\Models\Marca;
use App\Models\MedioPago;
use App\Models\OrdenCambio;
use App\Models\OrdenControlCalidad;
use App\Models\OrdenEquipoCambio;
use App\Models\OrdenPago;
use App\Models\OrdenReparacion;
use App\Models\OrdenSolicitud;
use App\Models\OrdenTiempo;
use App\Models\SimulacionEvento;
use App\Models\TipoTrabajo;
use App\Support\Catalogo\IdentidadEquipo;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Telefonos;
use App\Support\Demo\ModoDemo;
use App\Support\Demo\PreparadorDemo;
use App\Support\Demo\ReinicioDemo;
use App\Support\Esquema\Correcciones;
use App\Support\Ordenes\FlujoOrden;
use App\Support\Ordenes\PagosOrden;
use App\Support\Ordenes\RegistroOrden;
use App\Support\Ordenes\RelojOrden;
use App\Support\Ordenes\Tecnicos;
use App\Support\Ordenes\VerificacionEquipo;
use App\Support\Simulacion\Motor\ControlMotor;
use App\Support\Simulacion\Motor\EjecutorCiclo;
use App\Support\Simulacion\Tiempo\RelojNegocio;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador', ['name' => 'Admin']);
    $this->vendedor = e17Usuario('vendedor', ['name' => 'Vera Vendedora']);
    $this->tecnico = e17Usuario('tecnico', ['name' => 'Técnico Uno']);
    $this->tecnico2 = e17Usuario('tecnico', ['name' => 'Técnico Dos']);
    Correcciones::olvidar();
});

afterEach(function () {
    Carbon::setTestNow();
    Correcciones::olvidar();
});

/** Orden de $80.000 (precio fijo), recibida por el vendedor. */
function cfOrden(array $cambios = []): OrdenReparacion
{
    return e17Orden(test()->vendedor, $cambios + ['precio_modalidad' => 'fijo', 'precio_desde' => '80000']);
}

/** Seña o pago por la ruta real, como el vendedor. */
function cfPagar(OrdenReparacion $o, array $datos)
{
    auth()->forgetGuards();

    return test()->actingAs(test()->vendedor)->post(route('panel.ordenes.pagos', $o), $datos);
}

/** Lleva la orden a «en reparación» con la cotización aprobada (precio $80.000). */
function cfHastaReparacion(OrdenReparacion $o): void
{
    e17CotizarYAprobar($o, test()->admin, '80000');
    auth()->forgetGuards();
    test()->actingAs(test()->admin)->post(route('panel.ordenes.estado', $o), ['estado' => 'en_reparacion'])->assertSessionHasNoErrors();
}

function cfToken(): string
{
    return bin2hex(random_bytes(20));
}

// ---------------------------------------------------------------- 1–5. Señas y pagos

test('1. seña y pago parcial con recargo: $80.000, seña $20.000 en efectivo y $30.000 con tarjeta', function () {
    MedioPago::where('clave', 'tarjeta')->update(['recargo_porcentaje' => '10.00']);
    $o = cfOrden();

    cfPagar($o, ['tipo' => 'sena', 'importe' => '20000', 'medio' => 'efectivo', 'token' => cfToken()])->assertSessionHasNoErrors();
    cfHastaReparacion($o);
    cfPagar($o, ['tipo' => 'pago', 'importe' => '30000', 'medio' => 'tarjeta', 'token' => cfToken(), 'observaciones' => 'Visa'])->assertSessionHasNoErrors();

    $r = PagosOrden::resumen($o->fresh());
    expect($r['total'])->toBe('80000.00')->and($r['senado'])->toBe('20000.00')->and($r['pagado'])->toBe('50000.00')
        ->and($r['saldo'])->toBe('30000.00')->and($r['recargos'])->toBe('3000.00')->and($r['total_cobrado'])->toBe('53000.00');
    $medios = collect($r['por_medio'])->keyBy('medio');
    expect($medios['efectivo']['importe'])->toBe('20000.00')->and($medios['efectivo']['recargo'])->toBe('0.00')
        ->and($medios['tarjeta']['importe'])->toBe('30000.00')->and($medios['tarjeta']['recargo'])->toBe('3000.00')->and($medios['tarjeta']['total'])->toBe('33000.00');

    // La ficha muestra el resumen.
    auth()->forgetGuards();
    $this->actingAs($this->vendedor)->get(route('panel.ordenes.show', $o))
        ->assertInertia(fn (Assert $p) => $p->where('orden.pagos_resumen.saldo', '30000.00')->where('orden.pagos_resumen.senado', '20000.00'));
});

test('2. no se acepta un pago mayor al saldo y no queda nada registrado', function () {
    $o = cfOrden();
    cfPagar($o, ['tipo' => 'sena', 'importe' => '20000', 'medio' => 'efectivo'])->assertSessionHasNoErrors();
    $antes = [ClienteMovimiento::count(), CajaMovimiento::count(), OrdenPago::count()];

    cfPagar($o, ['tipo' => 'sena', 'importe' => '60000.01', 'medio' => 'efectivo'])->assertSessionHasErrors('importe');
    // Pago combinado que en total supera el saldo: tampoco.
    cfPagar($o, ['tipo' => 'sena', 'pagos' => [['importe' => '40000', 'medio' => 'efectivo'], ['importe' => '20001', 'medio' => 'transferencia', 'llegada' => 'llego']]])->assertSessionHasErrors('importe');
    expect([ClienteMovimiento::count(), CajaMovimiento::count(), OrdenPago::count()])->toBe($antes);

    cfPagar($o, ['tipo' => 'sena', 'importe' => '60000', 'medio' => 'efectivo'])->assertSessionHasNoErrors(); // exactamente el saldo
    expect(PagosOrden::resumen($o->fresh())['saldo'])->toBe('0.00');
});

test('3. un pago no se duplica entre caja, cuenta corriente y contabilidad', function () {
    MedioPago::where('clave', 'tarjeta')->update(['recargo_porcentaje' => '10.00']);
    $o = cfOrden();
    $antes = ['cc' => ClienteMovimiento::count(), 'caja' => CajaMovimiento::count(), 'asientos' => DB::table('asientos')->count()];
    cfPagar($o, ['tipo' => 'sena', 'importe' => '30000', 'medio' => 'tarjeta'])->assertSessionHasNoErrors();

    $p = OrdenPago::sole();
    // Caja: un solo movimiento por el total cobrado (incluye el recargo).
    expect(CajaMovimiento::count() - $antes['caja'])->toBe(1)
        ->and(number_format((float) CajaMovimiento::latest('id')->value('importe'), 2, '.', ''))->toBe('33000.00');
    // Cuenta corriente: el cargo del recargo y un ingreso (el recargo no cambia el saldo de la orden).
    expect(ClienteMovimiento::count() - $antes['cc'])->toBe(2)
        ->and($p->cliente_movimiento_id)->not->toBeNull()->and($p->recargo_movimiento_id)->not->toBeNull()
        ->and(CajaMovimiento::latest('id')->value('cliente_movimiento_id'))->toBe($p->cliente_movimiento_id);
    // Contabilidad: si genera asientos, uno por movimiento de caja y nunca duplicado.
    expect(DB::table('asientos')->count() - $antes['asientos'])->toBeLessThanOrEqual(2);
    expect(PagosOrden::resumen($o->fresh())['saldo'])->toBe('50000.00');
});

test('4. el mismo envío repetido (doble clic) registra el pago una sola vez', function () {
    $o = cfOrden();
    $token = cfToken();
    cfPagar($o, ['tipo' => 'sena', 'importe' => '10000', 'medio' => 'efectivo', 'token' => $token])->assertSessionHasNoErrors();
    cfPagar($o, ['tipo' => 'sena', 'importe' => '10000', 'medio' => 'efectivo', 'token' => $token])->assertSessionHasNoErrors();
    expect(OrdenPago::count())->toBe(1)->and(CajaMovimiento::where('tipo', 'cobro_orden')->count())->toBe(1)
        ->and(PagosOrden::resumen($o->fresh())['saldo'])->toBe('70000.00');
});

test('5. cada pago guarda medio, recargo, fecha, quién lo recibió y queda en el historial', function () {
    Carbon::setTestNow('2026-12-08 15:30:00');
    $o = cfOrden();
    cfPagar($o, ['tipo' => 'sena', 'importe' => '15000', 'medio' => 'transferencia', 'llegada' => 'llego', 'observaciones' => 'Alias del local'])->assertSessionHasNoErrors();
    $h = PagosOrden::resumen($o->fresh())['historial'];
    expect($h)->toHaveCount(1)
        ->and($h[0]['tipo'])->toBe('sena')->and($h[0]['medio'])->toBe('Transferencia')->and($h[0]['importe'])->toBe('15000.00')
        ->and($h[0]['recibio'])->toBe('Vera Vendedora')->and($h[0]['fecha'])->toBe('08/12/2026 12:30')
        ->and($h[0]['observaciones'])->toBe('Alias del local');
    // Una seña después de aprobar no corresponde: es un pago.
    cfHastaReparacion($o);
    cfPagar($o, ['tipo' => 'sena', 'importe' => '1000', 'medio' => 'efectivo'])->assertSessionHasErrors('tipo');
});

// ---------------------------------------------------------------- 6–8. Mayorista / minorista

test('6. la clasificación se elige al crear el cliente (obligatoria) y queda en su historial', function () {
    $this->actingAs($this->vendedor)->post(route('panel.clientes.store'), ['nombre' => 'Taller', 'apellido' => 'Sur'])->assertSessionHasErrors('categoria');
    expect(Cliente::where('nombre', 'Taller')->exists())->toBeFalse();

    $this->actingAs($this->vendedor)->post(route('panel.clientes.store'), ['nombre' => 'Taller', 'apellido' => 'Sur', 'categoria' => 'mayorista'])->assertSessionHasNoErrors();
    $c = Cliente::where('nombre', 'Taller')->sole();
    expect($c->categoria)->toBe('mayorista')
        ->and(ClienteCategoriaCambio::where('cliente_id', $c->id)->sole()->only(['anterior', 'nueva']))->toBe(['anterior' => null, 'nueva' => 'mayorista']);
    // El alta rápida desde la recepción también la exige.
    $this->actingAs($this->vendedor)->postJson(route('panel.clientes.rapido'), ['nombre' => 'Pedro', 'apellido' => 'Ruiz'])->assertJsonValidationErrors('categoria');
});

test('7. la orden toma la clasificación de la ficha y no se puede cambiar desde la orden', function () {
    $c = Cliente::create(['nombre' => 'Taller', 'apellido' => 'Norte', 'categoria' => 'mayorista']);
    [, $d] = e17Base();
    $datos = e17Recepcion(['cliente_id' => $c->id, 'dispositivo_id' => $d->id, 'tipo_dispositivo' => 'celular', 'estado_encendido' => 'enciende',
        'porta_sim' => 'no', 'chip_memoria' => 'no', 'funda' => 'no', 'desbloqueo' => 'no_informado', 'falla_declarada' => 'No carga',
        'fecha_ingreso' => now(CuentaCorriente::ZONA)->subHour()->format('Y-m-d\TH:i')]);
    $this->actingAs($this->vendedor)->post(route('panel.ordenes.store'), $datos + ['categoria_cliente' => 'minorista'])->assertSessionHasErrors('categoria_cliente');
    $this->actingAs($this->vendedor)->post(route('panel.ordenes.store'), $datos)->assertSessionHasNoErrors(); // sin mandar: la de la ficha
    $o = OrdenReparacion::sole();
    expect($o->categoria_cliente)->toBe('mayorista')->and($o->numero)->toStartWith('OR-M-');
});

test('8. cambiar la clasificación exige permiso, queda registrado y las órdenes anteriores conservan la suya', function () {
    $c = Cliente::create(['nombre' => 'Laura', 'apellido' => 'Gómez', 'categoria' => 'minorista']);
    $o = e17Orden($this->vendedor, ['cliente_id' => $c->id, 'precio_modalidad' => 'fijo', 'precio_desde' => '50000']);

    expect(e17Estado($this->tecnico, 'patch', route('panel.clientes.categoria', $c), ['categoria' => 'mayorista']))->toBe(403);
    auth()->forgetGuards();
    $this->actingAs($this->vendedor)->patch(route('panel.clientes.categoria', $c), ['categoria' => 'mayorista', 'motivo' => 'Compra por cantidad'])->assertSessionHasNoErrors();

    $cambio = ClienteCategoriaCambio::where('cliente_id', $c->id)->latest('id')->first();
    expect($c->fresh()->categoria)->toBe('mayorista')
        ->and($cambio->only(['anterior', 'nueva', 'motivo', 'user_id']))->toBe(['anterior' => 'minorista', 'nueva' => 'mayorista', 'motivo' => 'Compra por cantidad', 'user_id' => $this->vendedor->id]);
    $o->refresh();
    expect($o->categoria_cliente)->toBe('minorista')->and($o->numero)->toStartWith('OR-F-')->and($o->textoPrecio())->toBe('$ 50.000,00');
});

// ---------------------------------------------------------------- 9–10. Catálogo 4G / 5G

test('9. el buscador no ofrece el genérico «X» si existen «X 4G» y «X 5G», salvo que sea un equipo real o ya usado', function () {
    $m = Marca::obtenerOCrear('Samsung');
    $crear = fn (string $modelo) => Dispositivo::create(['marca_id' => $m->id, 'modelo' => $modelo, 'clave' => Dispositivo::claveDe('Samsung', $modelo)]);
    $generico = $crear('Galaxy A25');
    $crear('Galaxy A25 4G');
    $crear('Galaxy A25 5G');
    $real = $crear('Galaxy A35');
    DispositivoCodigo::create(['dispositivo_id' => $real->id, 'codigo' => 'SM-A356E']);
    $crear('Galaxy A35 4G');
    $crear('Galaxy A35 5G');

    $modelos = fn (string $q) => collect($this->actingAs($this->admin)->getJson(route('panel.dispositivos.buscar', ['q' => $q, 'detalle' => 1]))->assertOk()->json())->pluck('modelo')->all();
    expect($modelos('Galaxy A25'))->toContain('Galaxy A25 4G', 'Galaxy A25 5G')->not->toContain('Galaxy A25')
        ->and($modelos('Galaxy A35'))->toContain('Galaxy A35'); // tiene código técnico: es un equipo real

    // No se borra nada del catálogo: el genérico sigue en la base y, si una orden lo usa, se vuelve a mostrar.
    expect(Dispositivo::whereKey($generico->id)->exists())->toBeTrue();
    e17Orden($this->vendedor, ['dispositivo_id' => $generico->id]);
    expect($modelos('Galaxy A25'))->toContain('Galaxy A25');
});

test('10. no se infiere «4G» para el genérico si ya existe la variante «X 4G»; sin duplicados', function () {
    $m = Marca::obtenerOCrear('Motorola');
    $g = Dispositivo::create(['marca_id' => $m->id, 'modelo' => 'Moto G54', 'clave' => Dispositivo::claveDe('Motorola', 'Moto G54')]);
    $g4 = Dispositivo::create(['marca_id' => $m->id, 'modelo' => 'Moto G54 4G', 'clave' => Dispositivo::claveDe('Motorola', 'Moto G54 4G')]);
    $g5 = Dispositivo::create(['marca_id' => $m->id, 'modelo' => 'Moto G54 5G', 'clave' => Dispositivo::claveDe('Motorola', 'Moto G54 5G')]);
    $v = IdentidadEquipo::variantes(Dispositivo::with('codigos')->whereIn('id', [$g->id, $g4->id, $g5->id])->get());
    expect($v[$g->id] ?? null)->toBeNull()->and($v[$g4->id] ?? null)->toBe('4G')->and($v[$g5->id] ?? null)->toBe('5G');
    // La clave única impide un duplicado del mismo modelo.
    expect(fn () => Dispositivo::create(['marca_id' => $m->id, 'modelo' => 'Moto G54 5G', 'clave' => Dispositivo::claveDe('Motorola', 'Moto G54 5G')]))->toThrow(Exception::class);
});

// ---------------------------------------------------------------- 11–13. Recepción

test('11. la modalidad de precio es obligatoria en el servidor y «Precio fijo» es la predeterminada del formulario', function () {
    [$c, $d] = e17Base();
    $datos = ['cliente_id' => $c->id, 'dispositivo_id' => $d->id, 'tipo_dispositivo' => 'celular', 'estado_encendido' => 'enciende', 'porta_sim' => 'no',
        'chip_memoria' => 'no', 'funda' => 'no', 'desbloqueo' => 'no_informado', 'falla_declarada' => 'No carga', 'como_se_dano' => 'Caída',
        'fecha_ingreso' => now(CuentaCorriente::ZONA)->subHour()->format('Y-m-d\TH:i')];
    $this->actingAs($this->vendedor)->post(route('panel.ordenes.store'), $datos)->assertSessionHasErrors('precio_modalidad');
    $this->actingAs($this->vendedor)->post(route('panel.ordenes.store'), $datos + ['precio_modalidad' => 'sin_precio'])->assertSessionHasErrors('precio_modalidad');
    $this->actingAs($this->vendedor)->post(route('panel.ordenes.store'), $datos + ['precio_modalidad' => 'fijo'])->assertSessionHasErrors('precio_desde');
    expect(OrdenReparacion::count())->toBe(0);
    // Quien no ve importes (técnico) no carga precio y no se le exige.
    auth()->forgetGuards();
    $this->actingAs($this->tecnico)->post(route('panel.ordenes.store'), $datos)->assertSessionDoesntHaveErrors('precio_modalidad');

    $tsx = file_get_contents(resource_path('js/pages/Ordenes/Create.tsx'));
    // P01: el predeterminado pasó a «A cotizar» (una modalidad explícita, sin importe); elegir sigue siendo obligatorio.
    expect($tsx)->toContain("precio_modalidad: inicial.precio_modalidad || 'cotizar'")->not->toContain("'Sin precio'");
});

test('12. «¿Cómo se dañó?» (o la falla) es obligatorio y se ve en la ficha, el comprobante y el historial de la orden', function () {
    [$c, $d] = e17Base();
    $base = e17Recepcion(['cliente_id' => $c->id, 'dispositivo_id' => $d->id, 'tipo_dispositivo' => 'celular', 'estado_encendido' => 'enciende', 'porta_sim' => 'no',
        'chip_memoria' => 'no', 'funda' => 'no', 'desbloqueo' => 'no_informado', 'falla_declarada' => 'No carga',
        'fecha_ingreso' => now(CuentaCorriente::ZONA)->subHour()->format('Y-m-d\TH:i')]);
    // Ajustes de recepción: alcanza con uno de los dos; sin falla ni causa, se rechaza.
    $this->actingAs($this->vendedor)->post(route('panel.ordenes.store'), ['como_se_dano' => '', 'falla_declarada' => ''] + $base)->assertSessionHasErrors(['como_se_dano', 'falla_declarada']);
    $this->actingAs($this->vendedor)->post(route('panel.ordenes.store'), ['como_se_dano' => 'Se mojó con agua de lluvia'] + $base)->assertSessionHasNoErrors();
    $o = OrdenReparacion::sole();
    expect($o->como_se_dano)->toBe('Se mojó con agua de lluvia')->and($o->falla_declarada)->toBe('No carga');

    $this->get(route('panel.ordenes.show', $o))->assertInertia(fn (Assert $p) => $p->where('orden.recepcion.como_se_dano', 'Se mojó con agua de lluvia'));
    $this->get(route('panel.ordenes.comprobante', [$o, 'recepcion']))->assertInertia(fn (Assert $p) => $p->where('orden.como_se_dano', 'Se mojó con agua de lluvia'));
    expect(file_get_contents(resource_path('js/pages/Ordenes/Comprobante.tsx')))->toContain('¿Cómo se dañó?');
});

test('13. «Cambio de glass» existe una sola vez como tipo de trabajo y se puede elegir', function () {
    $glass = TipoTrabajo::where('nombre', 'Cambio de glass')->sole();
    expect($glass->activo)->toBeTrue()
        ->and(TipoTrabajo::whereRaw("LOWER(nombre) LIKE '%glass%'")->count())->toBe(1);
    $o = e17Orden($this->vendedor, ['tipos_trabajo' => [$glass->id]]);
    expect($o->tiposTrabajo()->pluck('nombre')->all())->toBe(['Cambio de glass']);
});

// ---------------------------------------------------------------- 14–15. Teléfonos y WhatsApp

test('14. normalización telefónica argentina configurable', function () {
    $n = fn (string $v, array $r = []) => Telefonos::normalizar($v, $r ?: ['pais' => 'AR']);
    // Celulares: con 15, con 9 o como contacto de WhatsApp (siempre celular).
    foreach (['0261 15 635-0112', '261 15 6350112', '+54 9 261 635-0112', '5492616350112', '00 54 9 261 6350112'] as $v) {
        expect($n($v)['normalizado'])->toBe('+5492616350112')->and($n($v)['estado'])->toBe('valido');
    }
    foreach (['2616350112', '261 635-0112'] as $v) {
        expect(Telefonos::normalizar($v, ['pais' => 'AR'], true)['normalizado'])->toBe('+5492616350112');
    }
    // Fijos: sin 15 ni 9, como teléfono, no se les agrega el prefijo de celular.
    expect($n('(0351) 422-1234')['normalizado'])->toBe('+543514221234')
        ->and($n('2616350112')['normalizado'])->toBe('+542616350112')
        ->and(Telefonos::esMovil('+543514221234'))->toBeFalse()->and(Telefonos::esMovil('+5492616350112'))->toBeTrue();
    expect($n('635-0112')['estado'])->toBe('incompleto')->and($n('635-0112')['normalizado'])->toBeNull()
        ->and($n('26163501123456')['estado'])->toBe('invalido')
        ->and($n('abc')['estado'])->toBe('invalido')
        ->and($n('+1 415 555 2671')['normalizado'])->toBe('+14155552671');
    // Configurable: con «asumir celular», los teléfonos sin 15 ni 9 se toman como celulares.
    expect($n('2616350112', ['pais' => 'AR', 'asumir_movil' => true])['normalizado'])->toBe('+5492616350112');
    // Los ajustes se guardan y se usan.
    auth()->forgetGuards();
    $this->actingAs($this->admin)->put(route('panel.ajustes.telefonos'), ['pais' => 'AR', 'codigo_pais' => '54', 'prefijo_nacional' => '0', 'prefijo_movil_internacional' => '9',
        'prefijo_movil_local' => '15', 'digitos_nacionales' => 10, 'asumir_movil' => true, 'whatsapp_url' => 'https://wa.me/'])->assertSessionHasNoErrors();
    expect(Telefonos::normalizar('2616350112')['normalizado'])->toBe('+5492616350112');
});

test('15. el enlace de WhatsApp solo aparece con un número válido; la corrección manual cubre los casos especiales', function () {
    $c = Cliente::create(['nombre' => 'Ana', 'apellido' => 'Paz', 'categoria' => 'minorista']);
    $wa = $c->contactos()->create(['tipo' => 'whatsapp', 'valor' => '2616350112', 'principal' => true]);
    expect($wa->fresh()->valor)->toBe('2616350112') // el original no se toca
        ->and($wa->fresh()->valor_normalizado)->toBe('+5492616350112')
        ->and(array_column($wa->fresh()->acciones(), 'url', 'tipo')['whatsapp'])->toBe('https://wa.me/5492616350112');

    // Incompleto: no se guarda como WhatsApp (no se podría abrir la conversación).
    expect(ClienteContacto::errorDeValor('whatsapp', '635-0112'))->not->toBeNull()
        ->and(ClienteContacto::errorDeValor('telefono', '635-0112'))->toBeNull(); // como teléfono sí, con aviso

    // Caso especial: número corregido a mano.
    auth()->forgetGuards();
    $this->actingAs($this->vendedor)->post(route('panel.clientes.store'), ['nombre' => 'Luis', 'apellido' => 'Rey', 'categoria' => 'minorista',
        'contactos' => [['tipo' => 'whatsapp', 'valor' => '635-0112', 'numero_manual' => '+5492616350112']]])->assertSessionHasNoErrors();
    $manual = Cliente::where('nombre', 'Luis')->sole()->contactos()->sole();
    expect($manual->normalizacion)->toBe('manual')->and($manual->valor_normalizado)->toBe('+5492616350112')->and($manual->valor)->toBe('635-0112')
        ->and(collect($manual->acciones())->pluck('tipo')->all())->toContain('whatsapp');
});

// ---------------------------------------------------------------- 16. PIN

test('16. el PIN nunca aparece en listados, tablero, actividad, notificaciones ni registros', function () {
    $log = storage_path('logs/laravel.log');
    $tamano = is_file($log) ? filesize($log) : 0;
    $o = e17Orden($this->admin, ['desbloqueo' => 'pin', 'credencial_valor' => '482915', 'credencial_consentimiento' => true]);

    $textos = [
        $this->actingAs($this->admin)->get(route('panel.ordenes.index'))->getContent(),
        $this->actingAs($this->admin)->get(route('panel.ordenes.show', $o))->getContent(),
        $this->actingAs($this->admin)->get(route('panel.tablero'))->getContent(),
        json_encode(DB::table('actividades')->get()),
        json_encode(DB::table('ordenes_reparacion')->get()),
        json_encode(DB::table('orden_estados_historial')->get()),
        is_file($log) ? (string) file_get_contents($log, false, null, $tamano) : '',
    ];
    if (Schema::hasTable('notifications')) {
        $textos[] = json_encode(DB::table('notifications')->get());
    }
    foreach ($textos as $t) {
        expect($t)->not->toContain('482915');
    }
    // El teclado del PIN no escribe en la consola ni guarda en el navegador.
    $tsx = file_get_contents(resource_path('js/components/ordenes/TecladoPin.tsx'));
    expect($tsx)->not->toContain('console.')->not->toContain('localStorage')->not->toContain('sessionStorage');
    expect(file_get_contents(resource_path('js/components/ordenes/AccesoDispositivo.tsx')))->toContain('TecladoPin');
});

// ---------------------------------------------------------------- 17–19. Tomar órdenes

test('17. cualquier técnico autorizado puede tomar una orden; sin permiso, no', function () {
    $o = e17Orden($this->vendedor);
    expect(e17Estado($this->vendedor, 'post', route('panel.ordenes.tomar', $o)))->toBe(403);
    expect(Tecnicos::esTecnico($this->admin))->toBeFalse(); // el acceso total no lo convierte en técnico

    // Etapa 22: el socio y el asistente toman órdenes (traen «ordenes.tomar»); el vendedor, no.
    expect(Tecnicos::esTecnico(e17Usuario('asistente')))->toBeTrue()->and(Tecnicos::puedeTomar(e17Usuario('vendedor')))->toBeFalse()->and(Tecnicos::esTecnico(e17Usuario('socio')))->toBeTrue();
    // Cualquiera de los técnicos activos la puede tomar (no solo el asignado de antemano).
    $otra = e17Orden($this->vendedor);
    auth()->forgetGuards();
    $this->actingAs($this->tecnico2)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    $this->actingAs($this->tecnico)->post(route('panel.ordenes.tomar', $otra))->assertSessionHasNoErrors();
    expect($o->fresh()->tecnico_id)->toBe($this->tecnico2->id)->and($otra->fresh()->tecnico_id)->toBe($this->tecnico->id);
    // Un técnico con la cuenta desactivada, no.
    $inactivo = e17Usuario('tecnico');
    $inactivo->forceFill(['activo' => false])->save();
    expect(Tecnicos::esTecnico($inactivo->fresh()))->toBeFalse();
});

test('18. tomar la orden asigna, guarda la hora, cambia el estado, registra la actividad y arranca el reloj juntos', function () {
    Carbon::setTestNow('2026-12-08 13:00:00');
    // P01d: sin precio (a cotizar) al tomarla pasa a diagnóstico; con precio iría directo a reparación.
    $o = e17Orden($this->vendedor, ['precio_modalidad' => 'cotizar']);
    $this->actingAs($this->tecnico)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    $o->refresh();
    expect($o->tecnico_id)->toBe($this->tecnico->id)
        ->and($o->toma_at->toIso8601String())->toBe(Carbon::parse('2026-12-08 13:00:00')->toIso8601String())
        ->and($o->estado)->toBe('en_diagnostico')
        ->and($o->asignaciones()->where('accion', 'tomar')->count())->toBe(1)
        ->and($o->historial()->where('estado_nuevo', 'en_diagnostico')->count())->toBe(1)
        ->and(OrdenTiempo::where('orden_id', $o->id)->where('origen', 'automatico')->whereNull('fin')->where('user_id', $this->tecnico->id)->count())->toBe(1);

    // Si algo falla en el medio, no queda nada a medias: una orden que no se puede tomar no cambia.
    $cancelada = e17Orden($this->vendedor);
    FlujoOrden::cambiar($cancelada, 'cancelado', 'Desistió', $this->admin);
    auth()->forgetGuards();
    $this->actingAs($this->tecnico)->post(route('panel.ordenes.tomar', $cancelada))->assertSessionHasErrors('orden');
    $cancelada->refresh();
    expect($cancelada->tecnico_id)->toBeNull()->and($cancelada->toma_at)->toBeNull()->and(OrdenTiempo::where('orden_id', $cancelada->id)->count())->toBe(0);
});

test('19. si dos técnicos la toman a la vez gana uno y el otro ve quién es el responsable', function () {
    $o = e17Orden($this->vendedor);
    // El segundo intenta con la orden ya leída (sin técnico): la actualización condicionada lo frena.
    $leida = OrdenReparacion::find($o->id);
    Tecnicos::tomar($o, $this->tecnico);
    try {
        Tecnicos::tomar($leida, $this->tecnico2);
        $this->fail('El segundo técnico no debería poder tomarla.');
    } catch (ValidationException $e) {
        expect($e->errors()['orden'][0])->toContain('Técnico Uno')->toContain('reasignación');
    }
    expect($o->fresh()->tecnico_id)->toBe($this->tecnico->id)
        ->and(OrdenTiempo::where('orden_id', $o->id)->count())->toBe(1)
        ->and($o->asignaciones()->where('accion', 'tomar')->count())->toBe(1);
});

// ---------------------------------------------------------------- 20–23. Reloj automático

test('20. no hay reloj manual: ni botones ni minutos cargados a mano', function () {
    $o = e17Orden($this->vendedor);
    cfHastaReparacion($o);
    foreach (['iniciar', 'pausar', 'reanudar', 'finalizar'] as $accion) {
        auth()->forgetGuards();
        $this->actingAs($this->admin)->post(route('panel.ordenes.cronometro', [$o, $accion]))->assertSessionHasErrors('cronometro');
    }
    $this->actingAs($this->admin)->put(route('panel.ordenes.reparacion', $o), ['reparacion_trabajo' => 'Cambio de pin', 'reparacion_minutos' => 90])
        ->assertSessionHasErrors('reparacion_minutos');
    $this->actingAs($this->admin)->put(route('panel.ordenes.reparacion', $o), ['reparacion_trabajo' => 'Cambio de pin'])->assertSessionHasNoErrors();
    expect(OrdenTiempo::where('orden_id', $o->id)->where('origen', 'manual')->count())->toBe(0);
    expect(file_get_contents(resource_path('js/pages/Ordenes/Show.tsx')))->toContain('!corregida');
});

test('21. el reloj distingue transcurrido y trabajado y no se reinicia al cambiar de técnico', function () {
    Carbon::setTestNow('2026-12-08 13:00:00');
    $o = e17Orden($this->vendedor);
    Tecnicos::tomar($o, $this->tecnico);
    Carbon::setTestNow('2026-12-08 13:20:00');
    Tecnicos::asignar($o->fresh(), $this->tecnico2->id, $this->admin, 'Cambio de turno');
    Carbon::setTestNow('2026-12-08 13:50:00');
    Tecnicos::asignar($o->fresh(), $this->tecnico->id, $this->admin, 'Vuelve');
    Carbon::setTestNow('2026-12-08 14:00:00');

    $r = RelojOrden::resumen($o->fresh());
    expect($o->fresh()->toma_at->toIso8601String())->toBe(Carbon::parse('2026-12-08 13:00:00')->toIso8601String())
        ->and($r['transcurrido'])->toBe(3600)->and($r['trabajado'])->toBe(3600)
        ->and(collect($r['por_persona'])->pluck('segundos', 'nombre')->all())->toBe(['Técnico Uno' => 1800, 'Técnico Dos' => 1800])
        ->and(RelojOrden::minutosTrabajados($o->fresh()))->toBe(60);
});

test('22. en la espera el reloj de trabajo se pausa y el transcurrido sigue', function () {
    Carbon::setTestNow('2026-12-08 13:00:00');
    $o = e17Orden($this->vendedor);
    Tecnicos::tomar($o, $this->tecnico);
    Carbon::setTestNow('2026-12-08 13:40:00');
    e17CotizarYAprobar($o, $this->admin, '30000', false); // cotizado: esperando aprobación
    Carbon::setTestNow('2026-12-08 15:00:00');
    $r = RelojOrden::resumen($o->fresh());
    expect($r['en_espera'])->toBeTrue()->and($r['corriendo'])->toBeFalse()->and($r['trabajado'])->toBe(2400)->and($r['transcurrido'])->toBe(7200);

    // Al aprobar y pasar a reparación vuelve a correr (sin reiniciar).
    $c = $o->cotizaciones()->latest('id')->first();
    auth()->forgetGuards();
    $this->actingAs($this->admin)->post(route('panel.ordenes.cotizaciones.decidir', [$o, $c]), [
        'decision' => 'aprobada', 'fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i'), 'medio' => 'whatsapp',
    ])->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->post(route('panel.ordenes.estado', $o), ['estado' => 'en_reparacion'])->assertSessionHasNoErrors();
    Carbon::setTestNow('2026-12-08 15:30:00');
    expect(RelojOrden::resumen($o->fresh())['trabajado'])->toBe(4200);
});

test('23. en una operación simulada el reloj usa la hora virtual y la pantalla no lo adelanta', function () {
    Carbon::setTestNow('2026-12-08 13:00:00');
    $o = e17Orden($this->vendedor);
    expect(RelojNegocio::operativoVirtual())->toBeFalse();
    $virtual = Carbon::parse('2026-12-20 10:00:00');
    $dentro = RelojNegocio::congelar($virtual, function () use ($o) {
        Tecnicos::tomar($o, $this->tecnico);

        return [RelojNegocio::operativoVirtual(), RelojOrden::resumen($o->fresh())['en_vivo']];
    });
    expect($dentro)->toBe([true, false])
        ->and($o->fresh()->toma_at->toIso8601String())->toBe($virtual->toIso8601String())
        ->and(now()->toIso8601String())->toBe(Carbon::parse('2026-12-08 13:00:00')->toIso8601String()) // la hora real no se tocó
        ->and(RelojOrden::resumen($o->fresh())['en_vivo'])->toBeTrue();
});

// ---------------------------------------------------------------- 24–25. Verificación del equipo

test('24. el técnico verifica o corrige los datos del equipo; la corrección guarda anterior y nuevo', function () {
    $o = e17Orden($this->vendedor, ['imei1' => '356938035643809']);
    expect(VerificacionEquipo::estado($o->fresh()))->toBe('pendiente');

    $this->actingAs($this->tecnico)->post(route('panel.ordenes.equipo.confirmar', $o))->assertSessionHasNoErrors();
    expect(VerificacionEquipo::estado($o->fresh()))->toBe('verificado');

    $this->actingAs($this->tecnico)->put(route('panel.ordenes.equipo.modificar', $o), ['imei1' => '12'])->assertSessionHasErrors('imei1');
    // Etapa 22: el IMEI lo cargó el vendedor (nivel 50) y el técnico es nivel 30: su corrección
    // queda como solicitud; completar la versión (vacía) se aplica directo. P01d: el motivo es opcional.
    $this->actingAs($this->tecnico)->put(route('panel.ordenes.equipo.modificar', $o), ['imei1' => '356938035643817', 'variante' => '5G'])->assertSessionHasNoErrors();
    $o->refresh();
    expect(VerificacionEquipo::estado($o))->toBe('modificado')->and($o->imei1)->toBe('356938035643809')->and($o->variante)->toBe('5G')
        ->and($o->equipo_verificado_por)->toBe($this->tecnico->id);
    $variante = OrdenEquipoCambio::where('orden_id', $o->id)->where('campo', 'variante')->sole();
    expect($variante->anterior)->toBeNull()->and($variante->nuevo)->toBe('5G')->and($variante->user_id)->toBe($this->tecnico->id);
    $s = OrdenSolicitud::where('orden_id', $o->id)->where('ambito', 'dato')->sole();
    expect($s->campo)->toBe('imei1')->and($s->valor_anterior)->toBe('356938035643809')->and($s->autor_original_nivel)->toBe(50);
    // Quien resuelve (nivel suficiente) aprueba: el cambio se aplica con historial.
    $this->actingAs($this->admin)->post(route('panel.solicitudes.resolver', $s), ['decision' => 'aprobar'])->assertSessionHasNoErrors();
    expect($o->fresh()->imei1)->toBe('356938035643817')
        ->and(OrdenCambio::where('orden_id', $o->id)->where('campo', 'imei1')->sole()->anterior)->toBe('356938035643809');

    // Aprobado después de verificar: el dato cambió, así que vuelve a pedir verificación.
    $this->actingAs($this->tecnico)->get(route('panel.ordenes.show', $o))
        ->assertInertia(fn (Assert $p) => $p->where('orden.verificacion_equipo.estado', 'pendiente'));
});

test('25. si los datos cambian después de verificar, vuelve a «Pendiente de verificar»', function () {
    $o = e17Orden($this->vendedor);
    VerificacionEquipo::confirmar($o, $this->tecnico);
    expect(VerificacionEquipo::verificado($o->fresh()))->toBeTrue();
    // Cambio posterior por otra vía (edición de la orden): la huella ya no coincide.
    $o->fresh()->forceFill(['serie' => 'R58N123ABC'])->save();
    expect(VerificacionEquipo::estado($o->fresh()))->toBe('pendiente')
        ->and(OrdenEquipoCambio::where('orden_id', $o->id)->where('accion', 'confirmar')->count())->toBe(1); // el historial se conserva
});

// ---------------------------------------------------------------- 26–29. Control de calidad

test('26. los ítems obligatorios se responden y «No corresponde» solo donde se admite', function () {
    $o = e17Orden($this->vendedor);
    cfHastaReparacion($o);
    e17Checklist($o, $this->tecnico, ['trabajo' => ['resultado' => null]])->assertSessionHasErrors('items.trabajo');
    e17Checklist($o, $this->tecnico, ['trabajo' => ['resultado' => 'no_corresponde']])->assertSessionHasErrors('items.trabajo');
    e17Checklist($o, $this->tecnico, ['carga' => ['resultado' => 'no_verificado']], 'Falla')->assertSessionHasErrors('items.carga'); // falta la explicación
    expect(OrdenControlCalidad::count())->toBe(0);
    e17Checklist($o, $this->tecnico, ['senal' => ['resultado' => 'no_corresponde'], 'camaras' => ['resultado' => null]])->assertSessionHasNoErrors();
    expect(OrdenControlCalidad::sole()->resultado)->toBe('aprobado')->and($o->fresh()->estado)->toBe('en_control_calidad');
});

// P01c: el control de calidad es opcional y nunca bloquea «Orden lista»; si se hace, queda registrado con su resultado.
test('27. un control con observaciones no aprueba y exige el detalle, pero no bloquea «Orden lista» (P01c)', function () {
    $o = e17Orden($this->vendedor);
    cfHastaReparacion($o);
    VerificacionEquipo::confirmar($o, $this->tecnico);
    e17Checklist($o, $this->tecnico, ['audio' => ['resultado' => 'no_verificado', 'observacion' => 'El parlante no suena']])->assertSessionHasErrors('observaciones');
    e17Checklist($o, $this->tecnico, ['audio' => ['resultado' => 'no_verificado', 'observacion' => 'El parlante no suena']], 'Cambiar parlante')->assertSessionHasNoErrors();
    expect(OrdenControlCalidad::sole()->resultado)->toBe('rechazado');
    auth()->forgetGuards();
    $this->actingAs($this->tecnico)->post(route('panel.ordenes.lista', $o))->assertSessionHasNoErrors();
    expect($o->fresh()->estado)->toBe('listo_para_retirar')
        ->and(OrdenControlCalidad::sole()->resultado)->toBe('rechazado'); // el registro del control no se toca
});

test('28. un segundo control lo hace otra persona y no borra el primero', function () {
    $o = e17Orden($this->vendedor);
    cfHastaReparacion($o);
    e17Checklist($o, $this->tecnico)->assertSessionHasNoErrors();
    e17Checklist($o, $this->tecnico)->assertSessionHasErrors('control'); // la misma persona no repite
    e17Checklist($o, $this->vendedor, ['limpieza' => ['resultado' => 'no_corresponde']])->assertSessionHasNoErrors();
    $controles = OrdenControlCalidad::where('orden_id', $o->id)->orderBy('id')->get();
    expect($controles)->toHaveCount(2)
        ->and($controles->pluck('numero')->all())->toBe([1, 2])
        ->and($controles->pluck('user_id')->all())->toBe([$this->tecnico->id, $this->vendedor->id])
        ->and($controles[0]->items()->count())->toBe(count(config('taller.control_calidad')));
});

test('29. con el equipo verificado, «Orden lista» se habilita sin checklist (P01c: el control es opcional)', function () {
    $o = e17Orden($this->vendedor);
    cfHastaReparacion($o);
    auth()->forgetGuards();
    // El equipo se verificó al cotizar: sin checklist ya se puede, también por el cambio de estado directo.
    $this->actingAs($this->tecnico)->post(route('panel.ordenes.estado', $o), ['estado' => 'listo_para_retirar'])->assertSessionHasNoErrors();
    expect($o->fresh()->estado)->toBe('listo_para_retirar')
        ->and(OrdenControlCalidad::query()->count())->toBe(0);
});

// ---------------------------------------------------------------- 30–32. Acciones finales y cotización

test('30. «Sin reparación» con motivo opcional: si se escribe queda en el historial', function () {
    // P01d: el motivo no es obligatorio; el historial guarda igual usuario y fecha.
    $sinMotivo = e17Orden($this->vendedor, ['precio_modalidad' => 'cotizar']);
    Tecnicos::tomar($sinMotivo, $this->tecnico);
    $this->actingAs($this->tecnico)->post(route('panel.ordenes.estado', $sinMotivo), ['estado' => 'sin_reparacion'])->assertSessionHasNoErrors();
    expect($sinMotivo->fresh()->estado)->toBe('sin_reparacion')
        ->and($sinMotivo->historial()->reorder('id', 'desc')->first()->user_id)->toBe($this->tecnico->id);

    $o = e17Orden($this->vendedor, ['precio_modalidad' => 'cotizar']);
    Tecnicos::tomar($o, $this->tecnico);
    expect($o->fresh()->estado)->toBe('en_diagnostico');
    $this->actingAs($this->tecnico)->post(route('panel.ordenes.sin-reparacion', $o), ['motivo' => 'Placa madre en corto, sin repuesto'])->assertSessionHasNoErrors();
    expect($o->fresh()->estado)->toBe('sin_reparacion')
        ->and($o->historial()->reorder('id', 'desc')->value('observacion'))->toBe('Placa madre en corto, sin repuesto')
        ->and(RelojOrden::resumen($o->fresh())['corriendo'])->toBeFalse();
});

test('31. «Cotizar» informa y exige sus requisitos: equipo verificado, diagnóstico y cotización con importe', function () {
    $o = e17Orden($this->vendedor);
    auth()->forgetGuards();
    $this->actingAs($this->admin)->post(route('panel.ordenes.estado', $o), ['estado' => 'en_diagnostico'])->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->get(route('panel.ordenes.show', $o))
        ->assertInertia(fn (Assert $p) => $p->where('orden.requisitos.cotizar', fn ($l) => count($l) === 3));
    $this->actingAs($this->admin)->post(route('panel.ordenes.cotizaciones.store', $o), [
        'lineas' => [['tipo' => 'repuesto', 'descripcion' => 'Pin de carga', 'cantidad' => '1', 'precio_unitario' => '30000']],
        'descuento' => '0', 'sena' => '0', 'fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d'),
    ])->assertSessionHasNoErrors();
    $c = $o->cotizaciones()->latest('id')->first();
    $this->actingAs($this->admin)->patch(route('panel.ordenes.cotizaciones.marcar', [$o, $c]), ['estado' => 'enviada'])->assertSessionHasErrors();
    VerificacionEquipo::confirmar($o, $this->tecnico);
    $this->actingAs($this->admin)->patch(route('panel.ordenes.cotizaciones.marcar', [$o, $c]), ['estado' => 'enviada'])->assertSessionHasErrors(); // falta el diagnóstico
    $this->actingAs($this->admin)->post(route('panel.ordenes.diagnostico', $o), ['diagnostico' => 'Pin de carga dañado'])->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->patch(route('panel.ordenes.cotizaciones.marcar', [$o, $c]), ['estado' => 'enviada'])->assertSessionHasNoErrors();
    expect($o->fresh()->estado)->toBe('esperando_aprobacion');
});

test('32. Presupuestar, Cotizar, Cotizado, Lista y Sin reparación siguen siendo estados y acciones distintos', function () {
    $estados = OrdenReparacion::ESTADOS;
    expect($estados['esperando_aprobacion'])->toBe('Cotizado')
        ->and($estados)->toHaveKeys(['en_diagnostico', 'esperando_aprobacion', 'listo_para_retirar', 'sin_reparacion'])
        ->and($estados['listo_para_retirar'])->not->toBe($estados['sin_reparacion']);
    // Tres rutas separadas: lista, sin reparación y el marcado de la cotización.
    expect(route('panel.ordenes.lista', 1))->not->toBe(route('panel.ordenes.sin-reparacion', 1));
    $tsx = file_get_contents(resource_path('js/components/ordenes/Correcciones.tsx'));
    expect($tsx)->toContain('Orden lista')->toContain('Sin reparación')->toContain('Cotizar');
});

// ---------------------------------------------------------------- 33. Confirmaciones transaccionales

test('33. lo rechazado no deja nada guardado y el resumen previo no guarda antes de confirmar', function () {
    $o = e17Orden($this->vendedor);
    cfHastaReparacion($o);
    $antes = [OrdenPago::count(), ClienteMovimiento::count(), CajaMovimiento::count(), OrdenControlCalidad::count(), DB::table('orden_control_items')->count()];
    cfPagar($o, ['tipo' => 'pago', 'importe' => '999999', 'medio' => 'efectivo'])->assertSessionHasErrors();
    e17Checklist($o, $this->tecnico, ['trabajo' => ['resultado' => null]])->assertSessionHasErrors();
    expect([OrdenPago::count(), ClienteMovimiento::count(), CajaMovimiento::count(), OrdenControlCalidad::count(), DB::table('orden_control_items')->count()])->toBe($antes)
        ->and($o->fresh()->estado)->toBe('en_reparacion');
    // El mismo checklist enviado dos veces (doble clic) se guarda una vez.
    $token = cfToken();
    $items = collect(config('taller.control_calidad'))->map(fn () => ['resultado' => 'verificado'])->all();
    auth()->forgetGuards();
    $this->actingAs($this->tecnico)->post(route('panel.ordenes.control-calidad', $o), ['items' => $items, 'token' => $token])->assertSessionHasNoErrors();
    $this->actingAs($this->tecnico)->post(route('panel.ordenes.control-calidad', $o), ['items' => $items, 'token' => $token])->assertSessionHasNoErrors();
    expect(OrdenControlCalidad::count())->toBe(1);
    // El resumen de confirmación tiene Revisar / Volver a editar / Confirmar / Cancelar y evita el doble envío.
    $tsx = file_get_contents(resource_path('js/components/ordenes/Correcciones.tsx'));
    expect($tsx)->toContain('Volver a editar')->toContain('Confirmar')->toContain('Cancelar')->toContain('Revisar')->toContain('useEnvioUnico');
});

// ---------------------------------------------------------------- 34. Aislamiento y base sin actualizar

test('34. lo que se hace en la demo no toca la base real, y una base sin actualizar sigue funcionando', function () {
    PreparadorDemo::preparar();
    $real = DB::connection(ModoDemo::conexionReal());
    $antes = [$real->table('ordenes_reparacion')->count(), $real->table('orden_pagos')->count(), $real->table('orden_tiempos')->count(), $real->table('cliente_categoria_cambios')->count()];
    ModoDemo::usar(function () {
        $c = Cliente::create(['nombre' => 'Demo', 'apellido' => 'Cliente', 'categoria' => 'minorista']);
        $o = RegistroOrden::crear(['cliente_id' => $c->id, 'tipo_dispositivo' => 'celular', 'equipo_no_catalogado' => 'Moto E', 'estado_encendido' => 'enciende',
            'porta_sim' => false, 'chip_memoria' => false, 'funda' => false, 'desbloqueo' => 'no_informado', 'falla_declarada' => 'No carga', 'como_se_dano' => 'Caída',
            'precio_modalidad' => 'fijo', 'precio_desde' => '10000.00', 'fecha_ingreso' => now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i')], $this->admin);
        Tecnicos::tomar($o, $this->tecnico);
        PagosOrden::registrar($o, 'sena', [['medio' => 'efectivo', 'importe' => '5000.00']], $this->admin);
        expect(OrdenPago::count())->toBe(1)->and(OrdenTiempo::count())->toBe(1);
    });
    expect([$real->table('ordenes_reparacion')->count(), $real->table('orden_pagos')->count(), $real->table('orden_tiempos')->count(), $real->table('cliente_categoria_cambios')->count()])->toBe($antes);

    // Base sin la migración (como «mobilpro» hoy): se usa la regla anterior, sin errores.
    Schema::drop('orden_control_items');
    Schema::drop('orden_controles_calidad');
    Correcciones::olvidar();
    expect(Correcciones::migrada())->toBeFalse();
    $o = cfOrden();
    cfPagar($o, ['importe' => '1000', 'medio' => 'efectivo'])->assertSessionHasNoErrors();
    auth()->forgetGuards();
    $this->actingAs($this->tecnico)->post(route('panel.ordenes.cronometro', [$o, 'iniciar']))->assertSessionHasNoErrors(); // el cronómetro anterior sigue
    $this->actingAs($this->admin)->get(route('panel.ordenes.show', $o))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('orden.control_calidad.disponible', false));
    expect(OrdenPago::where('orden_id', $o->id)->count())->toBe(0);
});

// ---------------------------------------------------------------- 35. Simulador R0–R2

test('35. el simulador (R0–R2) recorre el flujo nuevo en la demo: verificación, checklist y reloj automático', function () {
    $marca = Marca::obtenerOCrear('SAMSUNG');
    foreach (['Galaxy A13', 'Galaxy A32', 'Galaxy A54 5G'] as $i => $modelo) {
        $d = Dispositivo::create(['marca_id' => $marca->id, 'modelo' => $modelo, 'clave' => Dispositivo::claveDe('SAMSUNG', $modelo)]);
        $a = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => $modelo, 'marca_id' => $marca->id, 'precio_venta' => 20000 + $i * 5000, 'stock' => 40, 'activo' => true, 'calidad' => 'OLED']);
        DB::table('articulo_dispositivo')->insert(['articulo_inventario_id' => $a->id, 'dispositivo_id' => $d->id, 'principal' => true, 'created_at' => now(), 'updated_at' => now()]);
    }
    PreparadorDemo::preparar();
    $real = DB::connection(ModoDemo::conexionReal());
    $antes = [$real->table('ordenes_reparacion')->count(), $real->table('orden_tiempos')->count(), $real->table('orden_controles_calidad')->count()];

    ModoDemo::usar(function () {
        ControlMotor::escenario('reparacion');
        foreach (range(1, 14) as $_) {
            EjecutorCiclo::ejecutar();
        }
    });

    ModoDemo::usar(function () {
        $orden = OrdenReparacion::orderBy('id')->firstOrFail();
        $camino = $orden->historial()->orderBy('id')->pluck('estado_nuevo')->all();
        expect($orden->como_se_dano)->not->toBeNull()
            ->and($orden->historial()->where('excepcion', true)->count())->toBe(0)
            ->and(VerificacionEquipo::verificado($orden))->toBeTrue() // se verificó para cotizar
            ->and(OrdenTiempo::where('orden_id', $orden->id)->where('origen', 'automatico')->count())->toBeGreaterThan(0);
        if (in_array('listo_para_retirar', $camino, true)) {
            expect(OrdenControlCalidad::where('orden_id', $orden->id)->where('resultado', 'aprobado')->count())->toBe(1);
        }
        expect(SimulacionEvento::where('tipo', 'operacion')->count())->toBeGreaterThanOrEqual(10);
    });
    expect([$real->table('ordenes_reparacion')->count(), $real->table('orden_tiempos')->count(), $real->table('orden_controles_calidad')->count()])->toBe($antes);
});

// ---------------------------------------------------------------- Cierre del bloque

test('36. la excepción administrativa de «Orden lista» exige permiso, queda registrada con su autor y no borra el control de calidad', function () {
    $o = e17Orden($this->vendedor);
    cfHastaReparacion($o);
    e17Checklist($o, $this->tecnico, ['audio' => ['resultado' => 'no_verificado', 'observacion' => 'No suena']], 'Falla el audio')->assertSessionHasNoErrors();
    $datos = ['estado' => 'listo_para_retirar', 'excepcion' => true, 'observacion' => 'El cliente lo retira igual, firmó conformidad'];

    // Sin el permiso: el vendedor no llega a la ruta y el técnico no puede usar la excepción.
    expect(e17Estado($this->vendedor, 'post', route('panel.ordenes.estado', $o), $datos))->toBe(403);
    auth()->forgetGuards();
    $this->actingAs($this->tecnico)->post(route('panel.ordenes.estado', $o), $datos)->assertSessionHasErrors('excepcion');
    expect($o->fresh()->estado)->toBe('en_control_calidad');

    auth()->forgetGuards();
    $this->actingAs($this->admin)->post(route('panel.ordenes.estado', $o), $datos)->assertSessionHasNoErrors();
    $h = $o->historial()->reorder('id', 'desc')->first();
    expect($o->fresh()->estado)->toBe('listo_para_retirar')
        ->and($h->excepcion)->toBeTrue()->and($h->user_id)->toBe($this->admin->id)
        ->and(DB::table('actividades')->where('accion', 'excepcion')->where('user_id', $this->admin->id)->count())->toBe(1)
        ->and(OrdenControlCalidad::where('orden_id', $o->id)->where('resultado', 'rechazado')->count())->toBe(1); // el historial del control se conserva
});

test('37. teléfonos: un fijo no recibe prefijo de celular ni enlace de WhatsApp en la orden; el original se conserva', function () {
    $c = Cliente::create(['nombre' => 'Rosa', 'apellido' => 'Paz', 'categoria' => 'minorista']);
    $fijo = $c->contactos()->create(['tipo' => 'telefono', 'valor' => '(0261) 423-4567', 'principal' => true]);
    expect($fijo->fresh()->valor)->toBe('(0261) 423-4567')->and($fijo->fresh()->valor_normalizado)->toBe('+542614234567')
        ->and(collect($fijo->fresh()->acciones())->pluck('tipo')->all())->toBe(['llamar']);
    $o = e17Orden($this->vendedor, ['cliente_id' => $c->id]);
    $this->actingAs($this->vendedor)->get(route('panel.ordenes.show', $o))->assertInertia(fn (Assert $p) => $p->where('orden.para_cliente.whatsapp', null));

    // Un teléfono celular (con 15) sí habilita el enlace.
    $fijo->update(['valor' => '0261 15 635-0112']);
    $this->actingAs($this->vendedor)->get(route('panel.ordenes.show', $o))->assertInertia(fn (Assert $p) => $p->where('orden.para_cliente.whatsapp', '5492616350112'));
});

test('38. medios de pago y recargos: cada base usa los suyos; en simulación no se leen ni modifican los de la real', function () {
    PreparadorDemo::preparar();
    $real = DB::connection(ModoDemo::conexionReal());
    $demo = DB::connection(ModoDemo::CONEXION);
    $real->table('medios_pago')->where('clave', 'tarjeta')->update(['recargo_porcentaje' => '10.00']);
    $demo->table('medios_pago')->where('clave', 'tarjeta')->update(['recargo_porcentaje' => '5.00']);

    // Con la simulación activa, Ajustes muestra y edita los de la demo.
    $this->admin->forceFill(['preferencias' => ['simulacion' => true]])->save();
    $idDemo = $demo->table('medios_pago')->where('clave', 'tarjeta')->value('id');
    $this->actingAs($this->admin->fresh())->get(route('panel.ajustes'))->assertInertia(fn (Assert $p) => $p->where('medios_base', 'demo')
        ->where('medios_pago', fn ($l) => (float) collect($l)->firstWhere('clave', 'tarjeta')['recargo_porcentaje'] === 5.0));
    $this->actingAs($this->admin->fresh())->put(route('panel.ajustes.medios.update', $idDemo), ['nombre' => 'Tarjeta', 'activo' => true, 'orden' => 2, 'recargo_porcentaje' => '7.5'])->assertSessionHasNoErrors();
    expect((float) $demo->table('medios_pago')->where('clave', 'tarjeta')->value('recargo_porcentaje'))->toBe(7.5)
        ->and((float) $real->table('medios_pago')->where('clave', 'tarjeta')->value('recargo_porcentaje'))->toBe(10.0);

    // Un cobro en la demo usa el recargo de la demo.
    ModoDemo::usar(function () {
        expect(PagosOrden::recargoDe('tarjeta', '1000.00')['recargo'])->toBe('75.00');
    });
    // Fuera de la simulación, la real.
    $this->admin->forceFill(['preferencias' => ['simulacion' => false]])->save();
    expect(PagosOrden::recargoDe('tarjeta', '1000.00')['recargo'])->toBe('100.00');
    $this->actingAs($this->admin->fresh())->get(route('panel.ajustes'))->assertInertia(fn (Assert $p) => $p->where('medios_base', 'real'));

    // Reiniciar la demo conserva sus recargos y no copia los de la real.
    ReinicioDemo::restaurar();
    expect((float) $demo->table('medios_pago')->where('clave', 'tarjeta')->value('recargo_porcentaje'))->toBe(7.5)
        ->and((float) $real->table('medios_pago')->where('clave', 'tarjeta')->value('recargo_porcentaje'))->toBe(10.0);
});
