<?php

/**
 * Mejoras de recepción: tipo de trabajo «Diagnóstico» y seña / pago inicial al recibir
 * (por PagosOrden: pago real, saldo, sin duplicados, transaccional).
 */

use App\Http\Controllers\Panel\Ordenes\OrdenController;
use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\Marca;
use App\Models\MedioPago;
use App\Models\OrdenPago;
use App\Models\OrdenReparacion;
use App\Models\TipoTrabajo;
use App\Models\User;
use App\Models\UsuarioRol;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Ordenes\PagosOrden;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = mrUsuario('admin_programador');
    $this->cliente = Cliente::create(['nombre' => 'Laura', 'apellido' => 'Gómez']);
    $marca = Marca::obtenerOCrear('Samsung');
    $this->dispositivo = Dispositivo::create(['marca_id' => $marca->id, 'modelo' => 'Galaxy A13', 'clave' => Dispositivo::claveDe('Samsung', 'Galaxy A13')]);
    $this->medio = MedioPago::claves()[0];
});

function mrUsuario(string $rol): User
{
    $u = User::factory()->create();
    UsuarioRol::create(['user_id' => $u->id, 'rol' => $rol]);

    return $u->fresh();
}

function mrDatos(array $cambios = []): array
{
    return e17Recepcion(array_merge([
        'cliente_id' => test()->cliente->id, 'dispositivo_id' => test()->dispositivo->id, 'tipo_dispositivo' => 'celular',
        'estado_encendido' => 'enciende', 'porta_sim' => 'no', 'chip_memoria' => 'no', 'funda' => 'no', 'desbloqueo' => 'no_informado',
        'categoria_cliente' => 'minorista', 'fecha_ingreso' => now(CuentaCorriente::ZONA)->subHour()->format('Y-m-d\TH:i'), 'falla_declarada' => 'No carga',
        'precio_modalidad' => 'fijo', 'precio_desde' => '30000',
    ], $cambios));
}

test('«Diagnóstico» es un tipo de trabajo propio, se guarda en la orden y no reemplaza a «Mojado / Daño por humedad»', function () {
    $diag = TipoTrabajo::query()->where('nombre', 'Diagnóstico')->first();
    expect($diag)->not->toBeNull()->and($diag->activo)->toBeTrue()->and($diag->grupo)->toBe('generales')
        ->and(TipoTrabajo::query()->where('nombre', 'Diagnóstico')->count())->toBe(1)
        ->and(TipoTrabajo::query()->where('nombre', 'Mojado / Daño por humedad')->where('activo', true)->exists())->toBeTrue();
    $humedad = TipoTrabajo::query()->where('nombre', 'Mojado / Daño por humedad')->value('id');
    $this->actingAs($this->admin)->post(route('panel.ordenes.store'), mrDatos(['tipos_trabajo' => [$diag->id, $humedad]]))->assertSessionHasNoErrors();
    $orden = OrdenReparacion::query()->latest('id')->first();
    expect($orden->tiposTrabajo->pluck('nombre')->sort()->values()->all())->toBe(['Diagnóstico', 'Mojado / Daño por humedad']);
    $this->get(route('panel.ordenes.show', $orden))->assertOk();
    // Comprobante / mensaje al cliente: los trabajos salen de la misma relación.
    expect(OrdenController::paraCliente($orden->fresh('tiposTrabajo'))['trabajos']->all())->toContain('Diagnóstico');
});

test('recepción sin seña: no se registra dinero y el saldo es el precio informado', function () {
    $this->actingAs($this->admin)->post(route('panel.ordenes.store'), mrDatos(['pago_inicial_importe' => '0']))->assertSessionHasNoErrors();
    $orden = OrdenReparacion::query()->latest('id')->first();
    $r = PagosOrden::resumen($orden);
    expect(OrdenPago::query()->count())->toBe(0)->and($r['saldo'])->toBe('30000.00')->and($r['pagado'])->toBe('0.00');
});

test('seña parcial: pago real con su medio, saldo pendiente en la cuenta de la orden; formato argentino', function () {
    $this->actingAs($this->admin)->post(route('panel.ordenes.store'), mrDatos(['pago_inicial_importe' => '10000,50', 'pago_inicial_medio' => $this->medio]))->assertSessionHasNoErrors();
    $orden = OrdenReparacion::query()->latest('id')->first();
    $p = OrdenPago::query()->sole();
    $r = PagosOrden::resumen($orden);
    expect($p->tipo)->toBe('sena')->and($p->medio)->toBe($this->medio)->and((float) $p->importe)->toBe(10000.5)
        ->and($r['saldo'])->toBe('19999.50')->and($p->cliente_movimiento_id)->not->toBeNull();
});

