<?php

namespace App\Support\Finanzas;

use App\Models\ArticuloInventario;
use App\Models\EquipoVenta;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Models\Venta;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\StockProveedores;
use App\Support\Impuestos\Desglose;
use App\Support\Inventario\Stock;
use App\Support\Permisos\DatosEconomicos;
use App\Support\Proveedores\CostosProveedor;
use App\Support\Ventas\RegistroVentas;
use Illuminate\Support\Facades\DB;

/**
 * Aviso de costo y margen de contribución (precio − costo) al cotizar, entregar y vender. Solo informa: nunca impide
 * guardar ni escribe datos.
 *
 * - Orden: los repuestos «usados» (Costos::deRepuesto) y los costos asignados, como Costos::margenOrden.
 * - Venta nueva: el costo actual del inventario (CostosProveedor), que no se guarda en la venta.
 * - Venta hecha: el costo guardado en ella (Costos::margenVenta).
 *
 * components/finanzas/AvisoMargen.tsx repite la regla de de() para el precio de una orden mientras se escribe.
 */
final class Margen
{
    public const ROJO = 'rojo';

    public const VERDE = 'verde';

    public const JUSTO = 'justo';

    public const SIN_REGISTRO = 'sin_registro';

    /**
     * @param  ?string  $costo  suma de los costos conocidos; null = no hay ninguno
     * @param  list<string>  $faltan  nombres de lo que no tiene costo registrado
     * @param  bool  $montos  false: solo el aviso, sin costo ni margen
     * @return array{estado: string, costo: ?string, margen: ?string, faltan: list<string>}
     */
    public static function de(string $precio, ?string $costo, array $faltan = [], bool $montos = true): array
    {
        $comparacion = $costo === null ? null : Dinero::comparar($costo, $precio);
        $estado = match (true) {
            $comparacion === null => self::SIN_REGISTRO,
            $comparacion > 0 => self::ROJO,
            $faltan !== [] => self::SIN_REGISTRO,
            $comparacion === 0 => self::JUSTO,
            default => self::VERDE,
        };
        $ver = $montos && $estado !== self::SIN_REGISTRO;

        return ['estado' => $estado, 'costo' => $ver ? $costo : null, 'margen' => $ver ? Dinero::restar($precio, $costo) : null,
            'faltan' => array_values(array_unique($faltan))];
    }

    /**
     * Costo de la orden y el aviso con su precio vigente (null si todavía no tiene precio). Para quien ve sus importes.
     *
     * @param  array{cargado: string}  $totales
     * @return array{costo: ?string, faltan: list<string>, vigente: ?array{estado: string, costo: ?string, margen: ?string, faltan: list<string>}}
     */
    public static function deOrden(OrdenReparacion $orden, array $totales): array
    {
        ['costo' => $costo, 'faltan' => $faltan, 'registrado' => $registrado] = Costos::deOrden($orden->id);
        $costo = $registrado ? $costo : null;
        $precio = self::precioDeOrden($orden, $totales);
        // Se entrega sin cobrar nada (p. ej. sin reparación): solo interesa si hubo costos.
        $sinNada = $precio === '0.00' && $costo === null && $faltan === [];

        return ['costo' => $costo, 'faltan' => $faltan, 'vigente' => $precio === null || $sinNada ? null : self::de($precio, $costo, $faltan)];
    }

    /** Precio vigente: entregada o por entregar, lo cargado al cliente; antes, la cotización abierta, la aprobada o el precio fijo. */
    private static function precioDeOrden(OrdenReparacion $orden, array $totales): ?string
    {
        if ($orden->estado === 'entregado' && $orden->entrega !== null) {
            return Dinero::normalizar((string) $orden->entrega->getRawOriginal('importe_final'));
        }
        if (in_array($orden->estado, OrdenReparacion::ENTREGABLES, true)) {
            return $totales['cargado'];
        }
        $cotizaciones = $orden->cotizaciones->where('estado', '!=', 'reemplazada')->sortByDesc('id');
        $vigente = $cotizaciones->whereIn('estado', ['borrador', 'enviada', 'pendiente'])->first() ?? $cotizaciones->firstWhere('estado', 'aprobada');
        if ($vigente !== null) {
            return Dinero::normalizar((string) $vigente->getRawOriginal('total'));
        }
        $fijo = $orden->precio_modalidad === 'fijo' && $cotizaciones->isEmpty() ? $orden->getRawOriginal('precio_desde') : null;

        return $fijo === null ? null : Dinero::normalizar((string) $fijo);
    }

