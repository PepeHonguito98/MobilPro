<?php

namespace App\Http\Controllers\Panel\Dispositivos;

use App\Http\Controllers\Controller;
use App\Http\Requests\DispositivoRequest;
use App\Models\Dispositivo;
use App\Models\Marca;
use App\Support\Catalogo\IdentidadEquipo;
use App\Support\Dispositivos\PreferenciasDispositivos;
use App\Support\Esquema\P01v3;
use App\Support\Inventario\NombreArticulo;
use App\Support\Ordenes\TiposEquipo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Catálogo de dispositivos (/panel/dispositivos).
 *
 * - index: listado con búsqueda por modelo o código técnico y filtros (ver index()).
 * - buscar: JSON para el selector de compatibilidades del formulario de artículo
 *   (busca en TODO el catálogo: un dispositivo se activa recién cuando un módulo lo usa).
 * - create/store/edit/update: alta y edición manual (validación en DispositivoRequest).
 *
 * "Activo" NO se elige a mano: activo = algún módulo lo usa (Dispositivo::sincronizarActivos).
 * Los dispositivos no se borran.
 *
 * La mayoría de los dispositivos vienen de la importación del catálogo
 * (php artisan catalogo:importar). Los cargados a mano quedan con fuente NULL.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class DispositivoController extends Controller
{
    /** Cantidades por página permitidas (cualquier otro valor usa 25). */
    private const POR_PAGINA = [10, 25, 50, 100];

    /** Órdenes por año de lanzamiento ('' = predeterminado: marca y modelo). */
    private const ORDENES = ['nuevos', 'antiguos'];

    /**
     * Listado. Cómo se combinan los controles (todos por la URL, todos juntos):
     *
     * 1. buscar, marca y estado (activos / inactivos) reducen el conjunto.
     * 2. Calendario "desde" (año): ese año en adelante + los Unknown; "unknown": solo los Unknown.
     * 3. "Ocultar modelos sin fecha" (sin_fecha=1) TIENE PRIORIDAD: excluye los Unknown aunque
     *    el calendario los incluya; con él activo, "desde=unknown" se ignora.
     * 4. Orden: predeterminado (marca, modelo), "nuevos" (año descendente) o "antiguos"
     *    (año ascendente). En todos, los Unknown van AL FINAL, y los empates se
     *    desempatan por marca, modelo e id (orden estable entre páginas).
     * 5. La paginación se aplica sobre el resultado y conserva todos los parámetros.
     */
    public function index(Request $request): Response
    {
        // Filtros que llegan por la URL; se validan para no aceptar valores raros.
        $filtros = [
            'buscar' => trim((string) $request->query('buscar', '')),
            'marca' => (string) $request->query('marca', ''),
            'estado' => in_array($request->query('estado'), ['activos', 'inactivos'], true) ? $request->query('estado') : '',
            'por_pagina' => in_array((int) $request->query('por_pagina'), self::POR_PAGINA, true) ? (int) $request->query('por_pagina') : 25,
            // Año de lanzamiento desde: un año con dispositivos, o "unknown" (solo los sin año).
            'desde' => '',
            // Ocultar modelos sin fecha (Unknown): '1' = ocultar.
            'sin_fecha' => $request->query('sin_fecha') === '1' ? '1' : '',
            'orden' => in_array($request->query('orden'), self::ORDENES, true) ? $request->query('orden') : '',
        ];
        $calendario = $this->calendarioAnios();
        $desde = (string) $request->query('desde', '');
        $conDispositivos = collect($calendario['anios'])->where('total', '>', 0)->pluck('anio')->all();
        // "Ocultar modelos sin fecha" tiene prioridad: con él activo no se puede pedir "solo Unknown".
        if ($desde === 'unknown' && $calendario['unknown'] > 0 && $filtros['sin_fecha'] === '') {
            $filtros['desde'] = 'unknown';
        } elseif (in_array((int) $desde, $conDispositivos, true)) {
            $filtros['desde'] = (int) $desde;
        }

        $dispositivos = Dispositivo::query()
            ->select('dispositivos.*') // antes de withCount para no perder la cuenta
            ->with(['marca:id,nombre', 'codigos:id,dispositivo_id,codigo'])
            ->withCount('articulos') // cuántos artículos del inventario son compatibles
            ->when($filtros['buscar'] !== '', fn ($q) => $q->buscar($filtros['buscar']))
            ->when($filtros['marca'] !== '', fn ($q) => $q->where('dispositivos.marca_id', (int) $filtros['marca']))
            ->when($filtros['estado'] === 'activos', fn ($q) => $q->where('dispositivos.activo', true))
            ->when($filtros['estado'] === 'inactivos', fn ($q) => $q->where('dispositivos.activo', false))
            // "Desde 2020": 2020 en adelante, y también los de año desconocido (NULL → "Unknown").
            ->when(is_int($filtros['desde']), fn ($q) => $q->where(fn ($q) => $q
                ->where('dispositivos.anio_lanzamiento', '>=', $filtros['desde'])
                ->orWhereNull('dispositivos.anio_lanzamiento')))
            // "Unknown" elegido en el calendario: solo los que no tienen año.
            ->when($filtros['desde'] === 'unknown', fn ($q) => $q->whereNull('dispositivos.anio_lanzamiento'))
            // Ocultar modelos sin fecha.
            ->when($filtros['sin_fecha'] === '1', fn ($q) => $q->whereNotNull('dispositivos.anio_lanzamiento'))
            // join solo para ordenar por nombre de marca (los datos de la marca vienen de with()).
            ->join('marcas', 'marcas.id', '=', 'dispositivos.marca_id')
            // Con búsqueda: primero modelo comercial, después marca + modelo, al final solo código técnico.
            ->when($filtros['buscar'] !== '', fn ($q) => $q->ordenRelevancia($filtros['buscar']))
            // Los de año desconocido van siempre al final (con y sin filtro de año).
            ->orderByRaw('CASE WHEN dispositivos.anio_lanzamiento IS NULL THEN 1 ELSE 0 END')
            // Orden por año (fecha de lanzamiento, nunca fecha de carga).
            ->when($filtros['orden'] !== '', fn ($q) => $q->orderBy(
                'dispositivos.anio_lanzamiento', $filtros['orden'] === 'nuevos' ? 'desc' : 'asc'))
            ->orderBy('marcas.nombre')
            ->orderBy('dispositivos.modelo')
            ->orderBy('dispositivos.id') // desempate estable entre páginas
            ->paginate($filtros['por_pagina'])
            ->withQueryString()
            ->through(fn (Dispositivo $d) => [
                'id' => $d->id,
                'marca' => $d->marca->nombre,
                'modelo' => $d->modelo,
                'anio' => $d->anio_lanzamiento, // null = "Unknown" (sin dato confiable)
                'codigos' => $d->codigos->pluck('codigo'),
                'activo' => $d->activo,
                'articulos' => $d->articulos_count,
                // P01 v3: tipo cargado en el catálogo (null = se infiere del nombre).
                'tipo_equipo' => $d->tipo_equipo,
                // Vista compacta: modelo con la marca, salvo que ya la diga ("Redmi Note 8", "iPhone 11").
                'nombre' => NombreArticulo::empiezaCon($d->modelo, $d->marca->nombre) ? $d->modelo : "{$d->marca->nombre} {$d->modelo}",
                // Inventario comercial de equipos para la venta: todavía no existe (ver
                // docs/etapa-9-dispositivos-responsive.md). Van vacíos a propósito: nunca se usan
                // el stock, el precio ni las compatibilidades de los módulos.
                'stock' => null,
                'stock_minimo' => null,
                'precio' => null,
            ]);

        return Inertia::render('Dispositivos/Index', [
            'dispositivos' => $dispositivos,
            'marcas' => Marca::orderBy('nombre')->get(['id', 'nombre']),
            'calendario' => $calendario,
            'filtros' => $filtros,
            // Vista (compacta / extendida) y columnas de la extendida, por usuario.
            'preferencias' => PreferenciasDispositivos::paraPagina($request->user()),
            // Para el selector Todos / Activos / Inactivos (todo el catálogo, sin filtros).
            'conteo' => [
                'todos' => Dispositivo::count(),
                'activos' => Dispositivo::where('activo', true)->count(),
                'inactivos' => Dispositivo::where('activo', false)->count(),
            ],
        ]);
    }

    /**
     * Datos del calendario de años ("Año de lanzamiento desde"):
     * todos los años desde el más viejo del catálogo hasta el actual (o el más
     * nuevo, si fuera posterior), en orden, con cuántos dispositivos tiene cada uno.
     * Los años con total 0 se muestran en gris y no se pueden elegir.
     * "unknown" = cantidad de dispositivos sin año (va al final del calendario).
     *
     * @return array{anios: list<array{anio: int, total: int}>, unknown: int}
     */
    private function calendarioAnios(): array
    {
        $totales = Dispositivo::query()
            ->whereNotNull('anio_lanzamiento')
            ->selectRaw('anio_lanzamiento, COUNT(*) AS total')
            ->groupBy('anio_lanzamiento')
            ->pluck('total', 'anio_lanzamiento')
            ->mapWithKeys(fn ($total, $anio) => [(int) $anio => (int) $total]);

        $anios = [];
        if ($totales->isNotEmpty()) {
            $hasta = max($totales->keys()->max(), (int) now()->year);
            for ($a = $totales->keys()->min(); $a <= $hasta; $a++) {
                $anios[] = ['anio' => $a, 'total' => $totales->get($a, 0)];
            }
        }

        return [
            'anios' => $anios,
            'unknown' => Dispositivo::whereNull('anio_lanzamiento')->count(),
        ];
    }

    /**
     * Buscador del selector de compatibilidades, por modelo o código técnico.
     * Busca en TODO el catálogo (activos e inactivos): "activo" significa "ya lo usa
     * algún módulo", así que filtrar por activos impediría cargar la primera compatibilidad.
     */
    public function buscar(Request $request): JsonResponse
    {
        $texto = trim((string) $request->query('q', ''));

        if (mb_strlen($texto) < 1) {
            return response()->json([]);
        }

        // Se traen hasta 50 coincidencias, se ordenan "natural" (A2 antes que A10) y se devuelven 20.
        // Con marca_id, solo los de esa marca (modelo principal del artículo).
        $marcaId = (int) $request->query('marca_id', 0);
        // Etapa 15 (alta de órdenes): ?tipo=celular|tablet|reloj|otro filtra por tipo de equipo
        // y ?detalle=1 agrega tipo, variante 4G/5G y el código técnico que coincidió.
        // P01 v3: cualquier tipo de equipo (también laptop, consola, televisor o uno desactivado). Gana el tipo
        // cargado en el catálogo; si no tiene, el que dice el nombre (IdentidadEquipo::tipo).
        $tipo = in_array($request->query('tipo'), self::tiposValidos(), true) ? $request->query('tipo') : null;
        $conColumna = P01v3::migrada();
        $detalle = $request->boolean('detalle');
        $resultados = Dispositivo::query()
            ->with(array_filter(['marca:id,nombre', $detalle ? 'codigos:id,dispositivo_id,codigo' : null]))
            ->when($marcaId > 0, fn ($q) => $q->where('marca_id', $marcaId))
            // Los tipos que el nombre no permite deducir (laptop, televisor, consola…) se buscan solo por la
            // columna: así los celulares sin tipo cargado no ocupan el límite de 200.
            ->when($tipo && $conColumna, fn ($q) => in_array($tipo, IdentidadEquipo::TIPOS, true)
                ? $q->where(fn ($q) => $q->where('dispositivos.tipo_equipo', $tipo)->orWhereNull('dispositivos.tipo_equipo'))
                : $q->where('dispositivos.tipo_equipo', $tipo))
            ->buscar($texto)
            // Primero los que coinciden por modelo comercial; los encontrados solo por código, después.
            ->ordenRelevancia($texto)
            ->orderBy('dispositivos.id')
            ->limit($tipo ? 200 : 50)
            ->get()
            ->when($tipo, fn ($c) => $c->filter(fn (Dispositivo $d) => $d->tipoEfectivo() === $tipo))
            // Dentro de cada grupo de relevancia, orden "natural" por marca y modelo.
            ->sortBy([
                fn ($a, $b) => self::relevancia($a, $texto) <=> self::relevancia($b, $texto),
                fn ($a, $b) => strnatcasecmp($a->marca->nombre.' '.$a->modelo, $b->marca->nombre.' '.$b->modelo),
            ])
            ->take(20)
            ->values();

        if (! $detalle) {
            return response()->json($resultados->map(fn ($d) => ['id' => $d->id, 'marca' => $d->marca->nombre, 'modelo' => $d->modelo])->values());
        }
        $resultados = self::sinGenericosRedundantes($resultados);
        $variantes = IdentidadEquipo::variantes($resultados);
        $buscado = mb_strtolower(preg_replace('/[\s\-]/', '', $texto));
        $codigoDe = fn ($d) => $buscado === '' ? null : $d->codigos->first(fn ($c) => str_contains(mb_strtolower(str_replace('-', '', $c->codigo)), $buscado))?->codigo;
        // Si lo buscado parece un código técnico (ej.: «A175», «SM-A175F»), primero los modelos
        // que lo tienen: «Galaxy A17 5G» contiene «A17 5» en el nombre, pero su código es A176.
        if (preg_match('/^[a-z0-9\-]{4,}$/i', trim($texto)) && preg_match('/\d/', $texto)) {
            $resultados = $resultados->sortBy(fn ($d) => $codigoDe($d) === null ? 1 : 0)->values();
        }

        return response()->json($resultados->map(fn ($d) => [
            'id' => $d->id, 'marca' => $d->marca->nombre, 'modelo' => $d->modelo,
            'tipo' => $d->tipoEfectivo(),
            'variante' => $variantes[$d->id] ?? null,
            'etiqueta' => IdentidadEquipo::etiqueta($d->modelo, $variantes[$d->id] ?? null),
            // El código técnico buscado, si la coincidencia fue por código (ej.: «A175» → SM-A175F).
            'codigo' => $codigoDe($d),
            'codigos' => $d->codigos->pluck('codigo')->take(6)->values(),
        ])->values());
    }

    /**
     * Correcciones funcionales (alta de órdenes): con «X 4G» y «X 5G» en el catálogo, un «X»
     * genérico solo se ofrece si es un dispositivo real e independiente: tiene códigos
     * técnicos propios o ya está usado (compatibilidades, órdenes, equipos a la venta). Si
     * no, sería una tercera opción ambigua. No se borra nada del catálogo: solo no se ofrece.
     *
     * @param  Collection<int, Dispositivo>  $resultados
     */
    private static function sinGenericosRedundantes($resultados)
    {
        $genericos = $resultados->filter(fn (Dispositivo $d) => IdentidadEquipo::varianteDelNombre($d->modelo) === null && $d->codigos->isEmpty());
        if ($genericos->isEmpty()) {
            return $resultados;
        }
        $hermanos = Dispositivo::query()
            ->whereIn('modelo', $genericos->flatMap(fn (Dispositivo $d) => [$d->modelo.' 4G', $d->modelo.' LTE', $d->modelo.' 5G'])->unique()->values())
            ->get(['marca_id', 'modelo'])->map(fn (Dispositivo $d) => $d->marca_id.'|'.mb_strtolower($d->modelo))->flip();
        $tiene = fn (Dispositivo $d, string $sufijo) => $hermanos->has($d->marca_id.'|'.mb_strtolower($d->modelo.' '.$sufijo));
        $candidatos = $genericos->filter(fn (Dispositivo $d) => $tiene($d, '5G') && ($tiene($d, '4G') || $tiene($d, 'LTE')))->pluck('id');
        if ($candidatos->isEmpty()) {
            return $resultados;
        }
        $usados = collect()
            ->merge(DB::table('articulo_dispositivo')->whereIn('dispositivo_id', $candidatos)->pluck('dispositivo_id'))
            ->merge(DB::table('ordenes_reparacion')->whereIn('dispositivo_id', $candidatos)->pluck('dispositivo_id'))
            ->merge(Schema::hasTable('equipos_venta') && Schema::hasColumn('equipos_venta', 'dispositivo_id')
                ? DB::table('equipos_venta')->whereIn('dispositivo_id', $candidatos)->pluck('dispositivo_id') : [])
            ->map(fn ($id) => (int) $id)->unique();
        $ocultar = $candidatos->diff($usados)->flip();

        return $resultados->reject(fn (Dispositivo $d) => $ocultar->has($d->id))->values();
    }

    /** Grupo de relevancia (igual que Dispositivo::scopeOrdenRelevancia). */
    private static function relevancia(Dispositivo $d, string $texto): int
    {
        $t = mb_strtolower(trim($texto));

        return match (true) {
            str_contains(mb_strtolower($d->modelo), $t) => 0,
            str_contains(mb_strtolower($d->marca->nombre.' '.$d->modelo), $t),
            str_contains(mb_strtolower($d->marca->nombre.' '.$d->clave), $t) => 1,
            default => 2,
        };
    }

    /** @return list<string> claves de tipo aceptadas por el buscador (las de siempre y todas las del catálogo de tipos) */
    private static function tiposValidos(): array
    {
        return array_values(array_unique(array_merge(IdentidadEquipo::TIPOS, array_column(TiposEquipo::lista(false), 'clave'))));
    }

    /** P01 v3: tipos para el select «Tipo de equipo» (también los desactivados en la recepción). */
    private static function tiposFormulario(): array
    {
        return collect(TiposEquipo::lista(false))->map(fn ($t) => ['clave' => $t['clave'], 'nombre' => $t['nombre']])->values()->all();
    }

    /** Formulario vacío. */
    public function create(): Response
    {
        return Inertia::render('Dispositivos/Form', [
            'dispositivo' => null,
            'marcas' => Marca::orderBy('nombre')->get(['id', 'nombre']),
            'tipos' => self::tiposFormulario(),
        ]);
    }

    /** Crea el dispositivo y vuelve al listado filtrado por el modelo recién creado. */
    public function store(DispositivoRequest $request): RedirectResponse
    {
        $dispositivo = DB::transaction(fn () => $this->guardar(new Dispositivo, $request));

        return redirect()->route('panel.dispositivos.index', ['buscar' => $dispositivo->modelo])
            ->with('success', 'Dispositivo creado.');
    }

    /** Formulario con los datos actuales. */
    public function edit(Dispositivo $dispositivo): Response
    {
        $dispositivo->load(['codigos']);

        return Inertia::render('Dispositivos/Form', [
            'dispositivo' => [
                'id' => $dispositivo->id,
                'marca_id' => $dispositivo->marca_id,
                'modelo' => $dispositivo->modelo,
                'codigos' => $dispositivo->codigos->pluck('codigo'),
                'observaciones' => $dispositivo->observaciones,
                'activo' => $dispositivo->activo, // solo informativo (automático)
                'articulos' => $dispositivo->articulos()->count(),
                'tipo_equipo' => $dispositivo->tipo_equipo,
            ],
            'marcas' => Marca::orderBy('nombre')->get(['id', 'nombre']),
            'tipos' => self::tiposFormulario(),
        ]);
    }

    /** Guarda los cambios y se queda en el formulario con un mensaje. */
    public function update(DispositivoRequest $request, Dispositivo $dispositivo): RedirectResponse
    {
        DB::transaction(fn () => $this->guardar($dispositivo, $request));

        return redirect()->route('panel.dispositivos.edit', $dispositivo)
            ->with('success', 'Dispositivo actualizado.');
    }

    /** Guarda los datos del formulario (se llama dentro de una transacción). */
    private function guardar(Dispositivo $dispositivo, DispositivoRequest $request): Dispositivo
    {
        // Marca elegida de la lista, o la marca nueva escrita a mano (sin duplicarla).
        $marca = $request->filled('marca_id')
            ? Marca::findOrFail((int) $request->input('marca_id'))
            : Marca::obtenerOCrear($request->input('marca_nueva'));

        $dispositivo->fill([
            'marca_id' => $marca->id,
            'modelo' => $request->input('modelo'),
            // Clave de duplicados, igual que en la importación (la base no permite dos iguales por marca).
            'clave' => Dispositivo::claveDe($marca->nombre, $request->input('modelo')),
            'observaciones' => $request->input('observaciones'),
            // "activo" no se toca: un dispositivo nuevo nace inactivo y después lo
            // decide Dispositivo::sincronizarActivos() según sus compatibilidades.
            // P01 v3: tipo de equipo (vacío = se infiere del nombre; si no viene en el formulario, no se toca).
        ] + (P01v3::migrada() && $request->has('tipo_equipo') ? ['tipo_equipo' => $request->input('tipo_equipo') ?: null] : []))->save();

        // Reemplaza los códigos por los del formulario: borra los que se quitaron
        // y crea los nuevos (los que ya estaban se dejan como están, con su trazabilidad).
        $codigos = $request->input('codigos', []);
        $dispositivo->codigos()->whereNotIn('codigo', $codigos)->delete();
        $existentes = $dispositivo->codigos()->pluck('codigo')->all();
        foreach (array_diff($codigos, $existentes) as $codigo) {
            $dispositivo->codigos()->create(['codigo' => $codigo]);
        }

        return $dispositivo;
    }
}
