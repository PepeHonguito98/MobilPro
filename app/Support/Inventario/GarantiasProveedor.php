<?php

namespace App\Support\Inventario;

use App\Models\ArticuloInventario;
use App\Models\GarantiaProveedor;
use App\Models\OrdenRepuesto;
use App\Models\Proveedor;
use App\Models\User;
use App\Models\VentaDevolucionDetalle;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\GarantiasProveedor as Esquema;
use App\Support\Esquema\StockProveedores as StockProveedoresEsquema;
use App\Support\Finanzas\Tesoreria;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * D2: repuestos fallados que se devuelven al proveedor por garantía (decisión del propietario, 21/12/2026).
 *
 * - Desde el inventario: el repuesto sale del stock al apartarlo (movimiento «Devuelto al proveedor por garantía»).
 * - Desde una orden (un repuesto usado) o una devolución de venta: ya no estaba en el stock; solo se aparta.
 * - Se ven en Faltantes hasta que el proveedor responde:
 *   - repone: vuelve al stock (movimiento «Reposición por garantía»);
 *   - nota de crédito: baja la deuda con el proveedor (movimiento de proveedor existente, con su asiento);
 *   - rechaza: queda como pérdida, sin stock ni dinero.
 * Nada se edita ni se borra: cada respuesta es un movimiento nuevo.
 */
final class GarantiasProveedor
{
    /**
     * @param  array{articulo_inventario_id: int, cantidad: int, proveedor_id?: ?int, motivo: string}  $datos
     */
    public static function desdeInventario(array $datos, User $usuario): GarantiaProveedor
    {
        Esquema::exigir();

        return DB::transaction(function () use ($datos, $usuario) {
            $articulo = ArticuloInventario::query()->findOrFail($datos['articulo_inventario_id']);
            $g = self::crear($articulo, (int) $datos['cantidad'], $datos['proveedor_id'] ?? null, 'inventario', $datos['motivo'], $usuario);
            Stock::mover($articulo, -$g->cantidad, 'garantia_proveedor', $g, $usuario, "Garantía al proveedor: {$g->motivo}", 'cantidad');

            return $g;
        });
    }

    /**
     * Un repuesto del inventario usado en una orden falló y se dio de baja (TallerOrden::bajaRepuesto): se devuelve al
     * proveedor. Ya había salido del stock con la orden, así que no mueve stock.
     */
    public static function desdeOrden(OrdenRepuesto $repuesto, string $motivo, User $usuario): GarantiaProveedor
    {
        Esquema::exigir();
        if ($repuesto->articulo_inventario_id === null || $repuesto->estado !== 'baja') {
            throw ValidationException::withMessages(['motivo' => 'Solo un repuesto del inventario dado de baja en la orden se devuelve al proveedor.']);
        }

        return self::crear($repuesto->articulo, (int) $repuesto->cantidad, $repuesto->proveedor_id, 'orden', $motivo, $usuario, ['orden_id' => $repuesto->orden_id]);
    }

    /** Un producto devuelto en una venta no vuelve al stock: va al proveedor por garantía. Lo llama Devoluciones. */
    public static function desdeVenta(VentaDevolucionDetalle $item, ArticuloInventario $articulo, string $motivo, User $usuario): GarantiaProveedor
    {
        Esquema::exigir();

        return self::crear($articulo, (int) $item->cantidad, null, 'venta', $motivo, $usuario, ['venta_devolucion_detalle_id' => $item->id]);
    }