    /**
     * Aviso de una venta que se está armando. Los precios se leen del inventario, como al confirmarla.
     *
     * @param  array{lineas: list<array{tipo: string, id?: ?int, descripcion?: ?string, cantidad: int, precio?: ?string}>, descuento: string, alicuota_id?: mixed, importe_modo?: mixed}  $datos
     * @return array{estado: string, costo: ?string, margen: ?string, faltan: list<string>}|null null = todavía falta un precio
     */
    public static function deVentaNueva(array $datos, User $usuario): ?array
    {
        $lineas = collect($datos['lineas']);
        $ids = fn (string $tipo): array => $lineas->where('tipo', $tipo)->pluck('id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $productos = [
            'articulo' => ArticuloInventario::query()->whereKey($ids('articulo'))->get()->keyBy('id'),
            'equipo' => EquipoVenta::query()->with('dispositivo.marca')->whereKey($ids('equipo'))->get()->keyBy('id'),
        ];
        $costos = ['articulo' => CostosProveedor::actuales($ids('articulo')), 'equipo' => Costos::actuales('equipo', $ids('equipo'))];
        // Líneas con un proveedor elegido: su precio y su costo (como al confirmar la venta).
        $conProveedor = StockProveedores::migrada() && $lineas->contains(fn ($l) => ! empty($l['proveedor_id']));
        $costosProveedor = $conProveedor ? CostosProveedor::porProveedor($ids('articulo')) : [];
        $preciosProveedor = $conProveedor ? DB::table('articulo_proveedor')->whereIn('articulo_inventario_id', $ids('articulo'))->whereNotNull('precio_venta')
            ->get()->mapWithKeys(fn ($v) => ["{$v->articulo_inventario_id}:{$v->proveedor_id}" => (string) $v->precio_venta])->all() : [];

        $subtotal = '0.00';
        $costo = null;
        $faltan = [];
        foreach ($lineas as $l) {
            $cantidad = (string) $l['cantidad'];
            $producto = $l['tipo'] === RegistroVentas::LINEA_OTRO ? null : ($productos[$l['tipo']][(int) $l['id']] ?? null);
            if ($producto === null && $l['tipo'] !== RegistroVentas::LINEA_OTRO) {
                return null;
            }
            $proveedor = $l['tipo'] === 'articulo' && ! empty($l['proveedor_id']) ? (int) $l['proveedor_id'] : null;
            $precio = ($proveedor !== null ? ($preciosProveedor["{$producto->id}:{$proveedor}"] ?? null) : null)
                ?? $producto?->getRawOriginal('precio_venta') ?? $l['precio'] ?? null;
            if ($precio === null) {
                return null;
            }
            $subtotal = Dinero::sumar($subtotal, Dinero::multiplicar($cantidad, Dinero::normalizar((string) $precio)));
            $unitario = $producto === null ? null : (($proveedor !== null ? ($costosProveedor[$producto->id][$proveedor]['pesos'] ?? null) : null)
                ?? $costos[$l['tipo']][$producto->id] ?? null);
            if ($unitario === null) {
                $faltan[] = $producto === null ? (string) ($l['descripcion'] ?? 'Otro') : Stock::nombre($producto);
            } else {
                $costo = Dinero::sumar($costo ?? '0.00', Dinero::multiplicar($cantidad, $unitario));
            }
        }
        if (Dinero::comparar($datos['descuento'], $subtotal) > 0) {
            return null;
        }
        $total = Dinero::restar($subtotal, $datos['descuento']);
        $total = Desglose::plan($total, $datos['alicuota_id'] ?? null, $datos['importe_modo'] ?? null)['total'] ?? $total;

        return self::de($total, $costo, $faltan, DatosEconomicos::mostrarCostos($usuario));
    }

    /**
     * Aviso de una venta hecha, con el costo guardado en ella y sin lo devuelto. Null = anulada o devuelta por completo.
     *
     * @return array{estado: string, costo: ?string, margen: ?string, faltan: list<string>}|null
     */
    public static function deVenta(Venta $venta, ?User $usuario): ?array
    {
        $vendidos = $venta->detalles->filter(fn ($d) => (int) $d->cantidad > (int) $d->cantidad_devuelta);
        if ($venta->estado === 'anulada' || $vendidos->isEmpty()) {
            return null;
        }
        $margen = Costos::margenVenta($venta->id);
        $faltan = $vendidos->filter(fn ($d) => $d->getRawOriginal('costo_unitario') === null);

        return self::de($margen['ingreso'], $faltan->count() === $vendidos->count() ? null : $margen['costo'],
            $faltan->pluck('descripcion')->values()->all(), DatosEconomicos::mostrarCostos($usuario));
    }
}
