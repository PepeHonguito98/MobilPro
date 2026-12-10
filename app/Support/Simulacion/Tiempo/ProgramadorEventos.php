<?php

namespace App\Support\Simulacion\Tiempo;

use App\Models\OrdenCotizacion;
use App\Models\OrdenReparacion;
use App\Models\SimulacionProgramado;
use App\Models\SimulacionReloj;
use App\Support\Actividad\RegistroActividad;
use App\Support\Demo\ModoDemo;
use App\Support\Simulacion\Clientes\ClientesVirtuales;
use App\Support\Simulacion\Escenarios\EconomiaSimulada;
use App\Support\Simulacion\Motor\BloqueoEscriturasReales;
use App\Support\Simulacion\Motor\GuardiaAislamiento;
use App\Support\Simulacion\Motor\RegistroEventos;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Eventos de negocio programados en tiempo virtual (etapa R1): los vencimientos.
 *
 * Las operaciones simuladas programan lo que vence más adelante (la fecha estimada de una
 * orden, el vencimiento de una cotización, el fin de una garantía). Cuando el reloj pasa
 * esa fecha —con el avance normal o con un avance manual— se procesan EN ORDEN de fecha,
 * cada uno en su transacción y con la hora virtual de su vencimiento.
 *
 * Sin duplicados: la clave de cada programado es única (no se programa dos veces) y al
 * procesarlo se bloquea la fila y se vuelve a comprobar que siga pendiente (aunque el
 * motor y un avance manual lo intenten a la vez, se procesa una sola vez).
 *
 * Solo registra hechos que el negocio ya tiene (no inventa estados nuevos): un atraso de
 * entrega, una cotización vencida sin respuesta o el fin de una garantía quedan como
 * eventos e incidencias (y en el registro de actividad de la demo).
 */
final class ProgramadorEventos
{
    public const TIPOS = [
        'entrega_estimada' => 'Fecha estimada de entrega',
        'cotizacion_vence' => 'Vencimiento de cotización',
        'garantia_vence' => 'Fin de garantía',
        'cliente_reclamo' => 'Un cliente vuelve a reclamar',
        'proveedor_entrega' => 'Llegada de un pedido al proveedor',
        // S2: el pago de una compra a proveedor vence a los días configurados.
        'proveedor_pago' => 'Pago de una compra a proveedor',
    ];

    /** Programa un vencimiento (si ya estaba programado con la misma clave, no hace nada). */
    public static function programar(string $tipo, string $clave, CarbonInterface $fecha, ?Model $sujeto = null, array $datos = []): void
    {
        SimulacionProgramado::query()->insertOrIgnore([
            'corrida_id' => SimulacionReloj::actual()->corrida_id,
            'tipo' => $tipo,
            'clave' => mb_substr($clave, 0, 120),
            'fecha' => CarbonImmutable::instance($fecha)->utc()->format('Y-m-d H:i:s.v'),
            'estado' => 'pendiente',
            'sujeto_type' => $sujeto?->getMorphClass(),
            'sujeto_id' => $sujeto?->getKey(),
            'datos' => json_encode($datos, JSON_UNESCAPED_UNICODE),
            'created_at' => RelojNegocio::realTexto(),
            'updated_at' => RelojNegocio::realTexto(),
        ]);
    }

    /** Procesa, en orden de fecha, los vencidos hasta $hasta. Devuelve cuántos procesó. */
    public static function procesarHasta(CarbonInterface $hasta, int $limite = 200): int
    {
        $limite = max(1, $limite);
        $tope = CarbonImmutable::instance($hasta)->utc()->format('Y-m-d H:i:s.v');
        $procesados = 0;
        while ($procesados < $limite) {
            $ids = SimulacionProgramado::query()->where('estado', 'pendiente')->where('fecha', '<=', $tope)
                ->orderBy('fecha')->orderBy('id')->limit(min(100, $limite - $procesados))->pluck('id');
            if ($ids->isEmpty()) {
                break;
            }
            foreach ($ids as $id) {
                if (self::procesar((int) $id)) {
                    $procesados++;
                }
            }
        }

        return $procesados;
    }

