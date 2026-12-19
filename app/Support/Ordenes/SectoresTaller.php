<?php

namespace App\Support\Ordenes;

use App\Models\OrdenEstadoHistorial;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * P01 — Tablero único del taller: reemplaza, para el trabajo diario, a las columnas del tablero,
 * la lista de pactadas y la búsqueda en el listado. Cuatro sectores:
 *
 * A. Disponibles para trabajar: SIN técnico — diagnósticos para cotizar, reparaciones aceptadas
 *    o directas y cambios de módulo autorizados. Al tomarla, la orden pasa a «En trabajo».
 * A2. En trabajo (P01b): las mismas, ya con un técnico (en diagnóstico, presupuesto, reparación).
 * B. En espera: presupuestos enviados sin respuesta (no autorizadas) y reparaciones AUTORIZADAS
 *    que esperan un repuesto, y las órdenes en pausa con su motivo (Pausas). Las autorizadas (esas se pueden tomar: quien la toma consigue el material).
 * C. Listos: reparación finalizada (falta control de calidad), listos para retirar, no reparados
 *    y cancelados sin entregar.
 * D. Entregados hoy (con enlace al historial completo en el listado de órdenes).
 *
 * Orden: por la fecha comprometida con el cliente (pactada o, si no, la entrega estimada al
 * recibirlo), la más próxima primero; las vencidas quedan arriba y las sin fecha al final.
 * No se inventan fechas ni se cambia ningún compromiso. Las tarjetas nunca llevan importes.
 */
final class SectoresTaller
{
    public const SECTORES = [
        'disponibles' => 'Disponibles para trabajar',
        'en_trabajo' => 'En trabajo',
        'espera' => 'En espera',
        'listos' => 'Listos',
        'entregados' => 'Entregados hoy',
    ];

    public const FILTROS = ['todas', 'sin_asignar', 'mias', 'otros', 'intervencion'];

    public static function sector(string $estado, ?string $cotizacion, ?int $tecnicoId = null, bool $pausada = false): string
    {
        return match (true) {
            $estado === 'entregado' => 'entregados',
            in_array($estado, ['en_control_calidad', 'listo_para_retirar', 'sin_reparacion', 'cancelado'], true) => 'listos',
            $estado === 'esperando_repuesto', $pausada => 'espera',
            $estado === 'esperando_aprobacion' && $cotizacion !== 'aprobada' => 'espera',
            $tecnicoId !== null => 'en_trabajo',
            default => 'disponibles',
        };
    }

    /** Qué es la orden para el taller, en pocas palabras (distingue autorizada de no autorizada). */
    public static function etiqueta(OrdenReparacion $o, ?string $cotizacion): string
    {
        // P01d: el precio fijo informado al recibir también es aceptación (salvo un presupuesto rechazado o abierto).
        $directa = $o->autorizacion_previa_importe !== null
            || (FlujoOrden::precioRecibido($o) !== null && ! in_array($cotizacion, ['borrador', 'enviada', 'pendiente', 'rechazada'], true));
        $modulo = $o->relationLoaded('tiposTrabajo') && $o->tiposTrabajo->contains(fn ($t) => Str::contains(Str::lower(Str::ascii($t->nombre)), 'modulo'));
        $aceptada = $modulo ? 'Cambio de módulo autorizado' : 'Reparación aceptada';

        return match ($o->estado) {
            'recibido', 'pendiente_diagnostico' => $directa ? ($modulo ? 'Cambio de módulo autorizado' : 'Reparación directa (autorizada)') : 'Diagnóstico y cotización',
            'en_diagnostico' => $cotizacion === 'borrador' ? 'Preparando presupuesto' : ($directa ? 'Reparación directa (autorizada)' : 'En diagnóstico'),
            'esperando_aprobacion' => $cotizacion === 'aprobada' ? $aceptada : (in_array($cotizacion, ['enviada', 'pendiente'], true)
                ? 'Presupuesto enviado: espera respuesta del cliente' : 'Espera autorización del cliente'),
            'pendiente_reparacion' => $aceptada,
            'en_reparacion' => 'En reparación',
            'esperando_repuesto' => 'Autorizada: espera repuesto',
            'en_control_calidad' => 'Reparación finalizada: falta control de calidad',
            'listo_para_retirar' => 'Listo para retirar',
            'sin_reparacion' => 'No reparada: lista para devolver',
            'cancelado' => 'Cancelada: lista para devolver',
            'entregado' => 'Entregada',
            default => OrdenReparacion::ESTADOS[$o->estado] ?? $o->estado,
        };
    }

