<?php

namespace App\Support\Inventario\Planilla;

/**
 * Aspecto de las listas de precios: copia el de la planilla que el local llevaba a mano (título naranja, nombre del local,
 * aviso, encabezados negros y una banda de color por marca).
 *
 * Arma los pedidos de la API de Google para dejar una hoja completa. Los colores de marcas y disponibilidad son formato
 * condicional y las filas alternadas, un diseño de Google, como en aquella: así acompañan al renglón si se ordena o filtra.
 * En cada envío reemplazan a los anteriores de la hoja.
 *
 * @phpstan-import-type Hoja from ListaClientes
 */
final class EstiloPlanilla
{
    /** Título, nombre del local, aviso y encabezados. */
    private const FILAS_FIJAS = 4;

    private const ANCHOS = [440, 150, 190];

    private const ALTOS = [44, 30, 26, 32];

    private const ALTO_FILA = 24;

    private const NARANJA = 'FF9900';

    private const BLANCO = 'FFFFFF';

    private const NEGRO = '000000';

    /** Fondo y letra de la banda de cada marca. */
    private const MARCAS = [
        'SAMSUNG' => ['12289F', 'FFFFFF'], 'MOTOROLA' => ['E11637', 'FFFFFF'], 'XIAOMI' => ['FF6900', 'FFFFFF'], 'REDMI' => ['993300', 'FFFFFF'],
        'POCO' => ['000000', 'FFD900'], 'IPHONE' => ['000000', 'FFFFFF'], 'HUAWEI' => ['CF082B', 'FFFFFF'], 'LG' => ['A30034', 'FFFFFF'],
        'TCL' => ['E60012', 'FFFFFF'], 'REALME' => ['FFC713', '000000'], 'OPPO' => ['FFFFFF', '00A860'], 'HONOR' => ['882BE0', 'FFFFFF'],
        'VIVO' => ['415EFF', 'FFFFFF'], 'TECNO' => ['0066CC', 'FFFFFF'], 'ZTE' => ['FFFFFF', '005BAB'], 'NOKIA' => ['FFFFFF', '124191'],
        'INFINIX' => ['00A857', '000000'],
    ];

    private const OTRA_MARCA = ['333333', 'FFFFFF'];

    private const DISPONIBILIDAD = [ListaClientes::DISPONIBLE => '33A854', ListaClientes::SIN_STOCK => 'D83030', ListaClientes::CONSULTAR => self::NARANJA];

