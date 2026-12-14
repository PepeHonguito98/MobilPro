<?php

/**
 * Plan maestro económico — Etapa 1: tesorería (cuentas financieras, acreditaciones, socios,
 * extractos, conciliación y cierres). Nada viene precargado: sin cuentas, todo funciona como antes.
 */

use App\Models\Asiento;
use App\Models\CajaMovimiento;
use App\Models\CuentaContable;
use App\Models\CuentaFinanciera;
use App\Models\ExtractoLinea;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Invariantes;
use App\Support\Finanzas\Tesoreria;
use App\Support\Tesoreria\Acreditaciones;
use App\Support\Tesoreria\Cierres;
use App\Support\Tesoreria\Conciliacion;
use App\Support\Tesoreria\CuentaDesconocida;
use App\Support\Tesoreria\Cuentas;
use App\Support\Tesoreria\Extractos;
use App\Support\Tesoreria\Socios;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador');
    Contabilidad::olvidarCuentas();
    $this->banco = Cuentas::crearCuenta(['nombre' => 'Banco Prueba', 'tipo' => 'banco'], $this->admin);
    $this->tarjetas = Cuentas::crearCuenta(['nombre' => 'Tarjetas a acreditar', 'tipo' => 'procesador'], $this->admin);
    $this->efectivo = Cuentas::crearCuenta(['nombre' => 'Caja del local', 'tipo' => 'efectivo'], $this->admin);
    $this->ingreso = fn (CuentaFinanciera $c, string $importe) => Tesoreria::ingreso(
        ['importe' => $importe, 'medio' => $c->medio, 'cuenta_financiera_id' => $c->id, 'concepto' => 'Ingreso de prueba', 'observaciones' => 'prueba'], $this->admin);
    $this->saldoContable = function (CuentaFinanciera $c): float {
        $id = $c->cuenta_contable_id;

        return (float) DB::table('asiento_lineas')->where('cuenta_id', $id)->selectRaw('COALESCE(SUM(debe - haber), 0) as s')->value('s');
    };
});

test('cada cuenta financiera crea su cuenta contable hija de Caja y bancos, sin saldos', function () {
    $contable = CuentaContable::findOrFail($this->banco->cuenta_contable_id);

    expect($contable->codigo)->toStartWith('1.1.')
        ->and($contable->imputable)->toBeTrue()
        ->and(Cuentas::saldo($this->banco->id))->toBe('0.00')
        ->and($this->tarjetas->medio)->toBe('tarjeta')
        ->and($this->efectivo->medio)->toBe('efectivo');
    expect(fn () => Cuentas::crearCuenta(['nombre' => 'Banco Prueba', 'tipo' => 'banco'], $this->admin))->toThrow(ValidationException::class);
});

test('un movimiento va a la cuenta indicada, a la del medio por defecto o a la cuenta del sistema del medio', function () {
    ($this->ingreso)($this->banco, '1000');
    expect(Cuentas::saldo($this->banco->id))->toBe('1000.00');

    $sin = Tesoreria::ingreso(['importe' => '300', 'medio' => 'transferencia', 'concepto' => 'Sin cuenta', 'observaciones' => 'prueba'], $this->admin);
    expect($sin->cuenta_financiera_id)->toBe(CuentaDesconocida::id('transferencia'))->not->toBeNull();

    Cuentas::asignarMedio('transferencia', $this->banco->id, $this->admin);
    $con = Tesoreria::ingreso(['importe' => '200', 'medio' => 'transferencia', 'concepto' => 'Por defecto', 'observaciones' => 'prueba'], $this->admin);
    expect($con->cuenta_financiera_id)->toBe($this->banco->id)
        ->and(Cuentas::saldo($this->banco->id))->toBe('1200.00');

    // La cuenta tiene que operar con el medio del movimiento.
    expect(fn () => Tesoreria::ingreso(['importe' => '1', 'medio' => 'efectivo', 'cuenta_financiera_id' => $this->banco->id, 'concepto' => 'x', 'observaciones' => 'prueba'], $this->admin))
        ->toThrow(ValidationException::class);
    expect(fn () => Cuentas::asignarMedio('efectivo', $this->banco->id, $this->admin))->toThrow(ValidationException::class);
});