    /** Urgencia según el compromiso: vencida | proxima | en_termino | sin_fecha. */
    public static function urgencia(OrdenReparacion $o): string
    {
        return match (Pactos::estado($o)) {
            'vencida' => 'vencida',
            'proxima' => 'proxima',
            'sin_pactar' => 'sin_fecha',
            default => 'en_termino',
        };
    }

    /** Consulta ordenada por el compromiso con el cliente (no por creación ni por técnico). */
    public static function consulta(): Builder
    {
        return TableroTaller::consulta()->reorder()
            ->orderByRaw('CASE WHEN '.Pactos::SQL_FECHA.' IS NULL THEN 1 ELSE 0 END')->orderByRaw(Pactos::SQL_FECHA)
            ->orderBy('fecha_ingreso')->orderBy('ordenes_reparacion.id');
    }

    public static function filtrar(Builder $q, string $filtro, User $usuario): Builder
    {
        return match ($filtro) {
            'sin_asignar' => $q->whereNull('tecnico_id'),
            'mias' => TableroTaller::aCargo($q, $usuario),
            'otros' => TableroTaller::deOtros($q, $usuario),
            'intervencion' => TableroTaller::requierenIntervencion($q, $usuario),
            default => $q,
        };
    }

    /**
     * @return array{sectores: array<string, list<array<string, mixed>>>, estrellas: list<array<string, mixed>>, recortado: bool}
     */
    public static function armar(User $usuario, string $filtro = 'todas', ?int $tecnico = null, ?FiltroFallas $fallas = null): array
    {
        $q = self::filtrar(self::consulta(), $filtro, $usuario)->when($tecnico !== null && $tecnico > 0, fn ($x) => $x->where('tecnico_id', $tecnico))
            ->when($fallas, fn ($x) => $fallas->aplicar($x));
        $filas = $q->limit(TableroTaller::LIMITE + 1)->get();
        $recortado = $filas->count() > TableroTaller::LIMITE;
        $filas = $filas->take(TableroTaller::LIMITE);
        $materiales = self::materiales($filas->where('estado', 'esperando_repuesto')->pluck('id')->all());

        $estrellas = Estrellas::deOrdenes($filas->pluck('id')->map(fn ($id) => (int) $id)->all());

        $sectores = ['disponibles' => [], 'en_trabajo' => [], 'espera' => [], 'listos' => [], 'entregados' => []];
        $marcadas = [];
        foreach ($filas as $o) {
            $tarjeta = self::tarjeta($o, $usuario) + ['material' => $materiales[$o->id] ?? null, 'estrellas' => $estrellas[$o->id] ?? []];
            $sectores[$tarjeta['sector']][] = $tarjeta;
            if ($tarjeta['estrellas'] !== []) {
                $marcadas[] = $tarjeta;
            }
        }
        // Las que tienen estrella, primero en su sector (el resto conserva el orden por fecha prometida).
        foreach ($sectores as &$lista) {
            usort($lista, fn (array $a, array $b) => ($b['estrellas'] !== []) <=> ($a['estrellas'] !== []));
        }
        unset($lista);
        // Franja «Estrellas»: la fecha de estrella más próxima primero, sin fecha al final.
        usort($marcadas, fn (array $a, array $b) => [$a['estrellas'][0]['fecha_iso'] === null, $a['estrellas'][0]['fecha_iso']]
            <=> [$b['estrellas'][0]['fecha_iso'] === null, $b['estrellas'][0]['fecha_iso']]);
        $sectores['entregados'] = self::entregadosHoy($usuario, $filtro, $tecnico, $fallas);

        return ['sectores' => $sectores, 'estrellas' => $marcadas, 'recortado' => $recortado];
    }

