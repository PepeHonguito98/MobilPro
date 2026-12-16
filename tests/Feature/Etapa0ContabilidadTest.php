<?php

/**
 * Plan maestro económico — Etapa 0: consolidación contable.
 *
 * - Equivalencia: los contabilizadores nuevos generan EXACTAMENTE los mismos asientos que la
 *   sincronización anterior (copia literal en Tests\Soporte\SincronizarLegado).
 * - Diarios y línea de negocio; la reversión los hereda.
 * - Fecha de inicio: lo anterior no se asienta, no es pendiente y no figura en los libros.
 * - Controles de integridad (Invariantes) y comandos de solo lectura.
 */

use App\Models\ArticuloInventario;
use App\Models\Asiento;
use App\Models\AsientoLinea;
use App\Models\ContabilidadInicio;
use App\Models\CuentaContable;
use App\Models\Gasto;
use App\Models\GastoCategoria;
use App\Models\Proveedor;
use App\Models\ProveedorMovimiento;
use App\Models\User;
use App\Models\Venta;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Costos;
use App\Support\Finanzas\Diarios;
use App\Support\Finanzas\Invariantes;
use App\Support\Finanzas\Tesoreria;
use App\Support\Tesoreria\CuentaDesconocida;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Soporte\SincronizarLegado;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador');
    Contabilidad::olvidarCuentas();
    Contabilidad::olvidarInicio();
});

afterEach(function () {
    Carbon::setTestNow();
    Contabilidad::olvidarInicio();
});

