<?php

/**
 * Fase 1 (S1–S5) del simulador: la corrida opera con los módulos reales de MobilPro.
 *
 * S1 asientos contables dentro de la corrida (sincronización real, idempotente, fechas virtuales);
 * S2 compras, pagos a proveedores y gastos por Tesoreria; S3 efecto del dólar en los costos;
 * S4 temporadas, fechas comerciales y medios de pago; S5 intervenciones de precios, stock y devoluciones.
 *
 * SQLite en memoria (real y demo). La base real no cambia en ningún caso.
 */

use App\Models\ArticuloInventario;
use App\Models\Asiento;
use App\Models\CajaMovimiento;
use App\Models\CostoHistorial;
use App\Models\Dispositivo;
use App\Models\EquipoVenta;
use App\Models\Gasto;
use App\Models\Marca;
use App\Models\Proveedor;
use App\Models\ProveedorMovimiento;
use App\Models\SimulacionClienteVirtual;
use App\Models\SimulacionCorrida;
use App\Models\SimulacionEmpleado;
use App\Models\SimulacionEvento;
use App\Models\SimulacionLiquidacion;
use App\Models\SimulacionMovimiento;
use App\Models\SimulacionProgramado;
use App\Models\SimulacionReloj;
use App\Models\User;
use App\Models\Venta;
use App\Models\VentaDevolucion;
use App\Support\Demo\GeneradorDemo;
use App\Support\Demo\ModoDemo;
use App\Support\Demo\PreparadorDemo;
use App\Support\Simulacion\Clientes\ClientesVirtuales;
use App\Support\Simulacion\Clientes\DecisionesCliente;
use App\Support\Simulacion\Corridas\Corridas;
use App\Support\Simulacion\Escenarios\CatalogoEscenarios;
use App\Support\Simulacion\Escenarios\EconomiaSimulada;
use App\Support\Simulacion\Escenarios\Escenarios;
use App\Support\Simulacion\Intervenciones\Intervenciones;
use App\Support\Simulacion\Motor\PasoSimulacion;
use App\Support\Simulacion\Negocio\ContabilidadSimulada;
use App\Support\Simulacion\Personal\Empleados;
use App\Support\Simulacion\Personal\Personal;
use App\Support\Simulacion\Tiempo\RelojVirtual;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

const S15_ZONA = 'America/Argentina/Buenos_Aires';

beforeEach(function () {
    $marca = Marca::obtenerOCrear('SAMSUNG');
    foreach (['Galaxy A13', 'Galaxy A32', 'Galaxy A54 5G'] as $i => $modelo) {
        $d = Dispositivo::create(['marca_id' => $marca->id, 'modelo' => $modelo, 'clave' => Dispositivo::claveDe('SAMSUNG', $modelo)]);
        $a = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => $modelo, 'marca_id' => $marca->id, 'precio_venta' => 20000 + $i * 5000,
            'stock' => 40, 'activo' => true, 'calidad' => 'OLED']);
        DB::table('articulo_dispositivo')->insert(['articulo_inventario_id' => $a->id, 'dispositivo_id' => $d->id, 'principal' => true, 'created_at' => now(), 'updated_at' => now()]);
    }
    EquipoVenta::create(['dispositivo_id' => Dispositivo::first()->id, 'condicion' => 'usado', 'almacenamiento_gb' => 64, 'precio_venta' => 150000]);
    Proveedor::create(['nombre' => 'Proveedor Real', 'activo' => true]);
    PreparadorDemo::preparar();
    Personal::olvidar();
    Escenarios::olvidar();
    ClientesVirtuales::olvidar();
    Intervenciones::olvidar();
    config(['simulacion.fallo_prueba' => null, 'simulacion.puntos_automaticos' => false, 'simulacion.confirmacion_ms' => 0]);
});

afterEach(fn () => Escenarios::olvidar());

