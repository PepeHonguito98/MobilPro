<?php

namespace App\Support\Catalogo;

use App\Models\Marca;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Calcula QUÉ haría una importación del catálogo, sin escribir nada.
 * Solo hace SELECT de marcas, dispositivos y dispositivo_codigos.
 *
 * Reglas aprobadas:
 * - Solo modelos con estado "ok" y códigos con estado "ok".
 * - Nunca se cambia el "modelo" de un dispositivo existente.
 * - Un dispositivo cargado a mano que coincide con el catálogo NO se toca:
 *   se informa como posible asociación (con sus códigos sugeridos).
 * - Un código que ya pertenece a otro dispositivo es un conflicto y no se importa.
 * - No se crean compatibilidades (articulo_dispositivo).
 */
class PlanificadorImportacion
{
    public const MAX_MODELO = 150;

    public const MAX_CODIGO = 50;

    /**
     * @param  list<array<string, string>>  $modelos  filas de catalogo-modelos.csv
     * @param  list<array<string, string>>  $codigos  filas de catalogo-codigos.csv
     * @param  array<string, string>  $referencias  fuente => referencia del original (sha256 / revid)
     */
    public function __construct(
        private array $modelos,
        private array $codigos,
        private array $referencias,
    ) {}

    public function planificar(): array
    {
        $plan = [
            'migracion_aplicada' => self::migracionAplicada(),
            'marcas' => [],
            'modelos_crear' => [],
            'modelos_actualizar' => [],
            'codigos_crear' => [],
            'duplicados' => [],
            'omitidos' => [],
            'conflictos' => [],
            'asociaciones' => [],
        ];

        // --- Estado actual de la base (solo lectura) ------------------------------
        $marcasExistentes = DB::table('marcas')->select(['id', 'nombre'])->get();
        $marcaPorNombre = [];   // nombre canónico => id (coincidencia exacta)
        $marcaBloqueada = [];   // canónica => motivo (existe con otro nombre: alias sin revisar)
        $canonicaDeId = [];

        foreach ($marcasExistentes as $m) {
            $nombre = Marca::normalizar($m->nombre);
            $canonica = self::canonica($nombre);
            $canonicaDeId[$m->id] = $canonica ?? $nombre;

            if ($canonica === $nombre) {
                $marcaPorNombre[$nombre] = $m->id;
            } elseif ($canonica !== null) {
                $marcaBloqueada[$canonica] = "ya existe la marca \"{$m->nombre}\" (alias de {$canonica}); revisar antes de importar";
            }
        }

        $columnasNuevas = $plan['migracion_aplicada'];
        $existentes = DB::table('dispositivos')
            ->select(array_merge(['id', 'marca_id', 'modelo'], $columnasNuevas ? ['clave', 'fuente', 'fuente_ref', 'fecha_fuente'] : []))
            ->orderBy('id')
            ->get();

        $dispositivoPorClave = []; // "MARCA|clave" => fila
        foreach ($existentes as $d) {
            $marca = $canonicaDeId[$d->marca_id];
            $clave = ($columnasNuevas && $d->clave) ? $d->clave : Normalizador::clave($marca, $d->modelo);
            $k = "{$marca}|{$clave}";

            if (isset($dispositivoPorClave[$k])) {
                $plan['conflictos'][] = ['dispositivo_existente', $marca, $d->modelo, "misma clave que el dispositivo #{$dispositivoPorClave[$k]->id} \"{$dispositivoPorClave[$k]->modelo}\""];

                continue;
            }
            $d->manual = ! $columnasNuevas || $d->fuente === null;
            $dispositivoPorClave[$k] = $d;
        }

        $codigoExistente = DB::table('dispositivo_codigos')->pluck('dispositivo_id', 'codigo')->all();

        // --- Marcas ---------------------------------------------------------------
        $marcasCatalogo = array_unique(array_column($this->modelos, 'marca'));
        sort($marcasCatalogo);
        foreach ($marcasCatalogo as $marca) {
            $plan['marcas'][$marca] = match (true) {
                isset($marcaBloqueada[$marca]) && ! isset($marcaPorNombre[$marca]) => ['accion' => 'bloqueada', 'motivo' => $marcaBloqueada[$marca]],
                isset($marcaPorNombre[$marca]) => ['accion' => 'existente', 'id' => $marcaPorNombre[$marca]],
                default => ['accion' => 'crear'],
            };
        }

        // --- Modelos --------------------------------------------------------------
        $destino = [];      // "MARCA|clave" => 'crear' | 'actualizar' | 'asociacion'
        $asociacion = [];   // "MARCA|clave" => índice en $plan['asociaciones']
        $vistos = [];
        $modelosVistos = [];

        foreach ($this->modelos as $m) {
            $marca = $m['marca'];
            $k = "{$marca}|{$m['clave']}";

            if ($m['estado'] !== 'ok') {
                $plan['omitidos'][] = ['modelo', $marca, $m['modelo_comercial'], 'modelo dudoso: '.$m['observaciones']];

                continue;
            }
            if ($plan['marcas'][$marca]['accion'] === 'bloqueada') {
                $plan['omitidos'][] = ['modelo', $marca, $m['modelo_comercial'], $plan['marcas'][$marca]['motivo']];

                continue;
            }
            if (mb_strlen($m['modelo_comercial']) > self::MAX_MODELO || $m['clave'] === '') {
                $plan['omitidos'][] = ['modelo', $marca, $m['modelo_comercial'], 'nombre vacío o de más de '.self::MAX_MODELO.' caracteres'];

                continue;
            }
            $textoModelo = $marca.'|'.mb_strtolower($m['modelo_comercial']);
            if (isset($vistos[$k]) || isset($modelosVistos[$textoModelo])) {
                $plan['duplicados'][] = ['modelo', $marca, $m['modelo_comercial'], 'repetido dentro del catálogo; se toma la primera aparición'];

                continue;
            }
            $vistos[$k] = true;
            $modelosVistos[$textoModelo] = true;

            $fuenteRef = $this->referencias[$m['fuente']] ?? null;
            $existente = $dispositivoPorClave[$k] ?? null;

            if ($existente === null) {
                $destino[$k] = 'crear';
                $plan['modelos_crear'][] = [
                    'marca' => $marca, 'modelo' => $m['modelo_comercial'], 'clave' => $m['clave'],
                    'fuente' => $m['fuente'], 'fuente_ref' => $fuenteRef, 'fecha_fuente' => $m['fecha_fuente'],
                ];
            } elseif ($existente->manual) {
                $destino[$k] = 'asociacion';
                $asociacion[$k] = count($plan['asociaciones']);
                $plan['asociaciones'][] = [
                    'dispositivo_id' => $existente->id, 'marca' => $marca, 'modelo_existente' => $existente->modelo,
                    'modelo_catalogo' => $m['modelo_comercial'], 'clave' => $m['clave'], 'codigos_sugeridos' => [],
                    'motivo' => 'dispositivo cargado a mano con la misma clave: no se modifica; revisar si se le agregan los códigos',
                ];
            } else {
                $cambios = array_filter([
                    'fuente' => $existente->fuente !== $m['fuente'] ? $m['fuente'] : null,
                    'fuente_ref' => $existente->fuente_ref !== $fuenteRef ? $fuenteRef : null,
                    'fecha_fuente' => $existente->fecha_fuente !== $m['fecha_fuente'] ? $m['fecha_fuente'] : null,
                ], fn ($v) => $v !== null);

                $destino[$k] = 'actualizar';
                if ($cambios !== []) {
                    $plan['modelos_actualizar'][] = [
                        'dispositivo_id' => $existente->id, 'marca' => $marca, 'modelo' => $existente->modelo,
                        'cambios' => $cambios,
                        'nota' => $existente->modelo !== $m['modelo_comercial'] ? "la fuente lo llama \"{$m['modelo_comercial']}\"; el nombre NO se cambia" : '',
                    ];
                }
            }
        }

        // --- Códigos --------------------------------------------------------------
        $codigosVistos = [];
        foreach ($this->codigos as $c) {
            $marca = $c['marca'];
            $k = "{$marca}|{$c['clave']}";
            $codigo = Normalizador::codigo($c['codigo']);

            if ($c['estado'] !== 'ok') {
                $plan['conflictos'][] = ['codigo_en_fuente', $marca, $codigo, "la fuente lo asigna a más de un modelo (aquí: {$c['modelo_comercial']})"];

                continue;
            }
            if (! isset($destino[$k])) {
                $plan['omitidos'][] = ['codigo', $marca, $codigo, "su modelo \"{$c['modelo_comercial']}\" no se importa"];

                continue;
            }
            if (mb_strlen($codigo) > self::MAX_CODIGO) {
                $plan['omitidos'][] = ['codigo', $marca, $codigo, 'más de '.self::MAX_CODIGO.' caracteres'];

                continue;
            }
            if (isset($codigosVistos[$codigo])) {
                $plan['duplicados'][] = ['codigo', $marca, $codigo, "repetido dentro del catálogo (ya en {$codigosVistos[$codigo]})"];

                continue;
            }
            $codigosVistos[$codigo] = $c['modelo_comercial'];

            if ($destino[$k] === 'asociacion') {
                $plan['asociaciones'][$asociacion[$k]]['codigos_sugeridos'][] = $codigo;

                continue;
            }

            if (isset($codigoExistente[$codigo])) {
                $propio = $destino[$k] === 'actualizar' && ($dispositivoPorClave[$k]->id ?? null) === $codigoExistente[$codigo];
                if ($propio) {
                    $plan['omitidos'][] = ['codigo', $marca, $codigo, 'ya existe en el mismo dispositivo (sin cambios)'];
                } else {
                    $plan['conflictos'][] = ['codigo_existente', $marca, $codigo, "ya está asignado al dispositivo #{$codigoExistente[$codigo]}; no se mueve"];
                }

                continue;
            }

            $plan['codigos_crear'][] = [
                'marca' => $marca, 'clave' => $c['clave'], 'codigo' => $codigo,
                'region' => $c['region'] !== '' ? $c['region'] : null,
                'fuente' => $c['fuente'], 'fuente_ref' => $c['fila_origen'], 'fecha_fuente' => $c['fecha_fuente'],
            ];
        }

        // Una marca nueva solo se crea si va a tener al menos un modelo.
        $marcasConModelos = array_flip(array_column($plan['modelos_crear'], 'marca'));
        foreach ($plan['marcas'] as $marca => $m) {
            if ($m['accion'] === 'crear' && ! isset($marcasConModelos[$marca])) {
                $plan['marcas'][$marca] = ['accion' => 'sin_modelos', 'motivo' => 'ningún modelo importable; no se crea'];
            }
        }

        $plan['totales'] = [
            'marcas_nuevas' => count(array_filter($plan['marcas'], fn ($m) => $m['accion'] === 'crear')),
            'marcas_existentes' => count(array_filter($plan['marcas'], fn ($m) => $m['accion'] === 'existente')),
            'marcas_bloqueadas' => count(array_filter($plan['marcas'], fn ($m) => $m['accion'] === 'bloqueada')),
            'modelos_crear' => count($plan['modelos_crear']),
            'modelos_actualizar' => count($plan['modelos_actualizar']),
            'codigos_crear' => count($plan['codigos_crear']),
            'duplicados' => count($plan['duplicados']),
            'omitidos_modelos' => count(array_filter($plan['omitidos'], fn ($o) => $o[0] === 'modelo')),
            'omitidos_codigos' => count(array_filter($plan['omitidos'], fn ($o) => $o[0] === 'codigo')),
            'conflictos' => count($plan['conflictos']),
            'posibles_asociaciones' => count($plan['asociaciones']),
        ];

        return $plan;
    }

    public static function migracionAplicada(): bool
    {
        return Schema::hasTable('catalogo_importaciones') && Schema::hasColumn('dispositivos', 'clave');
    }

    /** Marca canónica del catálogo para un nombre de la tabla marcas (o null si está fuera del alcance). */
    private static function canonica(string $nombre): ?string
    {
        if (array_key_exists($nombre, Normalizador::MARCAS)) {
            return $nombre;
        }

        return Normalizador::marca($nombre) ?? (Normalizador::MARCA_INVENTARIO[$nombre] ?? null);
    }
}
