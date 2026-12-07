<?php

namespace App\Support\Ordenes;

use App\Models\ArticuloInventario;
use App\Models\OrdenReparacion;
use App\Models\OrdenRepuesto;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Finanzas\Caja;
use App\Support\Finanzas\Costos;
use App\Support\Inventario\Stock;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Trabajo del taller sobre una orden: diagnóstico, reparación, repuestos (con stock),
 * control de calidad, fotos, pagos y entrega.
 */
final class TallerOrden
{
    /** Estados en los que se pueden registrar repuestos usados. */
    private const ESTADOS_REPUESTOS = ['en_diagnostico', 'esperando_repuesto', 'pendiente_reparacion', 'en_reparacion', 'en_control_calidad'];

    /** Nueva versión del diagnóstico. La falla declarada por el cliente no se toca. */
    public static function diagnosticar(OrdenReparacion $orden, array $datos, User $usuario): void
    {
        self::abierta($orden, 'diagnostico');
        // Etapa 17A: si se indica otro autor, tiene que ser un técnico activo.
        $autor = isset($datos['tecnico_id']) ? Tecnicos::exigirTecnico((int) $datos['tecnico_id']) : $usuario;
        $orden->diagnosticos()->create($datos + ['tecnico_id' => $autor->id]);
        // La orden sin técnico queda asignada a quien diagnostica solo si es técnico.
        Tecnicos::asignarSiCorresponde($orden, $autor);
    }

    public static function guardarReparacion(OrdenReparacion $orden, array $datos): void
    {
        self::abierta($orden, 'reparacion_trabajo');
        $orden->update($datos);
    }

    /**
     * Repuesto usado. Del inventario: se descuenta el stock en este momento (una sola vez,
     * con su movimiento asociado a este repuesto). Libre: solo queda registrado.
     */
    public static function usarRepuesto(OrdenReparacion $orden, array $datos, User $usuario): OrdenRepuesto
    {
        if (! in_array($orden->estado, self::ESTADOS_REPUESTOS, true)) {
            throw ValidationException::withMessages(['articulo_inventario_id' => 'Los repuestos se registran durante el diagnóstico o la reparación.']);
        }

        return DB::transaction(function () use ($orden, $datos, $usuario) {
            $articulo = isset($datos['articulo_inventario_id']) ? ArticuloInventario::findOrFail($datos['articulo_inventario_id']) : null;
            $repuesto = $orden->repuestos()->create([
                'articulo_inventario_id' => $articulo?->id,
                'descripcion' => $articulo ? Stock::nombre($articulo) : $datos['descripcion'],
                'cantidad' => $datos['cantidad'],
                'precio_unitario' => $articulo?->getRawOriginal('precio_venta'),
                // Etapa 19C: costo de ese momento (null si no tiene costo registrado).
                'costo_unitario' => $articulo ? Costos::actual('articulo', $articulo->id) : null,
                'estado' => 'usado',
                'user_id' => $usuario->id,
            ]);
            if ($articulo) {
                Stock::mover($articulo, -$datos['cantidad'], 'uso_reparacion', $repuesto, $usuario, "Orden {$orden->numero}", 'articulo_inventario_id');
            }

            return $repuesto;
        });
    }

    /** Repuesto no utilizado que vuelve: se reintegra el stock con un movimiento inverso (una sola vez). */
    public static function devolverRepuesto(OrdenRepuesto $repuesto, string $motivo, User $usuario): void
    {
        DB::transaction(function () use ($repuesto, $motivo, $usuario) {
            $repuesto = OrdenRepuesto::query()->with('orden')->lockForUpdate()->findOrFail($repuesto->id);
            if ($repuesto->estado !== 'usado') {
                throw ValidationException::withMessages(['motivo' => 'Este repuesto ya fue devuelto.']);
            }
            $repuesto->update(['estado' => 'devuelto', 'devuelto_por' => $usuario->id, 'devuelto_at' => now(), 'motivo_devolucion' => $motivo]);
            if ($repuesto->articulo_inventario_id) {
                Stock::mover(ArticuloInventario::findOrFail($repuesto->articulo_inventario_id), $repuesto->cantidad, 'devolucion_reparacion', $repuesto, $usuario,
                    "Orden {$repuesto->orden->numero}: {$motivo}", 'motivo');
            }
        });
    }

    /** Pruebas del control de calidad (solo con la orden en control de calidad). */
    public static function registrarPruebas(OrdenReparacion $orden, array $pruebas, User $usuario): void
    {
        if ($orden->estado !== 'en_control_calidad') {
            throw ValidationException::withMessages(['pruebas' => 'Pasá la orden a «En control de calidad» para registrar pruebas.']);
        }
        $ahora = now();
        $ronda = $orden->historial()->where('estado_nuevo', 'en_control_calidad')->max('id');
        foreach ($pruebas as $p) {
            $orden->pruebas()->create($p + ['user_id' => $usuario->id, 'fecha' => $ahora, 'historial_id' => $ronda]);
        }
    }