function s15Horario(): array
{
    $h = [];
    foreach (range(1, 7) as $d) {
        $h[(string) $d] = $d <= 5 ? ['entrada' => '09:00', 'salida' => '18:00'] : null;
    }

    return ['dias' => $h, 'descanso' => ['inicio' => null, 'minutos' => 0, 'pago' => false]];
}

function s15Empleado(array $cambios = []): SimulacionEmpleado
{
    return ModoDemo::usar(fn () => Empleados::crear(array_merge([
        'nombre' => 'Vera', 'apellido' => 'Prueba', 'rol' => 'vendedor', 'capacidades' => ['venta'],
        'especialidades' => [], 'habilidades' => ['tecnica' => 3, 'atencion' => 4, 'ventas' => 5, 'administracion' => 3, 'calidad' => 3],
        'experiencia_meses' => 36, 'autonomia' => 5, 'productividad' => 100, 'dificultad_maxima' => 5, 'max_ordenes' => 6, 'horario' => s15Horario(),
        'asistencia_pct' => 100, 'puntualidad_pct' => 100, 'permite_extra' => false, 'max_extra_min' => 0, 'objetivos' => [], 'modalidad' => 'mensual',
        'sueldo' => 1040000, 'comisiones' => [], 'bono_presentismo' => 0,
    ], $cambios)));
}

/** Lunes a viernes 09:00–18:00. 2026-12-07 es lunes. */
function s15Corrida(array $datos = []): SimulacionCorrida
{
    $semana = [];
    foreach (range(1, 5) as $d) {
        $semana[$d] = ['apertura' => '09:00', 'cierre' => '18:00'];
    }

    return ModoDemo::usar(fn () => Corridas::iniciar(Corridas::crear(array_merge([
        'nombre' => 'Fase 1', 'inicio' => '2026-12-07T09:00', 'escenario' => 'jornada', 'velocidad' => 1, 'operaciones_por_hora' => 1, 'ritmo' => 'tiempo',
        'fuera_de_horario' => false, 'calendario' => ['semana' => $semana + [6 => null, 7 => null], 'feriados' => [], 'especiales' => []],
    ], $datos))));
}

function s15Paso(int $minutos): array
{
    return ModoDemo::usar(function () use ($minutos) {
        RelojVirtual::tick($minutos * 60_000);
        SimulacionReloj::query()->update(['credito' => 0]);

        return PasoSimulacion::ejecutar(null);
    });
}

function s15Cliente(array $cambios = []): SimulacionClienteVirtual
{
    return ModoDemo::usar(fn () => ClientesVirtuales::crear(array_merge([
        'nombre' => 'Rico', 'apellido' => 'Virtual', 'edad' => 34, 'presupuesto' => 500000, 'exigencia' => 3, 'paciencia_min' => 120, 'sensibilidad_precio' => 3,
        'sensibilidad_espera' => 1, 'urgencia' => 3, 'frecuencia_dias' => 30, 'fidelidad' => 100, 'prob_regreso' => 50, 'prob_abandono' => 0,
        'preferencias' => ['interes' => 'compra', 'medio' => 'efectivo', 'producto' => 'accesorios'],
    ], $cambios)));
}

/** Conteos de la base real: la simulación nunca la toca. */
function s15HuellaReal(): array
{
    $real = DB::connection(ModoDemo::conexionReal());
    $h = [];
    foreach (['users', 'usuario_roles', 'clientes', 'ventas', 'venta_devoluciones', 'caja_movimientos', 'asientos', 'asiento_lineas', 'gastos', 'proveedor_movimientos',
        'costos_historial', 'inventario_movimientos', 'simulacion_movimientos', 'simulacion_intervenciones'] as $t) {
        $h[$t] = $real->getSchemaBuilder()->hasTable($t) ? $real->table($t)->count() : null;
    }
    $h['precios'] = $real->table('articulos_inventario')->orderBy('id')->pluck('precio_venta', 'id')->all();
    $h['stock'] = $real->table('articulos_inventario')->orderBy('id')->pluck('stock', 'id')->all();

    return $h;
}

