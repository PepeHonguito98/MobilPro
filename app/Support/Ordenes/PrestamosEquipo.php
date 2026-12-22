<?php

namespace App\Support\Ordenes;

use App\Models\EquipoVenta;
use App\Models\OrdenReparacion;
use App\Models\PrestamoEquipo;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Esquema\PrestamosEquipo as Esquema;
use App\Support\Inventario\Stock;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * O3: préstamo de un equipo de «Equipos en venta» al cliente mientras se repara el suyo (decisión del propietario,
 * 21/12/2026): sin depósito; sale del stock al prestarlo (queda «prestado», no se vende) y vuelve al devolverlo. La orden
 * no se entrega hasta registrar la devolución.
 */
final class PrestamosEquipo
{
    public static function prestar(OrdenReparacion $orden, int $equipoId, ?string $nota, User $usuario): PrestamoEquipo
    {
        Esquema::exigir();

        return DB::transaction(function () use ($orden, $equipoId, $nota, $usuario) {
            $orden = OrdenReparacion::query()->lockForUpdate()->findOrFail($orden->id);
            if (in_array($orden->estado, ['entregado', 'cancelado'], true)) {
                throw ValidationException::withMessages(['equipo_venta_id' => 'La orden ya está cerrada: no se presta un equipo.']);
            }
            if (self::abierto($orden) !== null) {
                throw ValidationException::withMessages(['equipo_venta_id' => 'Esta orden ya tiene un equipo prestado.']);
            }
            $equipo = EquipoVenta::query()->findOrFail($equipoId);
            $p = PrestamoEquipo::create(['orden_id' => $orden->id, 'equipo_venta_id' => $equipo->id, 'estado' => 'prestado',
                'nota' => ($n = trim((string) $nota)) !== '' ? mb_substr($n, 0, 300) : null, 'user_id' => $usuario->id]);
            // Sin stock, Stock::mover lo rechaza (no se presta lo que no está).
            Stock::mover($equipo, -1, 'prestamo_equipo', $p, $usuario, "Prestado al cliente de la orden {$orden->numero}", 'equipo_venta_id');
            RegistroActividad::registrar('ordenes', 'equipo_prestado', 'info',
                "Orden {$orden->numero}: se prestó «".self::nombre($equipo).'»', ['usuario' => $usuario, 'sujeto' => $orden]);

            return $p;
        });
    }

    public static function devolver(PrestamoEquipo $prestamo, ?string $nota, User $usuario): void
    {
        Esquema::exigir();
        DB::transaction(function () use ($prestamo, $nota, $usuario) {
            $p = PrestamoEquipo::query()->with(['equipo', 'orden'])->lockForUpdate()->findOrFail($prestamo->id);
            if ($p->estado !== 'prestado') {
                throw ValidationException::withMessages(['nota_devolucion' => 'Este préstamo ya se devolvió.']);
            }
            Stock::mover($p->equipo, 1, 'devolucion_prestamo', $p, $usuario, "Devuelto del préstamo (orden {$p->orden->numero})", 'nota_devolucion',
                deshace: Stock::originales($p->equipo, $p, ['prestamo_equipo']));
            $p->update(['estado' => 'devuelto', 'devuelto_at' => now(), 'devuelto_por' => $usuario->id,
                'nota_devolucion' => ($n = trim((string) $nota)) !== '' ? mb_substr($n, 0, 300) : null]);
            RegistroActividad::registrar('ordenes', 'equipo_prestado_devuelto', 'info',
                "Orden {$p->orden->numero}: devolvió «".self::nombre($p->equipo).'»', ['usuario' => $usuario, 'sujeto' => $p->orden]);
        });
    }

    /** Préstamo sin devolver de la orden (null si no tiene o la base no tiene préstamos). */
    public static function abierto(OrdenReparacion $orden): ?PrestamoEquipo
    {
        return Esquema::migrada() ? PrestamoEquipo::query()->where('orden_id', $orden->id)->where('estado', 'prestado')->first() : null;
    }

    /** Para la entrega: no se entrega con un equipo prestado sin devolver. */
    public static function exigirDevuelto(OrdenReparacion $orden): void
    {
        if (($p = self::abierto($orden)) !== null) {
            throw ValidationException::withMessages(['retirado_por' => 'El cliente tiene un equipo prestado («'.self::nombre($p->equipo).'»): registrá primero que lo devolvió.']);
        }
    }

    /**
     * Para la ficha de la orden.
     *
     * @return list<array{id: int, equipo: string, equipo_id: int, estado: string, nota: ?string, nota_devolucion: ?string, prestado: ?string, devuelto: ?string}>
     */
    public static function deOrden(OrdenReparacion $orden): array
    {
        if (! Esquema::migrada()) {
            return [];
        }
        $fecha = fn ($f) => $f?->copy()->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i');

        return PrestamoEquipo::query()->with('equipo')->where('orden_id', $orden->id)->orderByDesc('id')->get()
            ->map(fn (PrestamoEquipo $p) => [
                'id' => $p->id, 'equipo' => self::nombre($p->equipo), 'equipo_id' => $p->equipo_venta_id, 'estado' => $p->estado,
                'nota' => $p->nota, 'nota_devolucion' => $p->nota_devolucion, 'prestado' => $fecha($p->created_at), 'devuelto' => $fecha($p->devuelto_at),
            ])->all();
    }

    /**
     * Equipos en venta prestados ahora, por id de equipo (para el listado de Equipos).
     *
     * @return array<int, array{orden_id: int, orden: string, desde: ?string}>
     */
    public static function prestadosPorEquipo(): array
    {
        if (! Esquema::migrada()) {
            return [];
        }

        return PrestamoEquipo::query()->with('orden:id,numero')->where('estado', 'prestado')->get()
            ->mapWithKeys(fn (PrestamoEquipo $p) => [$p->equipo_venta_id => ['orden_id' => $p->orden_id, 'orden' => (string) $p->orden?->numero,
                'desde' => $p->created_at?->copy()->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y')]])->all();
    }

    private static function nombre(?EquipoVenta $equipo): string
    {
        return $equipo !== null ? Stock::nombre($equipo) : 'Equipo';
    }
}
