<?php

namespace App\Support\Avatar;

use App\Models\AvatarIntervencion;
use App\Models\Proveedor;
use App\Support\Demo\Entorno;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * MODO AVATAR sobre los proveedores: eliminar uno. Se borran sus vínculos con artículos (precio en su moneda) y sus
 * gastos; los repuestos de órdenes y los gastos recurrentes que lo nombraban quedan sin proveedor. Si tiene cuenta
 * corriente o gastos pagados (dinero), no se borra: esos registros no se editan (ver CLAUDE.md).
 */
final class Proveedores
{
    public const MODULO = 'proveedor';

    /** @return int vínculos con artículos que se borraron */
    public static function eliminar(Proveedor $proveedor, Intervencion $i): int
    {
        return DB::transaction(function () use ($proveedor, $i) {
            $p = Proveedor::query()->lockForUpdate()->findOrFail($proveedor->id);
            $dinero = collect(['proveedor_movimientos' => 'movimientos de cuenta corriente', 'gastos' => 'gastos registrados', 'pedidos_importador' => 'pedidos a importadores'])
                ->filter(fn ($_, $tabla) => Schema::hasTable($tabla) && DB::table($tabla)->where('proveedor_id', $p->id)->exists());
            if ($dinero->isNotEmpty()) {
                throw ValidationException::withMessages(['motivo' => "{$p->nombre} tiene {$dinero->implode(' y ')}: no se puede eliminar (desactivalo)."]);
            }

            $vinculos = DB::table('articulo_proveedor')->where('proveedor_id', $p->id)->count();
            DB::table('articulo_proveedor')->where('proveedor_id', $p->id)->delete();
            foreach (['orden_repuestos', 'gastos_recurrentes', 'clini_cargas'] as $tabla) {
                if (Schema::hasTable($tabla) && Schema::hasColumn($tabla, 'proveedor_id')) {
                    DB::table($tabla)->where('proveedor_id', $p->id)->update(['proveedor_id' => null]);
                }
            }
            if (Schema::hasTable('proveedor_gastos')) {
                DB::table('proveedor_gastos')->where('proveedor_id', $p->id)->delete();
            }
            DB::table('proveedores')->where('id', $p->id)->delete();

            AvatarIntervencion::create([
                'lote' => $i->lote, 'user_id' => $i->usuario->id, 'usuario' => $i->usuario->name, 'entorno' => Entorno::actual(), 'modulo' => self::MODULO,
                'modulo_id' => $p->id, 'referencia' => Str::limit("Proveedor {$p->nombre}", 30, ''), 'operacion' => 'proveedor_eliminar', 'entidad' => self::MODULO,
                'registro_id' => $p->id, 'campo' => Str::limit("Proveedor {$p->nombre}", 190, ''),
                'anterior' => ['texto' => $p->nombre.($p->activo ? '' : ' (inactivo)').($p->moneda ? " · {$p->moneda}" : '')],
                'nuevo' => ['texto' => 'Eliminado'.($vinculos > 0 ? " con {$vinculos} vínculos con artículos" : '')],
                'motivo' => $i->motivo, 'recupera_id' => $i->recuperaId, 'created_at' => now(),
            ]);

            return $vinculos;
        });
    }
}
