<?php

namespace App\Support\Inventario;

use App\Support\Catalogo\Normalizador;
use Illuminate\Support\Facades\DB;

/**
 * Revisión de la propuesta de compatibilidades contra el CATÁLOGO real
 * (marcas, dispositivos y códigos técnicos). Solo lee la base; no escribe nada.
 *
 * Para cada modelo escrito en un artículo ("REDMI 9/9 PRIME/POCO M2"):
 *
 * 1. Marca real: si el modelo empieza con otra marca ("POCO M2", "INFINIX SMART 7",
 *    "ALCATEL 3X") se busca en esa marca; si no, en la del artículo (IPHONE → APPLE).
 * 2. Nombres a probar:
 *    - el texto tal cual ("8A" en REDMI = "Redmi 8A");
 *    - si está incompleto (empieza con número), con la serie del primer modelo
 *      ("REDMI NOTE 9/9T" → "REDMI NOTE 9T");
 *    - si no tiene número ("EDGE 50 5G/PRO"), como sufijo del primer modelo ("EDGE 50 PRO").
 * 3. Coincidencia por CLAVE exacta (Normalizador::clave), la misma que usa el catálogo.
 *    - un solo dispositivo → "unico";
 *    - varios nombres posibles que llevan a dispositivos distintos → "ambiguo";
 *    - "A22 4G" sin un "A22 4G" en el catálogo = el modelo base "A22" (regla 4G/LTE);
 *    - "+" = "PLUS" si eso da un único dispositivo;
 *    - un código técnico exacto (ej. "SM-A135F") → su dispositivo;
 *    - variantes 4G/5G/Plus o una marca relacionada (HONOR/HUAWEI…) → "ambiguo";
 *    - nada → "nuevo" (nombre completo que el catálogo no tiene) o
 *      "insuficiente" (texto incompleto o sin número).
 *
 * Nunca inventa modelos ni códigos: solo devuelve dispositivos que existen.
 */
class RevisorCompatibilidades
{
    /** Proveedores conocidos: nunca son modelos ni calidades. */
    public const PROVEEDORES = ['GOLD EDITION', 'ITECNICO', 'CROWN', 'GX'];

    /**
     * Palabras que no forman parte del modelo (calidad, marco, color, proveedor, tipo de repuesto).
     * DISPLAY / TOUCH describen la pieza ("DISPLAY (G530/G531/G532)"); SERVIPACK es el
     * repuesto de servicio del fabricante ("MI A3 SERVIPACK").
     */
    private const RUIDO = ['OLED', 'INCELL', 'ORIGINAL', 'C/M', 'S/M', 'GOLD', 'EDITION', 'ITECNICO', 'CROWN', 'GX',
        'DISPLAY', 'TOUCH', 'SERVIPACK'];

    /** Abreviaturas de marca usadas en el negocio: "RL C65" = realme C65, "RM 14X" = Redmi, "PC C3" = POCO C3. */
    private const ABREVIATURAS_MARCA = ['rl' => 'REALME', 'rm' => 'REDMI', 'pc' => 'POCO'];

    /** @var array<string, array<string, list<array{id:int, marca:string, modelo:string}>>> marca => clave => dispositivos */
    private array $porClave = [];

    /** @var array<string, array{id:int, marca:string, modelo:string}> código técnico => dispositivo */
    private array $porCodigo = [];

    /** @var array<string, string> palabra de marca (minúsculas) => marca del catálogo */
    private array $palabrasMarca = [];

    /**
     * Marcas cuyos modelos se nombran con números ("TCL 505", "HONOR 90 Lite", "Redmi 9"):
     * al menos 15 % de sus claves empieza con un dígito. En ellas "505" es un nombre
     * completo; en las demás ("10C" en TECNO, que es "Spark 10C") falta la serie.
     *
     * @var array<string, true>
     */
    private array $marcasNumericas = [];

    /** @var array<string, array{dispositivo: array{id:int, marca:string, modelo:string}, motivo: string}> "MARCA|TEXTO" o "MARCA|TEXTO|articulo" => destino */
    private array $equivalencias = [];

