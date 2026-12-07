<?php

namespace App\Support\Numeracion;

use App\Support\Numerador;
use Illuminate\Database\Connection;
use InvalidArgumentException;

/**
 * Renumeración de documentos anteriores a la etapa 16B (opción A aprobada por el usuario).
 *
 * Órdenes con número viejo (OR-2026-000001, OR-DEMO-2026-000001):
 * - Se numeran en la serie de su categoría: OR-F (minorista) u OR-M (mayorista), por orden
 *   de creación (id), con el contador de la base en uso.
 * - El número viejo queda en "numero_anterior" (se puede buscar por él).
 * - La categoría nunca se deduce automáticamente. Solo se usa:
 *     1. la categoría ya guardada en la orden, o
 *     2. una clasificación explícita (ordenes:numeracion --clasificar=ID:categoria), que una
 *        persona confirma después de revisar la evidencia.
 *   El resto queda pendiente, con su número viejo, y se informa con indicios para revisar
 *   (categoría actual del cliente, si se modificó, si es anterior a la columna categoría).
 *   La categoría actual del cliente no alcanza sola: los clientes anteriores a la etapa 15
 *   tienen «minorista» por el valor predeterminado de la columna, y un respaldo restaurado
 *   pierde la información de transacciones que permitiría distinguirlos.
 *
 * Ventas con número viejo (V-2026-000001, V-DEMO-…): pasan a VT-000001 en orden de id y
 * guardan el número viejo en "numero_anterior" (no dependen de ninguna categoría).
 *
 * Solo cambia numero, numero_anterior y categoria_cliente. No toca fechas, clientes,
 * importes, estados, relaciones (son por id) ni los textos históricos que mencionan el
 * número viejo (cuenta corriente, stock, actividad). No borra numeradores viejos.
 * Repetirla no cambia nada: solo procesa lo que todavía tiene número viejo.
 */
final class RenumeracionHistorica
{
    /**
     * Lo que haría aplicar(), sin escribir.
     *
     * @param  array<int, string>  $clasificaciones  id de orden => minorista|mayorista (decisión de una persona)
     * @return array{ordenes: list<array{id: int, numero: string, categoria: string, evidencia: string}>,
     *               pendientes: list<array{id: int, numero: string, motivo: string, indicios: string}>,
     *               ventas: list<array{id: int, numero: string}>}
     */
    public static function planificar(Connection $db, array $clasificaciones = []): array
    {
        foreach ($clasificaciones as $id => $categoria) {
            if (! Numerador::categoriaValida($categoria)) {
                throw new InvalidArgumentException("Categoría inválida para la orden #{$id}: usá minorista o mayorista.");
            }
        }
        $ordenes = [];
        $pendientes = [];
        // Antes de migrar las columnas nuevas no existen: el plan se puede revisar igual.
        $esquema = $db->getSchemaBuilder();
        $migradaOrdenes = $esquema->hasColumn('ordenes_reparacion', 'numero_anterior');
        $migradaVentas = $esquema->hasColumn('ventas', 'numero_anterior');
        $pg = $db->getDriverName() === 'pgsql';
        $filas = $db->table('ordenes_reparacion as o')
            ->leftJoin('clientes as c', 'c.id', '=', 'o.cliente_id')
            ->when($migradaOrdenes, fn ($q) => $q->whereNull('o.numero_anterior'))
            ->where('o.numero', 'not like', Numerador::ORDEN_MINORISTA.'-%')
            ->where('o.numero', 'not like', Numerador::ORDEN_MAYORISTA.'-%')
            ->orderBy('o.id')
            ->select(['o.id', 'o.numero', 'o.created_at', 'c.id as cliente', 'c.categoria', 'c.created_at as cliente_creado', 'c.updated_at as cliente_actualizado'])
            ->when($migradaOrdenes, fn ($q) => $q->addSelect('o.categoria_cliente'))
            ->when($pg, fn ($q) => $q->addSelect($db->raw('c.xmin::text as cliente_xmin')))
            ->get();
        $xminColumna = self::xminColumnaCategoria($db);

        foreach ($filas as $f) {
            $id = (int) $f->id;
            if (Numerador::categoriaValida($f->categoria_cliente ?? null)) {
                $ordenes[] = ['id' => $id, 'numero' => $f->numero, 'categoria' => $f->categoria_cliente, 'evidencia' => 'categoría guardada en la orden'];
            } elseif (isset($clasificaciones[$id])) {
                $ordenes[] = ['id' => $id, 'numero' => $f->numero, 'categoria' => $clasificaciones[$id], 'evidencia' => 'clasificación confirmada por una persona'];
            } else {
                $pendientes[] = ['id' => $id, 'numero' => $f->numero, 'motivo' => 'sin categoría registrada en la orden', 'indicios' => self::indicios($f, $xminColumna)];
            }
        }

        $ventas = $db->table('ventas')->when($migradaVentas, fn ($q) => $q->whereNull('numero_anterior'))->where('numero', 'not like', Numerador::VENTA.'-%')
            ->orderBy('id')->get(['id', 'numero'])->map(fn ($v) => ['id' => (int) $v->id, 'numero' => $v->numero])->all();

        return ['ordenes' => $ordenes, 'pendientes' => $pendientes, 'ventas' => $ventas];
    }

