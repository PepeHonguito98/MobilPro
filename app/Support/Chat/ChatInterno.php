<?php

namespace App\Support\Chat;

use App\Models\ChatMensaje;
use App\Models\OrdenNota;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Demo\BarreraReal;
use App\Support\Demo\Entorno;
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
            $mensajes = ChatMensaje::query()->with('usuario:id,name')->orderByDesc('id')->limit(self::LIMITE)->get();
            $nombradas = self::ordenesNombradas($mensajes->where('tipo', 'aviso')->pluck('texto')->all());
            foreach ($mensajes as $m) {
                $orden = $m->tipo === 'aviso' && preg_match(self::NUMERO_ORDEN, $m->texto, $hallado) === 1 && isset($nombradas[$hallado[0]])
                    ? ['id' => $nombradas[$hallado[0]], 'numero' => $hallado[0]] : null;
                $lista[] = self::item('g', $m->id, $m->tipo, $m->texto, $m->usuario, $m->created_at, $orden, $lector);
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

    /** Aviso que escribe el sistema a nombre de quien hizo la acción (no exige el permiso de enviar avisos). */
    public static function avisoAutomatico(User $autor, string $texto): void
    {
        if (self::disponible()) {
            ChatMensaje::create(['user_id' => $autor->id, 'tipo' => 'aviso', 'texto' => self::limpio($texto), 'created_at' => now()]);
        }
    }

    public static function enviarEnOrden(OrdenReparacion $orden, User $usuario, string $texto): OrdenNota
    {
        Etapa22::exigir();
        if (! self::puedeEscribirEnOrden($usuario)) {
            throw ValidationException::withMessages(['texto' => 'No tenés permiso para escribir en esta orden.']);
        }

        return OrdenNota::create(['orden_id' => $orden->id, 'user_id' => $usuario->id, 'texto' => self::limpio($texto), 'created_at' => now()]);
    }

    /**
     * Mensajes y notas de otras personas posteriores a la última vez que abrió el chat. La primera vez (o si la base se
     * rehízo y los números retrocedieron) se parte de lo que hay: lo anterior no queda como pendiente.
     */
    public static function sinLeer(User $usuario): int
    {
        if (! $usuario->can('ordenes.ver')) {
            return 0;
        }
        $visto = $usuario->preferencias['chat_visto'][Entorno::actual()] ?? null;
        $ultimos = self::ultimos();
        if (! is_array($visto) || $visto['mensaje'] > $ultimos['mensaje'] || $visto['nota'] > $ultimos['nota']) {
            self::marcarVisto($usuario);

            return 0;
        }
        $ajenos = fn (string $modelo, int $desde) => $modelo::query()->where('id', '>', $desde)
            ->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', '!=', $usuario->id))->count();

        return ($ultimos['mensaje'] > $visto['mensaje'] ? $ajenos(ChatMensaje::class, $visto['mensaje']) : 0)
            + ($ultimos['nota'] > $visto['nota'] ? $ajenos(OrdenNota::class, $visto['nota']) : 0);
    }

    /** Guarda hasta dónde leyó, por base, en las preferencias de la persona (con la fila bloqueada: no pisa las demás). */
    public static function marcarVisto(User $usuario): void
    {
        $base = Entorno::actual();
        $ultimos = self::ultimos();
        if (($usuario->preferencias['chat_visto'][$base] ?? null) == $ultimos) {
            return;
        }
        // Las cuentas viven en la base real: es una preferencia personal, la excepción prevista de la barrera.
        BarreraReal::salvo(fn () => $usuario->getConnection()->transaction(function () use ($usuario, $base, $ultimos) {
            $fila = $usuario->newQuery()->lockForUpdate()->findOrFail($usuario->id);
            $preferencias = (array) $fila->preferencias;
            $preferencias['chat_visto'] = [...(array) ($preferencias['chat_visto'] ?? []), $base => $ultimos];
            $fila->timestamps = false;
            $fila->forceFill(['preferencias' => $preferencias])->saveQuietly();
            $usuario->forceFill(['preferencias' => $preferencias])->syncOriginalAttribute('preferencias');
        }));
    }

    /** @return array{mensaje: int, nota: int} */
    private static function ultimos(): array
    {
        return [
            'mensaje' => self::disponible() ? (int) ChatMensaje::query()->max('id') : 0,
            'nota' => Etapa22::migrada() ? (int) OrdenNota::query()->max('id') : 0,
        ];
    }

    private static function limpio(string $texto): string
    {
        $t = trim($texto);
        if (mb_strlen($t) < 1) {
            throw ValidationException::withMessages(['texto' => 'Escribí el mensaje.']);
        }

        return mb_substr($t, 0, 2000);
    }

    /** Número de orden dentro de un aviso («OR-F-000123 · Samsung…»): el aviso lleva a esa orden. */
    private const NUMERO_ORDEN = '/\\bOR-[A-Z]+-\\d{6}\\b/';

    /**
     * Órdenes que nombran los avisos, en una sola consulta.
     *
     * @param  list<string>  $textos
     * @return array<string, int> número → id
     */
    private static function ordenesNombradas(array $textos): array
    {
        $numeros = [];
        foreach ($textos as $texto) {
            if (preg_match(self::NUMERO_ORDEN, $texto, $hallado) === 1) {
                $numeros[] = $hallado[0];
            }
        }

        return $numeros === [] ? [] : OrdenReparacion::query()->whereIn('numero', array_unique($numeros))->pluck('id', 'numero')->map(fn ($id) => (int) $id)->all();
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
