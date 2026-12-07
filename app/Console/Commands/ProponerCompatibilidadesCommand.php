<?php

namespace App\Console\Commands;

use App\Support\Inventario\ClasificadorModelo;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Genera la propuesta de migración en CSV. SOLO LEE la base de datos.
 *
 * El CSV usa ";" como separador (Excel en español) y los dispositivos
 * propuestos de un artículo van separados por " | ".
 */
#[Signature('inventario:proponer-compatibilidades {--archivo=migracion/propuesta-compatibilidades.csv : Ruta dentro de storage/app/private}')]
#[Description('Genera un CSV con la propuesta de dispositivos, marco, color y calidad para cada artículo (no modifica datos)')]
class ProponerCompatibilidadesCommand extends Command
{
    public const COLUMNAS = [
        'articulo_id', 'marca', 'modelo_original', 'dispositivos_propuestos',
        'con_marco', 'color', 'calidad', 'proveedor_detectado',
        'compatibles_texto', 'notas_revision', 'estado', 'motivo',
    ];

    public function handle(ClasificadorModelo $clasificador): int
    {
        $flujo = fopen('php://temp', 'w+');
        fwrite($flujo, "\xEF\xBB\xBF"); // BOM: Excel abre bien los acentos
        fputcsv($flujo, self::COLUMNAS, ';');

        $totales = ['auto' => 0, 'pendiente' => 0];
        $motivos = [];
        $dispositivos = [];
        $proveedorDetectado = 0;

        $articulos = DB::table('articulos_inventario')
            ->select(['id', 'marca', 'modelo', 'descripcion'])
            ->orderBy('marca')->orderBy('id')
            ->get();

        foreach ($articulos as $a) {
            $r = $clasificador->clasificar($a->modelo, $a->descripcion);

            fputcsv($flujo, [
                $a->id,
                $a->marca,
                $a->modelo,
                implode(' | ', $r['dispositivos']),
                $r['con_marco'] ? 'si' : 'no',
                $r['color'] ?? '',
                $r['calidad'] ?? '',
                $r['proveedor_detectado'] ?? '',
                $r['compatibles_texto'] ?? '',
                $r['notas_revision'] ?? '',
                $r['estado'],
                implode('; ', $r['motivos']),
            ], ';');

            $totales[$r['estado']]++;
            // Un artículo cuenta una sola vez por tipo de motivo.
            foreach (array_unique(array_map(fn ($m) => preg_replace('/:.*$/u', '', $m), $r['motivos'])) as $clave) {
                $motivos[$clave] = ($motivos[$clave] ?? 0) + 1;
            }
            if ($r['estado'] === 'auto') {
                foreach ($r['dispositivos'] as $d) {
                    $dispositivos[mb_strtoupper($a->marca).'|'.mb_strtoupper($d)] = true;
                }
            }
            if ($r['proveedor_detectado']) {
                $proveedorDetectado++;
            }
        }

        rewind($flujo);
        Storage::put($this->option('archivo'), stream_get_contents($flujo));
        fclose($flujo);

        $this->info('Propuesta generada en: '.Storage::path($this->option('archivo')));
        $this->table(['Concepto', 'Cantidad'], [
            ['Artículos analizados', $articulos->count()],
            ['Listos (auto)', $totales['auto']],
            ['Pendientes de revisión', $totales['pendiente']],
            ['Dispositivos distintos propuestos (filas auto)', count($dispositivos)],
            ['Con proveedor detectado (ITECNICO/CROWN, no se aplica)', $proveedorDetectado],
        ]);

        if ($motivos !== []) {
            arsort($motivos);
            $this->table(['Motivo de pendiente', 'Artículos'], collect($motivos)->map(fn ($n, $m) => [$m, $n])->values()->all());
        }

        $this->comment('No se modificó la base de datos. Revisá el CSV y luego ejecutá inventario:aplicar-compatibilidades.');

        return self::SUCCESS;
    }
}