/** Una venta hecha por una vendedora virtual a un cliente virtual, dentro de la corrida. */
function s15Venta(): Venta
{
    s15Empleado();
    $cv = s15Cliente();
    ModoDemo::usar(fn () => ClientesVirtuales::encolar($cv->fresh(), 'venta', CarbonImmutable::parse('2026-12-07 09:00', S15_ZONA)->utc(), SimulacionCorrida::activa()));
    foreach ([2, 20, 1, 20] as $m) {
        s15Paso($m);
    }

    return ModoDemo::usar(fn () => Venta::query()->where('cliente_id', $cv->fresh()->cliente_id)->firstOrFail());
}

// ================================================================== S1 + S2: venta → caja, stock y contabilidad

test('S1/S2: la venta de la corrida impacta en caja, stock y, al cerrar la jornada, en asientos con fecha virtual; sincronizar de nuevo no duplica', function () {
    s15Corrida();
    ModoDemo::usar(fn () => Personal::configurar(['activo' => true]));
    $real = s15HuellaReal();
    $stockAntes = ModoDemo::usar(fn () => (int) ArticuloInventario::query()->sum('stock'));
    $venta = s15Venta();

    ModoDemo::usar(function () use ($venta, $stockAntes) {
        $unidades = (int) DB::table('venta_detalles')->where('venta_id', $venta->id)->where('producto_tipo', 'articulo')->sum('cantidad');
        expect($unidades)->toBeGreaterThan(0)
            ->and((int) ArticuloInventario::query()->sum('stock'))->toBe($stockAntes - $unidades)
            ->and((int) -DB::table('inventario_movimientos')->where('tipo', 'venta')->sum('cantidad'))->toBe($unidades)
            ->and(CajaMovimiento::query()->where('tipo', 'cobro_venta')->where('medio', 'efectivo')->sum('importe'))->toEqual((float) $venta->getRawOriginal('total'))
            ->and(Asiento::query()->count())->toBe(0); // todavía no cerró la jornada
    });

    // Cierre de la jornada (18:00): el motor pone la contabilidad al día, con la fecha de la operación.
    $r = null;
    for ($i = 0; $i < 20 && ! ($r['contabilidad'] ?? null); $i++) {
        $r = s15Paso(60);
    }
    ModoDemo::usar(function () use ($venta, $r) {
        expect($r['contabilidad'])->toBeGreaterThanOrEqual(2);
        $a = Asiento::query()->where('origen_clave', "venta:{$venta->id}")->firstOrFail();
        expect($a->fecha->format('Y-m-d'))->toBe('2026-12-07')
            ->and(Asiento::query()->where('origen_clave', "cmv_venta:{$venta->id}")->exists() || DB::table('venta_detalles')->where('venta_id', $venta->id)->whereNull('costo_unitario')->exists())->toBeTrue()
            ->and(Asiento::query()->where('origen_clave', 'like', 'caja:%')->count())->toBeGreaterThanOrEqual(1)
            ->and(SimulacionEvento::query()->where('codigo', 'contabilidad.sincronizada')->exists())->toBeTrue();
        // Cada asiento balancea.
        foreach (Asiento::with('lineas')->get() as $x) {
            expect(round((float) $x->lineas->sum('debe'), 2))->toBe(round((float) $x->lineas->sum('haber'), 2));
        }
        $n = Asiento::query()->count();
        expect(ContabilidadSimulada::sincronizar(SimulacionCorrida::activa()->id, RelojVirtual::instante(), 'prueba')['creados'])->toBe(0)
            ->and(Asiento::query()->count())->toBe($n);
    });
    // Repetir el cierre de la corrida tampoco duplica.
    ModoDemo::usar(function () {
        $n = Asiento::query()->count();
        Corridas::cerrar(SimulacionCorrida::activa(), 'finalizada', null, 'prueba');
        expect(Asiento::query()->count())->toBe($n);
    });
    expect(s15HuellaReal())->toBe($real);
});

// ================================================================== S2 + S3: compra, costo, pago

