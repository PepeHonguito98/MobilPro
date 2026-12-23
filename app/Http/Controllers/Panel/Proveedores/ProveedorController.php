<?php

namespace App\Http\Controllers\Panel\Proveedores;

use App\Http\Controllers\Controller;
use App\Models\ArticuloInventario;
use App\Models\Divisa;
use App\Models\Proveedor;
use App\Models\ProveedorContacto;
use App\Models\ProveedorGasto;
use App\Models\ProveedorMovimiento;
use App\Support\Actividad\RegistroActividad;
use App\Support\Avatar\ModoAvatar;
use App\Support\Catalogo\Normalizador;
use App\Support\Clientes\Contactos;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\Divisas as EsquemaDivisas;
use App\Support\Esquema\OrdenesCompra as OrdenesCompraEsquema;
use App\Support\Esquema\ProveedoresMoneda;
use App\Support\Esquema\ProveedorFicha;
use App\Support\Esquema\StockProveedores;
use App\Support\Finanzas\Divisas;
use App\Support\Inventario\NombreArticulo;
use App\Support\Proveedores\CostosProveedor;
use App\Support\Tesoreria\Compras;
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
        $ficha = ProveedorFicha::migrada();
        $conCategoria = OrdenesCompraEsquema::categoriaProveedores();

        return Inertia::render('Proveedores/Index', [
            'proveedores' => Proveedor::query()
                ->withCount('articulos')
                ->when($conMoneda, fn ($q) => $q->with('gastos'))
                // Número (el primer WhatsApp o teléfono) para escribirle o llamarlo desde el listado.
                ->when($ficha, fn ($q) => $q->with(['contactos' => fn ($c) => $c->whereIn('tipo', ['whatsapp', 'telefono'])]))
                ->when($filtros['buscar'] !== '', fn ($q) => $q->whereRaw(Normalizador::columna('nombre').' LIKE ? ESCAPE \'!\'', [Normalizador::contiene($filtros['buscar'])]))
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
                    'categoria' => $conCategoria ? $p->categoria : null,
                    'contacto' => $ficha && ($c = $p->contactos->first()) ? [
                        'tipo' => $c->tipo, 'valor' => $c->valor, 'url' => $c->acciones()[0]['url'] ?? null,
                    ] : null,
                    'ubicacion' => $ficha ? (collect([$p->direccion, $p->localidad])->filter(fn ($v) => trim((string) $v) !== '')->implode(' · ') ?: null) : null,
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

    /**
     * Ficha del proveedor: datos, contactos, dirección y notas, artículos que provee (precio solo con
     * «inventario.precios») y, con «finanzas.ver», lo que se le debe y sus últimos movimientos.
     */
    public function show(Request $request, Proveedor $proveedor): Response
    {
        $u = $request->user();
        $ficha = ProveedorFicha::migrada();
        $conStock = StockProveedores::migrada();
        $verPrecios = $u->can('inventario.precios');
        $articulos = ArticuloInventario::query()
            ->join('articulo_proveedor as ap', 'ap.articulo_inventario_id', '=', 'articulos_inventario.id')
            ->where('ap.proveedor_id', $proveedor->id)
            ->select('articulos_inventario.*', 'ap.preferido as ap_preferido', ...($conStock ? ['ap.precio_venta as ap_precio'] : []))
            ->orderBy('articulos_inventario.marca')->orderBy('articulos_inventario.modelo')->limit(200)->get();
        $stocks = $conStock ? DB::table('stock_proveedor')->where('proveedor_id', $proveedor->id)->pluck('cantidad', 'articulo_inventario_id') : collect();
        $finanzas = $u->can('finanzas.ver');
        $pendientes = $finanzas ? Compras::pendientes($proveedor->id, true) : collect();

        return Inertia::render('Proveedores/Show', [
            'proveedor' => [
                'id' => $proveedor->id,
                'nombre' => $proveedor->nombre,
                'activo' => $proveedor->activo,
                'moneda' => ProveedoresMoneda::migrada() ? $proveedor->moneda : null,
                'gastos' => ProveedoresMoneda::migrada() ? $proveedor->gastos->map(fn (ProveedorGasto $g) => ['nombre' => $g->nombre, 'porcentaje' => self::porcentaje($g->porcentaje)])->values() : [],
                'direccion' => $ficha ? $proveedor->direccion : null,
                'localidad' => $ficha ? $proveedor->localidad : null,
                'notas' => $ficha ? $proveedor->notas : null,
                'categoria' => OrdenesCompraEsquema::categoriaProveedores() ? $proveedor->categoria : null,
            ],
            'ficha' => $ficha,
            'contactos' => $ficha ? $proveedor->contactos()->get()->map(fn (ProveedorContacto $c) => Contactos::paraMostrar($c))->values() : [],
            'tipos_contacto' => collect(ProveedorContacto::TIPOS)->map(fn ($texto, $valor) => ['valor' => $valor, 'texto' => $texto])->values(),
            'articulos' => $articulos->map(fn (ArticuloInventario $a) => [
                'id' => $a->id,
                'nombre' => NombreArticulo::para($a)['texto'],
                'preferido' => (bool) $a->ap_preferido,
                'stock' => $conStock ? (int) ($stocks[$a->id] ?? 0) : null,
                'precio' => $verPrecios && $conStock && $a->ap_precio !== null ? Dinero::normalizar((string) $a->ap_precio) : null,
            ])->values(),
            'cuenta' => $finanzas ? [
                'pendiente' => $pendientes->reduce(fn ($s, $c) => Dinero::sumar($s, $c['pendiente']), '0.00'),
                'compras_pendientes' => $pendientes->count(),
                'movimientos' => ProveedorMovimiento::query()->where('proveedor_id', $proveedor->id)->orderByDesc('fecha')->orderByDesc('id')->limit(10)->get()
                    ->map(fn (ProveedorMovimiento $m) => [
                        'id' => $m->id,
                        'fecha' => $m->fecha->copy()->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'),
                        'tipo' => $m->tipo,
                        'tipo_texto' => ProveedorMovimiento::TIPOS[$m->tipo]['texto'] ?? $m->tipo,
                        'descripcion' => $m->descripcion,
                        'importe' => Dinero::normalizar((string) $m->getRawOriginal('importe')),
                    ])->values(),
            ] : null,
            'avatar' => ModoAvatar::activo($u),
        ]);
    }

    /** Cambio de nombre (edición en la misma fila) y, desde la ficha, dirección, localidad y notas. */
    public function update(Request $request, Proveedor $proveedor): RedirectResponse
    {
        $datos = $this->validar($request, $proveedor);
        if (OrdenesCompraEsquema::categoriaProveedores() && $request->has('categoria')) {
            $datos += $request->validate(['categoria' => ['required', 'string', Rule::in(array_keys(Proveedor::CATEGORIAS))]]);
        }
        if (ProveedorFicha::migrada() && $request->hasAny(['direccion', 'localidad', 'notas'])) {
            $datos += $request->validate([
                'direccion' => ['nullable', 'string', 'max:200'],
                'localidad' => ['nullable', 'string', 'max:100'],
                'notas' => ['nullable', 'string', 'max:2000'],
            ]);
        }
        $proveedor->update($datos);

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