    /**
     * Equivalencias verificadas a mano (database/data/etapa-8/equivalencias.csv):
     * un texto del inventario que corresponde a UN dispositivo concreto del catálogo.
     * Cada una: marca_inventario, texto, articulo_id (o null = toda la marca), dispositivo, motivo.
     *
     * @param  list<array<string, mixed>>  $equivalencias
     */
    public function __construct(array $equivalencias = [])
    {
        foreach ($equivalencias as $e) {
            $clave = mb_strtoupper(trim($e['marca_inventario'])).'|'.self::limpiar($e['texto']).($e['articulo_id'] ? '|'.$e['articulo_id'] : '');
            $this->equivalencias[$clave] = ['dispositivo' => $e['dispositivo'], 'motivo' => $e['motivo']];
        }

        $dispositivos = DB::table('dispositivos')
            ->join('marcas', 'marcas.id', '=', 'dispositivos.marca_id')
            ->get(['dispositivos.id', 'marcas.nombre as marca', 'dispositivos.modelo', 'dispositivos.clave']);

        foreach ($dispositivos as $d) {
            $info = ['id' => (int) $d->id, 'marca' => $d->marca, 'modelo' => $d->modelo];
            $clave = $d->clave ?: Normalizador::clave($d->marca, $d->modelo);
            $this->porClave[$d->marca][$clave][] = $info;
        }

        $codigos = DB::table('dispositivo_codigos')
            ->join('dispositivos', 'dispositivos.id', '=', 'dispositivo_codigos.dispositivo_id')
            ->join('marcas', 'marcas.id', '=', 'dispositivos.marca_id')
            ->where('dispositivo_codigos.tipo', 'tecnico')
            ->get(['dispositivo_codigos.codigo', 'dispositivos.id', 'marcas.nombre as marca', 'dispositivos.modelo']);
        foreach ($codigos as $c) {
            $this->porCodigo[mb_strtoupper($c->codigo)] = ['id' => (int) $c->id, 'marca' => $c->marca, 'modelo' => $c->modelo];
        }

        foreach ($this->porClave as $marca => $claves) {
            $numericas = count(array_filter(array_keys($claves), fn ($k) => preg_match('/^\d/', (string) $k)));
            if ($numericas / max(count($claves), 1) >= 0.15) {
                $this->marcasNumericas[$marca] = true;
            }
        }

        foreach (array_keys(Normalizador::MARCAS) as $marca) {
            $this->palabrasMarca[mb_strtolower($marca)] = $marca;
        }
        $this->palabrasMarca['iphone'] = 'APPLE';
        $this->palabrasMarca += self::ABREVIATURAS_MARCA;
    }

    /**
     * Revisa los modelos de un artículo.
     *
     * @param  list<string>  $modelos  modelos tal como están en la propuesta ("REDMI 9", "9 PRIME", "POCO M2")
     * @return list<array{texto: string, marca: string, estado: string, dispositivos: list<array>, probados: list<string>, motivo: string}>
     */
    public function revisarModelos(array $modelos, string $marcaArticulo, ?int $articuloId = null): array
    {
        $modelos = array_values(array_filter(array_map(fn ($m) => self::limpiar($m), $modelos)));
        // "A34 4G-5G" = las dos versiones: "A34 4G" y "A34 5G".
        $modelos = collect($modelos)->flatMap(fn ($m) => preg_match('/^(.+?)\s+4G-5G$/', $m, $x)
            ? ["{$x[1]} 4G", "{$x[1]} 5G"] : [$m])->values()->all();
        $primero = $modelos[0] ?? '';

        return array_map(fn ($m) => $this->resolver($m, $marcaArticulo, $m === $primero ? null : $primero, $articuloId), $modelos);
    }

