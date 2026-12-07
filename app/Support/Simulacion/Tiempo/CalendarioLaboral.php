<?php

namespace App\Support\Simulacion\Tiempo;

use App\Support\Ajustes\Negocio;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Demo\GeneradorDemo;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Calendario laboral de una corrida (etapa R1).
 *
 * - semana: horario de cada día (1 = lunes … 7 = domingo), o cerrado.
 * - feriados: fechas cerradas (con motivo).
 * - especiales: fechas con horario propio. tipo «especial» cambia el horario de un día
 *   que abre; «extraordinaria» abre un día que normalmente está cerrado (o feriado).
 *
 * Prioridad para una fecha: especial/extraordinaria > feriado > semana.
 *
 * El calendario inicial de una corrida se copia del horario del negocio guardado en la
 * base demo (Ajustes → horarios y días no laborables). Nunca se escribe en esos ajustes:
 * el simulador tiene su propio calendario.
 */
final class CalendarioLaboral
{
    /**
     * @param  array<int, array{apertura: string, cierre: string}|null>  $semana
     * @param  list<array{fecha: string, motivo: ?string}>  $feriados
     * @param  list<array{fecha: string, apertura: string, cierre: string, motivo: ?string, tipo: string}>  $especiales
     */
    private function __construct(private readonly array $semana, private readonly array $feriados, private readonly array $especiales, private readonly string $zona) {}

    /** Calendario inicial: copia del horario del negocio (solo lectura de los ajustes). */
    public static function inicial(): array
    {
        $h = Negocio::leer()['horarios'];
        $semana = [];
        foreach (array_keys(Negocio::DIAS) as $d) {
            $f = $h['semana'][$d] ?? null;
            $semana[$d] = $f ? ['apertura' => $f['apertura'], 'cierre' => $f['cierre']] : null;
        }

        return [
            'semana' => $semana,
            'feriados' => array_map(fn ($f) => ['fecha' => (string) $f, 'motivo' => 'Día no laborable del negocio'], $h['no_laborables'] ?? []),
            'especiales' => [],
            'origen' => $h['inicial'] ? 'Horario inicial del negocio' : 'Horario guardado en Ajustes',
        ];
    }

    /**
     * Valida y normaliza un calendario recibido del panel.
     *
     * @throws ValidationException
     */
    public static function validar(array $c): array
    {
        $v = Validator::make($c, [
            'semana' => ['required', 'array'],
            'semana.*' => ['nullable', 'array'],
            'semana.*.apertura' => ['required_with:semana.*', 'date_format:H:i'],
            'semana.*.cierre' => ['required_with:semana.*', 'date_format:H:i'],
            'feriados' => ['nullable', 'array', 'max:400'],
            'feriados.*.fecha' => ['required', 'date_format:Y-m-d'],
            'feriados.*.motivo' => ['nullable', 'string', 'max:100'],
            'especiales' => ['nullable', 'array', 'max:400'],
            'especiales.*.fecha' => ['required', 'date_format:Y-m-d'],
            'especiales.*.apertura' => ['required', 'date_format:H:i'],
            'especiales.*.cierre' => ['required', 'date_format:H:i'],
            'especiales.*.motivo' => ['nullable', 'string', 'max:100'],
            'especiales.*.tipo' => ['required', 'in:especial,extraordinaria'],
        ], [], ['semana' => 'horario semanal']);
        $v->after(function ($v) use ($c) {
            foreach ((array) ($c['semana'] ?? []) as $d => $f) {
                if (! in_array((int) $d, range(1, 7), true)) {
                    $v->errors()->add('semana', 'Día de la semana no válido.');
                } elseif (is_array($f) && isset($f['apertura'], $f['cierre']) && $f['cierre'] <= $f['apertura']) {
                    $v->errors()->add("semana.$d.cierre", 'El cierre del '.mb_strtolower(Negocio::DIAS[(int) $d]).' debe ser posterior a la apertura.');
                }
            }
            foreach ((array) ($c['especiales'] ?? []) as $i => $e) {
                if (is_array($e) && isset($e['apertura'], $e['cierre']) && $e['cierre'] <= $e['apertura']) {
                    $v->errors()->add("especiales.$i.cierre", 'En el día '.($e['fecha'] ?? '').' el cierre debe ser posterior a la apertura.');
                }
            }
            $fechas = array_column((array) ($c['especiales'] ?? []), 'fecha');
            if (count($fechas) !== count(array_unique($fechas))) {
                $v->errors()->add('especiales', 'Hay dos horarios especiales para la misma fecha.');
            }
        });
        $v->validate();

        $semana = [];
        foreach (range(1, 7) as $d) {
            $f = $c['semana'][$d] ?? $c['semana'][(string) $d] ?? null;
            $semana[$d] = is_array($f) ? ['apertura' => $f['apertura'], 'cierre' => $f['cierre']] : null;
        }
        $feriados = collect($c['feriados'] ?? [])->map(fn ($f) => ['fecha' => $f['fecha'], 'motivo' => $f['motivo'] ?? null])
            ->unique('fecha')->sortBy('fecha')->values()->all();
        $especiales = collect($c['especiales'] ?? [])->map(fn ($e) => ['fecha' => $e['fecha'], 'apertura' => $e['apertura'], 'cierre' => $e['cierre'],
            'motivo' => $e['motivo'] ?? null, 'tipo' => $e['tipo']])->sortBy('fecha')->values()->all();

        return ['semana' => $semana, 'feriados' => $feriados, 'especiales' => $especiales, 'origen' => (string) ($c['origen'] ?? 'Configurado en la corrida')];
    }

