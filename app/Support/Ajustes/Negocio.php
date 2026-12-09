<?php

namespace App\Support\Ajustes;

use App\Models\Ajuste;
use App\Models\User;

/**
 * Datos del negocio (etapa 15), en Ajustes → Ajustes avanzados:
 *
 * - Nombre comercial: el que aparece en la imagen de la orden para WhatsApp. Si no se
 *   cargó, se usa el de config/taller.php (TALLER_NOMBRE).
 * - Horarios (etapa 21.6: uno por día): cada día de la semana (1 = lunes … 7 = domingo)
 *   tiene su apertura y su cierre, o está cerrado. Una sola franja por día; la lectura ya acepta
 *   «franjas» para la jornada partida futura. Más los días no laborables (feriados). La entrega estimada «en N días
 *   hábiles» y «+1 hora» los respeta. Sin horario configurado, se cuentan de lunes a
 *   viernes sin límite de hora y la fecha se puede elegir a mano.
 *   Los horarios guardados antes (mismos días y una sola franja) se leen igual.
 *   Este es el horario REAL del local; el simulador usa su propio horario.
 * - Términos y condiciones (etapa 21.7): dirección del documento que se enlaza desde la
 *   orden y el comprobante. MobilPro no redacta ni modifica su contenido.
 */
final class Negocio
{
    public const CLAVE = 'negocio';