test('pago completo deja saldo cero; una seña mayor al precio se rechaza y no crea la orden', function () {
    $this->actingAs($this->admin)->post(route('panel.ordenes.store'), mrDatos(['pago_inicial_importe' => '30000', 'pago_inicial_medio' => $this->medio]))->assertSessionHasNoErrors();
    expect(PagosOrden::resumen(OrdenReparacion::query()->latest('id')->first())['saldo'])->toBe('0.00');
    $antes = OrdenReparacion::query()->count();
    $this->post(route('panel.ordenes.store'), mrDatos(['pago_inicial_importe' => '30001', 'pago_inicial_medio' => $this->medio]))->assertSessionHasErrors('pago_inicial_importe');
    expect(OrdenReparacion::query()->count())->toBe($antes)->and(OrdenPago::query()->count())->toBe(1);
});

test('confirmar dos veces con la misma reserva no duplica la orden ni la seña', function () {
    $token = $this->actingAs($this->admin)->postJson(route('panel.ordenes.vista-previa'), mrDatos())->assertOk()->json('token');
    $datos = mrDatos(['pago_inicial_importe' => '5000', 'pago_inicial_medio' => $this->medio, 'reserva_token' => $token]);
    $this->post(route('panel.ordenes.store'), $datos)->assertSessionHasNoErrors();
    $this->post(route('panel.ordenes.store'), $datos)->assertSessionHasNoErrors();
    expect(OrdenReparacion::query()->count())->toBe(1)->and(OrdenPago::query()->count())->toBe(1);
});

test('validación de importes y permisos: importe inválido, falta el medio, sin permiso de cobro', function () {
    $this->actingAs($this->admin)->post(route('panel.ordenes.store'), mrDatos(['pago_inicial_importe' => '1.2.3']))->assertSessionHasErrors('pago_inicial_importe');
    $this->post(route('panel.ordenes.store'), mrDatos(['pago_inicial_importe' => 'abc']))->assertSessionHasErrors('pago_inicial_importe');
    $this->post(route('panel.ordenes.store'), mrDatos(['pago_inicial_importe' => '100']))->assertSessionHasErrors('pago_inicial_medio');
    $this->post(route('panel.ordenes.store'), mrDatos(['pago_inicial_importe' => '100', 'pago_inicial_medio' => 'inexistente']))->assertSessionHasErrors('pago_inicial_medio');
    // El asistente recibe equipos pero no cobra: no puede registrar una seña.
    $asistente = mrUsuario('asistente');
    auth()->forgetGuards();
    $this->actingAs($asistente)->post(route('panel.ordenes.store'), mrDatos(['precio_modalidad' => null, 'precio_desde' => null, 'pago_inicial_importe' => '100', 'pago_inicial_medio' => $this->medio]))
        ->assertSessionHasErrors('pago_inicial_importe');
    expect(OrdenPago::query()->count())->toBe(0);
});

test('token de recepción completo (prefijo + reserva de 40) se guarda entero; reintento no duplica; tokens antiguos de 40 con pago combinado siguen funcionando', function () {
    $token = $this->actingAs($this->admin)->postJson(route('panel.ordenes.vista-previa'), mrDatos())->assertOk()->json('token');
    expect(strlen($token))->toBe(40);
    $datos = mrDatos(['pago_inicial_importe' => '5000', 'pago_inicial_medio' => $this->medio, 'reserva_token' => $token]);
    $this->post(route('panel.ordenes.store'), $datos)->assertSessionHasNoErrors();
    $p = OrdenPago::query()->sole();
    expect($p->token)->toBe('recepcion:'.$token)->and(strlen($p->token))->toBe(50);
    // Reintento de la misma recepción: misma orden, misma seña.
    $this->post(route('panel.ordenes.store'), $datos)->assertSessionHasNoErrors();
    expect(OrdenReparacion::query()->count())->toBe(1)->and(OrdenPago::query()->count())->toBe(1);

    // Token antiguo (40) con pago combinado: el segundo pago lleva «:1» (41 caracteres) y el reenvío devuelve lo mismo.
    $orden = OrdenReparacion::query()->sole();
    $viejo = str_repeat('a', 40);
    $lista = [['medio' => $this->medio, 'importe' => '1000.00'], ['medio' => $this->medio, 'importe' => '2000.00']];
    PagosOrden::registrar($orden, 'sena', $lista, $this->admin, $viejo);
    PagosOrden::registrar($orden, 'sena', $lista, $this->admin, $viejo);
    expect(OrdenPago::query()->where('token', 'like', $viejo.'%')->orderBy('id')->pluck('token')->all())->toBe([$viejo, $viejo.':1'])
        ->and(PagosOrden::resumen($orden->fresh())['saldo'])->toBe('22000.00');
});

