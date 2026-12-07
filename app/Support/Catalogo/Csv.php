<?php

namespace App\Support\Catalogo;

use Illuminate\Support\Facades\Storage;

/** CSV del catálogo: separador ";" y BOM UTF-8 (Excel abre bien los acentos), igual que la propuesta de compatibilidades. */
class Csv
{
    /**
     * Escribe un CSV en storage (disco por defecto = storage/app/private) y devuelve cuántas filas escribió.
     * Cada fila puede ser una lista o un array asociativo: se toman los valores en orden.
     *
     * @param  iterable<array<int|string, mixed>>  $filas
     */
    public static function escribir(string $ruta, array $columnas, iterable $filas): int
    {
        $flujo = fopen('php://temp', 'w+');
        fwrite($flujo, "\xEF\xBB\xBF");
        fputcsv($flujo, $columnas, ';', '"', '\\');

        $total = 0;
        foreach ($filas as $fila) {
            fputcsv($flujo, array_values($fila), ';', '"', '\\');
            $total++;
        }

        rewind($flujo);
        Storage::put($ruta, stream_get_contents($flujo));
        fclose($flujo);

        return $total;
    }

    /**
     * Lee un CSV escrito con escribir(): devuelve una lista de filas con
     * los nombres de columna como claves (ej. $fila['marca']).
     *
     * @return list<array<string, string>>
     */
    public static function leer(string $ruta): array
    {
        $texto = Storage::get($ruta);
        $texto = preg_replace('/^\xEF\xBB\xBF/', '', $texto);

        $flujo = fopen('php://temp', 'w+');
        fwrite($flujo, $texto);
        rewind($flujo);

        $columnas = fgetcsv($flujo, null, ';', '"', '');
        $filas = [];
        while (($fila = fgetcsv($flujo, null, ';', '"', '')) !== false) {
            if ($fila === [null]) {
                continue;
            }
            $filas[] = array_combine($columnas, $fila);
        }
        fclose($flujo);

        return $filas;
    }

    /**
     * Lee el CSV de Google Play (UTF-16 con BOM, separador ",").
     *
     * @return list<array{branding: string, marketing: string, device: string, model: string, fila: int}>
     */
    public static function leerGooglePlay(string $contenido): array
    {
        $texto = mb_convert_encoding($contenido, 'UTF-8', 'UTF-16');
        $texto = preg_replace('/^\xEF\xBB\xBF/', '', $texto);

        $flujo = fopen('php://temp', 'w+');
        fwrite($flujo, $texto);
        rewind($flujo);

        fgetcsv($flujo, null, ',', '"', ''); // encabezado: Retail Branding, Marketing Name, Device, Model
        $filas = [];
        $n = 1;
        while (($f = fgetcsv($flujo, null, ',', '"', '')) !== false) {
            $n++;
            if ($f === [null]) {
                continue;
            }
            $filas[] = [
                'branding' => trim($f[0] ?? ''),
                'marketing' => trim($f[1] ?? ''),
                'device' => trim($f[2] ?? ''),
                'model' => trim($f[3] ?? ''),
                'fila' => $n,
            ];
        }
        fclose($flujo);

        return $filas;
    }
}
