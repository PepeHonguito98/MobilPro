<?php

namespace App\Support\Avatar;

use App\Models\Auditoria;
use App\Models\AvatarIntervencion;
use App\Models\User;
use App\Support\Demo\Entorno;
use App\Support\Demo\ModoDemo;
use App\Support\Permisos\Permisos;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * MODO AVATAR: eliminar una cuenta de usuario (por ejemplo, las de pruebas viejas).
 *
 * Los usuarios viven en la base real, pero la demo y la prueba tienen su copia (para sus claves foráneas). En cada base
 * preparada, lo que la cuenta registró pasa a otra cuenta elegida, como pide la regla del modo avatar («lo que tiene uso
 * se pasa a otro registro»), según lo que dice cada clave foránea:
 * - RESTRICT / NO ACTION (ventas, caja, órdenes, asientos…): pasa a la cuenta destino;
 * - SET NULL (auditoría, recuentos, personal…): queda en blanco, como lo hace la base;
 * - CASCADE (rol, permisos, notificaciones, presencia): se borra con la cuenta.
 * Las columnas que guardan un usuario sin clave foránea (por ejemplo, la actividad) conservan el número.
 */
final class Usuarios
{
    public const MODULO = 'usuario';

    /** @var array<string, list<array{tabla: string, columna: string, regla: string}>> */
    private static array $claves = [];

    /** Bases donde se elimina: la real y, si están preparadas y verificadas, la demo y la prueba. @return array<string, string> entorno => conexión */
    public static function bases(): array
    {
        $bases = [Entorno::PRODUCCION => ModoDemo::conexionReal()];
        foreach ([Entorno::DEMO, Entorno::PRUEBA] as $entorno) {
            try {
                if (Entorno::verificada($entorno)) {
                    $bases[$entorno] = Entorno::conexion($entorno);
                }
            } catch (\Throwable) {
                // Una base que no está disponible no participa.
            }
        }

        return $bases;
    }

    /**
     * Registros de la cuenta en cada base, por tabla y columna.
     *
     * @return array<string, list<array{tabla: string, columna: string, regla: string, cantidad: int}>>
     */
    public static function usos(User $usuario): array
    {
        $usos = [];
        foreach (self::bases() as $entorno => $conexion) {
            $usos[$entorno] = collect(self::claves($conexion))
                ->map(fn (array $c) => $c + ['cantidad' => DB::connection($conexion)->table($c['tabla'])->where($c['columna'], $usuario->id)->count()])
                ->filter(fn (array $c) => $c['cantidad'] > 0)->values()->all();
        }

        return $usos;
    }

    /** Quién puede eliminar a quién: nunca la propia cuenta ni el superadministrador; otro Programador, solo el superadministrador. */
    public static function exigirPermitido(User $yo, User $usuario): void
    {
        if ($usuario->id === $yo->id) {
            throw ValidationException::withMessages(['usuario' => 'No podés eliminar tu propia cuenta.']);
        }
        if (Permisos::esProtegido($usuario)) {
            throw ValidationException::withMessages(['usuario' => 'La cuenta del superadministrador no se puede eliminar.']);
        }
        if (Permisos::rol($usuario) === 'admin_programador' && ! $yo->esSuperadmin()) {
            throw ValidationException::withMessages(['usuario' => 'Solo el superadministrador elimina la cuenta de otro Programador.']);
        }
    }

