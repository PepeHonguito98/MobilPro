<?php

namespace App\Http\Controllers\Panel\Proveedores;

use App\Http\Controllers\Controller;
use App\Models\Divisa;
use App\Models\Proveedor;
use App\Models\ProveedorGasto;
use App\Support\Actividad\RegistroActividad;
use App\Support\Catalogo\Normalizador;
use App\Support\Esquema\Divisas as EsquemaDivisas;
use App\Support\Esquema\ProveedoresMoneda;
use App\Support\Finanzas\Divisas;
use App\Support\Proveedores\CostosProveedor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Proveedores (/panel/proveedores). Alta y edición en la misma página.
 * No se borran: se desactivan.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class ProveedorController extends Controller
{
    /** Lista de proveedores con la cantidad de artículos de cada uno. */
    public function index(Request $request): Response
    {
        // Búsqueda por nombre y paginación (como los demás listados); 50 por página por defecto.
        $filtros = [
            'buscar' => trim((string) $request->query('buscar', '')),
            'por_pagina' => in_array((int) $request->query('por_pagina'), [10, 25, 50, 100], true) ? (int) $request->query('por_pagina') : 50,
        ];

        $conMoneda = ProveedoresMoneda::migrada();

        return Inertia::render('Proveedores/Index', [
            'proveedores' => Proveedor::query()
                ->withCount('articulos')
                ->when($conMoneda, fn ($q) => $q->with('gastos'))
                ->when($filtros['buscar'] !== '', fn ($q) => $q->whereRaw('LOWER(nombre) LIKE ? ESCAPE \'!\'', [Normalizador::contiene($filtros['buscar'])]))
                ->orderBy('nombre')
                ->orderBy('id')
                ->paginate($filtros['por_pagina'])
                ->withQueryString()
                ->through(fn (Proveedor $p) => [
                    'id' => $p->id,
                    'nombre' => $p->nombre,
                    'activo' => $p->activo,
                    'articulos' => $p->articulos_count,
                    // Moneda (null = pesos) y gastos encadenados; recargo = total de los gastos en %.
                    'moneda' => $conMoneda ? $p->moneda : null,
                    'gastos' => $conMoneda ? $p->gastos->map(fn (ProveedorGasto $g) => ['nombre' => $g->nombre, 'porcentaje' => self::porcentaje($g->porcentaje)])->values() : [],
                    'recargo' => $conMoneda ? CostosProveedor::aPesos(bcsub(CostosProveedor::factor($p->gastos), '1', 10), '100', '1') : '0.00',
                ]),
            'filtros' => $filtros,
            // Monedas para elegir: la principal y las divisas activas (null sin la migración).
            'monedas' => $conMoneda ? [Divisas::PRINCIPAL => 'Peso argentino (principal)'] + (EsquemaDivisas::migrada()
                ? Divisa::query()->where('activa', true)->orderBy('codigo')->get()->mapWithKeys(fn (Divisa $d) => [$d->codigo => "{$d->codigo} · {$d->nombre}"])->all() : []) : null,
        ]);
    }

    /** Alta desde el formulario de arriba de la lista. */
    public function store(Request $request): RedirectResponse
    {
        Proveedor::create($this->validar($request));

        return back()->with('success', 'Proveedor creado.');
    }

    /** Cambio de nombre (edición en la misma fila). */
    public function update(Request $request, Proveedor $proveedor): RedirectResponse
    {
        $proveedor->update($this->validar($request, $proveedor));

        return back()->with('success', 'Proveedor actualizado.');
    }

    /** Activa o desactiva. Los inactivos no aparecen al elegir proveedor en un artículo. */
    public function toggle(Proveedor $proveedor): RedirectResponse
    {
        $proveedor->update(['activo' => ! $proveedor->activo]);

        return back()->with('success', $proveedor->activo ? 'Proveedor activado.' : 'Proveedor desactivado.');
    }

    /**
     * Moneda del proveedor y sus gastos en porcentaje (se reemplazan todos, en el orden recibido). Los costos de sus
     * artículos se recalculan solos (se convierten en vivo).
     */
    public function costos(Request $request, Proveedor $proveedor): RedirectResponse
    {
        abort_unless(ProveedoresMoneda::migrada(), 422, 'Esta base todavía no tiene moneda y gastos de proveedores.');
        $monedas = [Divisas::PRINCIPAL, ...(EsquemaDivisas::migrada() ? Divisa::query()->where('activa', true)->pluck('codigo')->all() : [])];
        $request->merge(['gastos' => collect((array) $request->input('gastos', []))->map(fn ($g) => is_array($g)
            ? ['nombre' => trim((string) ($g['nombre'] ?? '')), 'porcentaje' => str_replace(',', '.', trim((string) ($g['porcentaje'] ?? '')))] : $g)->all()]);
        $datos = $request->validate([
            'moneda' => ['required', Rule::in($monedas)],
            'gastos' => ['array', 'max:10'],
            'gastos.*.nombre' => ['required', 'string', 'max:100'],
            'gastos.*.porcentaje' => ['required', 'regex:/^\d{1,3}(\.\d{1,4})?$/', 'numeric', 'max:500'],
        ], [
            'moneda.in' => 'Elegí el peso o una divisa activa.',
            'gastos.*.nombre.required' => 'Indicá qué es el gasto (ej. envío).',
            'gastos.*.porcentaje.required' => 'Indicá el porcentaje.',
            'gastos.*.porcentaje.regex' => 'Porcentaje con hasta 4 decimales (ej. 3 o 14,6668).',
            'gastos.*.porcentaje.max' => 'El porcentaje no puede superar 500.',
        ]);

        DB::transaction(function () use ($proveedor, $datos) {
            $proveedor->update(['moneda' => $datos['moneda'] === Divisas::PRINCIPAL ? null : $datos['moneda']]);
            $proveedor->gastos()->delete();
            foreach (array_values($datos['gastos'] ?? []) as $i => $g) {
                $proveedor->gastos()->create(['nombre' => $g['nombre'], 'porcentaje' => $g['porcentaje'], 'orden' => $i]);
            }
        });
        RegistroActividad::registrar('inventario', 'proveedor_costos', 'info', "Proveedor {$proveedor->nombre}: moneda ".($datos['moneda'])
            .', gastos '.(collect($datos['gastos'] ?? [])->map(fn ($g) => "{$g['nombre']} {$g['porcentaje']} %")->implode(', ') ?: 'ninguno'), ['usuario' => $request->user()]);

        return back()->with('success', "Moneda y gastos de {$proveedor->nombre} guardados.");
    }

    /** «14.6668» o «3» (sin ceros de más). */
    private static function porcentaje(mixed $valor): string
    {
        $texto = bcadd((string) $valor, '0', 4);

        return str_contains($texto, '.') ? rtrim(rtrim($texto, '0'), '.') : $texto;
    }

    /** Nombre en mayúsculas y único (sin distinguir mayúsculas). */
    private function validar(Request $request, ?Proveedor $proveedor = null): array
    {
        app()->setLocale('es'); // mensajes de validación en español
        // "  sally  " → "SALLY" antes de validar, así "Sally" y "SALLY" no quedan duplicados.
        $request->merge(['nombre' => mb_strtoupper(preg_replace('/\s+/u', ' ', trim((string) $request->input('nombre'))))]);

        return $request->validate([
            'nombre' => ['required', 'string', 'max:100', Rule::unique('proveedores', 'nombre')->ignore($proveedor?->id)],
        ], [], ['nombre' => 'nombre']);
    }
}
