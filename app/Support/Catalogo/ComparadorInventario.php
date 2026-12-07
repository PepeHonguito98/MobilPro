<?php

namespace App\Support\Catalogo;

/**
 * Compara un modelo del inventario contra el catálogo de importación.
 *
 * - segura: misma marca (o alias declarado), misma clave y modelo del catálogo "ok".
 * - probable: difiere solo en 4G/5G/LTE o "+"/"Plus", está en una marca relacionada,
 *   el modelo del catálogo es dudoso o el artículo quedó pendiente en la propuesta.
 * - no_encontrada: nada de lo anterior.
 *
 * Nunca convierte una coincidencia aproximada en segura.
 */
class ComparadorInventario
{
    public const SEGURA = 'segura';

    public const PROBABLE = 'probable';

    public const NO_ENCONTRADA = 'no_encontrada';

    /** @var array<string, array<string, array<string, string>>> marca => clave => fila del catálogo */
    private array $exacto = [];

    /** @var array<string, array<string, list<array<string, string>>>> marca => clave flexible => filas */
    private array $flexible = [];

    /** @var array<string, list<string>> "marca|clave" => códigos sin conflicto */
    private array $codigos = [];

    /**
     * @param  list<array<string, string>>  $modelos  filas de catalogo-modelos.csv
     * @param  list<array<string, string>>  $codigos  filas de catalogo-codigos.csv
     */
    public function __construct(array $modelos, array $codigos)
    {
        foreach ($modelos as $m) {
            $this->exacto[$m['marca']][$m['clave']] = $m;
            $this->flexible[$m['marca']][Normalizador::claveFlexible($m['clave'])][] = $m;
        }
        foreach ($codigos as $c) {
            if ($c['estado'] === 'ok') {
                $this->codigos[$c['marca'].'|'.$c['clave']][] = $c['codigo'];
            }
        }
    }

    /**
     * @return array{categoria: string, candidatos: list<string>, codigos: list<string>, motivo: string}
     */
    public function comparar(string $marcaInventario, string $modelo, bool $articuloPendiente = false): array
    {
        $marca = Normalizador::marcaDeInventario($marcaInventario);

        if (! array_key_exists($marca, Normalizador::MARCAS)) {
            return $this->resultado(self::NO_ENCONTRADA, [], 'marca fuera del alcance del catálogo');
        }

        $clave = Normalizador::clave($marca, $modelo);
        if ($clave === '') {
            return $this->resultado(self::NO_ENCONTRADA, [], 'el modelo queda vacío al normalizar');
        }

        if (isset($this->exacto[$marca][$clave])) {
            $m = $this->exacto[$marca][$clave];

            if ($articuloPendiente) {
                return $this->resultado(self::PROBABLE, [$m], 'coincidencia exacta, pero el artículo está pendiente de revisión en la propuesta');
            }
            if ($m['estado'] !== 'ok') {
                return $this->resultado(self::PROBABLE, [$m], 'coincidencia exacta con un modelo dudoso del catálogo: '.$m['observaciones']);
            }

            return $this->resultado(self::SEGURA, [$m], 'coincidencia exacta de marca y modelo', $this->codigos["{$marca}|{$clave}"] ?? []);
        }

        $candidatos = $this->flexible[$marca][Normalizador::claveFlexible($clave)] ?? [];
        if ($candidatos !== []) {
            return $this->resultado(self::PROBABLE, $candidatos, 'difiere en 4G/5G/LTE o en "+"/"Plus"'.(count($candidatos) > 1 ? '; hay varios candidatos' : ''));
        }

        // Marca relacionada: el modelo tal cual, o con la marca del inventario delante
        // (Google publica muchos Honor como "HUAWEI" con nombre "HONOR 20").
        foreach (Normalizador::MARCAS_RELACIONADAS[$marca] ?? [] as $relacionada) {
            foreach ([$modelo, "{$marca} {$modelo}"] as $texto) {
                $claveRelacionada = Normalizador::clave($relacionada, $texto);
                $candidatos = isset($this->exacto[$relacionada][$claveRelacionada])
                    ? [$this->exacto[$relacionada][$claveRelacionada]]
                    : ($this->flexible[$relacionada][Normalizador::claveFlexible($claveRelacionada)] ?? []);

                if ($candidatos !== []) {
                    return $this->resultado(self::PROBABLE, $candidatos, "encontrado en la marca relacionada {$relacionada}, no en {$marca}");
                }
            }
        }

        return $this->resultado(self::NO_ENCONTRADA, [], 'sin coincidencias en el catálogo');
    }

    private function resultado(string $categoria, array $candidatos, string $motivo, array $codigos = []): array
    {
        return [
            'categoria' => $categoria,
            'candidatos' => array_map(fn ($m) => $m['marca'].' '.$m['modelo_comercial'], $candidatos),
            'codigos' => $categoria === self::SEGURA ? $codigos : [],
            'motivo' => $motivo,
        ];
    }
}