    /** Fotos en el disco privado: solo se ven a través de la aplicación con sesión iniciada. */
    public static function adjuntar(OrdenReparacion $orden, array $archivos, string $etapa, User $usuario): void
    {
        foreach ($archivos as $archivo) {
            /** @var UploadedFile $archivo */
            $ruta = $archivo->store("ordenes/{$orden->id}", 'local');
            $orden->adjuntos()->create([
                'ruta' => $ruta,
                'nombre_original' => mb_substr($archivo->getClientOriginalName(), 0, 255),
                'mime' => $archivo->getMimeType() ?? 'application/octet-stream',
                'tamano' => $archivo->getSize(),
                'etapa' => $etapa,
                'user_id' => $usuario->id,
            ]);
        }
    }

    /**
     * Pago o seña del cliente por esta orden. Correcciones funcionales: pasa por PagosOrden
     * (saldo, recargo del medio, libro de pagos); se conserva la firma de siempre.
     */
    public static function registrarPago(OrdenReparacion $orden, string $importe, string $medio, User $usuario, ?string $operacion = null): void
    {
        PagosOrden::registrar($orden, null, [['medio' => $medio, 'importe' => $importe]], $usuario);
    }

    /**
     * Pago combinado (etapa 17A): varios medios en una sola operación, todo o nada.
     *
     * @param  list<array{medio: string, importe: string}>  $pagos
     */
    public static function registrarPagos(OrdenReparacion $orden, array $pagos, User $usuario, ?string $tipo = null, ?string $token = null, ?string $observaciones = null): void
    {
        PagosOrden::registrar($orden, $tipo, $pagos, $usuario, $token, $observaciones);
    }

    /** Devolución de dinero pagado por esta orden (no puede superar lo pagado). */
    public static function devolverDinero(OrdenReparacion $orden, string $importe, string $motivo, User $usuario, string $medio = 'efectivo'): void
    {
        // La orden queda bloqueada mientras se controla: dos devoluciones simultáneas no
        // pueden superar juntas lo pagado.
        Caja::exigirMedio($medio);
        DB::transaction(function () use ($orden, $importe, $motivo, $usuario, $medio) {
            $orden = OrdenReparacion::query()->lockForUpdate()->findOrFail($orden->id);
            $totales = CuentaCorriente::totalesDeOrigen($orden);
            if (Dinero::comparar($importe, $totales['pagado']) > 0) {
                throw ValidationException::withMessages(['importe' => 'No se puede devolver más de lo pagado por esta orden ('.Dinero::formatear($totales['pagado']).').']);
            }
            $movimiento = CuentaCorriente::registrar($orden->cliente, [
                'tipo' => 'devolucion', 'importe' => $importe, 'concepto' => "Devolución {$orden->numero}", 'observaciones' => $motivo,
            ], $usuario, $orden);
            Caja::registrar([
                'tipo' => 'devolucion_orden', 'importe' => $importe, 'medio' => $medio, 'concepto' => "Devolución {$orden->numero}",
                'observaciones' => $motivo, 'origen' => $orden, 'referencia' => $movimiento, 'cliente_movimiento_id' => $movimiento->id,
            ], $usuario);
        });
    }

    /**
     * Entrega del equipo: (opcionalmente) cobra el pago final, guarda los importes del
     * momento y pasa la orden a «Entregado». Solo desde listo para retirar, sin reparación o cancelado.
     */
    public static function entregar(OrdenReparacion $orden, array $datos, User $usuario): void
    {
        DB::transaction(function () use ($orden, $datos, $usuario) {
            $orden = OrdenReparacion::query()->lockForUpdate()->findOrFail($orden->id);
            if (! in_array($orden->estado, OrdenReparacion::ENTREGABLES, true)) {
                throw ValidationException::withMessages(['retirado_por' => 'Solo se entrega una orden lista para retirar, sin reparación o cancelada.']);
            }
            // Etapa 17A: pagos[] (uno o varios medios); se aceptan los campos de antes.
            $pagos = $datos['pagos'] ?? (! empty($datos['pago_importe']) ? [['importe' => $datos['pago_importe'], 'medio' => $datos['pago_medio'] ?? 'efectivo']] : []);
            if ($pagos !== []) {
                self::registrarPagos($orden, $pagos, $usuario);
            }
            $totales = CuentaCorriente::totalesDeOrigen($orden);
            $orden->entrega()->create([
                'fecha' => now(),
                'entregado_por' => $usuario->id,
                'retirado_por' => $datos['retirado_por'],
                'retirado_documento' => $datos['retirado_documento'] ?? null,
                'estado_final' => $datos['estado_final'],
                'trabajos_realizados' => $datos['trabajos_realizados'] ?? $orden->reparacion_trabajo,
                'importe_final' => $totales['cargado'],
                'importe_pagado' => $totales['pagado'],
                'saldo_pendiente' => $totales['pendiente'],
                'garantia_dias' => $datos['garantia_dias'] ?? null,
                'garantia_alcance' => $datos['garantia_alcance'] ?? null,
                'observaciones' => $datos['observaciones'] ?? null,
                'conformidad' => (bool) ($datos['conformidad'] ?? false),
            ]);
            FlujoOrden::marcarEntregada($orden, $usuario, 'Retiró: '.$datos['retirado_por']);
        });
    }

    private static function abierta(OrdenReparacion $orden, string $campo): void
    {
        if (in_array($orden->estado, ['entregado', 'cancelado'], true)) {
            throw ValidationException::withMessages([$campo => 'La orden está cerrada.']);
        }
    }
}
