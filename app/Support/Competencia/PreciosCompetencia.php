<?php

namespace App\Support\Competencia;

use App\Models\ArticuloInventario;
use App\Models\Competidor;
use App\Models\ListaCompetencia;
use App\Models\PrecioCompetencia;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\Dinero;
use App\Support\Clini\Coincidencias;
use App\Support\Clini\Lectura;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Precios de la competencia. Clini lee la lista de un competidor (texto o PDF) con el mismo lector de las cargas, cada
 * producto se cruza con el inventario (Coincidencias) y la lista queda guardada con su fecha. Lo que Clini no encuentra
 * con seguridad queda «A revisar» o «No lo tenemos», y se corrige a mano. Lo que no se lee queda vacío, nunca se supone.
 */
final class PreciosCompetencia
{
    private const CONSIGNA = 'Leé la lista de precios de venta de un comercio de la competencia. En «costo» va su precio de venta por unidad '
        .'(no es mercadería recibida: la cantidad casi nunca figura). Un renglón por producto.';

    public static function subir(string $competidor, ?string $fecha, ?string $texto, ?UploadedFile $pdf, User $u): ListaCompetencia
    {
        $leido = Lectura::leer($texto, $pdf, $u, self::CONSIGNA);
        $encontrados = Coincidencias::buscar($leido['renglones']);

        return DB::transaction(function () use ($competidor, $fecha, $pdf, $u, $leido, $encontrados) {
            $nombre = trim(preg_replace('/\s+/u', ' ', $competidor));
            $c = Competidor::query()->whereRaw('UPPER(nombre) = ?', [mb_strtoupper($nombre)])->first() ?? Competidor::create(['nombre' => $nombre]);
            $lista = ListaCompetencia::create(['competidor_id' => $c->id, 'fecha' => $fecha ?? now('America/Argentina/Buenos_Aires')->format('Y-m-d'), 'user_id' => $u->id,
                'archivo_nombre' => $pdf === null ? null : mb_substr($pdf->getClientOriginalName(), 0, 200), 'aviso' => $leido['aviso']]);
            foreach ($leido['renglones'] as $i => $r) {
                $lista->precios()->create(['descripcion' => mb_substr((string) $r['texto'], 0, 200), 'precio' => $r['costo'], 'moneda' => $r['moneda'],
                    'articulo_inventario_id' => $encontrados[$i]['articulo_id'], 'coincidencia' => $encontrados[$i]['coincidencia']]);
            }
            RegistroActividad::registrar('inventario', 'lista_competencia', 'info', "Lista de precios de {$c->nombre} cargada", [
                'usuario' => $u, 'descripcion' => count($leido['renglones']).' productos']);

            return $lista;
        });
    }

    /** Corrige con qué artículo nuestro se compara un producto (null: no lo tenemos). */
    public static function elegir(PrecioCompetencia $precio, ?int $articuloId): void
    {
        $precio->update(['articulo_inventario_id' => $articuloId, 'coincidencia' => $articuloId === null ? 'nuevo' : 'manual']);
    }

    /**
     * Diferencia de su precio con el nuestro, en %, solo si los dos están en pesos. Positivo: ellos son más caros.
     */
    public static function diferencia(PrecioCompetencia $p, ?ArticuloInventario $a): ?string
    {
        if ($p->precio === null || $p->moneda !== 'ARS' || $a === null || ! Dinero::esPositivo((string) $a->getRawOriginal('precio_venta'))) {
            return null;
        }
        $nuestro = Dinero::normalizar((string) $a->getRawOriginal('precio_venta'));

        return bcdiv(bcmul(bcsub(Dinero::normalizar((string) $p->getRawOriginal('precio')), $nuestro, 2), '100', 4), $nuestro, 1);
    }
}