    /**
     * Resuelve un texto (modelo o código) contra el catálogo.
     *
     * @param  ?string  $contexto  primer modelo del artículo, para completar textos incompletos
     */
    public function resolver(string $texto, string $marcaArticulo, ?string $contexto = null, ?int $articuloId = null): array
    {
        $texto = self::limpiar($texto);
        $resultado = fn ($estado, $marca, $dispositivos, $probados, $motivo, $regla = null) => [
            'texto' => $texto, 'marca' => $marca, 'estado' => $estado,
            'dispositivos' => array_values($dispositivos), 'probados' => $probados, 'motivo' => $motivo,
            'regla' => $regla ?? $estado,
        ];

        if ($texto === '') {
            return $resultado('insuficiente', '', [], [], 'texto vacío');
        }

        // 0) Equivalencia verificada a mano (primero la del artículo, después la de la marca).
        $base = mb_strtoupper(trim($marcaArticulo)).'|'.$texto;
        $equivalencia = ($articuloId !== null ? $this->equivalencias["{$base}|{$articuloId}"] ?? null : null)
            ?? $this->equivalencias[$base] ?? null;
        if ($equivalencia !== null) {
            $d = $equivalencia['dispositivo'];

            return $resultado('unico', $d['marca'], [$d], [$texto], 'equivalencia verificada: '.$equivalencia['motivo'], 'equivalencia');
        }

        // ¿Código técnico exacto? (SM-A135F, XT2347-1…)
        if (isset($this->porCodigo[mb_strtoupper($texto)])) {
            $d = $this->porCodigo[mb_strtoupper($texto)];

            return $resultado('codigo', $d['marca'], [$d], [$texto], 'código técnico del catálogo');
        }

        // Código Samsung escrito sin "SM-" ("A105F", "A217", "G532"): vale si TODOS los
        // códigos que empiezan así son de UN mismo dispositivo.
        if (Normalizador::marcaDeInventario($marcaArticulo) === 'SAMSUNG' && preg_match('/^[A-Z]\d{3}[A-Z]{0,2}\d?$/', $texto)) {
            $prefijo = 'SM-'.$texto;
            $porCodigo = [];
            foreach ($this->porCodigo as $codigo => $d) {
                if (str_starts_with($codigo, $prefijo)) {
                    $porCodigo[$d['id']] = $d;
                }
            }
            if (count($porCodigo) === 1) {
                return $resultado('codigo', 'SAMSUNG', $porCodigo, [$prefijo.'…'], "código técnico Samsung ({$prefijo}…)");
            }
        }

        [$marca, $resto, $explicita] = $this->marcaDe($texto, $marcaArticulo);
        [$marcaCtx, $restoCtx] = $contexto !== null ? $this->marcaDe($contexto, $marcaArticulo) : [null, null];

        // Nombres a probar.
        $nombres = [$resto];
        $incompleto = (bool) preg_match('/^\d/', $resto);
        $sinNumero = ! preg_match('/\d/', $resto);
        if ($contexto !== null && ! $explicita && $marcaCtx === $marca) {
            $serie = self::serie($restoCtx);
            if ($incompleto && $serie !== '') {
                $nombres[] = "{$serie} {$resto}";       // "REDMI NOTE" + "9T"
            }
            if ($sinNumero) {
                $nombres[] = trim(preg_replace('/\s+(4G|5G|LTE)$/i', '', $restoCtx)).' '.$resto; // "EDGE 50" + "PRO"
            }
        }
        $nombres = array_values(array_unique($nombres));

        // 1) Clave exacta.
        $encontrados = [];
        foreach ($nombres as $n) {
            foreach ($this->porClave[$marca][Normalizador::clave($marca, $n)] ?? [] as $d) {
                $encontrados[$d['id']] = $d;
            }
        }
        if (count($encontrados) === 1) {
            return $resultado('unico', $marca, $encontrados, $nombres, 'clave exacta en el catálogo');
        }
        if (count($encontrados) > 1) {
            return $resultado('ambiguo', $marca, $encontrados, $nombres, 'el texto puede ser más de un modelo: '.self::lista($encontrados));
        }

        // 2) Reglas de equivalencia, solo si dan UN dispositivo.
        foreach ($nombres as $n) {
            $clave = Normalizador::clave($marca, $n);
            // "A22 4G" = "A22" (el catálogo nombra la versión 4G/LTE sin sufijo).
            if (preg_match('/^(.+?)(4g|lte)$/', $clave, $m) && count($this->porClave[$marca][$m[1]] ?? []) === 1) {
                return $resultado('unico', $marca, $this->porClave[$marca][$m[1]], $nombres, '4G/LTE = modelo base del catálogo');
            }
            // "+" = "PLUS".
            foreach ([str_replace('+', 'plus', $clave), str_replace('plus', '+', $clave)] as $alternativa) {
                if ($alternativa !== $clave && count($this->porClave[$marca][$alternativa] ?? []) === 1) {
                    return $resultado('unico', $marca, $this->porClave[$marca][$alternativa], $nombres, '"+" = "PLUS"');
                }
            }
        }

        // 3) Parecidos: variantes 4G/5G/Plus en la misma marca o la misma clave en una marca relacionada.
        $parecidos = [];
        foreach ($nombres as $n) {
            $flexible = Normalizador::claveFlexible(Normalizador::clave($marca, $n));
            foreach ($this->porClave[$marca] ?? [] as $clave => $lista) {
                if (Normalizador::claveFlexible($clave) === $flexible) {
                    foreach ($lista as $d) {
                        $parecidos[$d['id']] = $d;
                    }
                }
            }
            // En la marca relacionada se busca CON la palabra de marca: "REDMI 9" en XIAOMI es
            // "redmi9" (no "9", que sería el "Mi 9").
            foreach (Normalizador::MARCAS_RELACIONADAS[$marca] ?? [] as $relacionada) {
                foreach ($this->porClave[$relacionada][Normalizador::clave($relacionada, "{$marca} {$n}")] ?? [] as $d) {
                    $parecidos[$d['id']] = $d;
                }
            }
        }
        if ($parecidos !== []) {
            return $resultado('ambiguo', $marca, $parecidos, $nombres, 'no hay coincidencia exacta; posibles: '.self::lista($parecidos));
        }

        // 4) Sin coincidencia.
        if ($sinNumero) {
            return $resultado('insuficiente', $marca, [], $nombres, 'texto sin número de modelo');
        }
        if ($incompleto && ! isset($this->marcasNumericas[$marca])) {
            return $resultado('insuficiente', $marca, [], $nombres, 'modelo incompleto: falta la serie (ej. Spark, Camon, Y)');
        }

        return $resultado('nuevo', $marca, [], $nombres, 'nombre completo que no existe en el catálogo');
    }

