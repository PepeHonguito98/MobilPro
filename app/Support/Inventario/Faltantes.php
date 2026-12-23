<?php

namespace App\Support\Inventario;

use App\Models\ArticuloInventario;
use App\Models\Faltante;
use App\Models\OrdenReparacion;
use App\Models\Proveedor;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Telefonos;
use App\Support\Esquema\MejorasOrdenes;
use App\Support\Esquema\ProveedorFicha;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Faltantes: lo que hay que pedirle a cada proveedor.
 *
 * - Entran a mano, desde una orden en pausa por un repuesto y como sugerencia (artículos con stock mínimo cargado que
 *   llegaron a él). Van al proveedor elegido del artículo (articulo_proveedor.preferido) y se pueden pasar a otro.
 * - Es solo una lista: pedir o recibir NO mueve stock, caja ni deuda. Eso sigue en la compra al proveedor.
 */
final class Faltantes
{
    /** Cuántos cerrados (recibidos o descartados) se muestran. */
    private const CERRADOS = 50;

    /**
     * @param  array{articulo_inventario_id?: ?int, descripcion?: ?string, cantidad?: ?int, proveedor_id?: ?int, nota?: ?string, orden_id?: ?int}  $datos
     */
    public static function agregar(array $datos, User $usuario): Faltante
    {
        MejorasOrdenes::exigir();
        $articulo = ! empty($datos['articulo_inventario_id']) ? ArticuloInventario::query()->findOrFail($datos['articulo_inventario_id']) : null;
        $descripcion = trim((string) ($datos['descripcion'] ?? ''));
        if ($articulo !== null) {
            $descripcion = Stock::nombre($articulo);
        }
        if (mb_strlen($descripcion) < 2) {
            throw ValidationException::withMessages(['descripcion' => 'Elegí un artículo o escribí qué falta.']);
        }

        $faltante = Faltante::create([
            'articulo_inventario_id' => $articulo?->id,
            'descripcion' => mb_substr($descripcion, 0, 200),
            'cantidad' => max(1, (int) ($datos['cantidad'] ?? 1)),
            'proveedor_id' => ! empty($datos['proveedor_id']) ? (int) $datos['proveedor_id'] : ($articulo ? self::favorito($articulo) : null),
            'orden_id' => $datos['orden_id'] ?? null,
            'nota' => trim((string) ($datos['nota'] ?? '')) !== '' ? mb_substr(trim((string) $datos['nota']), 0, 500) : null,
            'estado' => 'pendiente',
            'user_id' => $usuario->id,
        ]);
        RegistroActividad::registrar('inventario', 'faltante', 'info', "Faltante anotado: {$faltante->cantidad} × {$faltante->descripcion}", ['usuario' => $usuario]);

        return $faltante;
    }

    /**
     * Repuesto que falta en una orden en pausa: queda en la lista y se devuelve su nombre.
     *
     * @param  array{material?: ?string, cantidad?: ?int, articulo_inventario_id?: ?int}  $datos
     */
    public static function desdeOrden(OrdenReparacion $orden, array $datos, ?string $nota, User $usuario): string
    {
        return self::agregar(['descripcion' => $datos['material'] ?? null, 'cantidad' => $datos['cantidad'] ?? 1,
            'articulo_inventario_id' => $datos['articulo_inventario_id'] ?? null, 'orden_id' => $orden->id, 'nota' => $nota], $usuario)->descripcion;
    }

    /** @param  array{cantidad?: int, proveedor_id?: ?int, nota?: ?string}  $datos */
    public static function editar(Faltante $faltante, array $datos): void
    {
        $faltante->update(collect($datos)->only(['cantidad', 'proveedor_id', 'nota'])->all());
    }

    /**
     * Pasa varios juntos a otro estado. Volver a «Para pedir» borra las marcas anteriores.
     *
     * @param  list<int>  $ids
     */
    public static function marcar(array $ids, string $estado, User $usuario): int
    {
        MejorasOrdenes::exigir();
        if (! array_key_exists($estado, Faltante::ESTADOS)) {
            throw ValidationException::withMessages(['estado' => 'Estado no válido.']);
        }

        return DB::transaction(function () use ($ids, $estado, $usuario) {
            $filas = Faltante::query()->whereIn('id', $ids)->where('estado', '!=', $estado)->orderBy('id')->lockForUpdate()->get();
            foreach ($filas as $f) {
                $f->update(['estado' => $estado] + match ($estado) {
                    'pendiente' => ['pedido_at' => null, 'pedido_por' => null, 'cerrado_at' => null, 'cerrado_por' => null],
                    'pedido' => ['pedido_at' => now(), 'pedido_por' => $usuario->id, 'cerrado_at' => null, 'cerrado_por' => null],
                    default => ['cerrado_at' => now(), 'cerrado_por' => $usuario->id],
                });
            }
            if ($filas->isNotEmpty()) {
                RegistroActividad::registrar('inventario', 'faltante', 'info', 'Faltantes: '.Faltante::ESTADOS[$estado].' ('.$filas->count().')', [
                    'usuario' => $usuario, 'descripcion' => mb_substr($filas->map(fn (Faltante $f) => "{$f->cantidad} × {$f->descripcion}")->implode(', '), 0, 1000),
                ]);
            }

            return $filas->count();
        });
    }