    /** Procesa un programado (idempotente). true si lo procesó esta llamada. */
    public static function procesar(int $id): bool
    {
        GuardiaAislamiento::verificar();

        return BloqueoEscriturasReales::durante(fn () => DB::connection(ModoDemo::CONEXION)->transaction(function () use ($id) {
            $p = SimulacionProgramado::query()->lockForUpdate()->find($id);
            if ($p === null || $p->estado !== 'pendiente') {
                return false; // ya lo procesó otro (motor o avance manual)
            }
            $fecha = CarbonImmutable::instance($p->fecha);
            [$estado, $resultado] = RegistroActividad::comoSimulacion(fn () => RelojNegocio::congelar($fecha, fn () => match ($p->tipo) {
                'entrega_estimada' => self::entregaEstimada($p),
                'cotizacion_vence' => self::cotizacionVence($p),
                'garantia_vence' => self::garantiaVence($p),
                'cliente_reclamo' => ClientesVirtuales::reclamoProgramado($p),
                'proveedor_entrega' => EconomiaSimulada::entregaProveedor($p),
                'proveedor_pago' => EconomiaSimulada::pagoProveedor($p),
                default => ['descartado', 'Tipo de vencimiento desconocido'],
            }));
            $p->fill(['estado' => $estado, 'resultado' => mb_substr($resultado, 0, 255), 'procesado_at' => RelojNegocio::real()])->save();

            return true;
        }));
    }

    /** @return array{0: string, 1: string} */
    private static function entregaEstimada(SimulacionProgramado $p): array
    {
        $orden = OrdenReparacion::query()->find($p->sujeto_id);
        if ($orden === null) {
            return ['descartado', 'La orden ya no existe'];
        }
        if (in_array($orden->estado, ['listo_para_retirar', 'entregado', 'sin_reparacion', 'cancelado', 'abandonada'], true)) {
            return ['procesado', 'A tiempo (estado: '.$orden->estado.')'];
        }
        $texto = 'Estado actual: '.(OrdenReparacion::ESTADOS[$orden->estado] ?? $orden->estado);
        self::evento('La orden superó la fecha estimada de entrega', $orden->numero, $texto, 'vencimiento.entrega_atrasada', $p, $orden);
        RegistroActividad::registrar('ordenes', 'entrega_atrasada', 'advertencia', 'Orden atrasada', ['descripcion' => "{$orden->numero}: venció la fecha estimada de entrega", 'sujeto' => $orden]);

        return ['procesado', 'Atrasada: '.$orden->estado];
    }

    /** @return array{0: string, 1: string} */
    private static function cotizacionVence(SimulacionProgramado $p): array
    {
        $c = OrdenCotizacion::query()->find($p->sujeto_id);
        if ($c === null) {
            return ['descartado', 'La cotización ya no existe'];
        }
        if (! in_array($c->estado, ['borrador', 'enviada', 'pendiente'], true)) {
            return ['procesado', 'Respondida antes del vencimiento ('.$c->estado.')'];
        }
        $orden = $c->orden()->first();
        self::evento('Venció una cotización sin respuesta del cliente', $orden?->numero, 'Vencimiento: '.CarbonImmutable::instance($p->fecha)->format('d/m/Y'),
            'vencimiento.cotizacion', $p, $orden);

        return ['procesado', 'Vencida sin respuesta'];
    }

    /** @return array{0: string, 1: string} */
    private static function garantiaVence(SimulacionProgramado $p): array
    {
        $orden = OrdenReparacion::query()->find($p->sujeto_id);
        if ($orden === null) {
            return ['descartado', 'La orden ya no existe'];
        }
        self::evento('Terminó la garantía de una reparación', $orden->numero, ($p->datos['dias'] ?? '?').' días de garantía desde la entrega', 'garantia.vencida', $p, $orden);

        return ['procesado', 'Garantía terminada'];
    }

    private static function evento(string $accion, ?string $referencia, string $resultado, string $codigo, SimulacionProgramado $p, ?Model $sujeto): void
    {
        (new RegistroEventos(null, null, $p->corrida_id))->registrar('Sistema', 'sistema', 'vencimiento', $accion, self::TIPOS[$p->tipo] ?? $p->tipo, $referencia,
            $resultado, $sujeto, 'vencimiento', null, null, $codigo);
    }
}
