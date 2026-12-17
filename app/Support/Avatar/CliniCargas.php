<?php

namespace App\Support\Avatar;

use App\Models\AvatarIntervencion;
use App\Models\CliniCarga;
use App\Support\Clini\Cargas;
use App\Support\Demo\Entorno;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * MODO AVATAR sobre las cargas de Clini. Para corregir una confirmada se revierte lo que movió y vuelve a ser un borrador
 * editable; eliminar revierte lo mismo y borra la carga con su PDF. Los movimientos de stock y de proveedores no se borran.
 */
final class CliniCargas
{
    public const MODULO = 'clini_carga';

    public static function reabrir(CliniCarga $carga, Intervencion $i): void
    {
        DB::transaction(function () use ($carga, $i) {
            $c = CliniCarga::query()->lockForUpdate()->findOrFail($carga->id);
            $antes = self::describir($c);
            if ($c->estado === 'borrador') {
                throw ValidationException::withMessages(['motivo' => 'Esta carga todavía es un borrador: se corrige directamente.']);
            }
            if ($c->estado === 'confirmada') {
                Cargas::revertir($c, $i->motivo, $i->usuario);
            }
            CliniCarga::query()->whereKey($c->id)->update(['estado' => 'borrador', 'destino' => null, 'compra_id' => null, 'confirmada_por' => null, 'confirmada_at' => null,
                'revertida_por' => null, 'revertida_at' => null, 'motivo_reversion' => null]);
            self::registrar('clini_reabrir', $c, $antes, 'Vuelve a ser un borrador', $i);
        });
    }

    public static function eliminar(CliniCarga $carga, Intervencion $i): void
    {
        $ruta = DB::transaction(function () use ($carga, $i) {
            $c = CliniCarga::query()->lockForUpdate()->findOrFail($carga->id);
            $antes = self::describir($c);
            if ($c->estado === 'confirmada') {
                Cargas::revertir($c, $i->motivo, $i->usuario);
            }
            $c->delete(); // los renglones, en cascada
            self::registrar('clini_eliminar', $c, $antes, 'Eliminada', $i);

            return $c->archivo_ruta;
        });
        if ($ruta !== null) {
            Storage::disk('local')->delete($ruta);
        }
    }

    private static function describir(CliniCarga $c): string
    {
        return CliniCarga::ESTADOS[$c->estado].($c->destino !== null ? ' · '.CliniCarga::DESTINOS[$c->destino] : '')
            ." · {$c->renglones()->count()} renglones, ".(int) $c->renglones()->sum('cantidad').' unidades';
    }

    private static function registrar(string $operacion, CliniCarga $c, string $antes, string $nuevo, Intervencion $i): void
    {
        AvatarIntervencion::create([
            'lote' => $i->lote, 'user_id' => $i->usuario->id, 'usuario' => $i->usuario->name, 'entorno' => Entorno::actual(), 'modulo' => self::MODULO,
            'modulo_id' => $c->id, 'referencia' => "Carga de Clini {$c->id}", 'operacion' => $operacion, 'entidad' => self::MODULO,
            'registro_id' => $c->id, 'campo' => 'Carga de stock', 'anterior' => ['texto' => $antes], 'nuevo' => ['texto' => $nuevo],
            'motivo' => $i->motivo, 'recupera_id' => $i->recuperaId, 'created_at' => now(),
        ]);
    }
}
