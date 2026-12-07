<?php

namespace App\Support\Equipos;

use App\Models\Dispositivo;
use App\Models\EquipoVenta;
use App\Models\Marca;
use App\Support\Catalogo\Normalizador;

/**
 * Carga inicial de equipos para la venta desde la lista del propietario (CSV ";").
 *
 * Columnas (las que falten quedan vacías):
 *   marca;modelo;almacenamiento;ram;precio;condicion;observaciones
 *
 * Reglas (nunca se inventa nada):
 * - Marca: tiene que existir en `marcas` (no se crean marcas).
 * - Modelo: se busca en el catálogo técnico de esa marca (nombre exacto o misma clave,
 *   ej. "A54 5G" = "Galaxy A54 5G"); si no está, en las marcas relacionadas
 *   (XIAOMI ↔ REDMI/POCO, HONOR ↔ HUAWEI…) solo si hay UN candidato.
 *   Si no aparece: no se carga; queda en "modelos a crear" para que se apruebe su alta.
 * - Stock y mínimo: SIEMPRE vacíos (sin cargar). Condición: solo si la lista la dice.
 * - Precio: el informado, como valor inicial.
 * - Repetidos (mismo modelo, condición, almacenamiento y RAM): se carga UNO y queda
 *   "a revisar" con los precios vistos, para no duplicar el producto por accidente.
 * - Ya existente en la base: no se vuelve a cargar (se puede correr dos veces).
 * - Datos insuficientes (sin nuevo/usado, sin almacenamiento o sin precio): "a revisar".
 * - Observaciones: se conservan tal cual. Solo si lo dicen expresamente, además se completan
 *   la batería ("batería 73%" → 73 %, nunca stock ni precio) y los accesorios ("EN CAJA").
 * - Resolución de modelos (opcional, revisada a mano; ver database/data/etapa-10/resolucion-modelos.csv):
 *   "vincular" = el texto de la lista es ESE dispositivo (se verifica id + nombre);
 *   "crear" / "revisar" = no se carga y queda en "modelos a crear" con la justificación.
 */
class ImportadorEquipos
{
    public const COLUMNAS = ['marca', 'modelo', 'almacenamiento', 'ram', 'precio', 'condicion', 'observaciones'];

