<?php

namespace App\Http\Controllers\Panel\Equipos;

use App\Http\Controllers\Controller;
use App\Http\Requests\EquipoVentaRequest;
use App\Models\EquipoVenta;
use App\Models\Marca;
use App\Models\Proveedor;
use App\Support\Catalogo\Normalizador;
use App\Support\Demo\FotosDemo;
use App\Support\Equipos\MensajeDisponibles;
use App\Support\Equipos\PreferenciasEquipos;
use App\Support\Equipos\ValoresEquipo;
use App\Support\Esquema\ProveedorEquipos;
use App\Support\Finanzas\Costos;
use App\Support\Inventario\ClasificacionInventario;
use App\Support\Inventario\NombreArticulo;
use App\Support\Inventario\RetornoInventario;
use App\Support\Inventario\ValoresArticulo;
use App\Support\Ordenes\PrestamosEquipo;
use App\Support\Permisos\DatosEconomicos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Equipos para la venta (/panel/equipos) — inventario comercial, etapa 10.
 *
 * Independiente de los módulos (articulos_inventario) y del catálogo técnico:
 * cada equipo apunta a un dispositivo del catálogo (de ahí salen marca y modelo)
 * y tiene sus propios datos de venta (condición, RAM, almacenamiento, precio, stock…).
 *
 * Listado: búsqueda (marca, modelo, marca + modelo o código técnico del modelo) con
 * prioridad del modelo comercial, filtros (marca, estado del stock, nuevo/usado,
 * a revisar), orden y paginación de 50. Vista compacta / extendida por usuario.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class EquipoVentaController extends Controller
{
    private const ORDENES = ['marca', 'modelo', 'precio', 'stock'];

    private const POR_PAGINA = [10, 25, 50, 100];

    private const ESTADOS = ['disponible', 'bajo', 'sin_stock', 'sin_cargar'];

    public function index(Request $request): Response
    {
        // Etapa 16B: sin "inventario.precios" no se envía el precio ni se ordena por él.
        $verPrecios = DatosEconomicos::mostrarPrecios($request->user());
        // Costo y ganancia: solo con «inventario.costos» (sin la capacidad las claves no se envían).
        $verCostos = DatosEconomicos::mostrarCostos($request->user());
        $filtros = [
            'buscar' => trim((string) $request->query('buscar', '')),
            'marca' => (string) $request->query('marca', ''),
            'estado' => in_array($request->query('estado'), self::ESTADOS, true) ? $request->query('estado') : '',
            'condicion' => in_array($request->query('condicion'), [...EquipoVenta::CONDICIONES, 'sin_dato'], true) ? $request->query('condicion') : '',
            'revision' => $request->query('revision') === '1' ? '1' : '',
            'proveedor' => ProveedorEquipos::migrada() && ctype_digit((string) $request->query('proveedor')) ? (string) $request->query('proveedor') : '',
            'orden' => in_array($request->query('orden'), self::ORDENES, true) && ($verPrecios || $request->query('orden') !== 'precio') ? $request->query('orden') : 'marca',
            'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc',
            'por_pagina' => in_array((int) $request->query('por_pagina'), self::POR_PAGINA, true) ? (int) $request->query('por_pagina') : 50,
        ];
        $like = Normalizador::contiene($filtros['buscar']);

        $equipos = EquipoVenta::query()
            ->select('equipos_venta.*')
            ->with(['dispositivo:id,marca_id,modelo', 'dispositivo.marca:id,nombre', ...(ProveedorEquipos::migrada() ? ['proveedor:id,nombre'] : [])])
            // join solo para ordenar por marca y modelo (los datos vienen de with()).
            ->join('dispositivos', 'dispositivos.id', '=', 'equipos_venta.dispositivo_id')
            ->join('marcas', 'marcas.id', '=', 'dispositivos.marca_id')
            ->when($filtros['buscar'] !== '', fn ($q) => $q->where(fn ($q) => $q
                ->whereHas('dispositivo', fn ($d) => $d->buscar($filtros['buscar']))
                ->orWhereRaw(Normalizador::columna('marcas.nombre').' LIKE ? ESCAPE \'!\'', [$like])))
            ->when($filtros['marca'] !== '', fn ($q) => $q->where('dispositivos.marca_id', (int) $filtros['marca']))
            ->when($filtros['estado'] !== '', fn ($q) => $q->estadoStock($filtros['estado']))
            ->when($filtros['condicion'] === 'sin_dato', fn ($q) => $q->whereNull('equipos_venta.condicion'))
            ->when(in_array($filtros['condicion'], EquipoVenta::CONDICIONES, true), fn ($q) => $q->where('equipos_venta.condicion', $filtros['condicion']))
            ->when($filtros['revision'] === '1', fn ($q) => $q->where('equipos_venta.requiere_revision', true))
            ->when($filtros['proveedor'] !== '', fn ($q) => $q->where('equipos_venta.proveedor_id', (int) $filtros['proveedor']))
            // Con búsqueda: primero modelo comercial, después marca + modelo, al final solo código técnico.
            ->when($filtros['buscar'] !== '', fn ($q) => $q->orderByRaw(
                'CASE WHEN '.Normalizador::columna('dispositivos.modelo')." LIKE ? ESCAPE '!' THEN 0
                    WHEN ".Normalizador::columna("marcas.nombre || ' ' || dispositivos.modelo")." LIKE ? ESCAPE '!'
                        OR ".Normalizador::columna("marcas.nombre || ' ' || COALESCE(dispositivos.clave, '')")." LIKE ? ESCAPE '!' THEN 1
                    ELSE 2 END",
                [$like, $like, $like]))
            ->tap(fn ($q) => match ($filtros['orden']) {
                'marca' => $q->orderBy('marcas.nombre', $filtros['dir'])->orderBy('dispositivos.modelo', $filtros['dir']),
                'modelo' => $q->orderBy('dispositivos.modelo', $filtros['dir']),
                // Sin precio ("A definir") o sin stock cargado: al final en los dos sentidos.
                'precio' => $q->orderByRaw('CASE WHEN equipos_venta.precio_venta IS NULL THEN 1 ELSE 0 END')
                    ->orderBy('equipos_venta.precio_venta', $filtros['dir']),
                'stock' => $q->orderByRaw('CASE WHEN equipos_venta.stock IS NULL THEN 1 ELSE 0 END')
                    ->orderBy('equipos_venta.stock', $filtros['dir']),
            })
            // Variantes del mismo modelo, de menor a mayor almacenamiento y RAM.
            ->orderBy('equipos_venta.almacenamiento_gb')
            ->orderBy('equipos_venta.ram_gb')
            ->orderBy('equipos_venta.id')
            ->paginate($filtros['por_pagina'])
            ->withQueryString();
        $costos = $verCostos ? Costos::actuales('equipo', $equipos->getCollection()->pluck('id')->all()) : [];
        // O3: los prestados al cliente de una orden (salieron del stock hasta que vuelvan).
        $prestados = PrestamosEquipo::prestadosPorEquipo();
        $equipos = $equipos->through(fn (EquipoVenta $e) => $this->fila($e, $verPrecios) + ['prestado' => $prestados[$e->id] ?? null]
            + ($verCostos ? ValoresArticulo::ganancia($e->getRawOriginal('precio_venta'), $costos[$e->id] ?? null) : []));

        return Inertia::render('Equipos/Index', [
            'equipos' => $equipos,
            'filtros' => $filtros,
            // Marcas con equipos a la venta y cuántos tiene cada una (navegación por marca).
            'marcas' => Marca::query()
                ->join('dispositivos', 'dispositivos.marca_id', '=', 'marcas.id')
                ->join('equipos_venta', 'equipos_venta.dispositivo_id', '=', 'dispositivos.id')
                ->groupBy('marcas.id', 'marcas.nombre')
                ->orderBy('marcas.nombre')
                ->get(['marcas.id', 'marcas.nombre', DB::raw('COUNT(equipos_venta.id) AS cantidad')])
                ->map(fn ($m) => ['id' => $m->id, 'nombre' => $m->nombre, 'cantidad' => (int) $m->cantidad]),
            // Barra Repuestos · Equipos · Insumos · Accesorios · Otros, con cantidades.
            'clasificaciones' => ClasificacionInventario::resumen(),
            // Proveedores con equipos cargados, para filtrar (vacío sin la migración).
            'proveedores' => ProveedorEquipos::migrada() ? Proveedor::query()->whereIn('id', EquipoVenta::query()->whereNotNull('proveedor_id')->select('proveedor_id'))
                ->orderBy('nombre')->get(['id', 'nombre']) : [],
            'pendientes' => [
                'sin_stock_cargado' => EquipoVenta::whereNull('stock')->count(),
                'a_revisar' => EquipoVenta::where('requiere_revision', true)->count(),
            ],
            'preferencias' => (function (array $p) use ($verPrecios) {
                if (! $verPrecios) {
                    $p['columnas'] = DatosEconomicos::sinColumna($p['columnas'], 'precio');
                }

                return $p;
            })(PreferenciasEquipos::paraPagina($request->user())),
            'ver_precios' => $verPrecios,
            'ver_costos' => $verCostos,
            // Modo edición (precio y costo con doble clic): «inventario.valores», como en el inventario.
            'puede_valores' => (bool) $request->user()?->can('inventario.valores') && $verPrecios && $verCostos,
        ]);
    }

    /** Modo edición: guarda el precio de venta o el costo de un equipo y devuelve sus valores actualizados. */
    public function valores(Request $request, EquipoVenta $equipo): JsonResponse
    {
        $datos = $request->validate(['campo' => ['required', 'in:precio,costo'], 'valor' => ['required']], ['valor.required' => 'Escribí un valor.']);
        $datos['campo'] === 'precio'
            ? ValoresEquipo::precio($equipo, $datos['valor'], $request->user())
            : ValoresEquipo::costo($equipo, $datos['valor'], $request->user());

        return response()->json(ValoresEquipo::edicion($equipo->id));
    }

    public function create(Request $request): Response
    {
        return Inertia::render('Equipos/Form', [
            'equipo' => null,
            'volver' => RetornoInventario::seguro($request->query('volver'), 'panel.equipos.index'),
            'marcas' => Marca::orderBy('nombre')->get(['id', 'nombre']),
            'con_proveedor' => ProveedorEquipos::migrada(),
        ]);
    }

    public function store(EquipoVentaRequest $request): RedirectResponse
    {
        $equipo = new EquipoVenta($this->datos($request));
        $equipo->forceFill(['origen' => 'formulario'])->save();

        return redirect(RetornoInventario::seguro($request->input('volver'), 'panel.equipos.index'))
            ->with('success', '«'.$this->nombreCompleto($equipo->fresh('dispositivo.marca')).'» agregado.');
    }

    public function edit(Request $request, EquipoVenta $equipo): Response
    {
        $equipo->load(['dispositivo.marca', ...(ProveedorEquipos::migrada() ? ['proveedor:id,nombre'] : [])]);

        return Inertia::render('Equipos/Form', [
            'equipo' => [
                'id' => $equipo->id,
                'marca' => ['id' => $equipo->dispositivo->marca->id, 'nombre' => $equipo->dispositivo->marca->nombre],
                'dispositivo' => ['id' => $equipo->dispositivo->id, 'marca' => $equipo->dispositivo->marca->nombre, 'modelo' => $equipo->dispositivo->modelo],
            ] + $equipo->only(['condicion', 'ram_gb', 'almacenamiento_gb', 'stock', 'stock_minimo', 'estado_fisico',
                'bateria_porcentaje', 'accesorios', 'descripcion', 'observaciones', 'requiere_revision', 'motivo_revision', 'origen'])
                + ['precio_venta' => $equipo->precio_venta === null ? null : (float) $equipo->precio_venta]
                + ['proveedor' => ProveedorEquipos::migrada() && $equipo->proveedor ? ['id' => $equipo->proveedor->id, 'nombre' => $equipo->proveedor->nombre] : null],
            'volver' => RetornoInventario::seguro($request->query('volver'), 'panel.equipos.index'),
            'marcas' => Marca::orderBy('nombre')->get(['id', 'nombre']),
            'con_proveedor' => ProveedorEquipos::migrada(),
            'foto' => FotosDemo::para('equipo', $equipo->dispositivo->marca->nombre, $equipo->id),
        ]);
    }

    public function update(EquipoVentaRequest $request, EquipoVenta $equipo): RedirectResponse
    {
        $equipo->update($this->datos($request));

        return redirect(RetornoInventario::seguro($request->input('volver'), 'panel.equipos.index'))
            ->with('success', '«'.$this->nombreCompleto($equipo->fresh('dispositivo.marca')).'» actualizado.');
    }

    /** Campos del equipo. Sin "a revisar", el motivo no tiene sentido y se borra. */
    private function datos(EquipoVentaRequest $request): array
    {
        $datos = $request->safe()->only((new EquipoVenta)->getFillable());
        if (! ProveedorEquipos::migrada()) {
            unset($datos['proveedor_id']); // la base todavía no tiene la columna
        }
        if (! ($datos['requiere_revision'] ?? false)) {
            $datos['motivo_revision'] = null;
        }

        return $datos;
    }

    /** Una fila del listado (y de su ficha). */
    /** I3: mensaje con los equipos disponibles y su precio, para copiar o mandar por WhatsApp (solo quien ve precios). */
    public function mensaje(Request $request): JsonResponse
    {
        abort_unless(DatosEconomicos::mostrarPrecios($request->user()), 403);

        return response()->json(['texto' => MensajeDisponibles::texto()]);
    }

    private function fila(EquipoVenta $e, bool $verPrecios = false): array
    {
        $marca = $e->dispositivo->marca->nombre;
        $modelo = $e->dispositivo->modelo;

        return [
            'id' => $e->id,
            'dispositivo_id' => $e->dispositivo_id,
            'marca' => $marca,
            'modelo' => $modelo,
            'nombre' => NombreArticulo::empiezaCon($modelo, $marca) ? $modelo : "{$marca} {$modelo}",
            'variante' => $this->variante($e),
            // Etapa 14: foto ilustrativa, solo en la demo (null en la base real).
            'foto' => FotosDemo::para('equipo', $marca, $e->id),
            'condicion' => $e->condicion,
            'ram_gb' => $e->ram_gb,
            'almacenamiento_gb' => $e->almacenamiento_gb,
            'precio' => ! $verPrecios || $e->precio_venta === null ? null : (float) $e->precio_venta,
            'stock' => $e->stock,
            'stock_minimo' => $e->stock_minimo,
            'estado' => $e->estadoStock(),
            'estado_fisico' => $e->estado_fisico,
            'bateria' => $e->bateria_porcentaje,
            'accesorios' => $e->accesorios,
            'descripcion' => $e->descripcion,
            'observaciones' => $e->observaciones,
            'requiere_revision' => $e->requiere_revision,
            'motivo_revision' => $e->motivo_revision,
            'origen' => $e->origen,
            'proveedor' => ProveedorEquipos::migrada() ? $e->proveedor?->nombre : null,
        ];
    }

    /** "256 GB · 8 GB RAM · Usado" (solo lo informado). */
    private function variante(EquipoVenta $e): string
    {
        return implode(' · ', array_filter([
            $e->almacenamiento_gb ? self::capacidad($e->almacenamiento_gb) : null,
            $e->ram_gb ? "{$e->ram_gb} GB RAM" : null,
            $e->condicion ? ucfirst($e->condicion) : null,
        ]));
    }

    private static function capacidad(int $gb): string
    {
        return $gb >= 1024 && $gb % 1024 === 0 ? ($gb / 1024).' TB' : "{$gb} GB";
    }

    private function nombreCompleto(EquipoVenta $e): string
    {
        $f = $this->fila($e);

        return trim($f['nombre'].($f['variante'] !== '' ? ' '.$f['variante'] : ''));
    }
}
