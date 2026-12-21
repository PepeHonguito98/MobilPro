<?php

namespace App\Support\Proveedores;

use App\Models\Proveedor;
use App\Models\ProveedorContacto;
use App\Support\Actividad\RegistroActividad;
use App\Support\Esquema\ProveedorFicha;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Contactos de un proveedor, con la misma regla que los del cliente: si tiene contactos, exactamente uno es el principal.
 * Son datos de la ficha (no movimientos): se editan y se borran, y cada cambio queda en la actividad.
 */
final class ContactosProveedor
{
    public static function guardar(Proveedor $proveedor, array $datos, ?ProveedorContacto $contacto = null): ProveedorContacto
    {
        ProveedorFicha::migrada() ?: throw ValidationException::withMessages(['valor' => 'Esta base todavía no tiene la ficha del proveedor.']);

        return DB::transaction(function () use ($proveedor, $datos, $contacto) {
            Proveedor::query()->whereKey($proveedor->id)->lockForUpdate()->first(['id']);
            $quiereSerPrincipal = (bool) ($datos['principal'] ?? false);
            $manual = trim((string) ($datos['numero_manual'] ?? '')) ?: null;
            unset($datos['principal'], $datos['numero_manual']);

            $nuevo = $contacto === null;
            $contacto ??= new ProveedorContacto(['principal' => false]);
            $contacto->fill($datos);
            $contacto->numeroManual = $manual;
            if ($manual === null && $contacto->exists && $contacto->normalizacion === 'manual') {
                $contacto->normalizacion = null;
            }
            $contacto->proveedor_id = $proveedor->id;
            $contacto->save();

            $hayOtroPrincipal = ProveedorContacto::query()->where('proveedor_id', $proveedor->id)->where('principal', true)->whereKeyNot($contacto->id)->exists();
            if ($quiereSerPrincipal || ! $hayOtroPrincipal) {
                self::marcarPrincipal($proveedor, $contacto);
            } elseif ($contacto->principal) {
                $contacto->update(['principal' => false]);
            }
            RegistroActividad::registrar('proveedores', $nuevo ? 'contacto_agregado' : 'contacto_editado', 'info',
                ($nuevo ? 'Contacto agregado' : 'Contacto editado')." a {$proveedor->nombre}: ".(ProveedorContacto::TIPOS[$contacto->tipo] ?? $contacto->tipo)." {$contacto->valor}",
                ['sujeto' => $proveedor]);

            return $contacto->refresh();
        });
    }

    public static function marcarPrincipal(Proveedor $proveedor, ProveedorContacto $contacto): void
    {
        DB::transaction(function () use ($proveedor, $contacto) {
            ProveedorContacto::query()->where('proveedor_id', $proveedor->id)->whereKeyNot($contacto->id)->where('principal', true)->update(['principal' => false]);
            ProveedorContacto::query()->whereKey($contacto->id)->update(['principal' => true]);
        });
    }

    /** Elimina un contacto; si era el principal, pasa a serlo el más antiguo que quede. */
    public static function eliminar(Proveedor $proveedor, ProveedorContacto $contacto): void
    {
        DB::transaction(function () use ($proveedor, $contacto) {
            Proveedor::query()->whereKey($proveedor->id)->lockForUpdate()->first(['id']);
            $eraPrincipal = $contacto->principal;
            $texto = (ProveedorContacto::TIPOS[$contacto->tipo] ?? $contacto->tipo)." {$contacto->valor}";
            $contacto->delete();
            if ($eraPrincipal && ($siguiente = ProveedorContacto::query()->where('proveedor_id', $proveedor->id)->orderBy('id')->first())) {
                self::marcarPrincipal($proveedor, $siguiente);
            }
            RegistroActividad::registrar('proveedores', 'contacto_eliminado', 'info', "Contacto eliminado de {$proveedor->nombre}: {$texto}", ['sujeto' => $proveedor]);
        });
    }
}
