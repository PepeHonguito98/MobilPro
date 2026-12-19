<?php

namespace App\Support\Tesoreria;

use App\Models\ArticuloInventario;
use App\Models\EquipoVenta;
use App\Models\InventarioMovimiento;
use App\Models\ProveedorImputacion;
use App\Models\ProveedorMovimiento;
use App\Models\User;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\EtapaCCompras;
use App\Support\Inventario\IngresoProveedor;
use App\Support\Inventario\Stock;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Compras de proveedores (caja, etapa C).
 *
 * - Imputaciones: lo que reduce la deuda (pago, devolución, nota de crédito) se aplica a las compras que cancela.
 *   Un pago puede cubrir varias compras y una compra pagarse en varios pagos. Sin elección, se aplica a las
 *   compras pendientes más antiguas. Lo que sobra queda a cuenta. El pago sigue siendo un único movimiento de
 *   proveedor y un único movimiento de caja: la imputación solo los vincula.
 * - Stock: una compra con ítems puede ingresarlos al stock (Stock::mover, «Ingreso de mercadería»); si la compra
 *   se revierte, ese ingreso se revierte también.
 *
 * Todo se llama dentro de la transacción de Tesoreria::movimientoProveedor / revertirProveedor.
 */
final class Compras
{
    public const TIPO_REVERSION_STOCK = 'reversion_compra';

    /**
     * @param  list<array{compra_id: int|string, importe: string}>|null  $elegidas  null = automático (más antiguas primero)
     */
    public static function imputar(ProveedorMovimiento $aplicado, ?array $elegidas, User $u): void
    {
        if (! EtapaCCompras::migrada() || $aplicado->efecto >= 0) {
            return;
        }
        $disponible = Dinero::normalizar((string) $aplicado->getRawOriginal('importe'));
        $pendientes = self::pendientes($aplicado->proveedor_id, true, true)->keyBy('id');
        $plan = [];
        if ($elegidas === null) {
            foreach ($pendientes as $c) {
                if (! Dinero::esPositivo($disponible)) {
                    break;
                }
                $parte = Dinero::comparar($disponible, $c['pendiente']) >= 0 ? $c['pendiente'] : $disponible;
                $plan[] = [$c['id'], $parte];
                $disponible = Dinero::restar($disponible, $parte);
            }
        } else {
            foreach (array_values($elegidas) as $i => $e) {
                $importe = Dinero::desdeEntrada($e['importe'] ?? null);
                if ($importe === null || ! Dinero::esPositivo($importe)) {
                    continue;
                }
                $c = $pendientes[(int) ($e['compra_id'] ?? 0)] ?? throw ValidationException::withMessages([
                    "imputaciones.{$i}.compra_id" => 'Esa compra no está pendiente en la cuenta de este proveedor.']);
                if (Dinero::comparar($importe, $c['pendiente']) > 0) {
                    throw ValidationException::withMessages(["imputaciones.{$i}.importe" => 'A la compra del '.$c['fecha'].' le faltan '.Dinero::formatear($c['pendiente']).'.']);
                }
                // Lo que ya se aplicó en este mismo pago descuenta (la compra puede venir repetida).
                $pendientes[$c['id']] = ['pendiente' => Dinero::restar($c['pendiente'], $importe)] + $c;
                $plan[] = [$c['id'], $importe];
                $disponible = Dinero::restar($disponible, $importe);
            }
            if (Dinero::comparar($disponible, '0') < 0) {
                throw ValidationException::withMessages(['imputaciones' => 'Lo aplicado a las compras supera el importe del movimiento.']);
            }
        }
        foreach ($plan as [$compraId, $importe]) {
            ProveedorImputacion::create(['compra_id' => $compraId, 'aplicado_id' => $aplicado->id, 'importe' => $importe, 'user_id' => $u->id, 'created_at' => now()]);
        }
    }

    /**
     * Compras vigentes de un proveedor con lo pagado y lo pendiente (las imputaciones de movimientos revertidos no cuentan).
     *
     * @return Collection<int, array{id: int, fecha: string, importe: string, pagado: string, pendiente: string, estado: string}>
     */
    public static function pendientes(int $proveedorId, bool $soloPendientes = false, bool $bloquear = false): Collection
    {
        $compras = ProveedorMovimiento::query()->where('proveedor_id', $proveedorId)->where('tipo', 'compra')
            ->whereDoesntHave('reversion')->orderBy('fecha')->orderBy('id')->when($bloquear, fn ($q) => $q->lockForUpdate())->get();
        $pagado = self::pagadoPorCompra($compras->pluck('id')->all());

        return $compras->map(function (ProveedorMovimiento $c) use ($pagado) {
            $importe = Dinero::normalizar((string) $c->getRawOriginal('importe'));
            $p = $pagado[$c->id] ?? '0.00';
            $pendiente = Dinero::restar($importe, $p);

            return ['id' => $c->id, 'fecha' => $c->fecha->format('d/m/Y'), 'importe' => $importe, 'pagado' => $p, 'pendiente' => $pendiente,
                'estado' => ! Dinero::esPositivo($pendiente) ? 'pagada' : (Dinero::esPositivo($p) ? 'parcial' : 'pendiente'),
                'descripcion' => $c->descripcion, 'vencimiento' => $c->vencimiento?->format('d/m/Y')];
        })->when($soloPendientes, fn ($col) => $col->filter(fn ($c) => Dinero::esPositivo($c['pendiente'])))->values();
    }

