<?php

namespace App\Support\Permisos;

use App\Models\Ajuste;
use App\Models\Auditoria;
use App\Models\User;
use App\Support\Demo\ModoDemo;
use App\Support\Demo\PreparadorDemo;
use App\Support\Simulacion\Personal\UsuariosVirtuales;
use Illuminate\Validation\ValidationException;

/**
 * Etapa 22: niveles de autoridad.
 *
 * - Cada rol trae un nivel (NIVELES, en un solo lugar). Las reglas comparan números, no
 *   nombres de rol: cambiar la escala no obliga a tocar la lógica.
 * - Ajuste individual opcional (Ajustes → «niveles_usuarios», base real, sin migración):
 *   lo cambia quien administra usuarios, nunca por encima de su propio nivel (salvo el
 *   superadministrador) y siempre con motivo y auditoría.
 * - La vista de trabajo por rol (VistaPreviaRol) no cambia el nivel: usa NIVELES para saber qué roles se pueden elegir.
 * - Cuenta desactivada o sin rol = nivel 0. Actores del simulador: el nivel de su rol (solo en la demo).
 */
final class Jerarquia
{
    public const NIVELES = [
        'admin_programador' => 100,
        'socio' => 80,
        'vendedor' => 50,
        'asistente' => 40,
        'tecnico' => 30,
    ];

    /** Roles de los actores del simulador (PreparadorDemo::ACTORES) que no coinciden con una clave de NIVELES. */
    // «recepcion» (el actor Recepción) equivale a asistente: recibe equipos y asigna técnicos (nivel 40 > técnico 30).
    private const ACTORES = ['administrador' => 'admin_programador', 'recepcion' => 'asistente'];

    public const AJUSTE = 'niveles_usuarios';

    public const MINIMO = 1;

    public const MAXIMO = 100;

    /** @var \WeakMap<User, int>|null */
    private static ?\WeakMap $calculados = null;

    public static function nivelDeRol(?string $rol): int
    {
        return self::NIVELES[self::ACTORES[$rol] ?? $rol] ?? 0;
    }

    public static function nivel(?User $usuario): int
    {
        if ($usuario === null) {
            return 0;
        }
        self::$calculados ??= new \WeakMap;
        if (isset(self::$calculados[$usuario])) {
            return self::$calculados[$usuario];
        }

        return self::$calculados[$usuario] = self::calcular($usuario);
    }

    /**
     * Calcula de una vez el nivel de varios usuarios (listas de personas), con la misma regla que para uno solo.
     *
     * @param  iterable<User>  $usuarios
     */
    public static function precargar(iterable $usuarios): void
    {
        Permisos::precargar($usuarios);
        self::$calculados ??= new \WeakMap;
        $ajustes = null;
        foreach ($usuarios as $u) {
            if (! isset(self::$calculados[$u])) {
                self::$calculados[$u] = self::calcular($u, $ajustes ??= self::ajustes());
            }
        }
    }

    public static function olvidar(?User $usuario = null): void
    {
        if ($usuario === null) {
            self::$calculados = null;

            return;
        }
        self::$calculados ??= new \WeakMap;
        unset(self::$calculados[$usuario]);
    }

    /** Nivel individual guardado (o null si usa el de su rol). */
    public static function ajusteDe(User|int $usuario): ?int
    {
        $id = $usuario instanceof User ? $usuario->id : $usuario;
        $valor = self::ajustes()[(string) $id] ?? null;

        return $valor === null ? null : (int) $valor;
    }

    /** @return array<string, int> */
    public static function ajustes(): array
    {
        return array_map('intval', (array) Ajuste::leer(self::AJUSTE, []));
    }