test('S2/S3: la reposición es una compra real al proveedor (deuda, costo del ítem, stock); se paga al vencer por caja y genera sus asientos', function () {
    s15Corrida();
    $real = s15HuellaReal();
    ModoDemo::usar(function () {
        $a = ArticuloInventario::query()->orderBy('id')->firstOrFail();
        DB::table('articulo_proveedor')->insert(['articulo_inventario_id' => $a->id, 'proveedor_id' => Proveedor::query()->value('id'),
            'coste_usdt' => 10, 'preferido' => true, 'created_at' => now(), 'updated_at' => now()]);
        $stock = (int) $a->stock;
        $t = RelojVirtual::instante();
        $r = EconomiaSimulada::reponer($a->fresh(), 10, User::query()->findOrFail(PreparadorDemo::ID_ACTORES + 1), $t, SimulacionCorrida::activa());
        expect($r['pedido'])->toBeFalse();

        $compra = ProveedorMovimiento::query()->where('tipo', 'compra')->firstOrFail();
        expect((int) $a->fresh()->stock)->toBe($stock + 10)
            ->and((float) $compra->getRawOriginal('importe'))->toBe(120000.0)
            ->and($compra->comprobante_numero)->toStartWith('SIM-')
            ->and($compra->fecha->format('Y-m-d'))->toBe('2026-12-07')
            ->and((float) CostoHistorial::query()->where('item_type', 'articulo')->where('item_id', $a->id)->orderByDesc('id')->value('costo'))->toBe(12000.0)
            ->and(CostoHistorial::query()->where('origen', 'compra')->where('referencia_id', $compra->id)->exists())->toBeTrue()
            ->and(SimulacionMovimiento::query()->where('tipo', 'compra')->value('datos')['proveedor_movimiento_id'])->toBe($compra->id)
            ->and(SimulacionProgramado::query()->where('tipo', 'proveedor_pago')->where('estado', 'pendiente')->count())->toBe(1)
            ->and(CajaMovimiento::query()->where('tipo', 'pago_proveedor')->count())->toBe(0);

        // A los 7 días virtuales (plazo por defecto) se paga, una sola vez.
        RelojVirtual::avanzar('dias', 8);
        expect(CajaMovimiento::query()->where('tipo', 'pago_proveedor')->count())->toBe(1)
            ->and((float) CajaMovimiento::query()->where('tipo', 'pago_proveedor')->value('importe'))->toBe(120000.0)
            ->and(ProveedorMovimiento::query()->where('tipo', 'pago')->count())->toBe(1)
            ->and(SimulacionEvento::query()->where('codigo', 'economia.pago_proveedor')->count())->toBe(1);
        RelojVirtual::avanzar('dias', 1);
        expect(ProveedorMovimiento::query()->where('tipo', 'pago')->count())->toBe(1);

        ContabilidadSimulada::sincronizar(SimulacionCorrida::activa()->id, RelojVirtual::instante(), 'prueba');
        $pago = CajaMovimiento::query()->where('tipo', 'pago_proveedor')->firstOrFail();
        expect(Asiento::query()->where('origen_clave', "proveedor:{$compra->id}")->exists())->toBeTrue()
            ->and(Asiento::query()->where('origen_clave', "caja:{$pago->id}")->exists())->toBeTrue();
    });
    expect(s15HuellaReal())->toBe($real);
});

