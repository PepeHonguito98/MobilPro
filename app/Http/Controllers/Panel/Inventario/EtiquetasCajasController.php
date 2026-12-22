<?php

namespace App\Http\Controllers\Panel\Inventario;

use App\Http\Controllers\Controller;
use App\Models\Marca;
use App\Support\Esquema\CodigosCaja;
use App\Support\Inventario\Cajas\EtiquetasCajas;
use App\Support\Inventario\Cajas\GeneracionCodigos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Etiquetas de las cajas del estante (10 × 9,5 cm, 6 por hoja A4), para imprimir o guardar como PDF desde el
 * navegador. Las cajas se calculan con el stock de ahora (EtiquetasCajas); no se guarda nada.
 *
 * Filtros por la URL: ?marca=SAMSUNG&desde=1&hasta=40&codigos=SAM-001,SAM-014/M&control=1
 *
 * Modo «Elegir artículos»: la lista se arma en el navegador con buscar(); ?articulo=ID (botón «Imprimir etiqueta» de
 * la ficha) la abre con ese artículo agregado.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class EtiquetasCajasController extends Controller
{
    public function index(Request $request): Response
    {
        abort_unless(CodigosCaja::migrada(), 404);

        $datos = $request->validate([
            'marca' => ['nullable', 'string', 'max:60'],
            'desde' => ['nullable', 'integer', 'min:1', 'max:9999'],
            'hasta' => ['nullable', 'integer', 'min:1', 'max:9999'],
            'codigos' => ['nullable', 'string', 'max:2000'],
            'control' => ['nullable', 'boolean'],
            'articulo' => ['nullable', 'integer', 'min:1'],
        ]);
        $filtros = [
            'marca' => (string) ($datos['marca'] ?? ''),
            'desde' => isset($datos['desde']) ? (int) $datos['desde'] : null,
            'hasta' => isset($datos['hasta']) ? (int) $datos['hasta'] : null,
            'codigos' => array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', (string) ($datos['codigos'] ?? '')) ?: []))),
        ];

        return Inertia::render('Inventario/Etiquetas', [
            'cajas' => EtiquetasCajas::cajas($filtros),
            'filtros' => [...$filtros, 'codigos' => implode(', ', $filtros['codigos']), 'control' => (bool) ($datos['control'] ?? false)],
            // Marcas que ya tienen prefijo (las numeradas).
            'marcas' => Marca::query()->whereNotNull('prefijo_caja')->orderBy('nombre')->get(['nombre', 'prefijo_caja'])
                ->map(fn ($m) => ['nombre' => $m->nombre, 'prefijo' => $m->prefijo_caja])->values(),
            'capacidad' => EtiquetasCajas::CAPACIDAD,
            'preseleccion' => isset($datos['articulo']) ? EtiquetasCajas::articulo((int) $datos['articulo']) : null,
        ]);
    }

    /** Buscador del modo «Elegir artículos»: módulos con código, con o sin stock. */
    public function buscar(Request $request): JsonResponse
    {
        abort_unless(CodigosCaja::migrada(), 404);
        $datos = $request->validate(['q' => ['nullable', 'string', 'max:80']]);

        return response()->json(EtiquetasCajas::buscar((string) ($datos['q'] ?? '')));
    }

    /** Botones «Generar faltantes» y «Regenerar todo»: primero se simula, sin guardar nada. */
    public function simularCodigos(Request $request): JsonResponse
    {
        abort_unless(CodigosCaja::migrada(), 404);
        $datos = $request->validate(['modo' => ['required', Rule::in(GeneracionCodigos::MODOS)]]);

        try {
            return response()->json(GeneracionCodigos::ejecutar($datos['modo'], true, $request->user()));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /** Aplica lo simulado. «Regenerar todo» exige escribir REGENERAR: cambia los códigos de las etiquetas pegadas. */
    public function generarCodigos(Request $request): RedirectResponse
    {
        abort_unless(CodigosCaja::migrada(), 404);
        $datos = $request->validate([
            'modo' => ['required', Rule::in(GeneracionCodigos::MODOS)],
            'confirmar' => ['nullable', 'string', 'max:20'],
        ]);
        if ($datos['modo'] === 'todo' && mb_strtoupper(trim((string) ($datos['confirmar'] ?? ''))) !== 'REGENERAR') {
            throw ValidationException::withMessages(['confirmar' => 'Para regenerar todos los códigos escribí REGENERAR.']);
        }

        try {
            $r = GeneracionCodigos::ejecutar($datos['modo'], false, $request->user());
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['modo' => $e->getMessage()]);
        }

        return back()->with('success', ($datos['modo'] === 'todo' ? "Se borraron {$r['borrados']} códigos y se asignaron {$r['asignados']} desde cero." : "Se asignaron {$r['asignados']} códigos de caja.")
            .($r['sin_modelo'] !== [] ? ' '.count($r['sin_modelo']).' módulos quedaron sin código por no tener marca o modelo principal.' : ''));
    }
}