/** Un negocio con ventas, devolución, anulación, caja, gastos, proveedores, una entrega y cuenta corriente. */
function e0Escenario(User $admin): void
{
    $accion = fn (string $ruta, array $datos, mixed ...$parametros) => test()->actingAs($admin)->post(route($ruta, ...$parametros), $datos)->assertSessionHasNoErrors();
    $articulo = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A13', 'precio_venta' => 10000, 'stock' => 50, 'activo' => true, 'calidad' => 'OLED']);
    $otro = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A23', 'precio_venta' => 8000, 'stock' => 50, 'activo' => true, 'calidad' => 'OLED']);
    Costos::registrar('articulo', $articulo->id, '6000', $admin);
    Costos::registrar('articulo', $otro->id, '5000', $admin);
    [$cliente] = e17Base();

    // Ventas: a cuenta, al contado (después anulada) y con devolución parcial.
    $accion('panel.ventas.store', ['cliente_id' => $cliente->id, 'lineas' => [['tipo' => 'articulo', 'id' => $articulo->id, 'cantidad' => 2]], 'pagos' => [], 'descuento' => '0']);
    $accion('panel.ventas.store', ['lineas' => [['tipo' => 'articulo', 'id' => $otro->id, 'cantidad' => 1]], 'pagos' => [['medio' => 'efectivo', 'importe' => '8000']], 'descuento' => '0']);
    $contado = Venta::latest('id')->firstOrFail();
    $accion('panel.ventas.anular', ['motivo' => 'Error de carga en la venta', 'vuelve_al_stock' => true], $contado);
    $accion('panel.ventas.store', ['cliente_id' => $cliente->id, 'lineas' => [['tipo' => 'articulo', 'id' => $articulo->id, 'cantidad' => 3]], 'pagos' => [['medio' => 'efectivo', 'importe' => '30000']], 'descuento' => '0']);
    $conDevolucion = Venta::latest('id')->firstOrFail();
    $accion('panel.ventas.devoluciones', ['token' => 'tok-e0-0001', 'motivo' => 'No era el modelo', 'modalidad' => 'saldo',
        'items' => [['detalle_id' => $conDevolucion->detalles()->sole()->id, 'cantidad' => 1, 'destino' => 'stock']]], $conDevolucion);

    // Caja: ingreso, transferencia entre medios (y su anulación) y ajuste.
    $accion('panel.finanzas.caja.store', ['tipo' => 'ingreso', 'importe' => '5000', 'medio' => 'efectivo', 'concepto' => 'Aporte']);
    $accion('panel.finanzas.caja.store', ['tipo' => 'transferencia', 'importe' => '1000', 'medio' => 'efectivo', 'medio_destino' => 'transferencia']);
    $accion('panel.finanzas.caja.anular', ['motivo' => 'Era a otra cuenta'], DB::table('caja_movimientos')->where('tipo', 'transferencia')->first()->id);
    $accion('panel.finanzas.caja.store', ['tipo' => 'ajuste', 'sentido' => -1, 'importe' => '100', 'medio' => 'efectivo', 'concepto' => 'Arqueo', 'observaciones' => 'Faltante en el arqueo']);

    // Gastos: uno queda y otro se anula.
    $categoria = GastoCategoria::where('nombre', 'like', 'Alquiler%')->firstOrFail();
    $accion('panel.finanzas.gastos.store', ['categoria_id' => $categoria->id, 'descripcion' => 'Alquiler', 'importe' => '150000', 'medio' => 'transferencia']);
    $accion('panel.finanzas.gastos.store', ['categoria_id' => $categoria->id, 'descripcion' => 'Cargado dos veces', 'importe' => '900', 'medio' => 'efectivo']);
    $accion('panel.finanzas.gastos.anular', ['motivo' => 'Cargado dos veces'], Gasto::where('descripcion', 'Cargado dos veces')->firstOrFail());

    // Entrega de una orden, con un repuesto del inventario que tiene costo.
    $orden = e17Orden($admin);
    DB::table('orden_entregas')->insert([
        'orden_id' => $orden->id, 'fecha' => now(), 'entregado_por' => $admin->id, 'retirado_por' => 'Laura', 'estado_final' => 'Reparado',
        'importe_final' => 30000, 'importe_pagado' => 0, 'saldo_pendiente' => 30000, 'conformidad' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('orden_repuestos')->insert([
        'orden_id' => $orden->id, 'articulo_inventario_id' => $articulo->id, 'descripcion' => 'Módulo A13', 'cantidad' => 1, 'estado' => 'usado',
        'user_id' => $admin->id, 'costo_unitario' => '2500', 'created_at' => now(), 'updated_at' => now(),
    ]);
    CuentaCorriente::registrar($cliente, ['tipo' => 'cargo', 'importe' => '30000', 'concepto' => "Reparación {$orden->numero}"], $admin, $orden); // el cargo al aprobar

    // Proveedores: compra, pago (revertido) y una segunda compra que se revierte.
    $proveedor = Proveedor::create(['nombre' => 'Repuestos Sur', 'activo' => true]);
    $compra = fn (string $importe, ArticuloInventario $a) => $accion('panel.finanzas.proveedores.store', [
        'tipo' => 'compra', 'importe' => $importe, 'vencimiento' => now(CuentaCorriente::ZONA)->addDays(10)->format('Y-m-d'), 'comprobante_tipo' => 'factura', 'comprobante_numero' => 'B-'.$importe,
        'lineas' => [['tipo' => 'articulo', 'id' => $a->id, 'descripcion' => 'Módulo', 'cantidad' => 2, 'costo_unitario' => (string) ((int) $importe / 2)]],
    ], $proveedor);
    $compra('10000', $articulo);
    $accion('panel.finanzas.proveedores.store', ['tipo' => 'pago', 'importe' => '4000', 'medio' => 'efectivo'], $proveedor);
    $accion('panel.finanzas.proveedores.revertir', ['motivo' => 'Pago duplicado'], ProveedorMovimiento::where('tipo', 'pago')->firstOrFail());
    $compra('2000', $otro);
    $accion('panel.finanzas.proveedores.revertir', ['motivo' => 'Compra cargada por error'], ProveedorMovimiento::where('tipo', 'compra')->orderByDesc('id')->firstOrFail());

    // Cuenta corriente: cargos manuales con contrapartida elegida (uno se revierte).
    Contabilidad::guardarCuentaCargosManuales(CuentaContable::where('clave', 'otros_ingresos')->value('codigo'), $admin);
    $cargo = CuentaCorriente::registrar($cliente, ['tipo' => 'cargo', 'importe' => '8000', 'concepto' => 'Deuda vieja'], $admin);
    CuentaCorriente::registrar($cliente, ['tipo' => 'cargo', 'importe' => '1500', 'concepto' => 'Cargo de prueba'], $admin);
    CuentaCorriente::revertir($cliente, $cargo, 'Cargado por error', $admin);

    Contabilidad::sincronizar($admin);
}

/** Código contable de «Efectivo desconocido». */
function e0CodigoEfectivoSistema(): string
{
    return (string) DB::table('cuentas_financieras as f')->join('cuentas_contables as c', 'c.id', '=', 'f.cuenta_contable_id')
        ->where('f.id', CuentaDesconocida::id('efectivo'))->value('c.codigo');
}

/** Los asientos sin ids ni usuario (lo que tiene que ser idéntico entre una sincronización y otra). */
function e0Instantanea(): array
{
    $numeros = DB::table('asientos')->pluck('numero', 'id');
    $cuentas = DB::table('cuentas_contables')->pluck('codigo', 'id');

    return DB::table('asientos')->orderBy('numero')->get()->map(fn ($a) => [
        'numero' => (int) $a->numero, 'fecha' => substr((string) $a->fecha, 0, 10), 'periodo' => $a->periodo, 'tipo' => $a->tipo, 'origen' => $a->origen_clave,
        'descripcion' => $a->descripcion, 'total' => Dinero::normalizar((string) $a->total), 'revierte' => $a->revierte_id ? (int) $numeros[$a->revierte_id] : null,
        'lineas' => DB::table('asiento_lineas')->where('asiento_id', $a->id)->orderBy('id')->get()
            ->map(fn ($l) => [$cuentas[$l->cuenta_id], Dinero::normalizar((string) $l->debe), Dinero::normalizar((string) $l->haber), $l->detalle])->all(),
    ])->all();
}

/** Borra todos los asientos por fuera del modelo (que no lo permite) para regenerarlos desde cero. */
function e0Vaciar(): void
{
    DB::table('asiento_lineas')->delete();
    DB::table('asientos')->update(['revierte_id' => null]);
    DB::table('asientos')->delete();
    DB::table('numeradores')->where('clave', 'asiento')->update(['ultimo' => 0]);
}

test('equivalencia: los contabilizadores generan los mismos asientos que la sincronización anterior', function () {
    e0Escenario($this->admin);
    $prefijos = collect(e0Instantanea())->pluck('origen')->map(fn ($o) => $o === null ? null : explode(':', $o)[0])->unique()->values()->all();
    // El escenario tiene que ejercitar todos los orígenes: si no, la comparación no probaría nada.
    foreach (['venta', 'cmv_venta', 'venta_anulada', 'cmv_anulada', 'venta_devolucion', 'cmv_devolucion', 'entrega', 'cmv_orden', 'proveedor', 'caja', 'transferencia', 'transferencia_rev', 'cc_manual'] as $esperado) {
        expect($prefijos)->toContain($esperado);
    }

    // Los asientos del escenario se fueron creando operación por operación; para comparar se
    // regeneran TODOS desde cero, una vez con el código nuevo y otra con la copia del anterior.
    // La copia es anterior a las cuentas financieras: solo contabiliza por medio. Los movimientos que hoy caen en las
    // cuentas del sistema («Efectivo desconocido», «Cuenta desconocida») se comparan con la forma que tenían entonces.
    DB::table('caja_movimientos')->update(['cuenta_financiera_id' => null]);
    e0Vaciar();
    $resultadoNuevo = Contabilidad::sincronizar($this->admin);
    $nuevo = e0Instantanea();
    e0Vaciar();
    $resultadoLegado = SincronizarLegado::sincronizar($this->admin);
    $legado = e0Instantanea();

    expect(count($nuevo))->toBeGreaterThan(20)
        ->and($legado)->toBe($nuevo)
        ->and($resultadoNuevo)->toBe($resultadoLegado)
        ->and($resultadoNuevo['creados'])->toBe(count($nuevo));
    // La sincronización nueva sobre lo ya asentado no crea nada.
    expect(Contabilidad::sincronizar($this->admin)['creados'])->toBe(0)->and(e0Instantanea())->toBe($legado);
});

test('diarios y línea de negocio: se completan según el origen y la reversión los hereda', function () {
    e0Escenario($this->admin);
    foreach (Asiento::with('lineas')->get() as $a) {
        expect($a->diario)->toBe(Diarios::de($a->origen_clave), "diario del asiento {$a->numero}");
        foreach ($a->lineas as $l) {
            expect($l->linea_negocio)->toBe(Diarios::lineaNegocio($a->origen_clave), "línea de negocio del asiento {$a->numero}");
        }
    }
    $venta = Asiento::where('origen_clave', 'like', 'venta:%')->firstOrFail();
    $entrega = Asiento::where('origen_clave', 'like', 'entrega:%')->firstOrFail();
    $caja = Asiento::where('origen_clave', 'like', 'caja:%')->firstOrFail();
    $anulada = Asiento::where('origen_clave', 'like', 'venta_anulada:%')->firstOrFail();
    expect($venta->diario)->toBe('ventas')->and($venta->lineas->pluck('linea_negocio')->unique()->all())->toBe(['venta'])
        ->and($entrega->diario)->toBe('ventas')->and($entrega->lineas->pluck('linea_negocio')->unique()->all())->toBe(['servicio'])
        ->and($caja->diario)->toBe('tesoreria')->and($caja->lineas->pluck('linea_negocio')->unique()->all())->toBe([null])
        ->and($anulada->tipo)->toBe('reversion')->and($anulada->diario)->toBe('ventas');

    // Un asiento manual va a «varios»; revertir a mano un asiento automático conserva su diario y sus líneas.
    $manual = Contabilidad::registrar([[Contabilidad::cuenta('caja_efectivo'), '100', '0'], [Contabilidad::cuenta('capital'), '0', '100']],
        now(CuentaCorriente::ZONA)->format('Y-m-d'), 'Aporte de prueba', 'manual', $this->admin);
    expect($manual->diario)->toBe('varios');
    $reversion = Contabilidad::revertir($venta, 'Prueba de reversión manual', $this->admin);
    expect($reversion->diario)->toBe('ventas')->and($reversion->lineas->pluck('linea_negocio')->unique()->all())->toBe(['venta']);
});

test('inicio: lo anterior no se asienta, no es pendiente, no figura en los libros y no se puede revertir', function () {
    $hoy = now(CuentaCorriente::ZONA);
    $categoria = GastoCategoria::firstOrFail();
    $gasto = fn (string $descripcion, string $importe, CarbonInterface $fecha) => Tesoreria::gasto(
        ['categoria_id' => $categoria->id, 'descripcion' => $descripcion, 'importe' => $importe, 'medio' => 'efectivo', 'fecha' => $fecha->format('Y-m-d\TH:i')], null, $this->admin);
    // Fondo para poder pagar en efectivo: también es anterior al inicio y tiene su asiento.
    Tesoreria::ingreso(['importe' => '5000', 'medio' => 'efectivo', 'concepto' => 'Fondo de caja', 'fecha' => $hoy->copy()->subDays(11)->format('Y-m-d\TH:i')], $this->admin);
    $gasto('Viejo con asiento', '500', $hoy->copy()->subDays(10));
    Contabilidad::sincronizar($this->admin);
    expect(Asiento::count())->toBe(2)->and(Contabilidad::fechaInicio())->toBeNull();

    $inicio = $hoy->copy()->subDays(5)->format('Y-m-d');
    $gasto('Viejo sin asiento', '700', $hoy->copy()->subDays(8));
    $gasto('Nuevo', '300', $hoy);
    $impacto = Contabilidad::impactoDeInicio($inicio);
    expect($impacto)->toMatchArray(['asientos' => 2, 'caja' => 3, 'ventas' => 0, 'entregas' => 0, 'cuenta_corriente' => 0]);

    $i = Contabilidad::fijarInicio($inicio, $this->admin, 'Prueba de inicio');
    expect($i->fecha->format('Y-m-d'))->toBe($inicio)->and(Contabilidad::fechaInicio())->toBe($inicio)
        ->and(Contabilidad::pendientesDeSincronizar())->toBe(1); // solo «Nuevo»
    expect(Contabilidad::sincronizar($this->admin))->toBe(['creados' => 1, 'en_periodo_cerrado' => 0])
        ->and(Contabilidad::pendientesDeSincronizar())->toBe(0)
        ->and(Asiento::count())->toBe(3)
        ->and(Asiento::where('descripcion', 'like', '%Viejo sin asiento%')->exists())->toBeFalse();

    // Los libros arrancan en el inicio: el asiento anterior existe, pero no figura.
    $desde = $hoy->copy()->subDays(30)->format('Y-m-d');
    $resultado = Contabilidad::resultado($desde, $hoy->format('Y-m-d'));
    expect($resultado['gastos'])->toBe('300.00')
        // El gasto en efectivo sin cuenta va a la cuenta contable de «Efectivo desconocido» (cuenta del sistema del medio).
        ->and(collect(Contabilidad::sumasYSaldos($desde, $hoy->format('Y-m-d')))->firstWhere('codigo', e0CodigoEfectivoSistema())['saldo'])->toBe('-300.00');
    $cuentaGasto = (int) $categoria->cuenta_id;
    expect(Contabilidad::mayor($cuentaGasto, $desde, $hoy->format('Y-m-d'))['anterior'])->toBe('0.00');

    // No se registran asientos anteriores al inicio ni se revierten los que ya existían.
    $caja = Contabilidad::cuenta('caja_efectivo');
    $capital = Contabilidad::cuenta('capital');
    expect(fn () => Contabilidad::registrar([[$caja, '10', '0'], [$capital, '0', '10']], $hoy->copy()->subDays(6)->format('Y-m-d'), 'Anterior al inicio', 'manual', $this->admin))
        ->toThrow(ValidationException::class);
    expect(fn () => Contabilidad::revertir(Asiento::where('numero', 1)->firstOrFail(), 'No corresponde', $this->admin))->toThrow(ValidationException::class)
        ->and(Contabilidad::registrar([[$caja, '10', '0'], [$capital, '0', '10']], $inicio, 'En el día del inicio', 'manual', $this->admin)->numero)->toBe(4);

    // Anular un gasto cuyo asiento es anterior al inicio no rompe la sincronización ni asienta nada.
    $this->actingAs($this->admin)->post(route('panel.finanzas.gastos.anular', Gasto::where('descripcion', 'Viejo con asiento')->firstOrFail()), ['motivo' => 'Cargado por error'])
        ->assertSessionHasNoErrors();
    expect(Contabilidad::sincronizar($this->admin))->toBe(['creados' => 0, 'en_periodo_cerrado' => 0])->and(Contabilidad::pendientesDeSincronizar())->toBe(0);

    // La fecha de inicio se fija una sola vez y no se modifica ni se borra.
    expect(fn () => Contabilidad::fijarInicio($hoy->format('Y-m-d'), $this->admin))->toThrow(ValidationException::class)
        ->and(fn () => ContabilidadInicio::firstOrFail()->forceFill(['fecha' => $hoy->format('Y-m-d')])->save())->toThrow(LogicException::class)
        ->and(fn () => ContabilidadInicio::firstOrFail()->delete())->toThrow(LogicException::class);
});

test('inicio: una fecha inválida no se acepta', function () {
    expect(fn () => Contabilidad::fijarInicio('2027-02-30', $this->admin))->toThrow(ValidationException::class)
        ->and(fn () => Contabilidad::fijarInicio('01/01/2027', $this->admin))->toThrow(ValidationException::class)
        ->and(ContabilidadInicio::count())->toBe(0);
});

test('controles de integridad: con todo asentado están en orden y detectan una diferencia', function () {
    e0Escenario($this->admin);
    $estados = collect(Invariantes::revisar())->pluck('estado', 'clave')->all();
    expect($estados)->toBe(['balance' => 'ok', 'reversiones' => 'ok', 'caja' => 'ok', 'proveedores' => 'ok']);

    // Una operación sin asentar no se compara (no es un error).
    Tesoreria::ingreso(['importe' => '777', 'medio' => 'efectivo', 'concepto' => 'Sin asentar'], $this->admin);
    expect(Invariantes::caja()['estado'])->toBe('omitida')->and(Invariantes::proveedores()['estado'])->toBe('omitida');
    Contabilidad::sincronizar($this->admin);
    expect(Invariantes::caja()['estado'])->toBe('ok');

    // Un asiento manual sobre la caja que no salió de un movimiento de caja descuadra el control.
    Contabilidad::registrar([[Contabilidad::cuenta('caja_efectivo'), '123', '0'], [Contabilidad::cuenta('capital'), '0', '123']],
        now(CuentaCorriente::ZONA)->format('Y-m-d'), 'Diferencia de prueba', 'manual', $this->admin);
    $caja = Invariantes::caja();
    expect($caja['estado'])->toBe('error')->and($caja['ejemplos'][0])->toContain('caja_efectivo');

    // Un asiento que no cuadra se detecta (se fuerza por fuera del modelo, que no lo permite).
    DB::table('asiento_lineas')->where('id', AsientoLinea::query()->orderBy('id')->value('id'))->update(['debe' => '0.01']);
    expect(Invariantes::balance()['estado'])->toBe('error');
});

test('los comandos de verificación y de simulación del inicio son de solo lectura', function () {
    e0Escenario($this->admin);
    $asientos = Asiento::count();
    $estado = Artisan::call('contabilidad:verificar');
    expect($estado)->toBe(0, Artisan::output());
    $this->artisan('contabilidad:inicio-simular', ['fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d')])->assertExitCode(0);
    $this->artisan('contabilidad:inicio-simular', ['fecha' => 'mañana'])->assertExitCode(1);
    expect(Asiento::count())->toBe($asientos)->and(ContabilidadInicio::count())->toBe(0);
});