test('S3: el dólar del escenario cambia el costo de reposición (con y sin costo de proveedor) y la ganancia de una venta posterior', function () {
    s15Corrida();
    ModoDemo::usar(function () {
        $con = ArticuloInventario::query()->orderBy('id')->firstOrFail();
        $sin = ArticuloInventario::query()->orderByDesc('id')->firstOrFail();
        DB::table('articulo_proveedor')->insert(['articulo_inventario_id' => $con->id, 'proveedor_id' => Proveedor::query()->value('id'),
            'coste_usdt' => 10, 'preferido' => true, 'created_at' => now(), 'updated_at' => now()]);
        $dolar = CatalogoEscenarios::combinar([CatalogoEscenarios::efecto('tipo_cambio', 3)]);
        expect(EconomiaSimulada::costoUnitario($con, CatalogoEscenarios::NEUTROS))->toBe([12000.0, false])
            ->and(EconomiaSimulada::costoUnitario($con, $dolar))->toBe([14520.0, false])
            // Sin costo cargado se estima sobre el precio; dolarizado, también sigue al dólar.
            ->and(EconomiaSimulada::costoUnitario($sin, CatalogoEscenarios::NEUTROS))->toBe([16500.0, true])
            ->and(EconomiaSimulada::costoUnitario($sin, $dolar)[0])->toEqualWithDelta(16500 * 1.21, 0.01);
        Personal::configurar(['config' => ['costo_dolarizado' => false]]);
        expect(EconomiaSimulada::costoUnitario($sin, $dolar))->toBe([16500.0, true]);
        Personal::configurar(['config' => ['costo_dolarizado' => true]]);

        // Con el dólar arriba, la compra queda con el costo nuevo y es el que toman las operaciones siguientes.
        Escenarios::crear(['nombre' => 'Dólar', 'condiciones' => [['tipo' => 'tipo_cambio', 'intensidad' => 3]], 'prioridad' => 10, 'activo' => true]);
        EconomiaSimulada::reponer($con->fresh(), 5, User::query()->findOrFail(PreparadorDemo::ID_ACTORES + 1), RelojVirtual::instante(), SimulacionCorrida::activa());
        expect((float) CostoHistorial::query()->where('item_type', 'articulo')->where('item_id', $con->id)->orderByDesc('id')->value('costo'))->toBe(14520.0)
            ->and((float) ProveedorMovimiento::query()->where('tipo', 'compra')->value('importe'))->toBe(5 * 14520.0);
    });
});

// ================================================================== S2: gastos y sueldos

test('S2: gastos fijos, del escenario y sueldos se registran como gastos reales (caja y categoría) sin duplicar; la contabilidad los toma', function () {
    $c = s15Corrida();
    $real = s15HuellaReal();
    ModoDemo::usar(function () {
        Personal::configurar(['activo' => true, 'config' => ['gasto_fijo_diario' => 5000]]);
        Escenarios::crear(['nombre' => 'Gastos', 'condiciones' => [['tipo' => 'aumento_gastos', 'intensidad' => 2]], 'prioridad' => 10, 'activo' => true]);
    });
    s15Empleado(['nombre' => 'Sol']);
    ModoDemo::usar(function () use ($c) {
        $desde = RelojVirtual::instante();
        RelojVirtual::avanzar('dias', 2);
        EconomiaSimulada::gastosHasta($desde, RelojVirtual::instante(), $c->fresh(), RelojVirtual::calendario($c->fresh()));
        $fijos = Gasto::query()->whereHas('categoria', fn ($q) => $q->where('nombre', 'Alquiler'))->get();
        $esc = Gasto::query()->whereHas('categoria', fn ($q) => $q->where('nombre', 'Otros gastos'))->get();
        expect($fijos->count())->toBeGreaterThanOrEqual(2)->and((float) $fijos->first()->getRawOriginal('importe'))->toBe(5000.0)
            ->and($esc->count())->toBe($fijos->count())->and((float) $esc->first()->getRawOriginal('importe'))->toBe(30000.0)
            ->and(CajaMovimiento::query()->where('tipo', 'gasto')->count())->toBe($fijos->count() * 2)
            ->and(Gasto::query()->whereNull('caja_movimiento_id')->count())->toBe(0);
        // Volver a procesar el mismo tramo no agrega nada.
        $n = Gasto::query()->count();
        EconomiaSimulada::gastosHasta($desde, RelojVirtual::instante(), $c->fresh(), RelojVirtual::calendario($c->fresh()));
        expect(Gasto::query()->count())->toBe($n);

        // Sueldo: al cerrar el mes virtual, la liquidación es un gasto real de «Sueldos y cargas».
        RelojVirtual::avanzar('dias', 28);
        $l = SimulacionLiquidacion::query()->firstOrFail();
        $g = Gasto::query()->find($l->detalle['gasto_id'] ?? 0);
        expect($g)->not->toBeNull()->and($g->categoria->nombre)->toBe('Sueldos y cargas')
            ->and((float) $g->getRawOriginal('importe'))->toBe((float) $l->getRawOriginal('total'))
            ->and($g->fecha->format('Y-m-d'))->toBe('2026-12-31');

        ContabilidadSimulada::sincronizar($c->id, RelojVirtual::instante(), 'prueba');
        $g = Gasto::query()->orderBy('id')->firstOrFail();
        $asiento = Asiento::query()->with('lineas')->where('origen_clave', "caja:{$g->caja_movimiento_id}")->firstOrFail();
        expect($asiento->lineas->pluck('cuenta_id')->all())->toContain((int) $g->categoria->cuenta_id);
    });
    expect(s15HuellaReal())->toBe($real);
});

