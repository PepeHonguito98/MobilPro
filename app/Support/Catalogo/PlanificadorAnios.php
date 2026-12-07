<?php

namespace App\Support\Catalogo;

use Illuminate\Support\Facades\DB;

/**
 * Calcula el AÑO DE LANZAMIENTO de cada dispositivo del catálogo, sin escribir nada.
 *
 * 1. Junta "evidencias" de las fuentes: cada evidencia = marca(s) + nombre(s) de modelo
 *    + año (o motivo de por qué no hay año) + referencia de la fuente.
 *    - iPhone: fila "Released" de Wikipedia "List of iPhone models".
 *    - Resto: campo "released" de la ficha "Infobox mobile phone" de cada artículo.
 * 2. Asocia cada evidencia a dispositivos SOLO por coincidencia exacta de marca + clave
 *    (la misma clave de duplicados del catálogo: "Samsung Galaxy A13" → SAMSUNG|a13).
 *    Nada de parecidos: "Galaxy A13" no se asigna a "Galaxy A13 5G".
 * 3. Por dispositivo:
 *    - confirmado: todas las evidencias con año dicen el MISMO año;
 *    - conflicto:  las fuentes dan años distintos → NULL (no se elige uno);
 *    - sin_dato:   no se encontró o la fuente no da un año confiable → NULL ("Unknown").
 */
class PlanificadorAnios
{
    public const CONFIRMADO = 'confirmado';

    public const CONFLICTO = 'conflicto';

    public const SIN_DATO = 'sin_dato';

    /** Palabras (en minúscula) que identifican cada marca en la ficha de Wikipedia. */
    private const PALABRAS_MARCA = [
        'APPLE' => ['apple', 'iphone'],
        'LG' => ['lg', 'lg electronics'],
        'ALCATEL' => ['alcatel', 'tcl communication'],
        'HMD' => ['hmd', 'hmd global'],
        'ONEPLUS' => ['oneplus'],
    ];

    /** @var array<string, list<array{ref: string, anio: ?int, motivo: string, nombre: string}>> "MARCA|clave" => evidencias */
    private array $evidencias = [];

    /** @var list<array{fuente: string, nombre: string, motivo: string}> evidencias que no coincidieron con ningún dispositivo */
    public array $sinCoincidencia = [];

    public function __construct(private ?int $anioActual = null) {}

    /** Agrega los iPhone (fila "Released"); cada columna es un único modelo. */
    public function agregarIphone(array $lanzamientos, int $revid): void
    {
        foreach ($lanzamientos as $l) {
            $r = ExtractorAnio::deTexto($l['texto'], unSoloModelo: true, anioActual: $this->anioActual);
            $this->evidencia(['APPLE'], [$l['modelo']], $r, "wikipedia:List of iPhone models#rev={$revid}");
        }
    }