    /** @return array<string, mixed> */
    public static function tarjeta(OrdenReparacion $o, User $usuario): array
    {
        $cot = $o->cotizacion_estado ?? null;
        $pausada = Pausas::abierta($o) !== null;

        return TableroTaller::tarjeta($o, $usuario) + [
            'sector' => self::sector($o->estado, $cot, $o->tecnico_id, $pausada),
            // Cotizada: presupuesto enviado que espera la respuesta del cliente (grupo propio en «En espera»).
            'cotizada' => ! $pausada && $o->estado === 'esperando_aprobacion' && in_array($cot, ['enviada', 'pendiente'], true),
            'etiqueta' => self::etiqueta($o, $cot),
            'urgencia' => self::urgencia($o),
            'autorizada' => $o->autorizacion_previa_importe !== null || $cot === 'aprobada'
                || ($cot === null && FlujoOrden::precioRecibido($o) !== null), // P01d: precio fijo aceptado
        ];
    }

    /**
     * Entregadas hoy (hora del negocio), la última primero, con quién y a qué hora.
     *
     * @return list<array<string, mixed>>
     */
    public static function entregadosHoy(User $usuario, string $filtro = 'todas', ?int $tecnico = null, ?FiltroFallas $fallas = null): array
    {
        $desde = Carbon::now(CuentaCorriente::ZONA)->startOfDay()->setTimezone(config('app.timezone'));
        $entregas = OrdenEstadoHistorial::query()->where('estado_nuevo', 'entregado')->where('created_at', '>=', $desde)
            ->orderByDesc('id')->limit(TableroTaller::LIMITE)->get(['orden_id', 'user_id', 'created_at'])->unique('orden_id');
        if ($entregas->isEmpty()) {
            return [];
        }
        $q = OrdenReparacion::query()->with(['dispositivo.marca:id,nombre', 'tecnico:id,name', 'responsable:id,name', 'tiposTrabajo:id,nombre'])
            ->whereIn('id', $entregas->pluck('orden_id'))->where('estado', 'entregado')
            ->when($tecnico !== null && $tecnico > 0, fn ($x) => $x->where('tecnico_id', $tecnico))
            ->when($fallas, fn ($x) => $fallas->aplicar($x));
        $q = match ($filtro) {
            'mias' => TableroTaller::aCargo($q, $usuario),
            'otros' => TableroTaller::deOtros($q, $usuario),
            'sin_asignar' => $q->whereNull('tecnico_id'),
            default => $q,
        };
        $ordenes = $q->get()->keyBy('id');
        $nombres = User::query()->whereIn('id', $entregas->pluck('user_id')->filter())->pluck('name', 'id');

        return $entregas->filter(fn ($e) => $ordenes->has($e->orden_id))->map(function ($e) use ($ordenes, $nombres, $usuario) {
            $o = $ordenes[$e->orden_id];

            return self::tarjeta($o, $usuario) + [
                'entregada_a_las' => $e->created_at->copy()->setTimezone(CuentaCorriente::ZONA)->format('H:i'),
                'entregada_por' => $nombres[$e->user_id] ?? null,
                'material' => null,
            ];
        })->values()->all();
    }

    /** @param list<int> $ids @return array<int, string> */
    private static function materiales(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $res = [];
        $ultimas = DB::table('orden_estados_historial')->whereIn('orden_id', $ids)->where('estado_nuevo', 'esperando_repuesto')
            ->orderBy('id')->get(['orden_id', 'observacion']);
        foreach ($ultimas as $h) {
            $obs = (string) $h->observacion;
            if (str_starts_with($obs, TrabajoTecnico::PREFIJO_FALTA.': ')) {
                $res[(int) $h->orden_id] = mb_substr($obs, mb_strlen(TrabajoTecnico::PREFIJO_FALTA) + 2);
            }
        }

        return $res;
    }
}