test('el asiento usa la cuenta contable de la cuenta financiera y el control de caja cuadra', function () {
    ($this->ingreso)($this->banco, '1000');
    ($this->ingreso)($this->efectivo, '500');
    Contabilidad::sincronizar($this->admin);

    expect($this->saldoContable->__invoke($this->banco))->toBe(1000.0)
        ->and($this->saldoContable->__invoke($this->efectivo))->toBe(500.0);
    expect(Invariantes::caja()['estado'])->toBe('ok');
});

test('transferencia entre cuentas: mueve el saldo, no es flujo y se anula en conjunto con su asiento', function () {
    ($this->ingreso)($this->efectivo, '1000');
    $op = Tesoreria::transferencia(['cuenta_origen_id' => $this->efectivo->id, 'cuenta_destino_id' => $this->banco->id, 'importe' => '400'], $this->admin);
    Contabilidad::sincronizar($this->admin);

    expect(Cuentas::saldo($this->efectivo->id))->toBe('600.00')
        ->and(Cuentas::saldo($this->banco->id))->toBe('400.00')
        ->and($this->saldoContable->__invoke($this->banco))->toBe(400.0);
    expect(fn () => Tesoreria::transferencia(['cuenta_origen_id' => $this->banco->id, 'cuenta_destino_id' => $this->banco->id, 'importe' => '1'], $this->admin))
        ->toThrow(ValidationException::class);

    $fila = CajaMovimiento::where('operacion', $op)->first();
    Tesoreria::anularManual($fila, 'Error de carga', $this->admin);
    Contabilidad::sincronizar($this->admin);
    expect(Cuentas::saldo($this->efectivo->id))->toBe('1000.00')
        ->and(Cuentas::saldo($this->banco->id))->toBe('0.00')
        ->and($this->saldoContable->__invoke($this->banco))->toBe(0.0);
});

test('acreditación con comisión y retenciones: asiento cuadrado, cuentas elegidas a mano y reversión', function () {
    ($this->ingreso)($this->tarjetas, '10000');
    $comision = CuentaContable::where('codigo', '5.2.09')->firstOrFail();
    $retencion = CuentaContable::where('codigo', '5.2.10')->firstOrFail();

    // Sin cuenta contable de la comisión, no se registra: es un criterio del contador.
    expect(fn () => Acreditaciones::registrar(['cuenta_origen_id' => $this->tarjetas->id, 'cuenta_destino_id' => $this->banco->id, 'bruto' => '10000', 'comision' => '300'], $this->admin))
        ->toThrow(ValidationException::class);
    expect(fn () => Acreditaciones::registrar(['cuenta_origen_id' => $this->tarjetas->id, 'cuenta_destino_id' => $this->banco->id, 'bruto' => '100', 'comision' => '100'], $this->admin))
        ->toThrow(ValidationException::class);

    $a = Acreditaciones::registrar(['cuenta_origen_id' => $this->tarjetas->id, 'cuenta_destino_id' => $this->banco->id, 'bruto' => '10000',
        'comision' => '300', 'retenciones' => '150', 'cuenta_comision_id' => $comision->id, 'cuenta_retencion_id' => $retencion->id], $this->admin);
    Contabilidad::sincronizar($this->admin);

    expect((float) $a->getRawOriginal('neto'))->toBe(9550.0)
        ->and(Cuentas::saldo($this->tarjetas->id))->toBe('0.00')
        ->and(Cuentas::saldo($this->banco->id))->toBe('9550.00');
    $asiento = Asiento::where('origen_clave', "acreditacion:{$a->operacion}")->with('lineas')->firstOrFail();
    expect((float) $asiento->lineas->sum('debe'))->toBe(10000.0)->and((float) $asiento->lineas->sum('haber'))->toBe(10000.0)
        ->and($this->saldoContable->__invoke($this->banco))->toBe(9550.0)
        ->and($this->saldoContable->__invoke($this->tarjetas))->toBe(0.0);

    Tesoreria::anularManual(CajaMovimiento::where('operacion', $a->operacion)->first(), 'Se cargó dos veces', $this->admin);
    Contabilidad::sincronizar($this->admin);
    expect(Cuentas::saldo($this->banco->id))->toBe('0.00')
        ->and(Cuentas::saldo($this->tarjetas->id))->toBe('10000.00')
        ->and(Asiento::where('origen_clave', "acreditacion_rev:{$a->operacion}")->count())->toBe(1)
        ->and($this->saldoContable->__invoke($this->banco))->toBe(0.0);
    expect(Contabilidad::sincronizar($this->admin)['creados'] ?? 0)->toBe(0);
});