    /**
     * Imputaciones vigentes por movimiento, para la cuenta del proveedor: a qué compras se aplicó cada pago y con qué
     * pagos se canceló cada compra.
     *
     * @param  list<int>  $ids
     * @return array<int, list<array{id: int, fecha: string, tipo: string, importe: string}>>
     */
    public static function vinculos(array $ids): array
    {
        if (! EtapaCCompras::migrada() || $ids === []) {
            return [];
        }
        $filas = ProveedorImputacion::query()->with(['compra:id,fecha,tipo', 'aplicado:id,fecha,tipo'])
            ->where(fn ($q) => $q->whereIn('compra_id', $ids)->orWhereIn('aplicado_id', $ids))
            ->whereDoesntHave('compra.reversion')->whereDoesntHave('aplicado.reversion')->orderBy('id')->get();
        $res = [];
        foreach ($filas as $f) {
            $imp = Dinero::normalizar((string) $f->getRawOriginal('importe'));
            $res[$f->compra_id][] = ['id' => $f->aplicado_id, 'fecha' => $f->aplicado->fecha->format('d/m/Y'), 'tipo' => ProveedorMovimiento::TIPOS[$f->aplicado->tipo]['texto'] ?? $f->aplicado->tipo, 'importe' => $imp];
            $res[$f->aplicado_id][] = ['id' => $f->compra_id, 'fecha' => $f->compra->fecha->format('d/m/Y'), 'tipo' => 'Compra', 'importe' => $imp];
        }

        return $res;
    }

    /**
     * Pagado por compra (solo imputaciones vigentes).
     *
     * @param  list<int>  $compraIds
     * @return array<int, string>
     */
    public static function pagadoPorCompra(array $compraIds): array
    {
        if (! EtapaCCompras::migrada() || $compraIds === []) {
            return [];
        }

        return ProveedorImputacion::query()->whereIn('compra_id', $compraIds)->whereDoesntHave('aplicado.reversion')
            ->selectRaw('compra_id, SUM(importe) as total')->groupBy('compra_id')->pluck('total', 'compra_id')
            ->map(fn ($t) => Dinero::normalizar((string) $t))->all();
    }

    /** Lo aplicado a compras de un movimiento que reduce la deuda (vigente). */
    public static function aplicado(ProveedorMovimiento $m): string
    {
        if (! EtapaCCompras::migrada()) {
            return '0.00';
        }

        return Dinero::normalizar((string) (ProveedorImputacion::query()->where('aplicado_id', $m->id)->whereDoesntHave('compra.reversion')->sum('importe') ?: '0'));
    }

    /**
     * Ingresa al stock los ítems de una compra.
     *
     * @param  list<array{tipo: string, id: int, cantidad: int, descripcion?: string}>  $lineas
     */
    public static function ingresarStock(ProveedorMovimiento $compra, array $lineas, string $proveedor, User $u, ?int $proveedorId = null): void
    {
        foreach ($lineas as $i => $l) {
            $item = self::item($l['tipo'], (int) $l['id'])
                ?? throw ValidationException::withMessages(["lineas.{$i}.costo_unitario" => 'El ítem ya no existe.']);
            // Artículos: al renglón de este proveedor, con su costo y su precio de venta (ver IngresoProveedor).
            $renglon = $item instanceof ArticuloInventario && $proveedorId !== null
                ? IngresoProveedor::preparar($item, $proveedorId, $l['costo_unitario'], $l['precio_venta'] ?? null, $u, "lineas.{$i}.precio_venta")
                : Stock::AUTOMATICO;
            Stock::mover($item, (int) $l['cantidad'], 'ingreso_mercaderia', $compra, $u, "Compra a {$proveedor}", "lineas.{$i}.costo_unitario", $renglon);
        }
    }

    /** Revierte el ingreso al stock de una compra (si lo tuvo). Si ya se usó la mercadería, no deja revertir. */
    public static function revertirStock(ProveedorMovimiento $compra, string $motivo, User $u): void
    {
        $ingresos = InventarioMovimiento::query()->where('origen_type', $compra->getMorphClass())->where('origen_id', $compra->id)
            ->where('tipo', 'ingreso_mercaderia')->get();
        foreach ($ingresos as $mov) {
            $item = self::item($mov->inventariable_type, (int) $mov->inventariable_id);
            if ($item !== null) {
                Stock::mover($item, -$mov->cantidad, self::TIPO_REVERSION_STOCK, $compra, $u, "Reversión de la compra: {$motivo}", 'motivo', deshace: [$mov]);
            }
        }
    }

    private static function item(string $tipo, int $id): ArticuloInventario|EquipoVenta|null
    {
        return match ($tipo) {
            'articulo' => ArticuloInventario::query()->find($id),
            'equipo' => EquipoVenta::query()->find($id),
            default => null,
        };
    }
}
