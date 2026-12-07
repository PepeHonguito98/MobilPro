<?php

namespace App\Support\Catalogo;

/**
 * Arma el catálogo de importación a partir de las filas de las fuentes.
 * Solo trabaja en memoria: no lee ni escribe la base de datos.
 *
 * - Agrupa por marca + clave (mismo modelo escrito distinto).
 * - Separa lo que no son teléfonos y lo incompleto.
 * - Los códigos compartidos entre modelos distintos NO se resuelven: se marcan
 *   en conflicto y el modelo queda "dudoso".
 */
class ConstructorCatalogo
{
    /** @var array<string, array<string, array<string, mixed>>> marca => clave => datos */
    private array $modelos = [];

    /** @var array<string, array<string, string>> código => ["marca|clave" => nombre] */
    private array $codigoModelos = [];

    private array $noTelefonos = [];

    private array $incompletos = [];

    private int $fueraDeAlcance = 0;

    private int $filasLeidas = 0;

    /**
     * Procesa las filas de Google Play. Por cada fila decide:
     * fuera de alcance (otra marca) / incompleta / no-teléfono / modelo (+ código si "parece código").
     *
     * @param  list<array{branding: string, marketing: string, device: string, model: string, fila: int}>  $filas
     */
    public function agregarGoogle(array $filas, string $fecha): void
    {
        foreach ($filas as $f) {
            $this->filasLeidas++;
            $marca = Normalizador::marca($f['branding']);

            if ($marca === null) {
                $this->fueraDeAlcance++;

                continue;
            }

            if ($f['marketing'] === '') {
                $this->incompletos[] = [$f['branding'], '', $f['device'], $f['model'], 'google_play', $f['fila'], 'sin nombre comercial'];

                continue;
            }

            if (Normalizador::esNoTelefono($f['marketing'])) {
                $this->noTelefonos[] = [$marca, $f['marketing'], $f['device'], $f['model'], 'google_play', $f['fila']];

                continue;
            }

            $clave = Normalizador::clave($marca, $f['marketing']);
            if ($clave === '') {
                $this->incompletos[] = [$f['branding'], $f['marketing'], $f['device'], $f['model'], 'google_play', $f['fila'], 'el nombre comercial queda vacío al normalizar'];

                continue;
            }

            $m = &$this->modelo($marca, $clave, 'google_play', $fecha);
            $m['nombres'][$f['marketing']] = ($m['nombres'][$f['marketing']] ?? 0) + 1;
            if ($f['device'] !== '') {
                $m['codenames'][$f['device']] = true;
            }

            if (Normalizador::pareceCodigo($f['model'], $f['marketing'], $f['device'], $marca)) {
                $this->agregarCodigo($m, $marca, $clave, $f['marketing'], $f['model'], 'google_play', (string) $f['fila']);
            } elseif ($f['model'] !== '') {
                $this->incompletos[] = [$f['branding'], $f['marketing'], $f['device'], $f['model'], 'google_play', $f['fila'], 'el campo Model no parece un código técnico (no se usa)'];
            }
            unset($m);
        }
    }

    /**
     * Agrega los iPhone de Wikipedia (marca APPLE) con sus números de modelo A####.
     *
     * @param  list<array{modelo: string, codigos: list<string>, tabla: int}>  $modelos
     */
    public function agregarWikipedia(array $modelos, string $fecha): void
    {
        foreach ($modelos as $w) {
            $this->filasLeidas++;
            $clave = Normalizador::clave('APPLE', $w['modelo']);

            $m = &$this->modelo('APPLE', $clave, 'wikipedia', $fecha);
            $m['nombres'][$w['modelo']] = ($m['nombres'][$w['modelo']] ?? 0) + 1;

            if ($w['codigos'] === []) {
                $m['observaciones'][] = 'Wikipedia no lista números de modelo';
            }
            foreach ($w['codigos'] as $codigo) {
                $this->agregarCodigo($m, 'APPLE', $clave, $w['modelo'], $codigo, 'wikipedia', 'tabla '.$w['tabla']);
            }
            unset($m);
        }
    }