test('aportes y retiros: contrapartida elegida a mano, retiro con motivo y asiento propio', function () {
    $socio = Socios::crear('Socio Uno', $this->admin);
    $capital = CuentaContable::where('codigo', '3.1.01')->firstOrFail();
    $base = ['socio_id' => $socio->id, 'cuenta_financiera_id' => $this->banco->id, 'cuenta_contrapartida_id' => $capital->id, 'importe' => '5000'];

    expect(fn () => Socios::mover(array_merge($base, ['tipo' => 'aporte', 'cuenta_contrapartida_id' => $this->banco->cuenta_contable_id]), $this->admin))->toThrow(ValidationException::class);
    expect(fn () => Socios::mover($base + ['tipo' => 'retiro'], $this->admin))->toThrow(ValidationException::class);

    Socios::mover($base + ['tipo' => 'aporte'], $this->admin);
    Socios::mover(['importe' => '1000', 'tipo' => 'retiro', 'observaciones' => 'Retiro mensual'] + $base, $this->admin);
    Contabilidad::sincronizar($this->admin);

    expect(Cuentas::saldo($this->banco->id))->toBe('4000.00')
        ->and($this->saldoContable->__invoke($this->banco))->toBe(4000.0);
    expect(fn () => Socios::crear('Socio Uno', $this->admin))->toThrow(ValidationException::class);
});

test('importador CSV: mapeo elegido, débito/crédito, decimales, duplicados y errores', function () {
    $csv = "Fecha;Detalle;Debito;Credito;Saldo\n02/12/2026;Cobro cliente;;1.500,50;1.500,50\n03/12/2026;Comision;100,00;;1.400,50\n";
    $mapeo = ['delimitador' => 'auto', 'tiene_encabezado' => true, 'col_fecha' => 0, 'formato_fecha' => 'd/m/Y', 'col_descripcion' => 1, 'col_debito' => 2, 'col_credito' => 3, 'col_saldo' => 4, 'decimales' => 'coma'];

    $lectura = Extractos::leer($csv, $mapeo);
    expect($lectura['errores'])->toBe([])
        ->and(array_column($lectura['filas'], 'importe'))->toBe(['1500.50', '-100.00'])
        ->and($lectura['filas'][0]['fecha'])->toBe('2026-12-02');

    $e = Extractos::importar($this->banco, 'extracto.csv', $csv, $mapeo, null, $this->admin);
    expect($e->lineas)->toBe(2);
    expect(fn () => Extractos::importar($this->banco, 'extracto.csv', $csv, $mapeo, null, $this->admin))->toThrow(ValidationException::class);

    // Un extracto que se superpone solo agrega lo nuevo.
    $solapado = $csv."04/12/2026;Cobro;;200,00;1.600,50\n";
    expect(Extractos::importar($this->banco, 'solapado.csv', $solapado, $mapeo, null, $this->admin)->lineas)->toBe(1)
        ->and(ExtractoLinea::count())->toBe(3);

    $malo = Extractos::leer("Fecha;Detalle;Importe\n31/02/2026;X;10\n", ['col_fecha' => 0, 'formato_fecha' => 'd/m/Y', 'col_descripcion' => 1, 'col_importe' => 2]);
    expect($malo['errores'])->not->toBe([]);
    expect(fn () => Extractos::leer($csv, ['col_fecha' => 0, 'formato_fecha' => 'd/m/Y', 'col_descripcion' => 1]))->toThrow(ValidationException::class);
});

