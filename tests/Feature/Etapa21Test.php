<?php

/**
 * Etapa 21 — Estabilización para las pruebas operativas: precio máximo «Hasta», vista
 * «De otros» del tablero, informes y contabilidad de solo lectura (asientos al confirmar
 * operaciones y por comando), horarios por día, enlace a términos y menú de usuario.
 */

use App\Models\Ajuste;
use App\Models\Asiento;
use App\Models\CajaMovimiento;
use App\Models\Cliente;
use App\Models\CuentaContable;
use App\Support\Ajustes\Negocio;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Demo\ModoDemo;
use App\Support\Demo\PreparadorDemo;
use App\Support\Finanzas\Conciliacion;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Tesoreria;
use App\Support\Simulacion\Motor\ControlMotor;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador');
    $this->vendedor = e17Usuario('vendedor');
    $this->tecnico = e17Usuario('tecnico', ['name' => 'Técnico Uno']);
    $this->tecnico2 = e17Usuario('tecnico', ['name' => 'Técnico Dos']);
    Contabilidad::olvidarCuentas();
});

test('21.1: el precio máximo se muestra como «Hasta»', function () {
    $o = e17Orden($this->vendedor, ['precio_modalidad' => 'maximo', 'precio_hasta' => '50000']);
    expect($o->fresh()->textoPrecio())->toBe('Hasta $ 50.000,00');
});

test('21.4: «De otros» muestra solo las órdenes con otro responsable, sin botón de tomar', function () {
    $libre = e17Orden($this->vendedor);
    $mia = e17Orden($this->vendedor);
    $deOtro = e17Orden($this->vendedor);
    $this->actingAs($this->tecnico)->post(route('panel.ordenes.tomar', $mia))->assertSessionHasNoErrors();
    auth()->forgetGuards();
    $this->actingAs($this->tecnico2)->post(route('panel.ordenes.tomar', $deOtro))->assertSessionHasNoErrors();
    auth()->forgetGuards();

    $this->actingAs($this->tecnico)->get(route('panel.tablero', ['vista' => 'otros']))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('Tablero/Index')->where('vista', 'otros')->where('de_otros', 1)
            ->has('tarjetas', 1)->where('tarjetas.0.id', $deOtro->id)->where('tarjetas.0.tecnico.nombre', 'Técnico Dos')
            ->where('tarjetas.0.mia', false)->where('tarjetas.0.disponible', false));
    expect($libre->fresh()->tecnico_id)->toBeNull();
});

