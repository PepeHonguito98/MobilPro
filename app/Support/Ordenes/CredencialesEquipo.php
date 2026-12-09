<?php

namespace App\Support\Ordenes;

use App\Models\OrdenCredencial;
use App\Models\OrdenCredencialAcceso;
use App\Models\OrdenReparacion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Credencial temporal de desbloqueo de un equipo (PIN, patrón o contraseña).
 *
 * Por qué se guarda y cómo:
 * - El técnico necesita el dato ORIGINAL para probar el equipo, así que un hash no
 *   sirve. Se guarda cifrado con la APP_KEY (cast "encrypted": AES-256 + MAC).
 * - Solo se guarda con el consentimiento del cliente.
 * - Verlo exige el permiso "ver_credenciales" y volver a ingresar la propia
 *   contraseña (vale 15 minutos). Cada intento queda registrado, sin el dato.
 * - Nunca sale en props de Inertia, comprobantes, listados ni registros: solo en la
 *   respuesta puntual de "ver" (sin caché).
 * - Se borra al entregar, cancelar o cerrar sin reparación, y se puede borrar antes.
 *
 * El patrón se guarda como secuencia de puntos (1 a 9, de izquierda a derecha y de
 * arriba abajo), por ejemplo "1-5-9-6", nunca como imagen.
 */
final class CredencialesEquipo
{
    public const METODOS_CON_DATO = ['pin', 'patron', 'contrasena'];

    public const MINUTOS_CONFIRMACION = 15;

    public const ESTADOS_CIERRE = ['entregado', 'cancelado', 'sin_reparacion'];

    /** Valida el dato según el método. Devuelve el mensaje de error o null. */
    public static function errorDeValor(string $metodo, ?string $valor): ?string
    {
        if ($valor === null || $valor === '') {
            return 'Ingresá el '.mb_strtolower(OrdenCredencial::METODOS[$metodo] ?? 'dato').'.';
        }

        return match ($metodo) {
            'pin' => preg_match('/^\d{4,16}$/', $valor) ? null : 'El PIN tiene que tener entre 4 y 16 números.',
            'patron' => self::errorDePatron($valor),
            'contrasena' => mb_strlen($valor) > 128 ? 'La contraseña no puede superar los 128 caracteres.' : null,
            default => 'Método de desbloqueo no válido.',
        };
    }

    /**
     * Reglas del patrón: de 4 a 9 puntos distintos, y no se puede "saltar" por encima
     * de un punto que todavía no se usó (de 1 a 3 pasando por 2, por ejemplo), igual
     * que en los teléfonos.
     */
    public static function errorDePatron(string $valor): ?string
    {
        if (! preg_match('/^[1-9](-[1-9]){0,8}$/', $valor)) {
            return 'El patrón no es válido.';
        }
        $puntos = array_map('intval', explode('-', $valor));
        if (count($puntos) < 4) {
            return 'El patrón es demasiado simple: tiene que unir al menos 4 puntos.';
        }
        if (count(array_unique($puntos)) !== count($puntos)) {
            return 'El patrón no puede repetir puntos.';
        }
        $usados = [];
        foreach ($puntos as $i => $p) {
            if ($i > 0) {
                $medio = self::puntoIntermedio($puntos[$i - 1], $p);
                if ($medio !== null && ! in_array($medio, $usados, true)) {
                    return "El patrón no puede pasar por encima del punto {$medio} sin unirlo.";
                }
            }
            $usados[] = $p;
        }

        return null;
    }

    /** Punto que queda en el medio de dos (en línea recta), o null. */
    public static function puntoIntermedio(int $a, int $b): ?int
    {
        [$fa, $ca] = [intdiv($a - 1, 3), ($a - 1) % 3];
        [$fb, $cb] = [intdiv($b - 1, 3), ($b - 1) % 3];
        if (($fa + $fb) % 2 !== 0 || ($ca + $cb) % 2 !== 0) {
            return null;
        }

        return intdiv($fa + $fb, 2) * 3 + intdiv($ca + $cb, 2) + 1;
    }

    /** Registra (o reemplaza) la credencial de una orden abierta. */
    public static function registrar(OrdenReparacion $orden, string $metodo, string $valor, bool $consentimiento, User $usuario, ?string $ip = null): OrdenCredencial
    {
        if (! in_array($metodo, self::METODOS_CON_DATO, true)) {
            throw ValidationException::withMessages(['desbloqueo' => 'Método de desbloqueo no válido.']);
        }
        if (! $consentimiento) {
            throw ValidationException::withMessages(['credencial_consentimiento' => 'Hace falta el consentimiento del cliente para registrar el desbloqueo.']);
        }
        if ($error = self::errorDeValor($metodo, $valor)) {
            throw ValidationException::withMessages(['credencial_valor' => $error]);
        }
        if (in_array($orden->estado, self::ESTADOS_CIERRE, true)) {
            throw ValidationException::withMessages(['credencial_valor' => 'La orden está cerrada: no se registran credenciales.']);
        }

        return DB::transaction(function () use ($orden, $metodo, $valor, $usuario, $ip) {
            $credencial = OrdenCredencial::query()->updateOrCreate(['orden_id' => $orden->id], [
                'metodo' => $metodo,
                'valor' => $valor,
                'consentimiento' => true,
                'registrada_por' => $usuario->id,
                'eliminada_at' => null,
                'eliminada_por' => null,
                'motivo_eliminacion' => null,
            ]);
            $orden->forceFill(['desbloqueo' => $metodo])->save();
            self::anotar($orden, $usuario, 'registrar', $ip);

            return $credencial;
        });
    }