// ================================================================== S4: temporadas y escenarios

test('S4: temporadas y fechas comerciales cambian llegadas, conversión y regalos; medios de pago orientan el cobro; validación y combinación', function () {
    s15Corrida();
    ModoDemo::usar(function () {
        foreach (['navidad', 'dia_madre', 'dia_padre', 'vuelta_clases', 'vacaciones'] as $k) {
            expect(CatalogoEscenarios::CONDICIONES)->toHaveKey($k);
        }
        $nav = CatalogoEscenarios::combinar([CatalogoEscenarios::efecto('navidad', 5)]);
        $vac = CatalogoEscenarios::combinar([CatalogoEscenarios::efecto('vacaciones', 5)]);
        expect($nav['llegadas'])->toBeGreaterThan(1.0)->and($nav['regalos_pct'])->toBe(60)
            ->and($vac['llegadas'])->toBeLessThan(1.0)
            ->and(CatalogoEscenarios::NEUTROS['regalos_pct'])->toBe(0)->and(CatalogoEscenarios::NEUTROS['medio_preferido'])->toBeNull();

        $e = Escenarios::crear(['nombre' => 'Navidad con tarjeta', 'condiciones' => [['tipo' => 'navidad', 'intensidad' => 4], ['tipo' => 'medios_pago', 'intensidad' => 5, 'opcion' => 'tarjeta']],
            'prioridad' => 10, 'activo' => true]);
        $f = Escenarios::factores(RelojVirtual::instante());
        expect($f['medio_preferido'])->toBe('tarjeta')->and($f['medio_pct'])->toBe(75)->and($f['regalos_pct'])->toBe(48);
        expect(fn () => Escenarios::crear(['nombre' => 'Mal', 'condiciones' => [['tipo' => 'medios_pago', 'intensidad' => 2, 'opcion' => 'cheque']], 'prioridad' => 1]))
            ->toThrow(ValidationException::class);

        // Con el medio preferido del escenario, la mayoría paga con tarjeta; sin escenario, siempre su preferencia («cualquiera» → mezcla base).
        $cv = new SimulacionClienteVirtual(['preferencias' => ['interes' => 'compra', 'medio' => 'cualquiera', 'producto' => 'cualquiera'], 'presupuesto' => '100000.00']);
        $tarjeta = 0;
        for ($s = 1; $s <= 60; $s++) {
            $tarjeta += DecisionesCliente::medioPago($cv, $f, new GeneradorDemo($s))[0] === 'tarjeta' ? 1 : 0;
        }
        $base = 0;
        for ($s = 1; $s <= 60; $s++) {
            $base += DecisionesCliente::medioPago($cv, CatalogoEscenarios::NEUTROS, new GeneradorDemo($s))[0] === 'tarjeta' ? 1 : 0;
        }
        expect($tarjeta)->toBeGreaterThan($base);
        Escenarios::cambiarEstado($e->fresh(), false);
    });
});

// ================================================================== S5: intervenciones

