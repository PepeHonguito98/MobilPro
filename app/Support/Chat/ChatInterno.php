<?php

namespace App\Support\Chat;

use App\Models\ChatMensaje;
use App\Models\OrdenNota;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Esquema\Etapa22;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * P01 v2 — chat interno del taller (exclusivo del sistema, visible para quien ve órdenes).
 *
 * - Chat de una orden: las observaciones internas de esa orden (orden_notas). Escribir acá es
 *   lo mismo que agregar una observación: no hay dos lugares para lo mismo.
 * - Chat global: mensajes y avisos generales (chat_mensajes) MÁS todas las notas de las
 *   órdenes, cada una con el enlace a su orden.
 *
 * Persistencia real en la base; la pantalla se actualiza consultando cada pocos segundos
 * (el proyecto no tiene un servidor de difusión en tiempo real configurado).
 */
final class ChatInterno
{
    public const LIMITE = 150;

    /** @var array<string, bool> */
    private static array $cache = [];

    public static function disponible(): bool
    {
        $clave = DB::getDefaultConnection().'|'.DB::connection()->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection()->getSchemaBuilder()->hasTable('chat_mensajes');
    }

    public static function exigir(): void
    {
        if (! self::disponible()) {
            throw ValidationException::withMessages(['texto' => 'El chat necesita la actualización de la base de datos, que todavía no se aplicó en esta base.']);
        }
    }

    public static function puedeAvisar(User $usuario): bool
    {
        return $usuario->esSuperadmin() || $usuario->can('ordenes.supervisar');
    }

    public static function puedeEscribirEnOrden(User $usuario): bool
    {
        return $usuario->can('ordenes.editar') || $usuario->can('ordenes.trabajar');
    }

    /** @return list<array<string, mixed>> mensajes del chat global, del más viejo al más nuevo */
    public static function global(User $lector): array
    {
        $lista = [];
        if (self::disponible()) {
            foreach (ChatMensaje::query()->with('usuario:id,name')->orderByDesc('id')->limit(self::LIMITE)->get() as $m) {
                $lista[] = self::item('g', $m->id, $m->tipo, $m->texto, $m->usuario, $m->created_at, null, $lector);
            }
        }
        if (Etapa22::migrada()) {
            $notas = OrdenNota::query()->with('usuario:id,name')->orderByDesc('id')->limit(self::LIMITE)->get();
            $ordenes = OrdenReparacion::query()->whereIn('id', $notas->pluck('orden_id')->unique())->pluck('numero', 'id');
            foreach ($notas as $n) {
                $lista[] = self::item('n', $n->id, 'orden', $n->texto, $n->usuario, $n->created_at, ['id' => $n->orden_id, 'numero' => $ordenes[$n->orden_id] ?? '—'], $lector);
            }
        }

        return self::ordenar($lista);
    }

    /** @return list<array<string, mixed>> chat de una orden (sus observaciones internas) */
    public static function deOrden(OrdenReparacion $orden, User $lector): array
    {
        if (! Etapa22::migrada()) {
            return [];
        }
        $lista = [];
        foreach (OrdenNota::query()->with('usuario:id,name')->where('orden_id', $orden->id)->orderByDesc('id')->limit(self::LIMITE)->get() as $n) {
            $lista[] = self::item('n', $n->id, 'orden', $n->texto, $n->usuario, $n->created_at, null, $lector);
        }

        return self::ordenar($lista);
    }

    public static function enviarGlobal(User $usuario, string $texto, string $tipo = 'mensaje'): ChatMensaje
    {
        self::exigir();
        if ($tipo === 'aviso' && ! self::puedeAvisar($usuario)) {
            throw ValidationException::withMessages(['tipo' => 'Los avisos los envía quien supervisa el taller.']);
        }

        return ChatMensaje::create(['user_id' => $usuario->id, 'tipo' => $tipo, 'texto' => self::limpio($texto), 'created_at' => now()]);
    }

    public static function enviarEnOrden(OrdenReparacion $orden, User $usuario, string $texto): OrdenNota
    {
        Etapa22::exigir();
        if (! self::puedeEscribirEnOrden($usuario)) {
            throw ValidationException::withMessages(['texto' => 'No tenés permiso para escribir en esta orden.']);
        }

        return OrdenNota::create(['orden_id' => $orden->id, 'user_id' => $usuario->id, 'texto' => self::limpio($texto), 'created_at' => now()]);
    }

    private static function limpio(string $texto): string
    {
        $t = trim($texto);
        if (mb_strlen($t) < 1) {
            throw ValidationException::withMessages(['texto' => 'Escribí el mensaje.']);
        }

        return mb_substr($t, 0, 2000);
    }

    /** @param  array{id: int, numero: string}|null  $orden */
    private static function item(string $origen, int $id, string $tipo, string $texto, ?User $autor, ?CarbonInterface $fecha, ?array $orden, User $lector): array
    {
        return [
            'clave' => $origen.'-'.$id,
            'tipo' => $tipo,
            'texto' => $texto,
            'usuario' => $autor?->name ?? 'Usuario',
            'propio' => $autor?->id === $lector->id,
            'fecha' => $fecha?->copy()->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'),
            'ts' => $fecha?->getTimestamp() ?? 0,
            'orden' => $orden,
        ];
    }

    /** @param  list<array<string, mixed>>  $lista */
    private static function ordenar(array $lista): array
    {
        usort($lista, fn ($a, $b) => [$a['ts'], $a['clave']] <=> [$b['ts'], $b['clave']]);

        return array_values(array_slice($lista, -self::LIMITE));
    }
}