    /**
     * Aplica la renumeración en una transacción.
     *
     * @param  array<int, string>  $clasificaciones  id de orden => minorista|mayorista
     * @return array{ordenes: list<array{id: int, anterior: string, nuevo: string, categoria: string, evidencia: string}>,
     *               pendientes: list<array{id: int, numero: string, motivo: string, indicios: string}>,
     *               ventas: list<array{id: int, anterior: string, nuevo: string}>}
     */
    public static function aplicar(Connection $db, array $clasificaciones = []): array
    {
        return $db->transaction(function () use ($db, $clasificaciones) {
            $plan = self::planificar($db, $clasificaciones);
            $ordenes = [];
            foreach ($plan['ordenes'] as $o) {
                $nuevo = Numerador::siguiente(Numerador::serieDeOrden($o['categoria']), $db);
                $db->table('ordenes_reparacion')->where('id', $o['id'])->whereNull('numero_anterior')
                    ->update(['numero' => $nuevo, 'numero_anterior' => $o['numero'], 'categoria_cliente' => $o['categoria']]);
                $ordenes[] = ['id' => $o['id'], 'anterior' => $o['numero'], 'nuevo' => $nuevo, 'categoria' => $o['categoria'], 'evidencia' => $o['evidencia']];
            }
            $ventas = [];
            foreach ($plan['ventas'] as $v) {
                $nuevo = Numerador::siguiente(Numerador::VENTA, $db);
                $db->table('ventas')->where('id', $v['id'])->whereNull('numero_anterior')->update(['numero' => $nuevo, 'numero_anterior' => $v['numero']]);
                $ventas[] = ['id' => $v['id'], 'anterior' => $v['numero'], 'nuevo' => $nuevo];
            }

            return ['ordenes' => $ordenes, 'pendientes' => $plan['pendientes'], 'ventas' => $ventas];
        });
    }

    /** Datos para que una persona decida la categoría de una orden pendiente. */
    private static function indicios(object $f, ?int $xminColumna): string
    {
        if ($f->cliente === null) {
            return 'la orden no tiene un cliente que se pueda consultar';
        }
        $partes = ["cliente #{$f->cliente}, categoría actual: ".($f->categoria ?: 'sin definir')];
        $partes[] = strtotime((string) $f->cliente_actualizado) === strtotime((string) $f->cliente_creado)
            ? "sin modificaciones desde su alta ({$f->cliente_creado})"
            : "modificado después de su alta (alta {$f->cliente_creado}, última modificación {$f->cliente_actualizado})";
        $partes[] = strtotime((string) $f->cliente_creado) <= strtotime((string) $f->created_at)
            ? "alta anterior a la orden ({$f->created_at})" : "alta posterior a la orden ({$f->created_at})";
        if ($xminColumna !== null && isset($f->cliente_xmin)) {
            $partes[] = (int) $f->cliente_xmin > $xminColumna
                ? "fila escrita después de crear la columna categoría (transacción {$f->cliente_xmin} > {$xminColumna}; no vale en una base restaurada de un respaldo)"
                : "fila anterior a la columna categoría (transacción {$f->cliente_xmin} <= {$xminColumna}): la categoría es el valor predeterminado";
        }

        return implode('; ', $partes);
    }

    /** Transacción de PostgreSQL que creó la columna clientes.categoria (null en otros motores). */
    private static function xminColumnaCategoria(Connection $db): ?int
    {
        if ($db->getDriverName() !== 'pgsql') {
            return null;
        }
        $valor = $db->selectOne("select a.xmin::text as x from pg_attribute a join pg_class c on c.oid = a.attrelid
            where c.relname = 'clientes' and pg_table_is_visible(c.oid) and a.attname = 'categoria' and not a.attisdropped")?->x;

        return $valor === null ? null : (int) $valor;
    }
}