    /**
     * Agrega las fichas de Wikipedia.
     *
     * @param  list<array{titulo: string, revid: int, wikitext: string}>  $paginas
     */
    public function agregarFichas(array $paginas): void
    {
        foreach ($paginas as $p) {
            $parametros = ParserInfoboxTelefono::parametros($p['wikitext']);
            if ($parametros === null) {
                continue;
            }

            // Sin "(smartphone)", "(mobile phone)"…; se CONSERVA "(2017)" o "(2nd generation)",
            // que distinguen modelos distintos.
            $titulo = trim(preg_replace('/\s*\((?:[^)]*\b(?:smartphone|phone|mobile|handset|device|cellphone)\b[^)]*)\)\s*$/i', '', $p['titulo']));
            $nombres = array_values(array_unique(array_filter([$titulo, ...self::nombresDeFicha($parametros['name'] ?? '')])));

            $textoMarcas = mb_strtolower(implode(' ', [
                ParserInfoboxTelefono::texto($parametros['brand'] ?? ''),
                ParserInfoboxTelefono::texto($parametros['manufacturer'] ?? ''),
                $titulo,
            ]));
            $marcas = self::marcasEn($textoMarcas);
            if ($marcas === []) {
                continue; // marca fuera de las 22 del catálogo
            }

            // ¿La ficha describe un solo modelo? (todas sus variantes de nombre dan la misma clave)
            $claves = array_unique(array_map(fn ($n) => Normalizador::clave($marcas[0], $n), $nombres));
            // Campo de lanzamiento: "released". Si falta, "available" (disponibilidad por
            // región = fechas de venta). Nunca "announced" ni "discontinued".
            $campo = isset($parametros['released']) ? 'released' : (isset($parametros['available']) ? 'available' : 'released');
            $texto = ParserInfoboxTelefono::texto($parametros[$campo] ?? '');
            $r = ExtractorAnio::deTexto($texto, unSoloModelo: count($claves) === 1, anioActual: $this->anioActual);

            $sufijo = $campo === 'available' ? ' (available)' : '';
            $ref = 'wikipedia:'.mb_substr($p['titulo'], 0, 110)."#rev={$p['revid']}{$sufijo}";

            // Fechas de años distintos: se intenta leer la fecha de cada variante por su
            // etiqueta ("LTE: 2022 03 04 ; 5G: 2021 12 03"). Lo que no tiene etiqueta
            // sigue la regla general (un solo modelo → primera fecha; varios → sin dato).
            // Se hace POR MARCA: la clave depende de la marca ("Redmi 8" es "8" para REDMI pero
            // "redmi8" para XIAOMI, donde "8" es el "Mi 8").
            preg_match_all('/(?<!\d)(19[89]\d|20\d\d)(?!\d)/', $texto, $m);
            $variosAnios = count(array_unique($m[1])) > 1;

            foreach ($marcas as $marca) {
                $nombresMarca = $nombres;
                if ($variosAnios) {
                    $clavesMarca = array_values(array_unique(array_map(fn ($n) => Normalizador::clave($marca, $n), $nombres)));
                    $porVariante = self::fechasPorVariante($texto, $marca, $clavesMarca);
                    foreach ($porVariante as $clave => $v) {
                        $rv = ExtractorAnio::deTexto($v['texto'], unSoloModelo: true, anioActual: $this->anioActual);
                        $this->evidenciaPorClave($marca, $clave, $v['nombre'], $rv, $ref.' [variante]');
                    }
                    // Los nombres sin fecha propia siguen la regla general.
                    $nombresMarca = array_values(array_filter($nombres, fn ($n) => ! isset($porVariante[Normalizador::clave($marca, $n)])));
                }

                $this->evidencia([$marca], $nombresMarca, $r, $ref);
            }
        }
    }

    /**
     * Resultado por dispositivo, leyendo el catálogo actual (solo SELECT).
     *
     * @return array{dispositivos: list<array>, totales: array<string, int>}
     */
    public function planificar(): array
    {
        $filas = [];
        $usadas = [];
        $totales = [self::CONFIRMADO => 0, self::CONFLICTO => 0, self::SIN_DATO => 0];

        $dispositivos = DB::table('dispositivos')
            ->join('marcas', 'marcas.id', '=', 'dispositivos.marca_id')
            ->orderBy('dispositivos.id')
            ->get(['dispositivos.id', 'marcas.nombre as marca', 'dispositivos.modelo', 'dispositivos.clave']);

        foreach ($dispositivos as $d) {
            // Nombres en escritura no latina (ej. "荣耀平板 10"): al normalizar pierden los
            // caracteres y quedarían como "10", chocando con otro modelo. No se asocian.
            if (preg_match('/[\p{Han}\p{Hangul}\p{Hiragana}\p{Katakana}\p{Cyrillic}\p{Arabic}\p{Thai}\p{Devanagari}]/u', $d->modelo)) {
                $totales[self::SIN_DATO]++;
                $filas[] = ['id' => $d->id, 'marca' => $d->marca, 'modelo' => $d->modelo, 'anio' => null,
                    'estado' => self::SIN_DATO, 'fuente' => null, 'detalle' => 'nombre en escritura no latina: no se compara para evitar falsos positivos'];

                continue;
            }

            $marca = Normalizador::marcaDeInventario($d->marca);
            $k = $marca.'|'.($d->clave ?: Normalizador::clave($marca, $d->modelo));
            $usadas[$k] = true;
            // Misma clave pero distintos grupos de números ("C2-00" ≠ "C200") → no es el mismo modelo.
            $numeros = self::numeros($d->modelo);
            $evidencias = array_values(array_filter($this->evidencias[$k] ?? [],
                fn ($e) => $e['numeros'] === null || $e['numeros'] === $numeros));

            $conAnio = array_values(array_filter($evidencias, fn ($e) => $e['anio'] !== null));
            $anios = array_values(array_unique(array_column($conAnio, 'anio')));

            if (count($anios) === 1) {
                $estado = self::CONFIRMADO;
                $anio = $anios[0];
                $fuente = mb_substr(implode(' ; ', array_unique(array_column($conAnio, 'ref'))), 0, 200);
                $detalle = $conAnio[0]['motivo'];
            } elseif (count($anios) > 1) {
                $estado = self::CONFLICTO;
                $anio = null;
                $fuente = null;
                $detalle = 'las fuentes dan años distintos: '.implode(' | ', array_map(fn ($e) => "{$e['anio']} ({$e['ref']})", $conAnio));
            } else {
                $estado = self::SIN_DATO;
                $anio = null;
                $fuente = null;
                $detalle = $evidencias === []
                    ? 'no se encontró en las fuentes'
                    : implode(' | ', array_unique(array_map(fn ($e) => "{$e['motivo']} ({$e['ref']})", $evidencias)));
            }

            $totales[$estado]++;
            $filas[] = [
                'id' => $d->id, 'marca' => $d->marca, 'modelo' => $d->modelo,
                'anio' => $anio, 'estado' => $estado, 'fuente' => $fuente, 'detalle' => mb_substr($detalle, 0, 500),
            ];
        }

        // Evidencias con año que no encontraron dispositivo (informativo: modelos que el catálogo no tiene).
        foreach ($this->evidencias as $k => $lista) {
            if (! isset($usadas[$k])) {
                foreach ($lista as $e) {
                    $this->sinCoincidencia[] = ['clave' => $k, 'nombre' => $e['nombre'], 'anio' => $e['anio'], 'fuente' => $e['ref']];
                }
            }
        }

        return ['dispositivos' => $filas, 'totales' => $totales];
    }