test('21.5: Informes y Contabilidad no generan asientos al abrirse', function () {
    // Una operación registrada sin pasar por el panel (como un proceso externo) queda pendiente.
    Tesoreria::ingreso(['importe' => '5000', 'medio' => 'efectivo', 'concepto' => 'Aporte'], $this->admin);
    expect(Contabilidad::pendientesDeSincronizar())->toBe(1);
    $asientos = Asiento::count();

    $this->actingAs($this->admin)->get(route('panel.finanzas.informes'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('sin_sincronizar', 1));
    $this->actingAs($this->admin)->get(route('panel.contabilidad'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('pendientes', 1));
    expect(Asiento::count())->toBe($asientos)->and(Contabilidad::pendientesDeSincronizar())->toBe(1);
});

test('21.5: una operación confirmada en el panel deja su asiento; un error de validación no', function () {
    $this->actingAs($this->admin)->post(route('panel.finanzas.caja.store'), ['tipo' => 'ingreso', 'importe' => '', 'medio' => 'efectivo'])
        ->assertSessionHasErrors();
    expect(Asiento::count())->toBe(0);

    $this->actingAs($this->admin)->post(route('panel.finanzas.caja.store'), ['tipo' => 'ingreso', 'importe' => '5000', 'medio' => 'efectivo', 'concepto' => 'Aporte'])
        ->assertSessionHasNoErrors();
    $m = CajaMovimiento::sole();
    expect(Asiento::where('origen_clave', "caja:{$m->id}")->count())->toBe(1)
        ->and(Contabilidad::pendientesDeSincronizar())->toBe(0);
});

test('21.5: el comando contabilidad:sincronizar es idempotente', function () {
    Tesoreria::ingreso(['importe' => '5000', 'medio' => 'efectivo', 'concepto' => 'Aporte'], $this->admin);
    Tesoreria::ingreso(['importe' => '700', 'medio' => 'efectivo', 'concepto' => 'Otro'], $this->admin);

    $this->artisan('contabilidad:sincronizar')->expectsOutputToContain('2 asientos creados')->assertSuccessful();
    $this->artisan('contabilidad:sincronizar')->expectsOutputToContain('0 asientos creados')->assertSuccessful();
    expect(Asiento::count())->toBe(2)->and(Contabilidad::pendientesDeSincronizar())->toBe(0);
});

test('21.5: operaciones repetidas y el botón Sincronizar no duplican asientos', function () {
    foreach (['5000', '700'] as $imp) {
        $this->actingAs($this->admin)->post(route('panel.finanzas.caja.store'), ['tipo' => 'ingreso', 'importe' => $imp, 'medio' => 'efectivo', 'concepto' => 'Aporte'])
            ->assertSessionHasNoErrors();
    }
    // El botón sincroniza y el middleware vuelve a sincronizar después: sigue habiendo uno por movimiento.
    $this->actingAs($this->admin)->post(route('panel.contabilidad.sincronizar'))->assertSessionHas('success', 'La contabilidad ya estaba al día.');
    expect(Asiento::count())->toBe(2)
        ->and(Asiento::query()->whereNotNull('origen_clave')->distinct()->count('origen_clave'))->toBe(2);
});

test('21.5: si la sincronización falla, la operación queda registrada y el fallo se ve hasta que se corrija', function () {
    // Se rompe a propósito el plan de cuentas (falta la cuenta de otros ingresos).
    $cuenta = CuentaContable::where('clave', 'otros_ingresos')->firstOrFail();
    $datos = $cuenta->only(['codigo', 'nombre', 'tipo', 'imputable', 'activa', 'sistema']);
    $cuenta->update(['clave' => null]);
    Contabilidad::olvidarCuentas();

    $this->actingAs($this->admin)->post(route('panel.finanzas.caja.store'), ['tipo' => 'ingreso', 'importe' => '5000', 'medio' => 'efectivo', 'concepto' => 'Aporte'])
        ->assertSessionHasNoErrors()->assertRedirect();
    expect(CajaMovimiento::count())->toBe(1)->and(Asiento::count())->toBe(0);
    $this->actingAs($this->admin)->get(route('panel.contabilidad'))
        ->assertInertia(fn (Assert $p) => $p->where('pendientes', 1)->where('fallo_sincronizacion.mensaje', fn ($m) => str_contains($m, 'otros_ingresos')));
    $this->actingAs($this->admin)->get(route('panel.finanzas.informes'))
        ->assertInertia(fn (Assert $p) => $p->whereNot('fallo_sincronizacion', null));
    $this->artisan('contabilidad:sincronizar')->expectsOutputToContain('la sincronización falló')->assertFailed();

    // Corregido el plan, una sincronización completa asienta lo pendiente y borra el aviso.
    $cuenta->update(['clave' => 'otros_ingresos'] + $datos);
    Contabilidad::olvidarCuentas();
    $this->artisan('contabilidad:sincronizar')->expectsOutputToContain('1 asientos creados')->assertSuccessful();
    $this->actingAs($this->admin)->get(route('panel.contabilidad'))
        ->assertInertia(fn (Assert $p) => $p->where('pendientes', 0)->where('fallo_sincronizacion', null));
});

test('21.5: en modo simulación los asientos van a la demo y la real no cambia', function () {
    PreparadorDemo::preparar();
    $real = DB::connection(ModoDemo::conexionReal());
    $antes = $real->table('asientos')->count();
    $this->admin->forceFill(['preferencias' => ['simulacion' => true]])->save();

    $this->actingAs($this->admin)->post(route('panel.finanzas.caja.store'), ['tipo' => 'ingreso', 'importe' => '5000', 'medio' => 'efectivo', 'concepto' => 'Aporte demo'])
        ->assertSessionHasNoErrors();
    $demo = DB::connection('demo');
    $mov = $demo->table('caja_movimientos')->where('concepto', 'Aporte demo')->sole();
    expect($demo->table('asientos')->where('origen_clave', "caja:{$mov->id}")->count())->toBe(1)
        ->and($real->table('asientos')->count())->toBe($antes)
        ->and($real->table('caja_movimientos')->where('concepto', 'Aporte demo')->count())->toBe(0);
    $this->artisan('contabilidad:sincronizar --demo')->expectsOutputToContain('0 asientos creados')->assertSuccessful();
});

// ------------------------------------------------------------------ 21.6 horarios por día

test('21.6: sin horario guardado rige el inicial (lun-vie 10:30-19, sáb 10:30-15, domingo cerrado) y no se escribe solo', function () {
    $h = Negocio::leer()['horarios'];
    expect($h)->toMatchArray(['configurado' => true, 'inicial' => true, 'dias' => [1, 2, 3, 4, 5, 6], 'apertura' => '10:30', 'cierre' => '19:00'])
        ->and($h['semana'][5])->toBe(['apertura' => '10:30', 'cierre' => '19:00'])
        ->and($h['semana'][6])->toBe(['apertura' => '10:30', 'cierre' => '15:00'])
        ->and($h['semana'][7])->toBeNull()
        ->and(Ajuste::leer('negocio'))->toBeNull();

    $this->actingAs($this->admin)->get(route('panel.ajustes'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('negocio.horarios.inicial', true)->where('negocio.horarios.semana.6.cierre', '15:00')
            ->where('negocio.horarios.semana.7', null)->where('negocio.terminos_url', null));
});

function e21Semana(array $cambios = []): array
{
    $semana = [];
    foreach (range(1, 7) as $d) {
        $semana[$d] = ['abierto' => $d <= 6, 'apertura' => '10:30', 'cierre' => $d === 6 ? '15:00' : '19:00'];
    }

    return array_replace_recursive($semana, $cambios);
}

test('21.6: se guarda un horario distinto por día; sábado corto y domingo abierto', function () {
    $semana = e21Semana([6 => ['apertura' => '09:00', 'cierre' => '13:00'], 7 => ['abierto' => true, 'apertura' => '11:00', 'cierre' => '14:00']]);
    $this->actingAs($this->admin)->put(route('panel.ajustes.negocio'), ['nombre_comercial' => 'Taller', 'semana' => $semana, 'no_laborables' => []])
        ->assertSessionHasNoErrors();

    $h = Negocio::leer()['horarios'];
    expect($h['inicial'])->toBeFalse()
        ->and($h['semana'][6])->toBe(['apertura' => '09:00', 'cierre' => '13:00'])
        ->and($h['semana'][7])->toBe(['apertura' => '11:00', 'cierre' => '14:00'])
        ->and($h['dias'])->toBe([1, 2, 3, 4, 5, 6, 7])
        ->and($h['apertura'])->toBe('09:00')->and($h['cierre'])->toBe('19:00');
    $this->actingAs($this->admin)->get(route('panel.ordenes.create'))
        ->assertInertia(fn (Assert $p) => $p->where('opciones.horarios.semana.6.cierre', '13:00')->where('opciones.horarios.semana.7.apertura', '11:00'));
});

test('21.6: un día cerrado no se valida y queda cerrado; todo cerrado = sin horario', function () {
    // Cerrado con horas incoherentes en pantalla: no da error y se guarda como cerrado.
    $semana = e21Semana([7 => ['abierto' => false, 'apertura' => '18:00', 'cierre' => '08:00']]);
    $this->actingAs($this->admin)->put(route('panel.ajustes.negocio'), ['semana' => $semana])->assertSessionHasNoErrors();
    expect(Negocio::leer()['horarios']['semana'][7])->toBeNull();

    $cerrado = array_map(fn ($d) => ['abierto' => false, 'apertura' => '', 'cierre' => ''], e21Semana());
    $this->actingAs($this->admin)->put(route('panel.ajustes.negocio'), ['semana' => $cerrado])->assertSessionHasNoErrors();
    expect(Negocio::leer()['horarios'])->toMatchArray(['configurado' => false, 'inicial' => false]);
});

test('21.6: los errores se informan por día', function () {
    $semana = e21Semana([6 => ['cierre' => '09:00'], 3 => ['apertura' => ''], 2 => ['cierre' => '25:00']]);
    $this->actingAs($this->admin)->put(route('panel.ajustes.negocio'), ['semana' => $semana])
        ->assertSessionHasErrors([
            'semana.6.cierre' => 'El cierre tiene que ser después de la apertura.',
            'semana.3.apertura' => 'Falta la hora de apertura.',
            'semana.2.cierre' => 'Hora no válida.',
        ])
        ->assertSessionDoesntHaveErrors(['semana.1.apertura', 'semana.1.cierre', 'semana.7.cierre']);
    expect(Ajuste::leer('negocio'))->toBeNull();
});

test('21.6: los horarios guardados con el formato anterior se leen igual y se pueden pasar al nuevo', function () {
    Ajuste::guardar('negocio', ['nombre_comercial' => 'Viejo', 'horarios' => ['dias' => [1, 2, 3, 4, 5, 6], 'apertura' => '09:00', 'cierre' => '18:00', 'no_laborables' => ['2026-12-25']]], $this->admin);
    $h = Negocio::leer()['horarios'];
    expect($h['inicial'])->toBeFalse()
        ->and($h['configurado'])->toBeTrue()
        ->and($h['no_laborables'])->toBe(['2026-12-25'])
        ->and($h['semana'][6])->toBe(['apertura' => '09:00', 'cierre' => '18:00'])
        ->and($h['semana'][7])->toBeNull();

    // El envío anterior (días + una franja) se sigue aceptando.
    $this->actingAs($this->admin)->put(route('panel.ajustes.negocio'), ['dias' => [1, 2], 'apertura' => '08:00', 'cierre' => '12:00'])->assertSessionHasNoErrors();
    $h = Negocio::leer()['horarios'];
    expect($h['dias'])->toBe([1, 2])->and($h['semana'][2])->toBe(['apertura' => '08:00', 'cierre' => '12:00']);
});

test('21.6: la lectura acepta franjas (preparado para jornada partida)', function () {
    Ajuste::guardar('negocio', ['horarios' => ['semana' => [1 => ['franjas' => [['apertura' => '09:00', 'cierre' => '13:00'], ['apertura' => '16:00', 'cierre' => '20:00']]]]]], $this->admin);
    expect(Negocio::leer()['horarios']['semana'][1])->toBe(['apertura' => '09:00', 'cierre' => '20:00']);
});

test('21.6: guardar horarios exige ajustes.negocio y no pisa la dirección de términos', function () {
    $this->actingAs($this->vendedor)->put(route('panel.ajustes.negocio'), ['semana' => e21Semana()])->assertForbidden();
    $this->actingAs($this->admin)->put(route('panel.ajustes.negocio'), ['semana' => e21Semana(), 'terminos_url' => 'https://ejemplo.com/terminos'])->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->put(route('panel.ajustes.negocio'), ['semana' => e21Semana()])->assertSessionHasNoErrors();
    expect(Negocio::terminosUrl())->toBe('https://ejemplo.com/terminos');
    $this->actingAs($this->admin)->put(route('panel.ajustes.negocio'), ['terminos_url' => 'ftp://x', 'semana' => e21Semana()])->assertSessionHasErrors('terminos_url');
});

// ------------------------------------------------------------------ 21.7 términos y condiciones

test('21.7: la dirección de términos se muestra en la ficha y en ambos comprobantes; sin dirección no aparece', function () {
    $o = e17Orden($this->vendedor);
    $this->actingAs($this->admin)->get(route('panel.ordenes.show', $o))
        ->assertInertia(fn (Assert $p) => $p->where('negocio.terminos_url', null));
    $this->actingAs($this->admin)->get(route('panel.ordenes.comprobante', [$o, 'recepcion']))
        ->assertInertia(fn (Assert $p) => $p->where('terminos_url', null));

    $this->actingAs($this->admin)->put(route('panel.ajustes.negocio'), ['semana' => e21Semana(), 'terminos_url' => 'https://ejemplo.com/terminos-de-muestra'])
        ->assertSessionHasNoErrors();
    $this->actingAs($this->vendedor)->get(route('panel.ordenes.show', $o))
        ->assertInertia(fn (Assert $p) => $p->where('negocio.terminos_url', 'https://ejemplo.com/terminos-de-muestra'));
    $this->actingAs($this->vendedor)->get(route('panel.ordenes.comprobante', [$o, 'recepcion']))
        ->assertInertia(fn (Assert $p) => $p->component('Ordenes/Comprobante')->where('terminos_url', 'https://ejemplo.com/terminos-de-muestra'));
});

test('21.7: solo se aceptan direcciones http/https y se puede borrar', function () {
    foreach (['javascript:alert(1)', 'ejemplo.com', 'ftp://ejemplo.com/t'] as $mala) {
        $this->actingAs($this->admin)->put(route('panel.ajustes.negocio'), ['semana' => e21Semana(), 'terminos_url' => $mala])->assertSessionHasErrors('terminos_url');
    }
    $this->actingAs($this->admin)->put(route('panel.ajustes.negocio'), ['semana' => e21Semana(), 'terminos_url' => 'https://ejemplo.com/t'])->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->put(route('panel.ajustes.negocio'), ['semana' => e21Semana(), 'terminos_url' => ''])->assertSessionHasNoErrors();
    expect(Negocio::terminosUrl())->toBeNull();
});

// ------------------------------------------------------------------ 21.9 conciliación y cargos manuales

function e21Cliente(): Cliente
{
    return Cliente::create(['nombre' => 'Ana', 'apellido' => 'Cuenta']);
}

test('21.9: una orden aprobada y no entregada explica la diferencia entre cuenta corriente y contabilidad', function () {
    $o = e17Orden($this->vendedor);
    e17CotizarYAprobar($o, $this->admin, '30000');
    $this->artisan('contabilidad:sincronizar')->assertSuccessful();

    $c = Conciliacion::clientes();
    $ordenes = collect($c['conceptos'])->firstWhere('clave', 'ordenes');
    expect($c['diferencia'])->toBe('30000.00')
        ->and($c['sin_explicar'])->toBe('0.00')
        ->and($ordenes['cuenta_corriente'])->toBe('30000.00')
        ->and($ordenes['contable'])->toBe('0.00')
        ->and($ordenes['explicaciones'][0])->toMatchArray(['clave' => 'aprobadas_sin_entregar', 'importe' => '30000.00', 'cantidad' => 1]);
});

test('21.9: los cargos manuales quedan sin asiento hasta elegir la contrapartida; después se asientan una vez y su reversión también', function () {
    $cliente = e21Cliente();
    $cargo = CuentaCorriente::registrar($cliente, ['tipo' => 'cargo', 'importe' => '1500', 'concepto' => 'Cargo a mano'], $this->admin);
    CuentaCorriente::registrar($cliente, ['tipo' => 'ajuste', 'sentido' => 'a_favor', 'importe' => '200', 'concepto' => 'Bonificación'], $this->admin);
    $this->artisan('contabilidad:sincronizar')->expectsOutputToContain('0 asientos creados');

    $cc = collect(Conciliacion::clientes()['conceptos'])->firstWhere('clave', 'cuenta_corriente');
    expect($cc['diferencia'])->toBe('1300.00')->and($cc['sin_explicar'])->toBe('0.00')
        ->and($cc['explicaciones'][0])->toMatchArray(['clave' => 'manuales_sin_asiento', 'importe' => '1300.00', 'cantidad' => 2]);

    // Elegir una cuenta que no es de resultado se rechaza; una de ingresos, no.
    $this->actingAs($this->admin)->put(route('panel.contabilidad.cargos-manuales'), ['codigo' => '1.1.01'])->assertSessionHasErrors('codigo');
    $this->actingAs($this->vendedor)->put(route('panel.contabilidad.cargos-manuales'), ['codigo' => '4.2.01'])->assertForbidden();
    expect(Contabilidad::pendientesDeSincronizar())->toBe(0);
    $this->actingAs($this->admin)->put(route('panel.contabilidad.cargos-manuales'), ['codigo' => '4.2.01'])->assertSessionHasNoErrors();
    // El PUT es una operación confirmada en Contabilidad: el middleware ya asentó los dos.
    expect(Asiento::where('origen_clave', "cc_manual:{$cargo->id}")->count())->toBe(1)
        ->and(Asiento::where('origen_clave', 'like', 'cc_manual:%')->count())->toBe(2);
    $this->artisan('contabilidad:sincronizar')->expectsOutputToContain('0 asientos creados');

    CuentaCorriente::revertir($cliente, $cargo, 'Cargado por error', $this->admin);
    $this->artisan('contabilidad:sincronizar')->expectsOutputToContain('1 asientos creados');
    $c = Conciliacion::clientes();
    expect($c['diferencia'])->toBe('0.00')->and($c['sin_explicar'])->toBe('0.00')
        ->and(Asiento::where('tipo', 'reversion')->count())->toBe(1);
    $this->artisan('contabilidad:verificar')->expectsOutputToContain('Sin inconsistencias.')->assertSuccessful();
});

test('21.9: la vista de conciliación solo lee y requiere contabilidad.ver', function () {
    e17CotizarYAprobar(e17Orden($this->vendedor), $this->admin, '10000');
    $asientos = Asiento::count();
    $this->actingAs($this->admin)->get(route('panel.contabilidad', ['vista' => 'conciliacion']))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('conciliacion.diferencia', '10000.00')->where('conciliacion.sin_explicar', '0.00')
            ->where('cargos_manuales', null));
    $this->actingAs($this->vendedor)->get(route('panel.contabilidad', ['vista' => 'conciliacion']))->assertForbidden();
    expect(Asiento::count())->toBe($asientos);
});

test('21.9: contabilidad:verificar detecta asientos sin origen y no modifica nada', function () {
    Tesoreria::ingreso(['importe' => '5000', 'medio' => 'efectivo', 'concepto' => 'Aporte'], $this->admin);
    $this->artisan('contabilidad:sincronizar')->assertSuccessful();
    $this->artisan('contabilidad:verificar')->expectsOutputToContain('Sin inconsistencias.')->assertSuccessful();

    Contabilidad::registrar([[Contabilidad::cuenta('caja_efectivo'), '10', '0'], [Contabilidad::cuenta('otros_ingresos'), '0', '10']],
        now()->format('Y-m-d'), 'Prueba', 'automatico', $this->admin, 'caja:999999');
    $antes = Asiento::count();
    $this->artisan('contabilidad:verificar')->expectsOutputToContain('caja:999999')->assertFailed();
    expect(Asiento::count())->toBe($antes);
});

// ------------------------------------------------------------------ Reinicio de simulación

test('reinicio: informa qué borra, exige escribir REINICIAR, es repetible y no toca la base real', function () {
    PreparadorDemo::preparar();
    $this->artisan('demo:cargar')->assertSuccessful();
    $real = DB::connection(ModoDemo::conexionReal());
    $huellaReal = fn () => [$real->table('users')->count(), $real->table('clientes')->count(), $real->table('asientos')->count(), $real->table('ajustes')->count()];
    $antes = $huellaReal();
    $this->admin->forceFill(['preferencias' => ['simulacion' => true]])->save();

    $r = $this->actingAs($this->admin)->getJson(route('panel.simulacion.reinicio'))->assertOk()->json();
    expect($r['total'])->toBeGreaterThan(0)->and(collect($r['tablas'])->pluck('tabla'))->toContain('clientes')->not->toContain('users', 'migrations');

    ModoDemo::usar(fn () => ControlMotor::escenario('mostrador'));
    $this->actingAs($this->admin)->postJson(route('panel.simulacion.control'), ['accion' => 'reiniciar'])->assertStatus(422)->assertJsonValidationErrors('confirmacion');
    $this->actingAs($this->admin)->postJson(route('panel.simulacion.control'), ['accion' => 'reiniciar', 'confirmacion' => 'reiniciar'])->assertStatus(422);
    $this->actingAs($this->admin)->postJson(route('panel.simulacion.control'), ['accion' => 'reiniciar', 'confirmacion' => 'REINICIAR'])->assertOk()
        ->assertJsonPath('simulacion.escenario', 'jornada')->assertJsonPath('simulacion.pasos', 0)->assertJsonPath('motor.estado', 'detenida');
    $tras1 = $this->actingAs($this->admin)->getJson(route('panel.simulacion.reinicio'))->json('total');
    $this->actingAs($this->admin)->postJson(route('panel.simulacion.control'), ['accion' => 'reiniciar', 'confirmacion' => 'REINICIAR'])->assertOk();
    expect($this->actingAs($this->admin)->getJson(route('panel.simulacion.reinicio'))->json('total'))->toBe($tras1)
        ->and($huellaReal())->toBe($antes);

    // Fuera del modo simulación no hay resumen ni reinicio.
    $this->admin->forceFill(['preferencias' => ['simulacion' => false]])->save();
    $this->actingAs($this->admin)->getJson(route('panel.simulacion.reinicio'))->assertStatus(409);
    $this->actingAs($this->vendedor)->getJson(route('panel.simulacion.reinicio'))->assertForbidden();
});

test('reinicio: el comando sin --confirmar solo informa', function () {
    PreparadorDemo::preparar();
    $this->artisan('demo:cargar')->assertSuccessful();
    $clientes = ModoDemo::usar(fn () => Cliente::count());
    $this->artisan('simulacion:reiniciar')->expectsOutputToContain('No se borró nada')->assertSuccessful();
    expect(ModoDemo::usar(fn () => Cliente::count()))->toBe($clientes);
});