    /**
     * Respuesta del proveedor.
     *
     * @param  array{resultado: string, resolucion?: ?string, importe?: ?string}  $datos
     */
    public static function resolver(GarantiaProveedor $garantia, array $datos, User $usuario): void
    {
        Esquema::exigir();
        DB::transaction(function () use ($garantia, $datos, $usuario) {
            $g = GarantiaProveedor::query()->lockForUpdate()->findOrFail($garantia->id);
            if ($g->estado !== 'apartado') {
                throw ValidationException::withMessages(['resultado' => 'Esta garantía ya tiene respuesta del proveedor.']);
            }
            $resolucion = trim((string) ($datos['resolucion'] ?? ''));
            $movimiento = null;
            switch ($datos['resultado']) {
                case 'repuesto':
                    Stock::mover($g->articulo, $g->cantidad, 'reposicion_garantia', $g, $usuario, 'Reposición por garantía del proveedor',
                        'resultado', $g->proveedor_id !== null && StockProveedoresEsquema::migrada() ? $g->proveedor_id : Stock::AUTOMATICO);
                    break;
                case 'nota_credito':
                    if (! $usuario->can('compras.registrar')) {
                        throw ValidationException::withMessages(['resultado' => 'La nota de crédito la carga quien registra compras.']);
                    }
                    $proveedor = $g->proveedor_id !== null ? Proveedor::query()->find($g->proveedor_id) : null;
                    if ($proveedor === null) {
                        throw ValidationException::withMessages(['resultado' => 'Para una nota de crédito, la garantía tiene que tener el proveedor.']);
                    }
                    $importe = Dinero::desdeEntrada((string) ($datos['importe'] ?? ''));
                    if ($importe === null || ! Dinero::esPositivo($importe)) {
                        throw ValidationException::withMessages(['importe' => 'Indicá el importe de la nota de crédito.']);
                    }
                    $movimiento = Tesoreria::movimientoProveedor($proveedor, ['tipo' => 'nota_credito', 'importe' => $importe,
                        'descripcion' => "Garantía: {$g->cantidad} × ".Stock::nombre($g->articulo)], $usuario);
                    break;
                case 'rechazado':
                    if (mb_strlen($resolucion) < 3) {
                        throw ValidationException::withMessages(['resolucion' => 'Contá por qué la rechazó.']);
                    }
                    break;
                default:
                    throw ValidationException::withMessages(['resultado' => 'Elegí qué respondió el proveedor.']);
            }
            $g->update(['estado' => $datos['resultado'], 'resolucion' => $resolucion !== '' ? mb_substr($resolucion, 0, 300) : null,
                'proveedor_movimiento_id' => $movimiento?->id, 'resuelto_por' => $usuario->id, 'resuelto_at' => now()]);
            RegistroActividad::registrar('inventario', 'garantia_proveedor_resuelta', 'info',
                'Garantía con proveedor: '.GarantiaProveedor::ESTADOS[$g->estado]." · {$g->cantidad} × ".Stock::nombre($g->articulo), ['usuario' => $usuario]);
        });
    }

    /**
     * Para Faltantes: las abiertas y las últimas resueltas.
     *
     * @return array{abiertas: list<array<string, mixed>>, resueltas: list<array<string, mixed>>}
     */
    public static function paraMostrar(): array
    {
        if (! Esquema::migrada()) {
            return ['abiertas' => [], 'resueltas' => []];
        }
        $consulta = fn () => GarantiaProveedor::query()->with(['articulo', 'proveedor:id,nombre', 'orden:id,numero']);

        return [
            'abiertas' => $consulta()->where('estado', 'apartado')->orderBy('id')->get()->map(self::fila(...))->values()->all(),
            'resueltas' => $consulta()->where('estado', '!=', 'apartado')->orderByDesc('resuelto_at')->limit(20)->get()->map(self::fila(...))->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    private static function fila(GarantiaProveedor $g): array
    {
        $fecha = fn ($f) => $f?->copy()->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y');

        return [
            'id' => $g->id,
            'articulo' => $g->articulo ? Stock::nombre($g->articulo) : 'Artículo',
            'cantidad' => $g->cantidad,
            'proveedor' => $g->proveedor ? ['id' => $g->proveedor->id, 'nombre' => $g->proveedor->nombre] : null,
            'origen' => GarantiaProveedor::ORIGENES[$g->origen] ?? $g->origen,
            'orden' => $g->orden ? ['id' => $g->orden->id, 'numero' => $g->orden->numero] : null,
            'motivo' => $g->motivo,
            'estado' => $g->estado,
            'estado_texto' => GarantiaProveedor::ESTADOS[$g->estado] ?? $g->estado,
            'resolucion' => $g->resolucion,
            'fecha' => $fecha($g->created_at),
            'resuelta_el' => $fecha($g->resuelto_at),
        ];
    }

    /** @param  array<string, mixed>  $extra */
    private static function crear(ArticuloInventario $articulo, int $cantidad, ?int $proveedorId, string $origen, string $motivo, User $usuario, array $extra = []): GarantiaProveedor
    {
        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 3) {
            throw ValidationException::withMessages(['motivo' => 'Contá qué falla tiene.']);
        }
        if ($cantidad < 1) {
            throw ValidationException::withMessages(['cantidad' => 'Indicá cuántos.']);
        }
        $proveedorId ??= $articulo->proveedores()->wherePivot('preferido', true)->value('proveedores.id');
        $g = GarantiaProveedor::create([
            'articulo_inventario_id' => $articulo->id, 'cantidad' => $cantidad, 'proveedor_id' => $proveedorId, 'origen' => $origen,
            'motivo' => mb_substr($motivo, 0, 300), 'estado' => 'apartado', 'user_id' => $usuario->id,
        ] + $extra);
        RegistroActividad::registrar('inventario', 'garantia_proveedor', 'info',
            "Para devolver al proveedor por garantía: {$cantidad} × ".Stock::nombre($articulo)." ({$g->motivo})", ['usuario' => $usuario]);

        return $g;
    }
}