    /**
     * P01: el PATRÓN lo consulta todo usuario operativo de la orden (recibe, edita o trabaja) sin
     * volver a escribir su contraseña: el técnico lo necesita a cada rato para probar el equipo.
     * PIN y contraseña siguen exigiendo «credenciales.ver» y la confirmación de 15 minutos.
     * Cada acceso queda registrado igual, y el dato sigue sin salir en comprobantes ni mensajes.
     */
    public static function puedeVer(User $usuario, ?string $metodo): bool
    {
        if ($usuario->can('credenciales.ver')) {
            return true;
        }

        return $metodo === 'patron' && ($usuario->can('ordenes.trabajar') || $usuario->can('ordenes.crear') || $usuario->can('ordenes.editar'));
    }

    public static function requiereConfirmacion(?string $metodo): bool
    {
        return $metodo !== 'patron';
    }

    /** P01: el técnico también puede registrar un patrón (por ejemplo, si el cliente lo pasa después). */
    public static function puedeRegistrar(User $usuario, string $metodo): bool
    {
        return $usuario->can('credenciales.registrar') || ($metodo === 'patron' && $usuario->can('ordenes.trabajar'));
    }

    /** ¿Confirmó su contraseña hace menos de 15 minutos? */
    public static function confirmacionVigente(?int $momento): bool
    {
        return $momento !== null && $momento >= now()->subMinutes(self::MINUTOS_CONFIRMACION)->getTimestamp();
    }

    /**
     * Devuelve el dato descifrado. El control de permiso y contraseña lo hace el
     * controlador; acá se registra el acceso.
     *
     * @return array{metodo: string, valor: string}
     */
    public static function revelar(OrdenReparacion $orden, User $usuario, ?string $ip = null): array
    {
        $credencial = $orden->credencial;
        if ($credencial === null || ! $credencial->disponible()) {
            throw ValidationException::withMessages(['credencial' => 'Esta orden no tiene una credencial guardada.']);
        }
        self::anotar($orden, $usuario, 'ver', $ip);

        return ['metodo' => $credencial->metodo, 'valor' => (string) $credencial->valor];
    }

    /** Borra el dato (queda la constancia de que existió). */
    public static function eliminar(OrdenReparacion $orden, ?User $usuario, string $motivo, bool $automatico = false, ?string $ip = null): bool
    {
        $credencial = OrdenCredencial::query()->where('orden_id', $orden->id)->first();
        if ($credencial === null || $credencial->eliminada_at !== null) {
            return false;
        }
        $credencial->forceFill([
            'valor' => null,
            'eliminada_at' => now(),
            'eliminada_por' => $usuario?->id,
            'motivo_eliminacion' => mb_substr($motivo, 0, 120),
        ])->save();
        self::anotar($orden, $usuario, $automatico ? 'eliminar_auto' : 'eliminar', $ip);

        return true;
    }

    /** Al cerrar la orden (entregada, cancelada o sin reparación) la credencial se borra sola. */
    public static function eliminarAlCerrar(OrdenReparacion $orden, ?User $usuario, string $estado): void
    {
        if (in_array($estado, self::ESTADOS_CIERRE, true)) {
            self::eliminar($orden, $usuario, 'Orden cerrada ('.(OrdenReparacion::ESTADOS[$estado] ?? $estado).')', true);
        }
    }

    public static function anotar(OrdenReparacion $orden, ?User $usuario, string $accion, ?string $ip = null): void
    {
        OrdenCredencialAcceso::query()->create(['orden_id' => $orden->id, 'user_id' => $usuario?->id, 'accion' => $accion, 'ip' => $ip, 'created_at' => now()]);
    }

    /** Datos para la ficha (sin el dato). */
    public static function paraMostrar(OrdenReparacion $orden, User $usuario): ?array
    {
        $c = $orden->credencial()->with('registradaPor:id,name')->first();
        if ($c === null) {
            return null;
        }

        return [
            'metodo' => $c->metodo,
            'metodo_texto' => OrdenCredencial::METODOS[$c->metodo] ?? $c->metodo,
            'disponible' => $c->disponible(),
            'registrada_por' => $c->registradaPor?->name,
            'registrada_el' => $c->created_at?->timezone('America/Argentina/Buenos_Aires')->format('d/m/Y H:i'),
            'eliminada_el' => $c->eliminada_at?->timezone('America/Argentina/Buenos_Aires')->format('d/m/Y H:i'),
            'motivo_eliminacion' => $c->motivo_eliminacion,
            'puede_ver' => self::puedeVer($usuario, $c->metodo),
            'sin_confirmacion' => ! self::requiereConfirmacion($c->metodo),
            'puede_registrar_patron' => self::puedeRegistrar($usuario, 'patron'),
            'accesos' => OrdenCredencialAcceso::query()->where('orden_id', $orden->id)->with('usuario:id,name')->orderByDesc('id')->limit(10)->get()
                ->map(fn (OrdenCredencialAcceso $a) => [
                    'accion' => OrdenCredencialAcceso::ACCIONES[$a->accion] ?? $a->accion,
                    'usuario' => $a->usuario?->name ?? 'Sistema',
                    'fecha' => $a->created_at?->timezone('America/Argentina/Buenos_Aires')->format('d/m/Y H:i'),
                ])->values()->all(),
        ];
    }
}
