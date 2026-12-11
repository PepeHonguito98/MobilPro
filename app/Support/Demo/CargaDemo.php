<?php

namespace App\Support\Demo;

use App\Models\ArticuloInventario;
use App\Models\Cliente;
use App\Models\EquipoVenta;
use App\Models\InventarioMovimiento;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Models\Venta;
use App\Support\Actividad\RegistroActividad;
use App\Support\Avatar\Papelera;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Inventario\Stock;
use App\Support\Ordenes\Cotizaciones;
use App\Support\Ordenes\FlujoAutomatico;
use App\Support\Ordenes\FlujoOrden;
use App\Support\Ordenes\RegistroOrden;
use App\Support\Ordenes\TallerOrden;
use App\Support\Ventas\RegistroVentas;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Carga de demostración de la etapa 13 (base "demo"): 100 clientes, 20 órdenes y 20
 * ventas, relacionados entre sí.
 *
 * - Exige la conexión demo: nunca escribe en la base real.
 * - Idempotente: cada registro tiene una clave estable en datos_demo de la base demo
 *   ("e13-cliente-001", "e13-orden-07", "e13-venta-12"); lo ya creado no se repite.
 * - Todo pasa por los servicios de la aplicación: numeración OR-F / OR-M / VT (con contadores propios de la base demo),
 *   historial, cotizaciones, cuenta corriente y stock (de la copia demo).
 * - Clientes 1 a 20: tienen órdenes. Clientes 1 a 10 y 21 a 27: tienen compras. Así
 *   una parte tiene las dos actividades.
 */
final class CargaDemo
{
    public const CLIENTES = 100;

    /** [estado final, días desde el ingreso, días de atraso (o null), plantilla de trabajo]. */
    public const ORDENES = [
        ['recibido', 0, null, 'Cambio de módulo / pantalla'],
        ['recibido', 0, null, 'Reparación de pin de carga'],
        ['pendiente_diagnostico', 1, null, 'Daño por humedad'],
        ['en_diagnostico', 2, null, 'Problema de software'],
        ['en_diagnostico', 3, 1, 'Reparación de audio'],
        ['esperando_aprobacion', 3, null, 'Cambio de módulo / pantalla'],
        ['esperando_aprobacion', 4, null, 'Cambio de batería'],
        ['esperando_aprobacion', 6, 2, 'Reparación de cámaras'],
        ['esperando_repuesto', 5, null, 'Cambio de módulo / pantalla'],
        ['pendiente_reparacion', 4, null, 'Reparación de botones'],
        ['en_reparacion', 5, null, 'Cambio de módulo / pantalla'],
        ['en_reparacion', 7, 1, 'Problema de señal o conectividad'],
        ['en_control_calidad', 6, null, 'Cambio de batería'],
        ['listo_para_retirar', 8, null, 'Cambio de módulo / pantalla'],
        ['listo_para_retirar', 9, null, 'Reparación de pin de carga'],
        ['listo_para_retirar', 10, null, 'Mantenimiento'],
        ['entregado', 15, null, 'Cambio de módulo / pantalla'],
        ['entregado', 20, null, 'Cambio de batería'],
        ['sin_reparacion', 12, null, 'Daño por humedad'],
        ['cancelado', 14, null, 'Reparación de cámaras'],
    ];

