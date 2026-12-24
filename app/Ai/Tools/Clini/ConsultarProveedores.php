<?php

namespace App\Ai\Tools\Clini;

use App\Models\ArticuloInventario;
use App\Models\Proveedor;
use App\Models\ProveedorContacto;
use App\Support\Catalogo\Normalizador;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\OrdenesCompra as OrdenesCompraEsquema;
use App\Support\Esquema\ProveedoresMoneda;
use App\Support\Esquema\ProveedorFicha;
use App\Support\Esquema\StockProveedores;
use App\Support\Inventario\NombreArticulo;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Stringable;

/**
 * Proveedores: la lista (con filtros) o la ficha de uno (categoría, moneda, dirección, contactos y sus artículos), como
 * en la pantalla de Proveedores. El precio del proveedor solo con `inventario.precios`; la deuda está en deudas_proveedores.
 */
class ConsultarProveedores extends Herramienta
{
    private const LISTA = 100;

    private const ARTICULOS = 100;

    protected function capacidad(): string
    {
        return 'proveedores.ver';
    }

    public function description(): Stringable|string
    {
        return 'Consulta proveedores. Sin «proveedor»: la lista (con su id, categoría local/importador, moneda, localidad y cantidad de '
            .'artículos), con filtros. Con «proveedor» (id o parte del nombre): su ficha con dirección, notas, contactos y los artículos '
            .'que vende (stock y precio en el proveedor). Lo que se le debe está en deudas_proveedores.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'proveedor' => $schema->string()->description('Id o parte del nombre: devuelve su ficha.'),
            'categoria' => $schema->string()->enum(['', 'local', 'importador'])->description('Solo locales o importadores.'),
            'localidad' => $schema->string()->description('Solo los de esta localidad (parte del nombre).'),
            'inactivos' => $schema->boolean()->description('Incluir los inactivos (por defecto, solo activos).'),
        ];
    }

    protected function ejecutar(array $datos): string
    {
        $buscar = trim((string) ($datos['proveedor'] ?? ''));
        if ($buscar !== '') {
            $q = Proveedor::query();
            $proveedores = ctype_digit($buscar) ? $q->whereKey((int) $buscar)->get()
                : $q->whereRaw(Normalizador::columna('nombre')." LIKE ? ESCAPE '!'", [Normalizador::contiene($buscar)])->orderBy('nombre')->limit(10)->get();
            if ($proveedores->isEmpty()) {
                return "No encontré un proveedor «{$buscar}».";
            }
            $exacto = $proveedores->first(fn (Proveedor $p) => mb_strtoupper($p->nombre) === mb_strtoupper($buscar));
            if ($proveedores->count() > 1 && $exacto === null) {
                return "Hay varios proveedores con «{$buscar}»: ".$proveedores->map(fn (Proveedor $p) => "id {$p->id} {$p->nombre}")->implode(', ').'. Pedí uno por su id.';
            }

            return $this->ficha($exacto ?? $proveedores->first());
        }

        return $this->lista($datos);
    }

    /** @param  array<string, mixed>  $datos */
    private function lista(array $datos): string
    {
        $conCategoria = OrdenesCompraEsquema::categoriaProveedores();
        $ficha = ProveedorFicha::migrada();
        $categoria = (string) ($datos['categoria'] ?? '');
        $localidad = trim((string) ($datos['localidad'] ?? ''));
        $q = Proveedor::query()->withCount('articulos')
            ->when(! ($datos['inactivos'] ?? false), fn ($q) => $q->where('activo', true))
            ->when($conCategoria && in_array($categoria, ['local', 'importador'], true), fn ($q) => $q->where('categoria', $categoria))
            ->when($ficha && $localidad !== '', fn ($q) => $q->whereRaw(Normalizador::columna('localidad')." LIKE ? ESCAPE '!'", [Normalizador::contiene($localidad)]));
        $total = (clone $q)->count();
        $filas = $q->orderBy('nombre')->limit(self::LISTA)->get();
        if ($filas->isEmpty()) {
            return 'No hay proveedores con esos filtros.';
        }

        return "Proveedores ({$filas->count()}".($total > $filas->count() ? " de {$total}; filtrá para ver el resto" : '')."):\n"
            .$filas->map(fn (Proveedor $p) => "- id {$p->id}: {$p->nombre}".($p->activo ? '' : ' (inactivo)')
                .($conCategoria && $p->categoria ? ' · '.(Proveedor::CATEGORIAS[$p->categoria] ?? $p->categoria) : '')
                .(ProveedoresMoneda::migrada() ? ' · '.($p->moneda ?? 'ARS') : '')
                .($ficha && $p->localidad ? " · {$p->localidad}" : '')
                ." · {$p->articulos_count} artículos")->implode("\n");
    }

    private function ficha(Proveedor $p): string
    {
        $ficha = ProveedorFicha::migrada();
        $lineas = ["Proveedor id {$p->id}: {$p->nombre}".($p->activo ? '' : ' (inactivo)')];
        if (OrdenesCompraEsquema::categoriaProveedores() && $p->categoria) {
            $lineas[] = 'Categoría: '.(Proveedor::CATEGORIAS[$p->categoria] ?? $p->categoria);
        }
        if (ProveedoresMoneda::migrada()) {
            $gastos = $p->gastos->map(fn ($g) => "{$g->nombre} {$g->porcentaje} %")->implode(', ');
            $lineas[] = 'Moneda: '.($p->moneda ?? 'ARS (pesos)').($gastos !== '' ? " · gastos: {$gastos}" : '');
        }
        if ($ficha) {
            $lineas[] = 'Dirección: '.(trim(($p->direccion ?? '').' '.($p->localidad ? "({$p->localidad})" : '')) ?: 'sin dato');
            if ($p->notas) {
                $lineas[] = 'Notas: '.str($p->notas)->limit(300);
            }
            $contactos = $p->contactos()->get();
            $lineas[] = $contactos->isEmpty() ? 'Sin contactos cargados.' : 'Contactos: '.$contactos->map(fn (ProveedorContacto $c) => (ProveedorContacto::TIPOS[$c->tipo] ?? $c->tipo)
                .": {$c->valor}".($c->etiqueta ? " ({$c->etiqueta})" : ''))->implode(' · ');
        }

        $conStock = StockProveedores::migrada();
        $verPrecios = $this->usuario->can('inventario.precios');
        $articulos = ArticuloInventario::query()
            ->join('articulo_proveedor as ap', 'ap.articulo_inventario_id', '=', 'articulos_inventario.id')
            ->where('ap.proveedor_id', $p->id)
            ->select('articulos_inventario.*', 'ap.preferido as ap_preferido', ...($conStock ? ['ap.precio_venta as ap_precio'] : []))
            ->orderBy('articulos_inventario.marca')->orderBy('articulos_inventario.modelo')->limit(self::ARTICULOS + 1)->get();
        $stocks = $conStock ? DB::table('stock_proveedor')->where('proveedor_id', $p->id)->pluck('cantidad', 'articulo_inventario_id') : collect();
        if ($articulos->isEmpty()) {
            $lineas[] = 'No tiene artículos asociados.';
        } else {
            $lineas[] = 'Artículos que vende'.($articulos->count() > self::ARTICULOS ? ' (los primeros '.self::ARTICULOS.')' : '').':';
            foreach ($articulos->take(self::ARTICULOS) as $a) {
                $lineas[] = "- id {$a->id}: ".NombreArticulo::para($a)['texto'].($a->ap_preferido ? ' · preferido' : '')
                    .($conStock ? ' · stock en el proveedor '.(int) ($stocks[$a->id] ?? 0) : '')
                    .($verPrecios && $conStock && $a->ap_precio !== null ? ' · precio '.Dinero::normalizar((string) $a->ap_precio).' '.($p->moneda ?? 'ARS') : '');
            }
        }

        return implode("\n", $lineas);
    }
}