    /**
     * Fechas por variante en una ficha que cubre varios modelos. Formatos de Wikipedia:
     *   "'''LTE:''' 2022 03 04 ; '''5G:''' 2021 12 03"          (etiqueta: fecha)
     *   "'''S21, S21+ and S21 Ultra:''' 2021 01 14 ; '''S21 FE:''' 2022 01 04"
     *   "November 19, 2007 (VX8800); March 2008 (KF660)"           (fecha (etiqueta))
     *
     * Cada etiqueta se traduce a claves de modelo:
     * - el nombre tal cual si tiene algún número ("S21 FE" → s21fe; "Spain" o "MTK" no son modelos);
     * - un sufijo del modelo base ("5G" → a13 + 5g = a135g) si ese modelo está en la ficha;
     * - "LTE" / "4G" = el modelo base (Galaxy A13 LTE = Galaxy A13);
     * - "Note 8/Pro" → Note 8 y Note 8 Pro.
     * Lo que no tiene etiqueta reconocible no se asigna a ninguna variante.
     *
     * @param  list<string>  $clavesFicha  claves de los nombres de la ficha (la más corta = modelo base)
     * @return array<string, array{texto: string, nombre: ?string}> clave de variante => fechas y
     *                                                              nombre de la etiqueta (null si es un sufijo como "5G" o "LTE")
     */
    public static function fechasPorVariante(string $texto, string $marca, array $clavesFicha): array
    {
        $base = collect($clavesFicha)->sortBy(fn ($c) => strlen($c))->first();
        $texto = str_replace("'''", '', $texto);
        $segmentos = preg_split('/\s*[;|]\s*/u', $texto) ?: [];

        $resultado = [];
        $pendiente = null; // etiqueta cuya fecha viene en el segmento siguiente ("MTK:; 2016 08")

        foreach ($segmentos as $segmento) {
            $etiqueta = null;
            $fechas = $segmento;

            if (preg_match('/^([^:]{1,60}):\s*(.*)$/u', $segmento, $m) && ! preg_match('/^\d{4}\b/', $m[1])) {
                [$etiqueta, $fechas] = [$m[1], $m[2]];
            } elseif (preg_match('/^(.*\d{4}.*?)\s*\(([^()]{1,40})\)\s*$/u', $segmento, $m)) {
                [$fechas, $etiqueta] = [$m[1], $m[2]];
            } elseif ($pendiente !== null) {
                $etiqueta = $pendiente;
            }

            if ($etiqueta !== null && ! preg_match('/(?<!\d)(19[89]\d|20\d\d)(?!\d)/', $fechas)) {
                $pendiente = $etiqueta; // la fecha está en el próximo segmento

                continue;
            }
            $pendiente = null;

            if ($etiqueta === null) {
                continue;
            }

            foreach (self::clavesDeEtiqueta($etiqueta, $marca, $clavesFicha, $base) as $clave => $nombre) {
                $resultado[$clave] = [
                    'texto' => trim(($resultado[$clave]['texto'] ?? '').' '.$fechas),
                    'nombre' => $nombre,
                ];
            }
        }

        return $resultado;
    }