    /** Clientes de las ventas (null = consumidor final). */
    public const CLIENTES_VENTAS = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 21, 22, 23, 24, 25, 26, 27, null, null, null];

    /** @return array{clientes: int, ordenes: int, ventas: int, omitidas: string[]} */
    public static function cargar(?callable $informar = null): array
    {
        GeneradorDemo::exigirDemo();

        // Es el estado inicial de la demo: no se registra como actividad (etapa 14).
        return RegistroActividad::sinRegistro(fn () => self::cargarDatos($informar));
    }

    private static function cargarDatos(?callable $informar): array
    {
        $informar ??= fn () => null;
        $azar = new GeneradorDemo(2026);
        $resultado = ['clientes' => 0, 'ordenes' => 0, 'ventas' => 0, 'omitidas' => []];

        $recepcion = User::findOrFail(1_000_005);
        $tecnicos = [User::findOrFail(1_000_002), User::findOrFail(1_000_003)];
        $vendedor = User::findOrFail(1_000_004);

        // 1. Clientes.
        $clientes = [];
        foreach (range(1, self::CLIENTES) as $n) {
            $ref = sprintf('e13-cliente-%03d', $n);
            $c = self::existente('cliente', $ref, fn ($id) => Cliente::withTrashed()->find($id));
            if ($c === null) {
                $c = GeneradorDemo::crearCliente($n);
                self::registrar('cliente', $ref, $c->id);
                $resultado['clientes']++;
            }
            $clientes[$n] = $c;
        }
        $informar("Clientes: {$resultado['clientes']} nuevos.");

        // 2. Stock de demostración para los equipos comerciales (en la copia: los reales siguen sin cargar).
        if (! self::existente('stock', 'e13-stock-equipos', fn () => true)) {
            DB::transaction(function () use ($recepcion) {
                foreach (EquipoVenta::query()->whereNull('stock')->whereNotNull('precio_venta')->orderBy('id')->get() as $i => $e) {
                    $cantidad = 1 + $i % 3;
                    DB::table('equipos_venta')->where('id', $e->id)->update(['stock' => $cantidad]);
                    InventarioMovimiento::create([
                        'inventariable_type' => 'equipo', 'inventariable_id' => $e->id, 'tipo' => 'ajuste_manual', 'cantidad' => $cantidad,
                        'stock_anterior' => null, 'stock_posterior' => $cantidad, 'user_id' => $recepcion->id,
                        'observaciones' => 'Stock inicial de demostración',
                    ]);
                }
                self::registrar('stock', 'e13-stock-equipos', 0);
            });
        }

        // 3. Órdenes.
        foreach (self::ORDENES as $i => [$estado, $dias, $atraso, $plantilla]) {
            $ref = sprintf('e13-orden-%02d', $i + 1);
            if (self::existente('orden', $ref, fn ($id) => OrdenReparacion::withoutGlobalScope(Papelera::ALCANCE)->find($id))) {
                continue;
            }
            $dispositivo = $azar->dispositivoConModulos();
            if ($dispositivo === null) {
                $resultado['omitidas'][] = "{$ref}: no hay modelos en el catálogo demo";

                continue;
            }
            DB::transaction(function () use ($ref, $clientes, $i, $estado, $dias, $atraso, $plantilla, $dispositivo, $recepcion, $tecnicos, $azar) {
                $orden = self::crearOrden($clientes[$i + 1], $dispositivo->id, $estado, $dias, $atraso, $plantilla, $recepcion, $tecnicos[$i % 2], $azar);
                self::registrar('orden', $ref, $orden->id);
            });
            $resultado['ordenes']++;
        }
        $informar("Órdenes: {$resultado['ordenes']} nuevas.");

        // 4. Ventas (descuentan stock de la copia demo).
        foreach (self::CLIENTES_VENTAS as $i => $nCliente) {
            $ref = sprintf('e13-venta-%02d', $i + 1);
            if (self::existente('venta', $ref, fn ($id) => Venta::withoutGlobalScope(Papelera::ALCANCE)->find($id))) {
                continue;
            }
            $venta = self::crearVenta($nCliente ? $clientes[$nCliente] : null, $i, $vendedor, $azar);
            if ($venta === null) {
                $resultado['omitidas'][] = "{$ref}: no hay productos con stock en la copia demo";

                continue;
            }
            self::registrar('venta', $ref, $venta->id);
            $resultado['ventas']++;
        }
        $informar("Ventas: {$resultado['ventas']} nuevas.");

        return $resultado;
    }

    private static function crearOrden(Cliente $cliente, int $dispositivoId, string $estado, int $dias, ?int $atraso, string $plantilla,
        User $recepcion, User $tecnico, GeneradorDemo $azar): OrdenReparacion
    {
        $ahora = Carbon::now(CuentaCorriente::ZONA);
        $datos = GeneradorDemo::TRABAJOS[$plantilla];
        $falla = $azar->elegir($datos['fallas']);
        $tipo = GeneradorDemo::tipoTrabajo($plantilla);
        $orden = RegistroOrden::crear([
            'cliente_id' => $cliente->id,
            // Correcciones funcionales: la categoría es la de la ficha del cliente (RegistroOrden la aplica).
            'dispositivo_id' => $dispositivoId,
            'como_se_dano' => $azar->elegir(FlujoAutomatico::COMO_SE_DANO),
            'tipo_dispositivo' => 'celular',
            'color' => $azar->elegir(GeneradorDemo::COLORES),
            'estado_encendido' => str_contains($falla, 'no enciende') ? 'no_enciende' : 'enciende',
            'desbloqueo' => $azar->elegir(['sin_bloqueo', 'no_informado']),
            'fecha_ingreso' => $ahora->copy()->subDays($dias)->setTime(9 + $dias % 9, 10 + $dias % 40)->format('Y-m-d H:i:s'),
            'falla_declarada' => $falla,
            'fecha_estimada' => $atraso !== null ? $ahora->copy()->subDays($atraso)->format('Y-m-d') : $ahora->copy()->addDays(2 + $dias % 3)->format('Y-m-d'),
            'medio_comunicacion' => $azar->elegir(['whatsapp', 'telefono']),
            'checklist' => [
                ['item' => 'enciende', 'resultado' => str_contains($falla, 'no enciende') ? 'falla' : 'funciona'],
                ['item' => 'pantalla', 'resultado' => $plantilla === 'Cambio de módulo / pantalla' ? 'falla' : 'funciona'],
            ],
            'accesorios' => $dias % 3 === 0 ? [['nombre' => 'Funda', 'cantidad' => 1]] : [],
            'observaciones_recepcion' => 'Orden de demostración.',
            'tipos_trabajo' => $tipo ? [$tipo->id] : [],
            'tecnico_id' => $estado === 'recibido' ? null : $tecnico->id,
        ], $recepcion);

        $pasar = fn (string $nuevo, ?string $obs = null) => $orden->fresh()->estado === $nuevo ? null : FlujoOrden::cambiar($orden->fresh(), $nuevo, $obs, $tecnico);
        $diagnosticar = fn () => TallerOrden::diagnosticar($orden->fresh(), ['diagnostico' => $datos['diagnostico'], 'procedimiento' => 'Según diagnóstico.'], $tecnico);
        $cotizar = function (bool $aprobar) use ($orden, $datos, $tecnico, $recepcion, $plantilla) {
            $modulo = $datos['repuesto'] ? GeneradorDemo::moduloPara($orden->dispositivo_id) : null;
            $lineas = [['tipo' => 'mano_obra', 'descripcion' => 'Mano de obra', 'cantidad' => '1.00', 'precio_unitario' => $datos['mano_obra']]];
            $precio = $modulo?->getRawOriginal('precio_venta') !== null ? Dinero::normalizar($modulo->getRawOriginal('precio_venta')) : $datos['precio_repuesto'];
            if (Dinero::esPositivo($precio)) {
                $lineas[] = ['tipo' => 'repuesto', 'descripcion' => $modulo ? Stock::nombre($modulo) : "Repuesto ({$plantilla})", 'cantidad' => '1.00', 'precio_unitario' => $precio];
            }
            $c = Cotizaciones::guardarBorrador($orden->fresh(), null, ['lineas' => $lineas, 'descuento' => '0.00', 'sena' => '0.00',
                'fecha' => Carbon::now(CuentaCorriente::ZONA)->format('Y-m-d')], $tecnico);
            FlujoAutomatico::verificarEquipo($orden, $tecnico); // correcciones funcionales: requisito para cotizar
            Cotizaciones::marcar($c, 'pendiente');
            if ($aprobar) {
                Cotizaciones::decidir($c->fresh(), ['decision' => 'aprobada', 'fecha' => Carbon::now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i'), 'medio' => 'whatsapp'], $recepcion);
            }

            return $c->fresh();
        };
        $usarModulo = function () use ($orden, $datos, $tecnico) {
            $modulo = $datos['repuesto'] ? GeneradorDemo::moduloPara($orden->dispositivo_id) : null;
            if ($modulo) {
                TallerOrden::usarRepuesto($orden->fresh(), ['articulo_inventario_id' => $modulo->id, 'cantidad' => 1], $tecnico);
            }
        };

        switch ($estado) {
            case 'recibido':
                break;
            case 'pendiente_diagnostico':
                $pasar('pendiente_diagnostico');
                break;
            case 'en_diagnostico':
                $pasar('en_diagnostico');
                break;
            case 'esperando_aprobacion':
                $pasar('en_diagnostico');
                $diagnosticar();
                $cotizar(false);
                $pasar('esperando_aprobacion', 'Cotización enviada por WhatsApp');
                break;
            case 'cancelado':
                $pasar('en_diagnostico');
                $diagnosticar();
                $pasar('cancelado', 'El cliente retiró el pedido antes de cotizar');
                break;
            case 'sin_reparacion':
                $pasar('en_diagnostico');
                $diagnosticar();
                $c = $cotizar(false);
                $pasar('esperando_aprobacion');
                Cotizaciones::decidir($c, ['decision' => 'rechazada', 'fecha' => Carbon::now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i'), 'medio' => 'telefono'], $recepcion);
                $pasar('sin_reparacion', 'El cliente no aceptó el presupuesto');
                break;
            default:
                $pasar('en_diagnostico');
                $diagnosticar();
                $cotizar(true);
                if ($estado === 'esperando_repuesto') {
                    $pasar('esperando_repuesto', 'Se pidió el repuesto al proveedor');
                    break;
                }
                if ($estado === 'pendiente_reparacion') {
                    $pasar('pendiente_reparacion');
                    break;
                }
                $pasar('en_reparacion');
                // Seña en algunas órdenes aprobadas (pago real dentro de la base demo).
                if (in_array($estado, ['en_reparacion', 'listo_para_retirar'], true) && $dias % 2 === 1) {
                    TallerOrden::registrarPago($orden->fresh(), '10000.00', 'efectivo', $recepcion);
                }
                if ($estado === 'en_reparacion') {
                    $usarModulo();
                    break;
                }
                $usarModulo();
                TallerOrden::guardarReparacion($orden->fresh(), ['reparacion_trabajo' => 'Trabajo realizado: '.mb_strtolower($plantilla).'.', 'reparacion_fin' => now()]);
                $pasar('en_control_calidad');
                if ($estado === 'en_control_calidad') {
                    break;
                }
                FlujoAutomatico::controlAprobado($orden, $tecnico); // correcciones funcionales: checklist
                $pasar('listo_para_retirar');
                if ($estado === 'entregado') {
                    $pendiente = CuentaCorriente::totalesDeOrigen($orden)['pendiente'];
                    TallerOrden::entregar($orden->fresh(), [
                        'retirado_por' => $cliente->nombreCompleto(), 'estado_final' => 'Funciona correctamente.',
                        'pago_importe' => Dinero::esPositivo($pendiente) ? $pendiente : null, 'pago_medio' => 'transferencia',
                        'garantia_dias' => 30, 'garantia_alcance' => 'Sobre el trabajo realizado.', 'conformidad' => true,
                    ], $recepcion);
                }
        }

        return $orden->fresh();
    }

    private static function crearVenta(?Cliente $cliente, int $i, User $vendedor, GeneradorDemo $azar): ?Venta
    {
        $articulos = ArticuloInventario::query()->where('activo', true)->where('stock', '>', 1)->where('precio_venta', '>', 0)->orderBy('id')->limit(150)->get();
        if ($articulos->isEmpty()) {
            return null;
        }
        $lineas = [];
        foreach (range(1, 1 + $i % 2) as $_) {
            $a = $azar->elegir($articulos->all());
            $lineas['a'.$a->id] = ['tipo' => 'articulo', 'id' => $a->id, 'cantidad' => 1, 'precio' => $a->getRawOriginal('precio_venta')];
        }
        if ($i % 5 === 0 && ($equipo = EquipoVenta::query()->where('stock', '>', 0)->whereNotNull('precio_venta')->orderBy('id')->skip(intdiv($i, 5))->first())) {
            $lineas['e'.$equipo->id] = ['tipo' => 'equipo', 'id' => $equipo->id, 'cantidad' => 1, 'precio' => $equipo->getRawOriginal('precio_venta')];
        }
        $total = collect($lineas)->reduce(fn ($s, $l) => Dinero::sumar($s, Dinero::normalizar($l['precio'])), '0.00');
        // Ventas a crédito: algunos clientes pagan la mitad y el resto queda en su cuenta.
        $credito = $cliente !== null && $i % 4 === 1;
        $pagos = $credito
            ? [['medio' => 'efectivo', 'importe' => Dinero::normalizar(bcdiv($total, '2', 0))]]
            : ($i % 3 === 0 && Dinero::comparar($total, '20000.00') > 0
                ? [['medio' => 'efectivo', 'importe' => '10000.00'], ['medio' => 'transferencia', 'importe' => Dinero::restar($total, '10000.00')]]
                : [['medio' => $azar->elegir(['efectivo', 'transferencia', 'tarjeta']), 'importe' => $total]]);

        $venta = RegistroVentas::confirmar([
            'cliente_id' => $cliente?->id,
            'lineas' => collect($lineas)->map(fn ($l) => ['tipo' => $l['tipo'], 'id' => $l['id'], 'cantidad' => 1])->values()->all(),
            'pagos' => $pagos,
            'observaciones' => 'Venta de demostración.',
        ], $vendedor);
        // Fechas repartidas en las últimas semanas (la fecha de la venta no es un dato contable inmutable).
        $venta->update(['fecha' => Carbon::now(CuentaCorriente::ZONA)->subDays(20 - $i)->setTime(10 + $i % 8, 5 * ($i % 12))]);

        return $venta;
    }

    /** Registro de una carga anterior (o null si no existe o se borró a mano). */
    private static function existente(string $tipo, string $ref, callable $buscar): mixed
    {
        $id = DB::table('datos_demo')->where('tipo', $tipo)->where('ref', $ref)->value('registro_id');
        if ($id === null) {
            return null;
        }
        $registro = $buscar($id);
        if ($registro === null) {
            DB::table('datos_demo')->where('tipo', $tipo)->where('ref', $ref)->delete();
        }

        return $registro;
    }

    private static function registrar(string $tipo, string $ref, int $id): void
    {
        DB::table('datos_demo')->insert(['tipo' => $tipo, 'ref' => $ref, 'registro_id' => $id, 'created_at' => now(), 'updated_at' => now()]);
    }
}
