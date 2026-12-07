<?php

namespace App\Support\Clientes;

use App\Models\Cliente;
use App\Models\ClienteCategoriaCambio;
use App\Models\User;
use App\Support\Esquema\Correcciones;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Clasificación minorista / mayorista del cliente (correcciones funcionales).
 *
 * Vive en la ficha del cliente: se elige al crearlo y se aplica sola a cada orden nueva
 * (RegistroOrden). La orden guarda la suya (categoria_cliente) como dato histórico, así que
 * cambiar la ficha después no altera órdenes, números ni precios ya registrados.
 *
 * Cada alta y cada cambio queda en cliente_categoria_cambios (quién, cuándo, de qué a qué y
 * por qué). Cambiarla exige la capacidad «clientes.editar» (la controla la ruta).
 */
final class CategoriaCliente
{
    /** Registra la clasificación elegida en el alta. */
    public static function inicial(Cliente $cliente, User $usuario): void
    {
        if (Correcciones::migrada($cliente->getConnectionName())) {
            ClienteCategoriaCambio::create(['cliente_id' => $cliente->id, 'anterior' => null, 'nueva' => $cliente->categoria ?: 'minorista',
                'user_id' => $usuario->id, 'motivo' => 'Alta del cliente', 'created_at' => now()]);
        }
    }

    /** Cambia la clasificación (si es distinta) y deja el registro. Devuelve true si cambió. */
    public static function cambiar(Cliente $cliente, string $nueva, User $usuario, ?string $motivo = null): bool
    {
        return DB::transaction(function () use ($cliente, $nueva, $usuario, $motivo) {
            $actual = Cliente::query()->whereKey($cliente->id)->lockForUpdate()->value('categoria') ?: 'minorista';
            if ($actual === $nueva) {
                return false;
            }
            $cliente->forceFill(['categoria' => $nueva])->save();
            if (Correcciones::migrada($cliente->getConnectionName())) {
                ClienteCategoriaCambio::create(['cliente_id' => $cliente->id, 'anterior' => $actual, 'nueva' => $nueva, 'user_id' => $usuario->id,
                    'motivo' => $motivo !== null && trim($motivo) !== '' ? Str::limit(trim($motivo), 250) : null, 'created_at' => now()]);
            }

            return true;
        });
    }

    /** @return list<array{fecha: string, anterior: ?string, nueva: string, usuario: ?string, motivo: ?string}> */
    public static function historial(Cliente $cliente): array
    {
        if (! Correcciones::migrada($cliente->getConnectionName())) {
            return [];
        }

        return ClienteCategoriaCambio::query()->with('usuario:id,name')->where('cliente_id', $cliente->id)->orderByDesc('id')->limit(30)->get()
            ->map(fn (ClienteCategoriaCambio $c) => [
                'fecha' => $c->created_at?->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'),
                'anterior' => $c->anterior !== null ? (Cliente::CATEGORIAS[$c->anterior] ?? $c->anterior) : null,
                'nueva' => Cliente::CATEGORIAS[$c->nueva] ?? $c->nueva,
                'usuario' => $c->usuario?->name,
                'motivo' => $c->motivo,
            ])->values()->all();
    }
}