test('falla o causa: alcanza con «¿Cómo se dañó?» o con la falla escrita; sin ninguno se rechaza; no se copia una en la otra', function () {
    $this->actingAs($this->admin);
    // Solo la causa («Caída»), sin escribir la falla.
    $this->post(route('panel.ordenes.store'), mrDatos(['falla_declarada' => '', 'como_se_dano' => 'Caída']))->assertSessionHasNoErrors();
    $o = OrdenReparacion::query()->latest('id')->first();
    expect($o->como_se_dano)->toBe('Caída')->and($o->falla_declarada)->toBe('');
    $this->get(route('panel.ordenes.show', $o))->assertOk();
    // Solo la falla, sin causa.
    $this->post(route('panel.ordenes.store'), mrDatos(['falla_declarada' => 'No da imagen', 'como_se_dano' => '']))->assertSessionHasNoErrors();
    $o = OrdenReparacion::query()->latest('id')->first();
    expect($o->falla_declarada)->toBe('No da imagen')->and($o->como_se_dano)->toBeNull();
    // Ninguno de los dos: error en ambos y no se crea la orden.
    $antes = OrdenReparacion::query()->count();
    $this->post(route('panel.ordenes.store'), mrDatos(['falla_declarada' => '  ', 'como_se_dano' => '']))->assertSessionHasErrors(['falla_declarada', 'como_se_dano']);
    expect(OrdenReparacion::query()->count())->toBe($antes);
    // Frontend: la misma regla (no solo se oculta el mensaje).
    expect(file_get_contents(resource_path('js/pages/Ordenes/Create.tsx')))->toContain("if (falla === '' && comoSeDano === '' && data.fallas.length === 0)");
});

test('«Cambio de táctil» existe una sola vez en Hardware, junto a módulo y glass, y se guarda en la orden', function () {
    $tactil = TipoTrabajo::query()->where('nombre', 'Cambio de táctil')->sole();
    $modulo = TipoTrabajo::query()->where('nombre', 'Cambio de módulo')->sole();
    $glass = TipoTrabajo::query()->where('nombre', 'Cambio de glass')->sole();
    expect($tactil->grupo)->toBe('hardware')->and($tactil->activo)->toBeTrue()
        ->and($tactil->orden)->toBeGreaterThan($glass->orden)
        ->and(TipoTrabajo::query()->activos()->where('grupo', 'hardware')->where('orden', '>', $glass->orden)->where('orden', '<', $tactil->orden)->exists())->toBeFalse();
    $this->actingAs($this->admin)->post(route('panel.ordenes.store'), mrDatos(['tipos_trabajo' => [$tactil->id, $modulo->id, $glass->id]]))->assertSessionHasNoErrors();
    $o = OrdenReparacion::query()->latest('id')->first();
    expect($o->tiposTrabajo->pluck('nombre')->sort()->values()->all())->toBe(['Cambio de glass', 'Cambio de módulo', 'Cambio de táctil']);
    expect(OrdenController::paraCliente($o->fresh('tiposTrabajo'))['trabajos']->all())->toContain('Cambio de táctil');
    $this->get(route('panel.ordenes.show', $o))->assertOk();
    // El límite de 6 tipos sigue vigente.
    $siete = TipoTrabajo::query()->activos()->limit(7)->pluck('id')->all();
    $this->post(route('panel.ordenes.store'), mrDatos(['tipos_trabajo' => $siete]))->assertSessionHasErrors('tipos_trabajo');
});

test('confirmación: muestra precio total, seña con medio y saldo pendiente; confirmar registra la seña una sola vez', function () {
    $tsx = file_get_contents(resource_path('js/pages/Ordenes/Create.tsx'));
    expect($tsx)->toContain('Saldo pendiente')->toContain("'Sin seña'")->toContain('pago={');
    // «Diagnóstico» destacado junto a «Mojado / Daño por humedad» en la recepción.
    expect(file_get_contents(resource_path('js/components/ordenes/recepcion/TiposTrabajoAgrupados.tsx')))->toContain('esDiagnostico');

    $token = $this->actingAs($this->admin)->postJson(route('panel.ordenes.vista-previa'), mrDatos())->assertOk()->json('token');
    $datos = mrDatos(['precio_desde' => '120000', 'pago_inicial_importe' => '30000', 'pago_inicial_medio' => $this->medio, 'reserva_token' => $token]);
    $this->post(route('panel.ordenes.store'), $datos)->assertSessionHasNoErrors();
    $this->post(route('panel.ordenes.store'), $datos)->assertSessionHasNoErrors();
    $o = OrdenReparacion::query()->sole();
    expect(OrdenPago::query()->count())->toBe(1)->and(PagosOrden::resumen($o)['saldo'])->toBe('90000.00');
});
