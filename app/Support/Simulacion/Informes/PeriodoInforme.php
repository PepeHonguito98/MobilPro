<?php

namespace App\Support\Simulacion\Informes;

use App\Models\SimulacionCorrida;
use App\Models\SimulacionReloj;
use App\Support\Demo\ModoDemo;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Período de un informe (etapa R9), siempre en hora VIRTUAL de la corrida: días completos
 * en la zona del reloj. Sirve para filtrar a la vez los eventos (que guardan la hora de
 * negocio local, sin zona) y las tablas con instantes UTC (tareas, historial, movimientos).
 */
final class PeriodoInforme
{
    private function __construct(
        public readonly string $desde,      // Y-m-d (local)
        public readonly string $hasta,      // Y-m-d (local, inclusive)
        public readonly string $zona,
        public readonly CarbonImmutable $inicioUtc,
        public readonly CarbonImmutable $finUtc, // exclusivo (00:00 del día siguiente)
        public readonly bool $completo,     // cubre toda la corrida
        // Tramo ya simulado dentro del período: no cuenta horas anteriores al inicio de la corrida
        // ni posteriores al instante virtual alcanzado (para medir por hora sin horas «futuras»).
        public readonly ?CarbonImmutable $desdeSimulado = null,
        public readonly ?CarbonImmutable $hastaSimulado = null,
    ) {}

    /** Inicio efectivo (UTC) del tramo ya simulado del período. */
    public function inicioSimulado(): CarbonImmutable
    {
        return $this->desdeSimulado ?? $this->inicioUtc;
    }

    /** Fin efectivo (UTC) del tramo ya simulado del período. */
    public function finSimulado(): CarbonImmutable
    {
        return $this->hastaSimulado ?? $this->finUtc;
    }

    /** Período de toda la corrida o el pedido (recortado a la corrida). */
    public static function de(SimulacionCorrida $c, ?string $desde = null, ?string $hasta = null): self
    {
        $zona = SimulacionReloj::leer()->zona ?: 'America/Argentina/Buenos_Aires';
        [$min, $max] = self::extremos($c, $zona);
        $d = $desde ? self::fecha($desde, 'desde') : $min;
        $h = $hasta ? self::fecha($hasta, 'hasta') : $max;
        if ($h < $d) {
            throw ValidationException::withMessages(['hasta' => 'El fin del período tiene que ser igual o posterior al inicio.']);
        }
        $d = max($d, $min);
        $h = min($h, $max);
        if ($h < $d) { // el período pedido no toca la corrida: queda vacío pero válido
            $h = $d;
        }

        $ini = CarbonImmutable::parse($d.' 00:00:00', $zona)->utc();
        $fin = CarbonImmutable::parse($h.' 00:00:00', $zona)->addDay()->utc();
        [$iniCorrida, $finCorrida] = self::instantes($c, $zona);
        $desdeSim = min(max($ini, $iniCorrida->utc()), $fin);
        $hastaSim = max(min($fin, $finCorrida->utc()), $desdeSim);

        return new self($d, $h, $zona, $ini, $fin, $d === $min && $h === $max, $desdeSim, $hastaSim);
    }

    /** Primeros $dias días de la corrida (comparación de períodos equivalentes). */
    public static function primerosDias(SimulacionCorrida $c, int $dias): self
    {
        $zona = SimulacionReloj::leer()->zona ?: 'America/Argentina/Buenos_Aires';
        [$min] = self::extremos($c, $zona);

        return self::de($c, $min, CarbonImmutable::parse($min, $zona)->addDays(max(1, $dias) - 1)->format('Y-m-d'));
    }

    /** @return array{0: string, 1: string} primer y último día (local) que abarca la corrida */
    public static function extremos(SimulacionCorrida $c, string $zona): array
    {
        [$inicio, $fin] = self::instantes($c, $zona);

        return [$inicio->format('Y-m-d'), $fin->format('Y-m-d')];
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} inicio virtual y último instante simulado de la corrida (en la zona) */
    private static function instantes(SimulacionCorrida $c, string $zona): array
    {
        $inicio = CarbonImmutable::instance($c->inicio_virtual)->setTimezone($zona);
        $fin = $c->fin_virtual ? CarbonImmutable::instance($c->fin_virtual) : null;
        $reloj = SimulacionReloj::leer();
        if ($fin === null && $reloj->corrida_id === $c->id && $reloj->instante) {
            $fin = CarbonImmutable::instance($reloj->instante);
        }
        if ($fin === null) {
            $ultimo = DB::connection(ModoDemo::CONEXION)->table('simulacion_eventos')->where('corrida_id', $c->id)->max('hora');
            $fin = $ultimo ? CarbonImmutable::parse((string) $ultimo, $zona) : $inicio;
        }
        $fin = $fin->setTimezone($zona);

        return [$inicio, max($inicio, $fin)];
    }

    public function dias(): int
    {
        return (int) CarbonImmutable::parse($this->desde)->diffInDays(CarbonImmutable::parse($this->hasta)) + 1;
    }

    /** Límites para la columna «hora» de los eventos (hora local sin zona). */
    public function horaDesde(): string
    {
        return $this->desde.' 00:00:00';
    }

    public function horaHasta(): string
    {
        return $this->hasta.' 23:59:59';
    }

    public function utc(CarbonImmutable $t): string
    {
        return $t->utc()->format('Y-m-d H:i:s.v');
    }

    /** Día local (Y-m-d) de un instante UTC guardado. */
    public function diaDe(mixed $instante): ?string
    {
        if ($instante === null) {
            return null;
        }

        return CarbonImmutable::parse((string) $instante, 'UTC')->setTimezone($this->zona)->format('Y-m-d');
    }

    /** @return list<string> todos los días del período */
    public function listaDias(): array
    {
        $out = [];
        for ($d = CarbonImmutable::parse($this->desde); $d->format('Y-m-d') <= $this->hasta && count($out) < 800; $d = $d->addDay()) {
            $out[] = $d->format('Y-m-d');
        }

        return $out;
    }

    public function paraMostrar(): array
    {
        return ['desde' => $this->desde, 'hasta' => $this->hasta, 'dias' => $this->dias(), 'completo' => $this->completo];
    }

    private static function fecha(string $v, string $campo): string
    {
        $d = CarbonImmutable::createFromFormat('!Y-m-d', $v);
        if ($d === false || $d->format('Y-m-d') !== $v) {
            throw ValidationException::withMessages([$campo => 'Fecha no válida (AAAA-MM-DD).']);
        }

        return $v;
    }
}