    /** Anotado por error. No tiene stock ni dinero detrás: se borra y queda en la actividad. */
    public static function eliminar(Faltante $faltante, User $usuario): void
    {
        $faltante->delete();
        RegistroActividad::registrar('inventario', 'faltante', 'info', "Faltante eliminado: {$faltante->cantidad} × {$faltante->descripcion}", ['usuario' => $usuario]);
    }

    /**
     * @return array{abiertos: list<array<string, mixed>>, cerrados: list<array<string, mixed>>, sugeridos: list<array<string, mixed>>,
     *     proveedores: list<array{id: int, nombre: string}>}
     */
    public static function paraMostrar(): array
    {
        $filas = fn () => Faltante::query()->with(['proveedor:id,nombre', 'orden:id,numero', 'usuario:id,name', 'articulo:id,stock']);
        $abiertos = $filas()->whereIn('estado', Faltante::ABIERTOS)->orderBy('id')->get();

        return [
            'abiertos' => $abiertos->map(fn (Faltante $f) => self::fila($f))->all(),
            'cerrados' => $filas()->whereNotIn('estado', Faltante::ABIERTOS)->orderByDesc('cerrado_at')->orderByDesc('id')->limit(self::CERRADOS)->get()
                ->map(fn (Faltante $f) => self::fila($f))->all(),
            'sugeridos' => self::sugeridos($abiertos->pluck('articulo_inventario_id')->filter()),
            // Con el WhatsApp de cada uno (su contacto de WhatsApp o un celular), para mandarle el pedido directo.
            'proveedores' => Proveedor::query()->where('activo', true)->orderBy('nombre')
                ->when(ProveedorFicha::migrada(), fn ($q) => $q->with('contactos'))->get(['id', 'nombre'])
                ->map(fn (Proveedor $p) => ['id' => $p->id, 'nombre' => $p->nombre,
                    'whatsapp' => ProveedorFicha::migrada() ? Telefonos::whatsappDeContactos($p->contactos) : null])->all(),
        ];
    }

    /**
     * Artículos activos que llegaron a su stock mínimo y todavía no están en la lista.
     *
     * @param  Collection<int, int>  $anotados
     * @return list<array<string, mixed>>
     */
    private static function sugeridos(Collection $anotados): array
    {
        return ArticuloInventario::query()->where('activo', true)->where('stock_minimo', '>', 0)->whereColumn('stock', '<=', 'stock_minimo')
            ->whereNotIn('id', $anotados->all())->orderBy('stock')->orderBy('id')
            ->with(['marcaCatalogo', 'dispositivos.marca', 'dispositivos.codigos', 'proveedores'])->get()
            ->map(function (ArticuloInventario $a) {
                $p = $a->proveedores->first(fn ($p) => (bool) $p->pivot->preferido);

                return ['articulo_id' => $a->id, 'descripcion' => Stock::nombre($a), 'stock' => $a->stock, 'stock_minimo' => $a->stock_minimo,
                    'en_camino' => $a->en_camino, 'cantidad' => max(1, $a->stock_minimo - $a->stock - $a->en_camino), 'proveedor_id' => $p?->id, 'proveedor' => $p?->nombre];
            })->all();
    }

    private static function favorito(ArticuloInventario $articulo): ?int
    {
        return $articulo->proveedores()->wherePivot('preferido', true)->value('proveedores.id');
    }

    /** @return array<string, mixed> */
    private static function fila(Faltante $f): array
    {
        $fecha = fn ($f) => $f?->copy()->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y');

        return [
            'id' => $f->id, 'articulo_id' => $f->articulo_inventario_id, 'descripcion' => $f->descripcion, 'cantidad' => $f->cantidad, 'nota' => $f->nota,
            'estado' => $f->estado, 'estado_texto' => Faltante::ESTADOS[$f->estado] ?? $f->estado,
            'proveedor_id' => $f->proveedor_id, 'proveedor' => $f->proveedor?->nombre,
            'orden' => $f->orden ? ['id' => $f->orden->id, 'numero' => $f->orden->numero] : null,
            'stock' => $f->articulo?->stock, 'usuario' => $f->usuario?->name,
            'fecha' => $fecha($f->created_at), 'pedido' => $fecha($f->pedido_at), 'cerrado' => $fecha($f->cerrado_at),
        ];
    }
}