    /**
     * Pedidos que dejan la hoja exactamente con esta lista (no sobrevive nada de un envío anterior más largo).
     *
     * @param  Hoja  $hoja
     * @param  int  $reglas  reglas condicionales que la hoja ya tiene
     * @param  list<int>  $alternados  diseños de filas alternadas que ya tiene
     * @return list<array<string, mixed>>
     */
    public static function pedidos(int $id, array $hoja, string $local, string $actualizado, int $reglas = 0, array $alternados = []): array
    {
        $filas = [
            [self::celda($hoja['titulo'])],
            [self::celda(mb_strtoupper($local))],
            [self::celda("Consultá disponibilidad antes de realizar tu pedido. · Actualizado: {$actualizado}")],
            array_map(self::celda(...), ['DETALLE', 'PRECIO', 'DISPONIBILIDAD']),
            ...self::cuerpo($hoja['grupos']),
        ];
        // Al menos una fila debajo de los encabezados: Google no admite que todas estén fijas.
        $total = max(count($filas), self::FILAS_FIJAS + 1);
        $zona = fn (int $desde, int $hasta, int $col = 0, int $hastaCol = 3) => ['sheetId' => $id, 'startRowIndex' => $desde, 'endRowIndex' => $hasta,
            'startColumnIndex' => $col, 'endColumnIndex' => $hastaCol];
        $formato = fn (array $zona, array $f) => ['repeatCell' => ['range' => $zona, 'cell' => ['userEnteredFormat' => $f], 'fields' => 'userEnteredFormat']];

        return [
            ...array_fill(0, $reglas, ['deleteConditionalFormatRule' => ['sheetId' => $id, 'index' => 0]]),
            ...array_map(fn (int $b) => ['deleteBanding' => ['bandedRangeId' => $b]], $alternados),
            ['clearBasicFilter' => ['sheetId' => $id]],
            ['unmergeCells' => ['range' => ['sheetId' => $id]]],
            ['updateSheetProperties' => [
                'properties' => ['sheetId' => $id, 'tabColorStyle' => self::color(self::NARANJA), 'gridProperties' => [
                    'rowCount' => $total, 'columnCount' => count(self::ANCHOS), 'frozenRowCount' => self::FILAS_FIJAS, 'hideGridlines' => true,
                ]],
                'fields' => 'tabColorStyle,gridProperties(rowCount,columnCount,frozenRowCount,hideGridlines)',
            ]],
            $formato($zona(0, 1), self::formato('CENTER', 'Century', 20, self::BLANCO, self::NARANJA, ['bold' => true])),
            $formato($zona(1, 2), self::formato('CENTER', 'Century', 14, self::NARANJA, '212121', ['bold' => true])),
            $formato($zona(2, 3), self::formato('CENTER', 'Aptos Narrow', 11, '424242', 'F3F3F3', ['italic' => true])),
            $formato($zona(3, 4), self::formato('CENTER', 'Arial', 12, self::BLANCO, self::NEGRO, ['bold' => true])),
            $formato($zona(4, $total, 0, 1), self::formato('LEFT', 'Aptos Narrow', 11) + ['padding' => ['left' => 8]]),
            $formato($zona(4, $total, 1, 2), self::formato('CENTER', 'Aptos Narrow', 11)),
            $formato($zona(4, $total, 2), self::formato('CENTER', 'Aptos Narrow', 11, texto: ['bold' => true])),
            ['updateCells' => ['range' => ['sheetId' => $id], 'rows' => array_map(fn (array $f) => ['values' => $f], $filas), 'fields' => 'userEnteredValue,userEnteredFormat.numberFormat']],
            ...array_map(fn (int $f) => ['mergeCells' => ['range' => $zona($f, $f + 1), 'mergeType' => 'MERGE_ALL']], [0, 1, 2]),
            ...array_map(fn (int $c) => self::medida($id, 'COLUMNS', $c, $c + 1, self::ANCHOS[$c]), array_keys(self::ANCHOS)),
            ...array_map(fn (int $f) => self::medida($id, 'ROWS', $f, $f + 1, self::ALTOS[$f]), array_keys(self::ALTOS)),
            self::medida($id, 'ROWS', self::FILAS_FIJAS, $total, self::ALTO_FILA),
            ['setBasicFilter' => ['filter' => ['range' => $zona(self::FILAS_FIJAS - 1, $total)]]],
            ['addBanding' => ['bandedRange' => ['range' => $zona(self::FILAS_FIJAS, $total), 'rowProperties' => [
                'firstBandColorStyle' => self::color(self::BLANCO), 'secondBandColorStyle' => self::color('EEEEEE')]]]],
            ...self::reglas($zona(self::FILAS_FIJAS, $total), $zona(self::FILAS_FIJAS, $total, 2)),
        ];
    }

