<?php

namespace App\Support\Clientes;

use App\Models\Cliente;
use App\Models\ClienteContacto;
use Illuminate\Support\Facades\DB;

/**
 * Alta, edición y baja de contactos manteniendo la regla del contacto principal:
 * si el cliente tiene contactos, exactamente uno es el principal. Al elegir otro,
 * el anterior deja de serlo automáticamente (en la misma transacción).
 */
final class Contactos
{
    /** Crea o actualiza un contacto. */
    public static function guardar(Cliente $cliente, array $datos, ?ClienteContacto $contacto = null): ClienteContacto
    {
        return DB::transaction(function () use ($cliente, $datos, $contacto) {
            Cliente::query()->whereKey($cliente->id)->lockForUpdate()->first(['id']);
            $quiereSerPrincipal = (bool) ($datos['principal'] ?? false);
            $manual = self::manual($datos);
            unset($datos['principal'], $datos['numero_manual']);

            $contacto ??= new ClienteContacto(['principal' => false]);
            $contacto->fill($datos);
            $contacto->numeroManual = $manual;
            if ($manual === null && $contacto->exists && $contacto->normalizacion === 'manual') {
                $contacto->normalizacion = null; // se quitó la corrección manual: se recalcula
            }
            $contacto->cliente_id = $cliente->id;
            $contacto->save();

            $hayOtroPrincipal = ClienteContacto::where('cliente_id', $cliente->id)->where('principal', true)->whereKeyNot($contacto->id)->exists();
            if ($quiereSerPrincipal || ! $hayOtroPrincipal) {
                self::marcarPrincipal($cliente, $contacto);
            } elseif ($contacto->principal) {
                // Se le quitó "principal" y hay otro principal: no puede quedar con dos.
                $contacto->update(['principal' => false]);
            }

            return $contacto->refresh();
        });
    }

    /** Marca un contacto como principal y desmarca el anterior. */
    public static function marcarPrincipal(Cliente $cliente, ClienteContacto $contacto): void
    {
        DB::transaction(function () use ($cliente, $contacto) {
            // Primero se desmarca el anterior (el índice único no admite dos principales a la vez).
            ClienteContacto::where('cliente_id', $cliente->id)->whereKeyNot($contacto->id)->where('principal', true)->update(['principal' => false]);
            ClienteContacto::whereKey($contacto->id)->update(['principal' => true]);
        });
    }

    /** Elimina un contacto. Si era el principal, pasa a serlo el más antiguo que quede. */
    public static function eliminar(Cliente $cliente, ClienteContacto $contacto): void
    {
        DB::transaction(function () use ($cliente, $contacto) {
            Cliente::query()->whereKey($cliente->id)->lockForUpdate()->first(['id']);
            $eraPrincipal = $contacto->principal;
            $contacto->delete();
            if ($eraPrincipal && ($siguiente = ClienteContacto::where('cliente_id', $cliente->id)->orderBy('id')->first())) {
                self::marcarPrincipal($cliente, $siguiente);
            }
        });
    }

    /**
     * Contactos iniciales del alta: se respeta el elegido como principal
     * (si se marcaron varios, el primero; si ninguno, el primero de la lista).
     */
    public static function crearIniciales(Cliente $cliente, array $contactos): void
    {
        $principal = collect($contactos)->search(fn ($c) => ! empty($c['principal']));
        foreach (array_values($contactos) as $i => $c) {
            $contacto = new ClienteContacto(['principal' => $i === ($principal === false ? 0 : $principal)] + collect($c)->except(['principal', 'numero_manual'])->all());
            $contacto->numeroManual = self::manual($c);
            $contacto->cliente_id = $cliente->id;
            $contacto->save();
        }
    }

    /** Un contacto para mostrar (con sus acciones directas). */
    public static function paraMostrar(ClienteContacto $c): array
    {
        return [
            'id' => $c->id,
            'tipo' => $c->tipo,
            'tipo_texto' => ClienteContacto::TIPOS[$c->tipo] ?? $c->tipo,
            'valor' => $c->valor,
            'etiqueta' => $c->etiqueta,
            'principal' => $c->principal,
            'observaciones' => $c->observaciones,
            'acciones' => $c->acciones(),
            'aviso' => $c->aviso(),
            'normalizado' => ($n = $c->normalizacion())['normalizado'],
            'normalizacion' => $n['estado'],
            'normalizacion_texto' => $n['estado'] ? (Telefonos::ESTADOS[$n['estado']] ?? $n['estado']) : null,
        ];
    }

    private static function manual(array $datos): ?string
    {
        $v = trim((string) ($datos['numero_manual'] ?? ''));

        return $v === '' ? null : $v;
    }
}