    public static function desde(array $c, string $zona = CuentaCorriente::ZONA): self
    {
        $semana = [];
        foreach (range(1, 7) as $d) {
            $f = $c['semana'][$d] ?? $c['semana'][(string) $d] ?? null;
            $semana[$d] = is_array($f) && ! empty($f['apertura']) && ! empty($f['cierre']) ? ['apertura' => $f['apertura'], 'cierre' => $f['cierre']] : null;
        }

        return new self($semana, array_values($c['feriados'] ?? []), array_values($c['especiales'] ?? []), $zona);
    }

    public function zona(): string
    {
        return $this->zona;
    }

    /**
     * Franja de un día (en la zona del calendario) o null si está cerrado.
     *
     * @return array{apertura: CarbonImmutable, cierre: CarbonImmutable, tipo: string, motivo: ?string}|null
     */
    public function franja(CarbonInterface $dia): ?array
    {
        $d = CarbonImmutable::instance($dia)->setTimezone($this->zona)->startOfDay();
        $fecha = $d->format('Y-m-d');
        foreach ($this->especiales as $e) {
            if ($e['fecha'] === $fecha) {
                return $this->armar($d, $e['apertura'], $e['cierre'], $e['tipo'], $e['motivo'] ?? null);
            }
        }
        foreach ($this->feriados as $f) {
            if ($f['fecha'] === $fecha) {
                return null;
            }
        }
        $s = $this->semana[$d->dayOfWeekIso] ?? null;

        return $s ? $this->armar($d, $s['apertura'], $s['cierre'], 'normal', null) : null;
    }

    /** Motivo por el que una fecha está cerrada (feriado o día no laborable). */
    public function motivoCierre(CarbonInterface $dia): ?string
    {
        $fecha = CarbonImmutable::instance($dia)->setTimezone($this->zona)->format('Y-m-d');
        foreach ($this->feriados as $f) {
            if ($f['fecha'] === $fecha) {
                return 'Feriado'.($f['motivo'] ? ': '.$f['motivo'] : '');
            }
        }

        return $this->franja($dia) === null ? 'Día no laborable' : null;
    }

    public function abierto(CarbonInterface $t): bool
    {
        $f = $this->franja($t);

        return $f !== null && $t >= $f['apertura'] && $t < $f['cierre'];
    }

    /** Próxima apertura estrictamente posterior a $t (busca hasta un año). */
    public function proximaApertura(CarbonInterface $t): ?CarbonImmutable
    {
        $d = CarbonImmutable::instance($t)->setTimezone($this->zona);
        for ($i = 0; $i <= 370; $i++) {
            $f = $this->franja($d->addDays($i));
            if ($f !== null && $f['apertura'] > $t) {
                return $f['apertura'];
            }
        }

        return null;
    }