    public const DIAS = [1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles', 4 => 'Jueves', 5 => 'Viernes', 6 => 'Sábado', 7 => 'Domingo'];

    /**
     * Horario inicial (pedido por el negocio, etapa 21.6): rige solo mientras no se guardó
     * ningún horario. Al guardar desde Ajustes queda lo que el usuario elija (incluso todo
     * cerrado); nunca se escribe en la base por sí solo.
     */
    public const SEMANA_INICIAL = [
        1 => ['apertura' => '10:30', 'cierre' => '19:00'],
        2 => ['apertura' => '10:30', 'cierre' => '19:00'],
        3 => ['apertura' => '10:30', 'cierre' => '19:00'],
        4 => ['apertura' => '10:30', 'cierre' => '19:00'],
        5 => ['apertura' => '10:30', 'cierre' => '19:00'],
        6 => ['apertura' => '10:30', 'cierre' => '15:00'],
        7 => null,
    ];

    /**
     * @return array{nombre_comercial: string, terminos_url: ?string, horarios: array{configurado: bool, inicial: bool, semana: array<int, array{apertura: string, cierre: string}|null>, dias: int[], apertura: string, cierre: string, no_laborables: string[]}}
     */
    public static function leer(): array
    {
        $v = (array) Ajuste::leer(self::CLAVE, []);
        $h = (array) ($v['horarios'] ?? []);
        // Sin ningún horario guardado (ni formato nuevo ni anterior) rige el inicial.
        $inicial = ! isset($h['semana']) && empty($h['dias']);
        $semana = $inicial ? self::SEMANA_INICIAL : self::semana($h);
        $abiertos = array_filter($semana);
        $configurado = $abiertos !== [];

        return [
            'nombre_comercial' => trim((string) ($v['nombre_comercial'] ?? '')) ?: (string) config('taller.datos.nombre'),
            'terminos_url' => ($u = trim((string) ($v['terminos_url'] ?? ''))) !== '' ? $u : null,
            'horarios' => [
                'configurado' => $configurado,
                'inicial' => $inicial,
                'semana' => $semana,
                // Resumen (y compatibilidad): días abiertos, la apertura más temprana y el cierre más tardío.
                'dias' => $configurado ? array_keys($abiertos) : [1, 2, 3, 4, 5],
                'apertura' => $configurado ? min(array_column($abiertos, 'apertura')) : '',
                'cierre' => $configurado ? max(array_column($abiertos, 'cierre')) : '',
                'no_laborables' => array_values((array) ($h['no_laborables'] ?? [])),
            ],
        ];
    }

    /**
     * Franja de cada día (null = cerrado), del formato nuevo o del anterior.
     *
     * @return array<int, array{apertura: string, cierre: string}|null>
     */
    private static function semana(array $h): array
    {
        $semana = array_fill_keys(array_keys(self::DIAS), null);
        if (isset($h['semana']) && is_array($h['semana'])) {
            foreach ($semana as $dia => $_) {
                $f = $h['semana'][$dia] ?? $h['semana'][(string) $dia] ?? null;
                // Preparado para jornada partida: si un día trae «franjas», por ahora se toma
                // desde la primera apertura hasta el último cierre.
                if (is_array($f) && ! empty($f['franjas']) && is_array($f['franjas'])) {
                    $fr = array_values(array_filter($f['franjas'], fn ($x) => is_array($x) && ! empty($x['apertura']) && ! empty($x['cierre'])));
                    $f = $fr === [] ? null : ['apertura' => $fr[0]['apertura'], 'cierre' => $fr[count($fr) - 1]['cierre']];
                }
                if (is_array($f) && ! empty($f['apertura']) && ! empty($f['cierre'])) {
                    $semana[$dia] = ['apertura' => (string) $f['apertura'], 'cierre' => (string) $f['cierre']];
                }
            }

            return $semana;
        }
        if (! empty($h['dias']) && ! empty($h['apertura']) && ! empty($h['cierre'])) {
            foreach ((array) $h['dias'] as $dia) {
                if (array_key_exists((int) $dia, $semana)) {
                    $semana[(int) $dia] = ['apertura' => (string) $h['apertura'], 'cierre' => (string) $h['cierre']];
                }
            }
        }

        return $semana;
    }

    /**
     * Nombre comercial que se muestra (imagen de la orden, mensajes y comprobantes). Si la
     * configuración de marca activa (Ajustes → Apariencia) define el suyo, manda ese; si no,
     * el de Ajustes → Negocio (o el de config/taller.php).
     */
    public static function nombreComercial(): string
    {
        return Apariencia::nombreComercialActivo() ?? self::leer()['nombre_comercial'];
    }

    public static function terminosUrl(): ?string
    {
        return self::leer()['terminos_url'];
    }

    public static function reglas(): array
    {
        return [
            'nombre_comercial' => ['nullable', 'string', 'max:80'],
            'terminos_url' => ['nullable', 'string', 'max:500', 'url:http,https'],
            'semana' => ['array'],
            'semana.*.abierto' => ['boolean'],
            // Un día cerrado conserva las horas escritas en pantalla pero no se validan.
            'semana.*.apertura' => ['exclude_unless:semana.*.abierto,true', 'required', 'date_format:H:i'],
            'semana.*.cierre' => ['exclude_unless:semana.*.abierto,true', 'required', 'date_format:H:i', 'after:semana.*.apertura'],
            'no_laborables' => ['array', 'max:60'],
            'no_laborables.*' => ['date_format:Y-m-d', 'distinct'],
        ];
    }

    /** Mensajes con el nombre del día («El cierre del sábado…»). */
    public static function mensajes(): array
    {
        return [
            'semana.*.apertura.required' => 'Falta la hora de apertura.',
            'semana.*.cierre.required' => 'Falta la hora de cierre.',
            'semana.*.cierre.after' => 'El cierre tiene que ser después de la apertura.',
            'semana.*.apertura.date_format' => 'Hora no válida.',
            'semana.*.cierre.date_format' => 'Hora no válida.',
            'terminos_url.url' => 'Escribí una dirección completa, que empiece con https://.',
        ];
    }

    public static function guardar(array $datos, User $usuario): void
    {
        $semana = [];
        foreach (array_keys(self::DIAS) as $dia) {
            $f = $datos['semana'][$dia] ?? $datos['semana'][(string) $dia] ?? null;
            $semana[$dia] = is_array($f) && ! empty($f['abierto']) && ! empty($f['apertura']) && ! empty($f['cierre'])
                ? ['apertura' => (string) $f['apertura'], 'cierre' => (string) $f['cierre']] : null;
        }
        $feriados = array_values(array_unique($datos['no_laborables'] ?? []));
        sort($feriados);
        $anterior = (array) Ajuste::leer(self::CLAVE, []);
        Ajuste::guardar(self::CLAVE, [
            'nombre_comercial' => trim((string) ($datos['nombre_comercial'] ?? '')),
            'terminos_url' => array_key_exists('terminos_url', $datos) ? trim((string) $datos['terminos_url']) : (string) ($anterior['terminos_url'] ?? ''),
            'horarios' => ['semana' => $semana, 'no_laborables' => $feriados],
        ], $usuario);
    }
}