    /**
     * El renglón de una marca es el que no tiene disponibilidad. Las fórmulas no usan funciones ni separadores: valen en
     * cualquier idioma de la planilla.
     *
     * @param  array<string, int>  $todo
     * @param  array<string, int>  $disponibilidad
     * @return list<array<string, mixed>>
     */
    private static function reglas(array $todo, array $disponibilidad): array
    {
        $fila = self::FILAS_FIJAS + 1;
        $regla = fn (array $zona, string $tipo, string $valor, string $fondo, string $letra) => ['ranges' => [$zona], 'booleanRule' => [
            'condition' => ['type' => $tipo, 'values' => [['userEnteredValue' => $valor]]],
            'format' => ['backgroundColorStyle' => self::color($fondo), 'textFormat' => ['bold' => true, 'foregroundColorStyle' => self::color($letra)]],
        ]];
        $reglas = [];
        foreach (self::MARCAS as $marca => [$fondo, $letra]) {
            $reglas[] = $regla($todo, 'CUSTOM_FORMULA', "=(\$A{$fila}=\"{$marca}\")*(\$C{$fila}=\"\")=1", $fondo, $letra);
        }
        $reglas[] = $regla($todo, 'CUSTOM_FORMULA', "=(\$A{$fila}<>\"\")*(\$C{$fila}=\"\")=1", ...self::OTRA_MARCA);
        foreach (self::DISPONIBILIDAD as $texto => $fondo) {
            $reglas[] = $regla($disponibilidad, 'TEXT_EQ', $texto, $fondo, self::BLANCO);
        }

        return array_map(fn (array $r, int $i) => ['addConditionalFormatRule' => ['rule' => $r, 'index' => $i]], $reglas, array_keys($reglas));
    }

    /**
     * @param  list<array{marca: ?string, filas: list<array{string, ?string, string}>}>  $grupos
     * @return list<list<array<string, mixed>>>
     */
    private static function cuerpo(array $grupos): array
    {
        $filas = [];
        foreach ($grupos as $g) {
            if ($g['marca'] !== null) {
                $filas[] = [self::celda($g['marca'])];
            }
            foreach ($g['filas'] as [$detalle, $precio, $disponibilidad]) {
                $filas[] = [self::celda($detalle), $precio === null ? self::celda(ListaClientes::CONSULTAR) : self::precio($precio), self::celda($disponibilidad)];
            }
        }

        return $filas;
    }

    /**
     * stringValue se guarda tal cual: un nombre que empiece con «=» no se interpreta como fórmula.
     *
     * @return array<string, mixed>
     */
    private static function celda(string $texto): array
    {
        return ['userEnteredValue' => ['stringValue' => $texto]];
    }

    /**
     * Número con formato de pesos, para que se pueda ordenar; los centavos se ven solo si los hay.
     *
     * @return array<string, mixed>
     */
    private static function precio(string $precio): array
    {
        return ['userEnteredValue' => ['numberValue' => (float) $precio],
            'userEnteredFormat' => ['numberFormat' => ['type' => 'CURRENCY', 'pattern' => str_ends_with($precio, '.00') ? '[$$]#,##0' : '[$$]#,##0.00']]];
    }

    /**
     * @param  array<string, mixed>  $texto
     * @return array<string, mixed>
     */
    private static function formato(string $alineacion, string $fuente, int $tamano, ?string $letra = null, ?string $fondo = null, array $texto = []): array
    {
        $borde = ['style' => 'SOLID', 'colorStyle' => self::color('999999')];

        return ['horizontalAlignment' => $alineacion, 'verticalAlignment' => 'MIDDLE', 'textFormat' => ['fontFamily' => $fuente, 'fontSize' => $tamano]
            + ($letra === null ? [] : ['foregroundColorStyle' => self::color($letra)]) + $texto,
            'borders' => ['top' => $borde, 'bottom' => $borde, 'left' => $borde, 'right' => $borde]] + ($fondo === null ? [] : ['backgroundColorStyle' => self::color($fondo)]);
    }

    /** @return array<string, mixed> */
    private static function medida(int $id, string $dimension, int $desde, int $hasta, int $pixeles): array
    {
        return ['updateDimensionProperties' => ['range' => ['sheetId' => $id, 'dimension' => $dimension, 'startIndex' => $desde, 'endIndex' => $hasta],
            'properties' => ['pixelSize' => $pixeles], 'fields' => 'pixelSize']];
    }

    /** @return array{rgbColor: array{red: float, green: float, blue: float}} */
    private static function color(string $hex): array
    {
        [$r, $v, $a] = array_map(fn (string $p) => round(hexdec($p) / 255, 4), str_split($hex, 2));

        return ['rgbColor' => ['red' => $r, 'green' => $v, 'blue' => $a]];
    }
}