    /**
     * @return array{modelos: list<array>, codigos: list<array>, no_telefonos: list<array>, duplicados: list<array>, incompletos: list<array>, totales: array<string, int>}
     */
    public function resultado(): array
    {
        $conflictos = array_filter($this->codigoModelos, fn ($modelos) => count($modelos) > 1);

        $duplicados = [];
        foreach ($conflictos as $codigo => $modelos) {
            $duplicados[] = ['codigo_en_conflicto', explode('|', array_key_first($modelos))[0], $codigo, implode(' | ', $modelos), 'el mismo código figura con modelos distintos; no se resuelve'];
        }

        $modelos = [];
        $codigos = [];
        ksort($this->modelos);

        foreach ($this->modelos as $marca => $porClave) {
            ksort($porClave, SORT_NATURAL);

            foreach ($porClave as $clave => $m) {
                arsort($m['nombres']);
                $nombre = array_key_first($m['nombres']); // el más frecuente en la fuente

                if (count($m['nombres']) > 1) {
                    $duplicados[] = ['nombres_fusionados', $marca, $clave, implode(' | ', array_keys($m['nombres'])), 'mismo modelo escrito de formas distintas'];
                }

                $observaciones = $m['observaciones'];
                $enConflicto = [];
                foreach ($m['codigos'] as $codigo => $origen) {
                    if (isset($conflictos[$codigo])) {
                        $enConflicto[] = $codigo;
                    }
                    $codigos[] = [$marca, $nombre, $clave, $codigo, '', isset($conflictos[$codigo]) ? 'conflicto' : 'ok', $origen['fuente'], $origen['fila'], $m['fecha']];
                }
                if ($enConflicto !== []) {
                    $observaciones[] = 'códigos compartidos con otro modelo: '.implode(', ', $enConflicto);
                }
                if ($m['codigos'] === []) {
                    $observaciones[] = 'sin códigos técnicos en la fuente';
                }

                $modelos[] = [
                    $marca,
                    $nombre,
                    $clave,
                    implode(' | ', array_keys($m['nombres'])),
                    implode(' | ', array_keys($m['codenames'])),
                    count($m['codigos']),
                    $m['fuente'],
                    $m['fecha'],
                    $enConflicto === [] ? 'ok' : 'dudoso',
                    implode('; ', array_unique($observaciones)),
                ];
            }
        }

        return [
            'modelos' => $modelos,
            'codigos' => $codigos,
            'no_telefonos' => $this->noTelefonos,
            'duplicados' => $duplicados,
            'incompletos' => $this->incompletos,
            'totales' => [
                'filas_leidas' => $this->filasLeidas,
                'fuera_de_alcance' => $this->fueraDeAlcance,
                'modelos' => count($modelos),
                'codigos' => count($codigos),
                'codigos_en_conflicto' => count($conflictos),
                'no_telefonos' => count($this->noTelefonos),
                'incompletos' => count($this->incompletos),
                'duplicados' => count($duplicados),
            ],
        ];
    }

    /** Devuelve (por referencia, para modificarlo) el modelo marca+clave, creándolo vacío si no existe. */
    private function &modelo(string $marca, string $clave, string $fuente, string $fecha): array
    {
        if (! isset($this->modelos[$marca][$clave])) {
            $this->modelos[$marca][$clave] = [
                'nombres' => [], 'codenames' => [], 'codigos' => [], 'observaciones' => [],
                'fuente' => $fuente, 'fecha' => $fecha,
            ];
        }

        return $this->modelos[$marca][$clave];
    }

    /** Registra un código en su modelo y en el índice código → modelos (para detectar conflictos). */
    private function agregarCodigo(array &$m, string $marca, string $clave, string $nombre, string $codigo, string $fuente, string $fila): void
    {
        $codigo = Normalizador::codigo($codigo);
        $m['codigos'][$codigo] ??= ['fuente' => $fuente, 'fila' => $fila];
        $this->codigoModelos[$codigo]["{$marca}|{$clave}"] ??= "{$marca} {$nombre}";
    }
}
