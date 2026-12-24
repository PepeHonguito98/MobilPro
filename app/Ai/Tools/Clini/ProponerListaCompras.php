<?php

namespace App\Ai\Tools\Clini;

use App\Models\ArticuloInventario;
use App\Models\OrdenReparacion;
use App\Models\Proveedor;
use App\Support\Catalogo\Normalizador;
use App\Support\Clini\Propuestas;
use App\Support\Compras\OrdenesCompra;
use App\Support\Esquema\MejorasOrdenes;
use App\Support\Esquema\OrdenesCompra as OrdenesCompraEsquema;
use App\Support\Inventario\Stock;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Stringable;

/**
 * Propone anotar renglones en la lista de compras (lo que se sale a comprar a proveedores locales), como «Agregar a la
 * lista»: un artículo del inventario o un texto, con unidades, proveedor, nota y, si es para una orden, su número. Al
 * confirmar cada renglón se agrega con OrdenesCompra::agregar, que vuelve a validarlo.
 */
class ProponerListaCompras extends Proponer
{
    public const MAXIMO = 50;

    protected function capacidad(): string
    {
        return 'compras.registrar';
    }

    public function description(): Stringable|string
    {
        return 'Propone anotar en la lista de compras lo que hay que salir a comprar a proveedores locales (no importadores: para eso '
            .'proponer_pedido_importador). Cada renglón: artículo (id de buscar_articulos) o descripción, unidades, proveedor (id o '
            .'nombre, opcional), nota y orden (número, si el repuesto es para una orden abierta). Hasta '.self::MAXIMO.' renglones. '
            .'No cambia nada hasta que la persona confirma.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'renglones' => $schema->array()->required()->items($schema->object([
                'articulo' => $schema->integer()->description('Id del artículo del inventario. Sin artículo, va la descripción.'),
                'descripcion' => $schema->string()->description('Qué comprar, si no es un artículo del inventario.'),
                'cantidad' => $schema->integer()->required()->description('Unidades (1 a 1000).'),
                'proveedor' => $schema->string()->description('Id o nombre del proveedor local. Vacío = el preferido del artículo o ninguno.'),
                'nota' => $schema->string(),
                'orden' => $schema->string()->description('Número de la orden abierta para la que es (ej. "OR-F-1234" o "1234").'),
            ])),
        ];
    }

    protected function ejecutar(array $datos): string
    {
        if (! MejorasOrdenes::migrada()) {
            return 'Esta base todavía no tiene la lista de compras (falta una migración).';
        }
        $renglones = is_array($datos['renglones'] ?? null) ? array_values($datos['renglones']) : [];
        if ($renglones === []) {
            return 'No indicaste qué anotar.';
        }
        if (count($renglones) > self::MAXIMO) {
            return 'Son más de '.self::MAXIMO.' renglones: dividilo en varias propuestas.';
        }
        $validos = [];
        foreach ($renglones as $i => $r) {
            try {
                $validos[] = $this->validar(is_array($r) ? $r : []);
            } catch (ValidationException $e) {
                return 'Renglón '.($i + 1).': '.implode(' ', $e->validator->errors()->all());
            }
        }

        Propuestas::crear($this->conversacion, $this->usuario, 'lista_compras', ['renglones' => array_map(fn ($v) => $v['datos'], $validos)],
            'Anotar en la lista de compras:'."\n".collect($validos)->map(fn ($v) => '- '.$v['texto'])->implode("\n"));

        return self::LISTO;
    }

    /**
     * @param  array<string, mixed>  $r
     * @return array{datos: array{articulo_inventario_id: ?int, descripcion: ?string, cantidad: int, proveedor_id: ?int, nota: ?string, orden: ?string}, texto: string}
     */
    private function validar(array $r): array
    {
        $articulo = is_numeric($r['articulo'] ?? null) && (int) $r['articulo'] > 0 ? ArticuloInventario::query()->find((int) $r['articulo']) : null;
        if (is_numeric($r['articulo'] ?? null) && (int) $r['articulo'] > 0 && $articulo === null) {
            throw ValidationException::withMessages(['articulo' => "No hay un artículo con id {$r['articulo']}: buscalo con buscar_articulos."]);
        }
        $descripcion = trim((string) ($r['descripcion'] ?? ''));
        if ($articulo === null && mb_strlen($descripcion) < 2) {
            throw ValidationException::withMessages(['descripcion' => 'Falta el artículo o qué hay que comprar.']);
        }
        $cantidad = (int) ($r['cantidad'] ?? 0);
        if ($cantidad < 1 || $cantidad > 1000) {
            throw ValidationException::withMessages(['cantidad' => 'Las unidades van de 1 a 1000.']);
        }
        $proveedor = $this->proveedor(trim((string) ($r['proveedor'] ?? '')));
        $orden = trim((string) ($r['orden'] ?? ''));
        $numero = null;
        if ($orden !== '') {
            if (! $this->usuario->can('ordenes.ver')) {
                throw ValidationException::withMessages(['orden' => "{$this->usuario->name} no puede ver órdenes: el renglón va sin orden."]);
            }
            $numero = OrdenReparacion::query()->whereKey(OrdenesCompra::ordenAbierta($orden))->value('numero');
        }
        $nota = trim((string) ($r['nota'] ?? ''));

        return [
            'datos' => ['articulo_inventario_id' => $articulo?->id, 'descripcion' => $articulo ? null : mb_substr($descripcion, 0, 200), 'cantidad' => $cantidad,
                'proveedor_id' => $proveedor?->id, 'nota' => $nota === '' ? null : mb_substr($nota, 0, 500), 'orden' => $numero],
            'texto' => "{$cantidad} × ".($articulo ? Stock::nombre($articulo)." (artículo {$articulo->id})" : $descripcion)
                .' · '.($proveedor?->nombre ?? ($articulo ? 'proveedor preferido del artículo' : 'sin proveedor'))
                .($numero ? " · para la orden {$numero}" : ' · para el stock').($nota !== '' ? " · {$nota}" : ''),
        ];
    }

    private function proveedor(string $valor): ?Proveedor
    {
        if ($valor === '') {
            return null;
        }
        $q = Proveedor::query()->where('activo', true);
        $encontrados = ctype_digit($valor) ? $q->whereKey((int) $valor)->get()
            : $q->whereRaw(Normalizador::columna('nombre')." LIKE ? ESCAPE '!'", [Normalizador::contiene($valor)])->limit(5)->get();
        $p = $encontrados->first(fn (Proveedor $p) => mb_strtoupper($p->nombre) === mb_strtoupper($valor)) ?? ($encontrados->count() === 1 ? $encontrados->first() : null);
        if ($p === null) {
            throw ValidationException::withMessages(['proveedor' => $encontrados->isEmpty() ? "No hay un proveedor activo «{$valor}»."
                : "Hay varios proveedores con «{$valor}» (".$encontrados->pluck('nombre')->implode(', ').'): usá su id.']);
        }
        if (OrdenesCompraEsquema::categoriaProveedores() && $p->categoria === 'importador') {
            throw ValidationException::withMessages(['proveedor' => "{$p->nombre} es importador: lo de importadores va con proponer_pedido_importador."]);
        }

        return $p;
    }
}
