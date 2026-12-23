<?php

namespace App\Http\Controllers\Panel\Competencia;

use App\Http\Controllers\Controller;
use App\Models\Competidor;
use App\Models\ListaCompetencia;
use App\Models\PrecioCompetencia;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clini\Lectura;
use App\Support\Competencia\PreciosCompetencia;
use App\Support\Esquema\PreciosCompetencia as Esquema;
use App\Support\Inventario\Stock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Precios de la competencia: subir listas (quien usa Clini) y compararlas con nuestros precios (quien ve precios de venta). */
class CompetenciaController extends Controller
{
    public function index(Request $request): Response
    {
        $migrada = Esquema::migrada();
        $competidores = ! $migrada ? collect() : Competidor::query()->orderBy('nombre')
            ->with(['listas' => fn ($q) => $q->withCount('precios')->orderByDesc('fecha')->orderByDesc('id')])->get();
        $usuarios = User::query()->whereIn('id', $competidores->flatMap->listas->pluck('user_id')->unique())->pluck('name', 'id');

        return Inertia::render('Competencia/Index', [
            'migrada' => $migrada,
            'puede_cargar' => $request->user()->can('clini.usar'),
            'cupo' => $request->user()->can('clini.usar') ? Lectura::cupo($request->user()) : null,
            'competidores' => $competidores->map(fn (Competidor $c) => [
                'id' => $c->id, 'nombre' => $c->nombre,
                'listas' => $c->listas->map(fn (ListaCompetencia $l) => ['id' => $l->id, 'fecha' => $l->fecha->format('d/m/Y'), 'productos' => $l->precios_count,
                    'archivo' => $l->archivo_nombre, 'subida_por' => $usuarios[$l->user_id] ?? null])->values(),
            ])->values(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        self::exigir();
        $d = $request->validate([
            'competidor' => ['required', 'string', 'min:2', 'max:100'],
            'fecha' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'texto' => ['nullable', 'required_without:archivo', 'string', 'max:'.config('clini.texto_maximo')],
            'archivo' => ['nullable', 'file', 'mimes:pdf', 'max:'.config('clini.pdf_kb')],
        ], [
            'competidor.required' => 'Escribí de qué competidor es la lista.',
            'texto.required_without' => 'Pegá el texto de la lista o subí el PDF.',
            'texto.max' => 'El texto es demasiado largo: partilo en dos listas.',
            'archivo.mimes' => 'Subí la lista en PDF, o pegá el texto. Una foto mandásela a Clini en el chat para que la pase a texto.',
            'archivo.max' => 'El PDF no puede pesar más de '.intdiv((int) config('clini.pdf_kb'), 1024).' MB.',
        ]);
        $lista = PreciosCompetencia::subir($d['competidor'], $d['fecha'] ?? null, $d['texto'] ?? null, $request->file('archivo'), $request->user());

        return redirect()->route('panel.competencia.show', $lista)->with('success', 'Lista cargada. Revisá los productos marcados «A revisar».');
    }

    public function show(Request $request, ListaCompetencia $lista): Response
    {
        self::exigir();
        $lista->load(['competidor', 'precios.articulo']);

        return Inertia::render('Competencia/Lista', [
            'lista' => ['id' => $lista->id, 'competidor' => $lista->competidor->nombre, 'fecha' => $lista->fecha->format('d/m/Y'), 'archivo' => $lista->archivo_nombre,
                'aviso' => $lista->aviso],
            'puede_editar' => $request->user()->can('clini.usar'),
            'precios' => $lista->precios->map(fn (PrecioCompetencia $p) => [
                'id' => $p->id, 'descripcion' => $p->descripcion, 'precio' => $p->precio, 'moneda' => $p->moneda,
                'coincidencia' => $p->coincidencia, 'coincidencia_texto' => PrecioCompetencia::COINCIDENCIAS[$p->coincidencia] ?? $p->coincidencia,
                'articulo' => $p->articulo ? ['id' => $p->articulo->id, 'nombre' => Stock::nombre($p->articulo), 'precio' => $p->articulo->precio_venta === null ? null
                    : number_format((float) $p->articulo->getRawOriginal('precio_venta'), 2, '.', ''), 'stock' => (int) $p->articulo->stock] : null,
                'diferencia' => PreciosCompetencia::diferencia($p, $p->articulo),
            ])->values(),
        ]);
    }

    public function elegir(Request $request, PrecioCompetencia $precio): RedirectResponse
    {
        self::exigir();
        $d = $request->validate(['articulo_id' => ['nullable', 'integer', Rule::exists('articulos_inventario', 'id')]]);
        PreciosCompetencia::elegir($precio, $d['articulo_id'] ?? null);

        return back();
    }

    public function destroy(Request $request, ListaCompetencia $lista): RedirectResponse
    {
        self::exigir();
        $nombre = $lista->competidor->nombre;
        $lista->delete(); // sus precios, en cascada (no mueven stock ni dinero)
        RegistroActividad::registrar('inventario', 'lista_competencia_eliminada', 'info', "Lista de precios de {$nombre} del {$lista->fecha->format('d/m/Y')} eliminada",
            ['usuario' => $request->user()]);

        return redirect()->route('panel.competencia.index')->with('success', 'Lista eliminada.');
    }

    private static function exigir(): void
    {
        if (! Esquema::migrada()) {
            throw ValidationException::withMessages(['competidor' => 'Los precios de la competencia necesitan una actualización de la base de datos que todavía no se aplicó.']);
        }
    }
}