    /** @return array<string, ?string> clave => nombre, de los modelos que nombra una etiqueta ("S21, S21+ and S21 Ultra" → s21, s21+, s21ultra) */
    private static function clavesDeEtiqueta(string $etiqueta, string $marca, array $clavesFicha, ?string $base): array
    {
        $partes = preg_split('/\s*(?:,|\/|\band\b|&)\s*/u', trim($etiqueta)) ?: [];
        $primera = $partes[0] ?? '';
        $claves = [];

        foreach ($partes as $i => $parte) {
            if ($parte === '') {
                continue;
            }
            // "Note 8/Pro": "Pro" no tiene número → es "Note 8 Pro".
            if ($i > 0 && ! preg_match('/\d/', $parte) && preg_match('/\d/', $primera)) {
                $parte = "{$primera} {$parte}";
            }

            // "16 GB", "32 GB": capacidades, no modelos.
            if (preg_match('/\b\d+\s*(gb|tb|mb)\b/i', $parte)) {
                continue;
            }

            $k = Normalizador::clave($marca, $parte);
            if (in_array(mb_strtolower($parte), ['lte', '4g'], true) && $base !== null) {
                $claves[$base] = null;                // la versión LTE/4G es el modelo base
            } elseif ($base !== null && in_array($base.$k, $clavesFicha, true)) {
                $claves[$base.$k] = null;             // sufijo del modelo base ("5G")
            } elseif (in_array($k, $clavesFicha, true)
                || ($base !== null && $k !== '' && preg_match('/\d/', $parte) && str_starts_with($k, $base))) {
                // Nombre de modelo explícito: uno de los nombres de la ficha, o una extensión
                // del modelo base ("S21 FE" en la ficha del S21). Una etiqueta suelta como "8:"
                // en la ficha del Redmi 8 NO vale para XIAOMI, donde "8" sería el "Mi 8".
                $claves[$k] = $parte;
            }
        }

        return $claves;
    }

    /**
     * Nombres que lista el campo "name" de la ficha: "Samsung Galaxy S23 / S23+ / S23 Ultra"
     * → ["Samsung Galaxy S23", "S23+", "S23 Ultra"].
     *
     * @return list<string>
     */
    public static function nombresDeFicha(string $valor): array
    {
        $texto = ParserInfoboxTelefono::texto($valor);
        $partes = preg_split('/\s*(?:\/|;|,|\band\b|&)\s*/u', $texto) ?: [];

        return array_values(array_filter(array_map('trim', $partes), fn ($n) => $n !== '' && mb_strlen($n) <= 100));
    }

    /**
     * Marcas del catálogo mencionadas en un texto (palabra completa).
     *
     * @return list<string>
     */
    public static function marcasEn(string $texto): array
    {
        $encontradas = [];
        foreach (array_keys(Normalizador::MARCAS) as $marca) {
            $palabras = self::PALABRAS_MARCA[$marca] ?? [mb_strtolower($marca)];
            foreach ($palabras as $palabra) {
                if (preg_match('/(?<![a-z0-9])'.preg_quote($palabra, '/').'(?![a-z0-9])/u', $texto)) {
                    $encontradas[] = $marca;
                    break;
                }
            }
        }

        return $encontradas;
    }

    /** Registra una evidencia para una clave de modelo ya calculada (fechas por variante). */
    private function evidenciaPorClave(string $marca, string $clave, ?string $nombre, array $resultado, string $ref): void
    {
        if ($clave === '') {
            return;
        }
        $this->evidencias["{$marca}|{$clave}"][] = ['ref' => $ref, 'anio' => $resultado['anio'], 'motivo' => $resultado['motivo'],
            'nombre' => $nombre ?? $clave, 'numeros' => $nombre === null ? null : self::numeros($nombre)];
    }

    /**
     * Grupos de dígitos de un nombre, en orden: "Nokia C2-00" → "2,00"; "Nokia C200" → "200".
     * La clave los junta (las dos dan "c200"); esta firma los separa para no asociar
     * modelos distintos que solo difieren en guiones o puntos.
     */
    public static function numeros(string $nombre): string
    {
        preg_match_all('/\d+/', $nombre, $m);

        return implode(',', $m[0]);
    }

    /** Registra una evidencia para cada combinación marca + nombre (por su clave). */
    private function evidencia(array $marcas, array $nombres, array $resultado, string $ref): void
    {
        foreach ($marcas as $marca) {
            $vistas = [];
            foreach ($nombres as $nombre) {
                $k = $marca.'|'.Normalizador::clave($marca, $nombre);
                if (isset($vistas[$k]) || str_ends_with($k, '|')) {
                    continue;
                }
                $vistas[$k] = true;
                $this->evidencias[$k][] = ['ref' => $ref, 'anio' => $resultado['anio'], 'motivo' => $resultado['motivo'],
                    'nombre' => $nombre, 'numeros' => self::numeros($nombre)];
            }
        }
    }
}