test('S5: intervenciones de precio, stock y devolución usan los servicios reales, quedan auditadas y no se duplican', function () {
    s15Corrida();
    ModoDemo::usar(fn () => Personal::configurar(['activo' => true]));
    $real = s15HuellaReal();
    $venta = s15Venta();

    ModoDemo::usar(function () use ($venta) {
        $a = ArticuloInventario::query()->orderBy('id')->firstOrFail();
        $precio = (float) $a->getRawOriginal('precio_venta');

        // Precio de un artículo y de todos.
        $r = Intervenciones::registrar(['tipo' => 'precios', 'parametros' => ['alcance' => 'articulo', 'articulo_id' => $a->id, 'porcentaje' => 10], 'cuando' => 'ahora']);
        expect($r['intervencion']->fresh()->estado)->toBe('ejecutada')->and((float) $a->fresh()->getRawOriginal('precio_venta'))->toBe(round($precio * 1.1));
        $todos = ArticuloInventario::query()->where('activo', true)->pluck('precio_venta', 'id');
        Intervenciones::registrar(['tipo' => 'precios', 'parametros' => ['alcance' => 'todos', 'porcentaje' => -10], 'cuando' => 'ahora']);
        foreach ($todos as $id => $p) {
            expect((float) ArticuloInventario::query()->find($id)->getRawOriginal('precio_venta'))->toBe(max(1.0, round((float) $p * 0.9)));
        }
        expect(fn () => Intervenciones::registrar(['tipo' => 'precios', 'parametros' => ['alcance' => 'articulo', 'porcentaje' => 10], 'cuando' => 'ahora']))
            ->toThrow(ValidationException::class);

        // Stock: ajuste manual con su movimiento; no deja stock negativo.
        $stock = (int) $a->fresh()->stock;
        Intervenciones::registrar(['tipo' => 'stock', 'parametros' => ['articulo_id' => $a->id, 'cantidad' => -3, 'motivo' => 'rotura'], 'cuando' => 'ahora']);
        expect((int) $a->fresh()->stock)->toBe($stock - 3)
            ->and(DB::table('inventario_movimientos')->where('tipo', 'ajuste_manual')->where('observaciones', 'like', '%rotura%')->exists())->toBeTrue();
        $r = Intervenciones::registrar(['tipo' => 'stock', 'parametros' => ['articulo_id' => $a->id, 'cantidad' => -500], 'cuando' => 'ahora']);
        expect($r['intervencion']->fresh()->estado)->toBe('fallida')->and((int) $a->fresh()->stock)->toBe($stock - 3);

        // Devolución de la última venta: el producto vuelve al stock y el dinero sale por caja (venta del cliente virtual: saldo).
        $detalle = DB::table('venta_detalles')->where('venta_id', $venta->id)->orderBy('id')->first();
        $r = Intervenciones::registrar(['tipo' => 'devolucion', 'parametros' => ['venta_id' => $venta->id, 'motivo' => 'No le gustó', 'destino' => 'stock'], 'cuando' => 'ahora']);
        $i = $r['intervencion']->fresh();
        expect($i->estado)->toBe('ejecutada')->and(VentaDevolucion::query()->count())->toBe(1)
            ->and(VentaDevolucion::query()->value('token'))->toBe('sim-intervencion-'.$i->id)
            ->and((int) DB::table('venta_detalles')->where('id', $detalle->id)->value('cantidad_devuelta'))->toBe(1)
            ->and($i->efecto['devolucion_id'])->toBe(VentaDevolucion::query()->value('id'));
        expect(fn () => Intervenciones::registrar(['tipo' => 'devolucion', 'parametros' => ['venta_id' => 999999, 'motivo' => 'x y z'], 'cuando' => 'ahora']))
            ->toThrow(ValidationException::class);

        ContabilidadSimulada::sincronizar(SimulacionCorrida::activa()->id, RelojVirtual::instante(), 'prueba');
        expect(Asiento::query()->where('origen_clave', 'venta_devolucion:'.VentaDevolucion::query()->value('id'))->exists())->toBeTrue();
    });
    expect(s15HuellaReal())->toBe($real);
});
