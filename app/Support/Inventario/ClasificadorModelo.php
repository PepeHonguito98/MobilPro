<?php

namespace App\Support\Inventario;

/**
 * Lee el texto original de un artículo ("A15/A15 5G OLED C/M ITECNICO") y propone
 * cómo separarlo: dispositivos compatibles, marco, color y calidad.
 *
 * Es deliberadamente conservador: ante cualquier duda marca la fila como
 * "pendiente" con un motivo, en vez de adivinar. No escribe en la base de datos.
 *
 * Reglas acordadas:
 * - Calidad: solo ORIGINAL, OLED o INCELL.
 * - ITECNICO y CROWN son proveedores: se informan, pero no se aplican.
 * - El código de Byte de la descripción se ignora.
 * - "Compatibles: ..." de la descripción no se convierte en vínculos (mezcla
 *   modelos comerciales y códigos técnicos); queda para revisión manual.
 */
class ClasificadorModelo
{
    public const CALIDADES = ['ORIGINAL', 'OLED', 'INCELL'];

    public const PROVEEDORES = ['ITECNICO', 'CROWN'];

    public const COLORES = [
        'NEGRO', 'BLANCO', 'DORADO', 'AZUL', 'ROJO', 'VERDE', 'GRIS', 'PLATA',
        'PLATEADO', 'VIOLETA', 'ROSA', 'CELESTE', 'AMARILLO', 'MORADO', 'NARANJA',
    ];

    /** Palabras que aparecen en los datos pero no se sabe qué son: requieren revisión. */
    public const SIN_CLASIFICAR = ['TECNICO', 'GX', 'JK', 'GOLD', 'EDITION', 'AMOLED', 'TFT', 'INCEL'];

    /**
     * @return array{
     *   dispositivos: list<string>, con_marco: bool, color: ?string, calidad: ?string,
     *   proveedor_detectado: ?string, compatibles_texto: ?string, notas_revision: ?string,
     *   estado: 'auto'|'pendiente', motivos: list<string>
     * }
     */
    public function clasificar(string $modelo, ?string $descripcion = null): array
    {
        $motivos = [];
        $texto = mb_strtoupper(preg_replace('/\s+/u', ' ', trim($modelo)));

        // 1. Marco: se quita antes de separar por "/" (C/M lleva una barra).
        $conMarco = false;
        if (preg_match('~(^|\s)C/M(\s|$)~u', $texto)) {
            $conMarco = true;
            $texto = preg_replace('~(^|\s)C/M(?=\s|$)~u', ' ', $texto);
        }
        if (preg_match('~(^|\s)S/M(\s|$)~u', $texto)) {
            $motivos[] = 'tiene S/M';
            $texto = preg_replace('~(^|\s)S/M(?=\s|$)~u', ' ', $texto);
        }

        // 2. Palabras especiales (calidad, proveedor, color, sin clasificar), en cualquier posición.
        $calidades = [];
        $proveedores = [];
        $colores = [];
        $restantes = [];

        foreach (preg_split('/\s+/u', trim($texto), -1, PREG_SPLIT_NO_EMPTY) as $palabra) {
            match (true) {
                in_array($palabra, self::CALIDADES, true) => $calidades[] = $palabra,
                in_array($palabra, self::PROVEEDORES, true) => $proveedores[] = $palabra,
                in_array($palabra, self::COLORES, true) => $colores[] = $palabra,
                default => $restantes[] = $palabra,
            };
        }

        foreach ($restantes as $palabra) {
            if (in_array($palabra, self::SIN_CLASIFICAR, true)) {
                $motivos[] = "palabra sin clasificar: {$palabra}";
            }
        }

        if (count(array_unique($calidades)) > 1) {
            $motivos[] = 'más de una calidad: '.implode(', ', array_unique($calidades));
        }
        if (count(array_unique($colores)) > 1) {
            $motivos[] = 'más de un color: '.implode(', ', array_unique($colores));
        }

        // 3. Lo que queda son los modelos, separados por "/".
        $modelosTexto = implode(' ', array_filter($restantes, fn ($p) => ! in_array($p, self::SIN_CLASIFICAR, true)));
        $partes = array_values(array_filter(array_map(
            fn ($p) => trim(preg_replace('/\s+/u', ' ', $p)),
            explode('/', $modelosTexto),
        ), fn ($p) => $p !== ''));

        // Con un solo modelo, el texto completo ES el nombre ("HONOR 70 5G", "MOTO EDGE").
        // Con varios, un fragmento sin número o que empieza con número puede ser
        // un recorte del anterior ("IPHONE 12/12 PRO", "Y9S/Y PRIME"): no se adivina.
        $dispositivos = [];
        foreach ($partes as $parte) {
            if (count($partes) > 1) {
                if (! preg_match('/\d/u', $parte)) {
                    $motivos[] = "modelo sin número: {$parte}";
                } elseif (preg_match('/^\d/u', $parte)) {
                    $motivos[] = "modelo incompleto (empieza con número): {$parte}";
                }
            }
            $dispositivos[] = $parte;
        }

        $dispositivos = array_values(array_unique($dispositivos));
        if ($dispositivos === []) {
            $motivos[] = 'no se encontró ningún modelo';
        }

        // 4. Descripción: compatibles y notas (el código de Byte se ignora).
        $compatibles = [];
        $notas = [];
        foreach (explode('|', (string) $descripcion) as $parte) {
            $parte = trim($parte);
            if ($parte === '' || preg_match('/^Byte\b/u', $parte)) {
                continue;
            }
            if (str_starts_with($parte, 'Compatibles:')) {
                $compatibles[] = trim(mb_substr($parte, mb_strlen('Compatibles:')));
            } else {
                $notas[] = $parte;
            }
        }

        $color = $colores === [] ? null : $colores[0];

        return [
            'dispositivos' => $dispositivos,
            'con_marco' => $conMarco,
            'color' => $color === null || $color === 'NEGRO' ? null : mb_convert_case($color, MB_CASE_TITLE),
            'calidad' => $calidades === [] ? null : $calidades[0],
            'proveedor_detectado' => $proveedores === [] ? null : implode(', ', array_unique($proveedores)),
            'compatibles_texto' => $compatibles === [] ? null : implode('; ', $compatibles),
            'notas_revision' => $notas === [] ? null : implode(' | ', $notas),
            'estado' => $motivos === [] ? 'auto' : 'pendiente',
            'motivos' => array_values(array_unique($motivos)),
        ];
    }
}