test('conciliación manual: solo un movimiento de la misma cuenta e importe, con historial y sin duplicar', function () {
    $m = ($this->ingreso)($this->banco, '1500.50');
    $otro = ($this->ingreso)($this->efectivo, '1500.50');
    $csv = "Fecha;Detalle;Importe\n".now(CuentaCorriente::ZONA)->format('d/m/Y').";Cobro cliente;1.500,50\n";
    Extractos::importar($this->banco, 'e.csv', $csv, ['col_fecha' => 0, 'formato_fecha' => 'd/m/Y', 'col_descripcion' => 1, 'col_importe' => 2, 'decimales' => 'coma'], null, $this->admin);
    $linea = ExtractoLinea::firstOrFail();

    expect(array_column(Conciliacion::candidatos($linea), 'id'))->toBe([$m->id]);
    expect(fn () => Conciliacion::conciliar($linea, $otro, $this->admin))->toThrow(ValidationException::class);

    Conciliacion::conciliar($linea, $m, $this->admin);
    expect($linea->fresh()->caja_movimiento_id)->toBe($m->id)
        ->and(Conciliacion::resumen($this->banco)['lineas_sin_conciliar'])->toBe(0);
    expect(fn () => Conciliacion::conciliar($linea->fresh(), $m, $this->admin))->toThrow(ValidationException::class);

    Conciliacion::deshacer($linea->fresh(), $this->admin);
    expect($linea->fresh()->caja_movimiento_id)->toBeNull()
        ->and(DB::table('conciliacion_historial')->pluck('accion')->all())->toBe(['conciliada', 'deshecha']);
});

test('cierre de caja: la diferencia exige motivo, puede ajustarse y el registro no se modifica', function () {
    ($this->ingreso)($this->efectivo, '1000');

    expect(fn () => Cierres::registrar($this->efectivo, '900', null, false, $this->admin))->toThrow(ValidationException::class);
    $ok = Cierres::registrar($this->efectivo, '1000', null, false, $this->admin);
    expect((float) $ok->getRawOriginal('diferencia'))->toBe(0.0);

    $c = Cierres::registrar($this->efectivo, '900', 'Faltan 100 del cambio', true, $this->admin);
    expect((float) $c->getRawOriginal('diferencia'))->toBe(-100.0)
        ->and($c->ajuste_movimiento_id)->not->toBeNull()
        ->and(Cuentas::saldo($this->efectivo->id))->toBe('900.00');
    expect(fn () => $c->update(['observaciones' => 'otra']))->toThrow(LogicException::class);
    expect(fn () => $c->delete())->toThrow(LogicException::class);
});

test('una cuenta con saldo no se desactiva y las cuentas no se borran', function () {
    ($this->ingreso)($this->efectivo, '50');
    expect(fn () => Cuentas::actualizarCuenta($this->efectivo, ['nombre' => 'Caja del local', 'activa' => false], $this->admin))->toThrow(ValidationException::class);
    expect(fn () => $this->efectivo->delete())->toThrow(LogicException::class);
});

test('permisos: las pantallas de tesorería exigen su capacidad', function () {
    $vendedor = e17Usuario('vendedor');
    $this->actingAs($vendedor)->post(route('panel.finanzas.entidades.store'), ['nombre' => 'X', 'tipo' => 'banco'])->assertForbidden();
    $this->actingAs($vendedor)->get(route('panel.finanzas.conciliacion'))->assertForbidden();
    $this->actingAs($this->admin)->get(route('panel.finanzas.cuentas'))->assertOk();
    $this->actingAs($this->admin)->get(route('panel.finanzas.conciliacion'))->assertOk();
});
