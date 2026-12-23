<?php

namespace App\Ai\Tools\Clini;

use App\Models\Competidor;
use App\Models\ListaCompetencia;
use App\Models\PrecioCompetencia;
use App\Support\Competencia\PreciosCompetencia;
use App\Support\Esquema\PreciosCompetencia as Esquema;
use App\Support\Inventario\Stock;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Stringable;

/** Compara la lista más reciente de cada competidor (o de uno) con nuestros precios. */
class CompararCompetencia extends Herramienta
{
    protected function capacidad(): string
    {
        return 'inventario.precios';
    }

    public function permitida(): bool
    {
        return parent::permitida() && Esquema::migrada();
    }

    public function description(): Stringable|string
    {
        return 'Compara nuestros precios de venta con la lista más reciente de cada competidor cargada en «Precios de la competencia». '
            .'Devuelve, por producto, su precio, el nuestro y la diferencia en % (positivo: ellos más caros). Se puede filtrar por competidor o producto.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'competidor' => $schema->string()->description('Parte del nombre del competidor. Vacío = todos.'),
            'buscar' => $schema->string()->description('Parte del nombre del producto. Vacío = todos.'),
        ];
    }

    protected function ejecutar(array $datos): string
    {
        $nombre = trim((string) ($datos['competidor'] ?? ''));
        $buscar = mb_strtolower(trim((string) ($datos['buscar'] ?? '')));
        $competidores = Competidor::query()->when($nombre !== '', fn ($q) => $q->whereRaw('UPPER(nombre) LIKE ?', ['%'.mb_strtoupper($nombre).'%']))->orderBy('nombre')->get();
        $salida = [];
        foreach ($competidores as $c) {
            $lista = ListaCompetencia::query()->where('competidor_id', $c->id)->orderByDesc('fecha')->orderByDesc('id')->with('precios.articulo')->first();
            if ($lista === null) {
                continue;
            }
            $renglones = $lista->precios->filter(fn (PrecioCompetencia $p) => $buscar === '' || str_contains(mb_strtolower($p->descripcion.' '.($p->articulo ? Stock::nombre($p->articulo) : '')), $buscar))
                ->take(60)->map(fn (PrecioCompetencia $p) => "- {$p->descripcion}: ".($p->precio === null ? 'sin precio' : "{$p->moneda} {$p->precio}")
                    .($p->articulo ? ' · nuestro: '.Stock::nombre($p->articulo).' $'.number_format((float) $p->articulo->getRawOriginal('precio_venta'), 0, ',', '.') : ' · no lo tenemos')
                    .(($d = PreciosCompetencia::diferencia($p, $p->articulo)) !== null ? " · diferencia {$d} %" : ''));
            if ($renglones->isNotEmpty()) {
                $salida[] = "{$c->nombre} (lista del {$lista->fecha->format('d/m/Y')}):\n".$renglones->implode("\n");
            }
        }

        return $salida === [] ? 'No hay listas de la competencia que coincidan.' : implode("\n\n", $salida);
    }
}