    /**
     * Arma el plan sin escribir nada.
     *
     * @param  list<array<string, string>>  $filas
     * @return array{crear: list<array>, existentes: list<array>, modelos_a_crear: list<array>, duplicados: list<array>, errores: list<array>}
     */
    public function planificar(array $filas, array $resoluciones = []): array
    {
        $resoluciones = collect($resoluciones)->keyBy(fn ($r) => self::claveResolucion($r['marca'], $r['modelo_lista']))->all();
        $plan = ['crear' => [], 'existentes' => [], 'modelos_a_crear' => [], 'duplicados' => [], 'errores' => []];
        $variantes = [];

        foreach ($filas as $i => $fila) {
            $n = $i + 2; // línea del CSV (1 = encabezado)
            $fila = array_map(fn ($v) => trim((string) $v), $fila + array_fill_keys(self::COLUMNAS, ''));

            if ($fila['marca'] === '' || $fila['modelo'] === '') {
                $plan['errores'][] = ['linea' => $n, 'motivo' => 'Falta marca o modelo.', 'fila' => implode(' | ', $fila)];

                continue;
            }
            $marca = Marca::where('nombre', Marca::normalizar(Normalizador::marcaDeInventario($fila['marca'])))->first();
            if (! $marca) {
                $plan['errores'][] = ['linea' => $n, 'motivo' => "La marca «{$fila['marca']}» no existe en el catálogo.", 'fila' => implode(' | ', $fila)];

                continue;
            }

            $resolucion = $resoluciones[self::claveResolucion($fila['marca'], $fila['modelo'])] ?? null;
            [$dispositivo, $candidatos, $regla] = $resolucion && $resolucion['accion'] === 'vincular'
                ? [$this->vinculado($resolucion), [], 'resolución']
                : ($resolucion ? [null, [], ''] : $this->dispositivo($marca, $fila['modelo']));
            if (! $dispositivo) {
                $plan['modelos_a_crear'][] = [
                    'linea' => $n, 'marca' => $marca->nombre, 'modelo' => $fila['modelo'], 'precio' => $fila['precio'],
                    'candidatos' => implode(', ', $candidatos),
                    'accion' => $resolucion['accion'] ?? 'investigar',
                    'propuesta' => $resolucion['modelo_catalogo'] ?? '',
                    'motivo' => $resolucion['justificacion']
                        ?? ($candidatos === [] ? 'No existe en el catálogo técnico.' : 'Varios modelos posibles: elegir o crear.'),
                ];

                continue;
            }

            $almacenamiento = self::capacidadGb($fila['almacenamiento']);
            $ram = self::capacidadGb($fila['ram']);
            $condicion = self::condicion($fila['condicion']);
            $precio = self::precio($fila['precio']);
            if (($fila['almacenamiento'] !== '' && $almacenamiento === null) || ($fila['ram'] !== '' && $ram === null)
                || ($fila['precio'] !== '' && $precio === null) || ($fila['condicion'] !== '' && $condicion === null)) {
                $plan['errores'][] = ['linea' => $n, 'motivo' => 'Almacenamiento, RAM, precio o condición ilegibles.', 'fila' => implode(' | ', $fila)];

                continue;
            }

            $clave = implode('|', [$dispositivo->id, $condicion, $almacenamiento, $ram]);
            $registro = [
                'linea' => $n, 'dispositivo_id' => $dispositivo->id, 'marca' => $dispositivo->marca->nombre, 'modelo' => $dispositivo->modelo,
                'texto_lista' => "{$fila['marca']} {$fila['modelo']}", 'condicion' => $condicion, 'almacenamiento_gb' => $almacenamiento,
                'ram_gb' => $ram, 'precio_venta' => $precio, 'observaciones' => $fila['observaciones'] !== '' ? $fila['observaciones'] : null,
                'regla' => $regla, 'precio_lista' => $fila['precio'],
                'bateria_porcentaje' => self::bateria($fila['observaciones']),
                'accesorios' => self::accesorios($fila['observaciones']),
            ];

            // Repetido dentro de la lista: se suma al primero y queda para revisar.
            if (isset($variantes[$clave])) {
                $primero = &$plan['crear'][$variantes[$clave]];
                $primero['repetido_en'][] = $n;
                $primero['precios_vistos'][] = $precio;
                $plan['duplicados'][] = [
                    'linea' => $n, 'igual_a_linea' => $primero['linea'], 'marca' => $marca->nombre, 'modelo' => $dispositivo->modelo,
                    'variante' => self::textoVariante($registro), 'precio' => $precio, 'precio_primero' => $primero['precio_venta'],
                    'mismo_precio' => $precio === $primero['precio_venta'] ? 'sí' : 'no',
                ];
                unset($primero);

                continue;
            }

            if ($condicion !== 'usado' && ($existente = EquipoVenta::varianteExistente($dispositivo->id, $condicion, $almacenamiento, $ram))) {
                $plan['existentes'][] = $registro + ['equipo_id' => $existente->id];

                continue;
            }

            $variantes[$clave] = count($plan['crear']);
            $plan['crear'][] = $registro + ['repetido_en' => [], 'precios_vistos' => [$precio]];
        }

        // Motivos de revisión (datos que faltan o repetidos).
        foreach ($plan['crear'] as &$r) {
            $falta = array_keys(array_filter([
                'nuevo/usado' => $r['condicion'] === null,
                'almacenamiento' => $r['almacenamiento_gb'] === null,
                'precio' => $r['precio_venta'] === null,
            ]));
            $motivos = $falta === [] ? [] : ['Falta: '.implode(', ', $falta).'.'];
            if ($r['repetido_en'] !== []) {
                $precios = array_unique(array_map(fn ($p) => $p === null ? 'sin precio' : '$'.number_format($p, 0, ',', '.'), $r['precios_vistos']));
                $motivos[] = 'Aparece '.(count($r['repetido_en']) + 1).' veces en la lista (líneas '.implode(', ', [$r['linea'], ...$r['repetido_en']]).')'
                    .(count($precios) === 1 ? ' con el mismo precio' : ' con precios distintos: '.implode(' / ', $precios))
                    .': confirmar si es un solo producto.';
            }
            $r['requiere_revision'] = $motivos !== [];
            $r['motivo_revision'] = $motivos === [] ? null : mb_substr(implode(' ', $motivos), 0, 255);
        }
        unset($r);

        return $plan;
    }

    /**
     * Crea los equipos del plan. Stock y mínimo quedan vacíos (sin cargar).
     *
     * @return list<int> ids creados
     */
    public function aplicar(array $plan, string $origen): array
    {
        $ids = [];
        foreach ($plan['crear'] as $r) {
            $equipo = new EquipoVenta([
                'dispositivo_id' => $r['dispositivo_id'],
                'condicion' => $r['condicion'],
                'almacenamiento_gb' => $r['almacenamiento_gb'],
                'ram_gb' => $r['ram_gb'],
                'precio_venta' => $r['precio_venta'],
                'stock' => null,
                'stock_minimo' => null,
                'observaciones' => $r['observaciones'],
                'bateria_porcentaje' => $r['bateria_porcentaje'],
                'accesorios' => $r['accesorios'],
                'requiere_revision' => $r['requiere_revision'],
                'motivo_revision' => $r['motivo_revision'],
            ]);
            $equipo->forceFill(['origen' => mb_substr($origen, 0, 60)])->save();
            $ids[] = $equipo->id;
        }

        return $ids;
    }