    /** Próximo cierre (si está abierto, el de hoy). */
    public function proximoCierre(CarbonInterface $t): ?CarbonImmutable
    {
        $f = $this->franja($t);
        if ($f !== null && $t < $f['cierre'] && $t >= $f['apertura']) {
            return $f['cierre'];
        }
        $a = $this->proximaApertura($t);

        return $a ? $this->franja($a)['cierre'] : null;
    }

    /**
     * Tramos abiertos entre dos instantes (eficiente: un cálculo por día, no por minuto).
     *
     * @return list<array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    public function tramosAbiertos(CarbonInterface $desde, CarbonInterface $hasta): array
    {
        $desde = CarbonImmutable::instance($desde);
        $hasta = CarbonImmutable::instance($hasta);
        if ($hasta <= $desde) {
            return [];
        }
        $tramos = [];
        $dia = $desde->setTimezone($this->zona)->startOfDay();
        $ultimo = $hasta->setTimezone($this->zona)->startOfDay();
        for ($n = 0; $dia <= $ultimo && $n < 4000; $dia = $dia->addDay(), $n++) {
            $f = $this->franja($dia);
            if ($f === null) {
                continue;
            }
            $a = $f['apertura'] > $desde ? $f['apertura'] : $desde;
            $c = $f['cierre'] < $hasta ? $f['cierre'] : $hasta;
            if ($c > $a) {
                $tramos[] = [$a, $c];
            }
        }

        return $tramos;
    }

    public function horasAbiertas(CarbonInterface $desde, CarbonInterface $hasta): float
    {
        $s = 0;
        foreach ($this->tramosAbiertos($desde, $hasta) as [$a, $c]) {
            $s += $c->getTimestamp() - $a->getTimestamp();
        }

        return $s / 3600;
    }

    /**
     * $n instantes al azar dentro del horario abierto del intervalo, ordenados.
     *
     * @return list<CarbonImmutable>
     */
    public function instantesAbiertos(CarbonInterface $desde, CarbonInterface $hasta, int $n, GeneradorDemo $azar, bool $fueraDeHorario = false): array
    {
        $tramos = $fueraDeHorario ? [[CarbonImmutable::instance($desde), CarbonImmutable::instance($hasta)]] : $this->tramosAbiertos($desde, $hasta);
        $total = array_sum(array_map(fn ($t) => $t[1]->getTimestamp() - $t[0]->getTimestamp(), $tramos));
        if ($n <= 0 || $total <= 0) {
            return [];
        }
        $puntos = [];
        for ($i = 0; $i < $n; $i++) {
            $off = $azar->entero(1, max(1, $total));
            foreach ($tramos as [$a, $c]) {
                $largo = $c->getTimestamp() - $a->getTimestamp();
                if ($off <= $largo) {
                    $puntos[] = $a->addSeconds($off);
                    break;
                }
                $off -= $largo;
            }
        }
        usort($puntos, fn ($x, $y) => $x <=> $y);

        return $puntos;
    }

    /** Apertura de la N-ésima jornada laboral posterior al día de $t. */
    public function avanzarJornadas(CarbonInterface $t, int $n): ?CarbonImmutable
    {
        $d = CarbonImmutable::instance($t)->setTimezone($this->zona)->startOfDay();
        $encontradas = 0;
        for ($i = 1; $i <= 370 * max(1, $n); $i++) {
            $f = $this->franja($d->addDays($i));
            if ($f !== null && ++$encontradas === $n) {
                return $f['apertura'];
            }
        }

        return null;
    }

    /** Fecha N días laborales después de $t (para entregas estimadas). */
    public function sumarDiasLaborales(CarbonInterface $t, int $n): CarbonImmutable
    {
        return $this->avanzarJornadas($t, max(1, $n)) ?? CarbonImmutable::instance($t)->addDays($n);
    }

