<?php

namespace App\Http\Controllers\Panel\Finanzas;

use App\Http\Controllers\Controller;
use App\Support\Demo\Entorno;
use App\Support\Estadisticas\Periodo;
use App\Support\Impuestos\LibroImpuestos;
use Illuminate\Http\Request;
use Illuminate\Http\Response as Descarga;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Inertia\Inertia;
use Inertia\Response;

/** Libro de impuestos de gestión (plan maestro económico, etapa 3B). Solo lectura; exige «finanzas.ver». */
#[Middleware('auth')]
#[Middleware('verified')]
class ImpuestosController extends Controller
{
    public function index(Request $request): Response
    {
        [$desde, $hasta] = Periodo::desdeRequest($request);

        return Inertia::render('Finanzas/Impuestos', [
            'filtros' => ['desde' => $desde->format('Y-m-d'), 'hasta' => $hasta->format('Y-m-d')],
            'libro' => LibroImpuestos::resumen($desde->format('Y-m-d'), $hasta->format('Y-m-d')),
            'demo' => Entorno::dePrueba(),
        ]);
    }

    public function exportar(Request $request): Descarga
    {
        [$desde, $hasta] = Periodo::desdeRequest($request);
        $libro = LibroImpuestos::resumen($desde->format('Y-m-d'), $hasta->format('Y-m-d'));
        $filas = [['Libro', 'Alícuota', 'Tasa', 'Comprobantes', 'Neto', 'Impuesto', 'Total']];
        foreach (['ventas' => 'Ventas', 'compras' => 'Compras y gastos'] as $k => $texto) {
            foreach ($libro[$k]['alicuotas'] as $l) {
                $filas[] = [$texto, $l['nombre'], $l['tasa'], $l['comprobantes'], $l['neto'], $l['impuesto'], $l['total']];
            }
        }
        $csv = "\xEF\xBB\xBF".implode("\n", array_map(fn ($f) => implode(';', array_map(fn ($c) => '"'.str_replace('"', '""', (string) $c).'"', $f)), $filas));

        return response($csv, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="libro-impuestos-'.$desde->format('Ymd').'-'.$hasta->format('Ymd').'.csv"']);
    }
}