    /** Proveedores mencionados en el nombre original: [nombre, motivo, confianza]. */
    public static function proveedoresEn(string $modeloOriginal): array
    {
        $texto = ' '.mb_strtoupper(preg_replace('/\s+/u', ' ', $modeloOriginal)).' ';
        $detectados = [];
        foreach (self::PROVEEDORES as $p) {
            if (str_contains($texto, " {$p} ")) {
                $detectados[] = [$p, "\"{$p}\" aparece como palabra completa en el nombre (proveedor conocido)", 'alta'];
            }
        }
        // "TECNICO" suelto: muy probablemente ITECNICO mal escrito, pero no es seguro.
        if (str_contains($texto, ' TECNICO ') && ! str_contains($texto, ' ITECNICO ')) {
            $detectados[] = ['ITECNICO', '"TECNICO" parece ITECNICO escrito sin la I (no confirmado)', 'baja'];
        }

        return $detectados;
    }

    /** Quita del texto calidad, marco, color y proveedores (no son parte del modelo). */
    public static function limpiar(string $texto): string
    {
        $texto = str_replace(['(', ')'], ' ', $texto);
        $texto = ' '.mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $texto))).' ';
        foreach (self::RUIDO as $palabra) {
            $texto = str_replace(" {$palabra} ", ' ', $texto);
        }

        return trim(preg_replace('/\s+/u', ' ', $texto));
    }

    /** [marca del catálogo, resto del texto, ¿la marca estaba escrita?] */
    private function marcaDe(string $texto, string $marcaArticulo): array
    {
        $palabras = explode(' ', $texto);
        $primera = mb_strtolower($palabras[0]);
        $deArticulo = Normalizador::marcaDeInventario($marcaArticulo);

        if (isset($this->palabrasMarca[$primera]) && count($palabras) > 1) {
            $marca = $this->palabrasMarca[$primera];
            // "IPHONE 12" en un artículo IPHONE o "REDMI 9" en un artículo REDMI: la marca es la misma.
            $resto = $marca === 'APPLE' ? $texto : implode(' ', array_slice($palabras, 1));

            return [$marca, $resto, $marca !== $deArticulo];
        }

        return [$deArticulo, $texto, false];
    }

    /** Palabras del modelo antes del primer número: "REDMI NOTE 9" → "REDMI NOTE"; "EDGE 40" → "EDGE". */
    private static function serie(string $modelo): string
    {
        $serie = [];
        foreach (explode(' ', $modelo) as $palabra) {
            if (preg_match('/\d/', $palabra)) {
                break;
            }
            $serie[] = $palabra;
        }

        return implode(' ', $serie);
    }

    private static function lista(array $dispositivos): string
    {
        return implode(', ', array_map(fn ($d) => "{$d['marca']} {$d['modelo']} (#{$d['id']})", array_values($dispositivos)));
    }
}