    /** Clave de la resolución: marca y modelo tal como están en la lista, en mayúsculas y sin espacios de más. */
    public static function claveResolucion(string $marca, string $modelo): string
    {
        return mb_strtoupper(preg_replace('/\s+/u', ' ', trim($marca)).'|'.preg_replace('/\s+/u', ' ', trim($modelo)));
    }

    /** Dispositivo de una resolución "vincular": el id tiene que existir y llamarse como dice el archivo. */
    private function vinculado(array $resolucion): Dispositivo
    {
        $d = Dispositivo::with('marca')->find((int) $resolucion['dispositivo_id']);
        if (! $d || $d->modelo !== $resolucion['modelo_catalogo']) {
            throw new \RuntimeException("Resolución inválida para «{$resolucion['modelo_lista']}»: el dispositivo #{$resolucion['dispositivo_id']} no es «{$resolucion['modelo_catalogo']}».");
        }

        return $d;
    }

    /**
     * Modelo del catálogo: misma marca (nombre o clave) y, si no, marcas relacionadas con un único candidato.
     *
     * @return array{0: ?Dispositivo, 1: list<string>, 2: string} [dispositivo, candidatos si es ambiguo, regla]
     */
    private function dispositivo(Marca $marca, string $modelo): array
    {
        if ($porNombre = Dispositivo::deMarcaYModelo($marca->id, $modelo)) {
            return [$porNombre, [], 'nombre'];
        }
        if ($porClave = Dispositivo::deMarcaYClave($marca->id, Dispositivo::claveDe($marca->nombre, $modelo))) {
            return [$porClave, [], 'clave'];
        }

        $relacionadas = Marca::whereIn('nombre', Normalizador::MARCAS_RELACIONADAS[$marca->nombre] ?? [])->get();
        $candidatos = $relacionadas->map(fn (Marca $m) => Dispositivo::deMarcaYModelo($m->id, $modelo)
            ?? Dispositivo::deMarcaYClave($m->id, Dispositivo::claveDe($m->nombre, $modelo)))->filter()->unique('id')->values();

        if ($candidatos->count() === 1) {
            return [$candidatos->first(), [], 'marca relacionada'];
        }

        return [null, $candidatos->map(fn ($d) => $d->nombreCompleto()." (#{$d->id})")->all(), ''];
    }

    /** "256", "256GB", "256 gb", "1TB" → GB. Vacío o ilegible → null. */
    public static function capacidadGb(string $texto): ?int
    {
        if (! preg_match('/^\s*(\d+(?:[.,]\d+)?)\s*(gb|g|tb|t)?\s*$/i', $texto, $m)) {
            return null;
        }
        $valor = (float) str_replace(',', '.', $m[1]);
        $gb = in_array(strtolower($m[2] ?? ''), ['tb', 't'], true) ? $valor * 1024 : $valor;

        return $gb >= 1 ? (int) round($gb) : null;
    }

    /** "$ 450.000", "450000", "450.000,50" → 450000.0 / 450000.5. Vacío o ilegible → null. */
    public static function precio(string $texto): ?float
    {
        $t = preg_replace('/[\s$]|ARS/iu', '', $texto);
        if ($t === '' || ! preg_match('/^\d[\d.,]*$/', $t)) {
            return null;
        }
        if (str_contains($t, ',')) {
            $t = str_replace(['.', ','], ['', '.'], $t); // 450.000,50
        } elseif (preg_match('/\.\d{3}(\.|$)/', $t)) {
            $t = str_replace('.', '', $t); // 450.000
        }

        return is_numeric($t) ? (float) $t : null;
    }

    /** Batería SOLO si está escrita como "batería NN%" (0 a 100). Si no, null. */
    public static function bateria(string $observaciones): ?int
    {
        if (! preg_match('/bater[ií]a\s*:?\s*(\d{1,3})\s*%/iu', $observaciones, $m) || (int) $m[1] > 100) {
            return null;
        }

        return (int) $m[1];
    }

    /** Accesorios / presentación SOLO si la lista los dice (hoy: "EN CAJA"). */
    public static function accesorios(string $observaciones): ?string
    {
        return preg_match('/\ben\s+caja\b/iu', $observaciones) ? 'EN CAJA' : null;
    }

    /** "nuevo"/"N"/"usado"/"U" → nuevo|usado. Vacío o desconocido → null. */
    public static function condicion(string $texto): ?string
    {
        return match (mb_strtolower(trim($texto))) {
            'nuevo', 'nueva', 'n', 'new' => 'nuevo',
            'usado', 'usada', 'u', 'used' => 'usado',
            default => null,
        };
    }

    public static function textoVariante(array $r): string
    {
        return implode(' · ', array_filter([
            $r['almacenamiento_gb'] ? "{$r['almacenamiento_gb']} GB" : null,
            $r['ram_gb'] ? "{$r['ram_gb']} GB RAM" : null,
            $r['condicion'],
        ]));
    }
}