    /**
     * Cambios de jornada (aperturas y cierres) en el intervalo (desde, hasta].
     *
     * @return list<array{tipo: string, instante: CarbonImmutable, franja: array}>
     */
    public function cambios(CarbonInterface $desde, CarbonInterface $hasta, int $max = 20): array
    {
        $desde = CarbonImmutable::instance($desde);
        $hasta = CarbonImmutable::instance($hasta);
        $out = [];
        $dia = $desde->setTimezone($this->zona)->startOfDay();
        $ultimo = $hasta->setTimezone($this->zona)->startOfDay();
        for (; $dia <= $ultimo && count($out) < $max; $dia = $dia->addDay()) {
            $f = $this->franja($dia);
            if ($f === null) {
                continue;
            }
            foreach (['apertura', 'cierre'] as $tipo) {
                if ($f[$tipo] > $desde && $f[$tipo] <= $hasta) {
                    $out[] = ['tipo' => $tipo, 'instante' => $f[$tipo], 'franja' => $f];
                }
            }
        }

        return $out;
    }

    /** Resumen de un período: jornadas laborales, feriados y días cerrados. */
    public function resumenPeriodo(CarbonInterface $desde, CarbonInterface $hasta): array
    {
        $laborales = $feriados = $cerrados = 0;
        $dia = CarbonImmutable::instance($desde)->setTimezone($this->zona)->startOfDay()->addDay();
        $ultimo = CarbonImmutable::instance($hasta)->setTimezone($this->zona)->startOfDay();
        for ($n = 0; $dia <= $ultimo && $n < 4000; $dia = $dia->addDay(), $n++) {
            if ($this->franja($dia) !== null) {
                $laborales++;
            } elseif (str_starts_with((string) $this->motivoCierre($dia), 'Feriado')) {
                $feriados++;
            } else {
                $cerrados++;
            }
        }

        return ['laborales' => $laborales, 'feriados' => $feriados, 'cerrados' => $cerrados];
    }

    /** Estado del local en un instante, para el panel. */
    public function estado(CarbonInterface $t): array
    {
        $abierto = $this->abierto($t);
        $f = $this->franja($t);

        return [
            'abierto' => $abierto,
            'texto' => $abierto ? 'Abierto' : 'Cerrado',
            'motivo' => $abierto ? null : ($this->motivoCierre($t) ?? ($f && $t < $f['apertura'] ? 'Todavía no abrió' : 'Fuera de horario')),
            'franja_hoy' => $f ? $f['apertura']->format('H:i').'–'.$f['cierre']->format('H:i').($f['tipo'] !== 'normal' ? ' ('.($f['tipo'] === 'especial' ? 'horario especial' : 'jornada extraordinaria').')' : '') : null,
            'proximo_cambio' => ($abierto ? $this->proximoCierre($t) : $this->proximaApertura($t))?->toIso8601String(),
            'proximo_cambio_texto' => ($p = $abierto ? $this->proximoCierre($t) : $this->proximaApertura($t))
                ? ($abierto ? 'Cierra ' : 'Abre ').self::cuando($p, $t)
                : null,
        ];
    }

    /** «hoy 19:00», «mañana 10:30» o «lun 15/12 10:30». */
    public static function cuando(CarbonInterface $p, CarbonInterface $ref): string
    {
        $p = CarbonImmutable::instance($p);
        $dias = (int) CarbonImmutable::instance($ref)->setTimezone($p->getTimezone())->startOfDay()->diffInDays($p->startOfDay());

        return match ($dias) {
            0 => 'hoy '.$p->format('H:i'),
            1 => 'mañana '.$p->format('H:i'),
            default => mb_strtolower(mb_substr(Negocio::DIAS[$p->dayOfWeekIso], 0, 3)).' '.$p->format('d/m H:i'),
        };
    }

    private function armar(CarbonImmutable $dia, string $apertura, string $cierre, string $tipo, ?string $motivo): array
    {
        [$ha, $ma] = array_map('intval', explode(':', $apertura));
        [$hc, $mc] = array_map('intval', explode(':', $cierre));

        return ['apertura' => $dia->setTime($ha, $ma), 'cierre' => $dia->setTime($hc, $mc), 'tipo' => $tipo, 'motivo' => $motivo];
    }
}