    /**
     * Ajusta (o quita, con null) el nivel individual de un usuario.
     *
     * @throws ValidationException
     */
    public static function ajustar(User $objetivo, ?int $nivel, User $admin, string $motivo): void
    {
        if (! $admin->can('usuarios.administrar')) {
            throw ValidationException::withMessages(['nivel' => 'No tenés permiso para cambiar niveles.']);
        }
        if (Permisos::esProtegido($objetivo)) {
            throw ValidationException::withMessages(['nivel' => 'El nivel del administrador protegido no se cambia.']);
        }
        if (mb_strlen(trim($motivo)) < 5) {
            throw ValidationException::withMessages(['motivo' => 'Contá por qué se ajusta el nivel.']);
        }
        $mio = self::nivel($admin);
        if ($nivel !== null) {
            if ($nivel < self::MINIMO || $nivel > self::MAXIMO) {
                throw ValidationException::withMessages(['nivel' => 'El nivel va de '.self::MINIMO.' a '.self::MAXIMO.'.']);
            }
            if (! Permisos::esSuperadmin($admin) && $nivel >= $mio) {
                throw ValidationException::withMessages(['nivel' => "Solo podés asignar niveles menores al tuyo ({$mio})."]);
            }
        }
        if (! Permisos::esSuperadmin($admin) && self::nivel($objetivo) >= $mio) {
            throw ValidationException::withMessages(['nivel' => 'No podés cambiar el nivel de alguien de tu nivel o superior.']);
        }

        $ajustes = self::ajustes();
        $antes = $ajustes[(string) $objetivo->id] ?? null;
        if ($nivel === null) {
            unset($ajustes[(string) $objetivo->id]);
        } else {
            $ajustes[(string) $objetivo->id] = $nivel;
        }
        Ajuste::guardar(self::AJUSTE, $ajustes, $admin);
        Auditoria::registrar('usuario.nivel', $objetivo, ['nivel' => $antes], ['nivel' => $nivel], trim($motivo), $admin);
        self::olvidar();
    }

    /** ¿Puede $quien darle una orden a $destino? Igual o menor nivel, o con «ordenes.asignar_superior». */
    public static function puedeAsignarA(User $quien, ?User $destino): bool
    {
        if ($destino === null || $destino->id === $quien->id) {
            return true;
        }

        return self::nivel($destino) <= self::nivel($quien) || $quien->can('ordenes.asignar_superior');
    }

    /** @throws ValidationException */
    public static function exigirAsignable(User $quien, User $destino, string $campo = 'tecnico_id'): void
    {
        if (! self::puedeAsignarA($quien, $destino)) {
            throw ValidationException::withMessages([$campo => "{$destino->name} tiene un nivel mayor al tuyo: no le podés asignar órdenes sin autorización especial."]);
        }
    }

    /** @return array{nivel: int, rol: ?string, ajustado: bool} */
    public static function resumen(User $usuario): array
    {
        return ['nivel' => self::nivel($usuario), 'rol' => Permisos::rol($usuario), 'ajustado' => self::ajusteDe($usuario) !== null];
    }

    /** @param array<string, int>|null $ajustes niveles individuales ya leídos (null = se leen) */
    private static function calcular(User $usuario, ?array $ajustes = null): int
    {
        if ($usuario->id >= UsuariosVirtuales::ID_BASE) {
            // S6: empleado virtual: el nivel de su rol de MobilPro (guardado en la demo).
            return ModoDemo::activo() && ($usuario->activo ?? true) ? self::nivelDeRol(Permisos::rol($usuario)) : 0;
        }
        if ($usuario->id > PreparadorDemo::ID_ACTORES) {
            return ModoDemo::activo() ? self::nivelDeRol(PreparadorDemo::ACTORES[$usuario->id][1] ?? null) : 0;
        }
        if (! ($usuario->activo ?? true)) {
            return 0;
        }
        $rol = Permisos::rol($usuario);
        if ($rol === null) {
            return 0;
        }

        return ($ajustes ?? self::ajustes())[(string) $usuario->id] ?? self::nivelDeRol($rol);
    }
}