    /**
     * Elimina la cuenta: primero en la demo y la prueba, al final en la real. Cada base en su transacción.
     *
     * @return int registros que pasaron a la cuenta destino (sumando las bases)
     */
    public static function eliminar(User $usuario, ?User $destino, Intervencion $i): int
    {
        self::exigirPermitido($i->usuario, $usuario);
        $usos = self::usos($usuario);
        $aPasar = collect($usos)->flatten(1)->filter(fn (array $c) => $c['regla'] === 'pasar');
        if ($aPasar->isNotEmpty() && $destino === null) {
            throw ValidationException::withMessages(['destino_id' => "{$usuario->name} tiene registros: elegí a qué cuenta pasan."]);
        }
        if ($destino !== null && ($destino->id === $usuario->id || ! $destino->estaActivo())) {
            throw ValidationException::withMessages(['destino_id' => 'Elegí otra cuenta, activa, para pasarle los registros.']);
        }

        $pasados = 0;
        $detalle = [];
        // La real va al final: si otra base falla, la cuenta sigue existiendo y se puede reintentar.
        $orden = array_reverse(self::bases(), true);
        foreach ($orden as $entorno => $conexion) {
            $db = DB::connection($conexion);
            if (! $db->table('users')->where('id', $usuario->id)->exists()) {
                continue;
            }
            if ($destino !== null && ! $db->table('users')->where('id', $destino->id)->exists()) {
                Entorno::asegurarCuenta($destino, $entorno);
            }
            try {
                $db->transaction(function () use ($db, $conexion, $usuario, $destino, &$pasados, &$detalle, $entorno) {
                    foreach (self::claves($conexion) as $c) {
                        if ($c['regla'] !== 'pasar') {
                            continue;
                        }
                        $n = $db->table($c['tabla'])->where($c['columna'], $usuario->id)->update([$c['columna'] => $destino?->id]);
                        if ($n > 0) {
                            $pasados += $n;
                            $detalle[] = "{$entorno}: {$c['tabla']}.{$c['columna']} ({$n})";
                        }
                    }
                    $db->table('users')->where('id', $usuario->id)->delete();
                });
            } catch (QueryException $e) {
                throw ValidationException::withMessages(['destino_id' => "No se pudo eliminar en {$entorno}: un registro de {$usuario->name} choca con uno de "
                    .($destino?->name ?? 'otra cuenta').' (se canceló sin borrar nada en esa base). Detalle: '.Str::limit($e->getMessage(), 180)]);
            }
        }

        $texto = $pasados > 0 ? "Eliminado; {$pasados} registros pasaron a {$destino?->name}" : 'Eliminado (sin registros)';
        AvatarIntervencion::create([
            'lote' => $i->lote, 'user_id' => $i->usuario->id, 'usuario' => $i->usuario->name, 'entorno' => Entorno::actual(), 'modulo' => self::MODULO,
            'modulo_id' => $usuario->id, 'referencia' => Str::limit("Usuario {$usuario->name}", 30, ''), 'operacion' => 'usuario_eliminar', 'entidad' => self::MODULO,
            'registro_id' => $usuario->id, 'campo' => Str::limit("Usuario {$usuario->name} ({$usuario->email})", 190, ''),
            'anterior' => ['texto' => "{$usuario->name} · {$usuario->email}"],
            'nuevo' => ['texto' => Str::limit($texto.($detalle !== [] ? ': '.implode(', ', $detalle) : ''), 1000, '…')],
            'motivo' => $i->motivo, 'recupera_id' => $i->recuperaId, 'created_at' => now(),
        ]);
        Auditoria::registrar('usuario.eliminado', $usuario, ['nombre' => $usuario->name, 'email' => $usuario->email],
            ['registros_pasados' => $pasados, 'pasaron_a' => $destino?->name, 'detalle' => $detalle], $i->motivo, $i->usuario);

        return $pasados;
    }

    /** @return list<array{tabla: string, columna: string, regla: string}> claves foráneas hacia users (pasar, nulo o borrar) */
    private static function claves(string $conexion): array
    {
        $db = DB::connection($conexion);
        $clave = $conexion.'|'.$db->getDatabaseName();
        if (isset(self::$claves[$clave])) {
            return self::$claves[$clave];
        }
        $esquema = $db->getSchemaBuilder();
        $claves = [];
        foreach ($esquema->getTables() as $t) {
            if (isset($t['schema']) && $db->getDriverName() === 'pgsql' && $t['schema'] !== 'public') {
                continue;
            }
            foreach ($esquema->getForeignKeys($t['name']) as $fk) {
                if ($fk['foreign_table'] !== 'users' || count($fk['columns']) !== 1) {
                    continue;
                }
                $regla = match (strtolower((string) $fk['on_delete'])) {
                    'cascade' => 'borrar',
                    'set null' => 'nulo',
                    default => 'pasar',
                };
                $claves[] = ['tabla' => $t['name'], 'columna' => $fk['columns'][0], 'regla' => $regla];
            }
        }

        return self::$claves[$clave] = $claves;
    }

    public static function olvidar(): void
    {
        self::$claves = [];
    }
}
