<?php

namespace App\Support\Actividad;

use App\Models\Actividad;
use App\Models\User;
use App\Models\UsuarioPresencia;
use App\Models\UsuarioRol;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Throwable;

/**
 * Presencia de usuarios (etapa 14): latido HTTP periódico, sin infraestructura extra.
 *
 * - Cada pestaña abierta manda un latido cada 20 s (cada 55 s si está oculta) con la
 *   pantalla actual y cuánto hace que el usuario tocó el teclado, el mouse o la pantalla.
 * - Conectado: alguna pestaña con latido en los últimos 2 minutos y uso en los últimos 5.
 *   Inactivo: hay latido pero nadie la usa hace más de 5 minutos.
 *   Desconectado: sin latido hace más de 2 minutos (pestaña cerrada, sin conexión, PC
 *   suspendida) o pestañas cerradas / sesión terminada.
 * - Varias pestañas del mismo usuario cuentan como una sola persona.
 * - El latido no estira la sesión para siempre: si nadie usó MobilPro durante el tiempo
 *   de vida de la sesión (SESSION_LIFETIME), la sesión se cierra igual que antes.
 * - Vive en la base real (como los usuarios). No guarda contenido de las pantallas.
 */
final class Presencia
{
    public const LATIDO_MS = 20_000;

    public const LATIDO_OCULTO_MS = 55_000;

    public const DESCONECTADO_TRAS = 120; // segundos sin latido

    public const INACTIVO_TRAS = 300; // segundos sin uso

    /** Pantallas: nombre de ruta (o prefijo) => [módulo, qué está haciendo]. */
    private const PANTALLAS = [
        'panel' => ['Inicio', 'En el inicio'],
        'panel.ordenes.create' => ['Órdenes', 'Registrando una orden'],
        'panel.ordenes.show' => ['Órdenes', 'Trabajando en una orden'],
        'panel.ordenes.comprobante' => ['Órdenes', 'Imprimiendo un comprobante'],
        'panel.ordenes.' => ['Órdenes', 'Revisando órdenes'],
        'panel.ventas.create' => ['Ventas', 'Registrando una venta'],
        'panel.ventas.' => ['Ventas', 'Revisando ventas'],
        'panel.clientes.create' => ['Clientes', 'Cargando un cliente'],
        'panel.clientes.edit' => ['Clientes', 'Editando un cliente'],
        'panel.clientes.' => ['Clientes', 'Revisando clientes'],
        'panel.inventario.create' => ['Inventario', 'Cargando un módulo'],
        'panel.inventario.edit' => ['Inventario', 'Editando un módulo'],
        'panel.inventario' => ['Inventario', 'Revisando inventario'],
        'panel.equipos.create' => ['Inventario', 'Cargando un equipo a la venta'],
        'panel.equipos.edit' => ['Inventario', 'Editando un equipo a la venta'],
        'panel.equipos.' => ['Inventario', 'Revisando equipos a la venta'],
        'panel.dispositivos.' => ['Catálogo', 'Revisando el catálogo de dispositivos'],
        'panel.proveedores.' => ['Proveedores', 'Revisando proveedores'],
        'panel.analisis' => ['Análisis', 'Revisando análisis e informes'],
        'panel.operaciones' => ['Centro de operaciones', 'Mirando la actividad en vivo'],
        'panel.ajustes.preferencias' => ['Preferencias', 'En sus preferencias'],
        'panel.ajustes' => ['Ajustes', 'En ajustes'],
        'settings.' => ['Perfil', 'En su perfil'],
    ];

    /**
     * @param  array{pestana: string, ruta?: ?string, inactivo_ms?: ?int, cerrar?: bool}  $datos
     * @return bool false si la sesión venció por inactividad (hay que cerrarla)
     */
    public static function latido(User $usuario, string $sesionId, array $datos, bool $enSimulacion): bool
    {
        $ahora = now();
        $sesion = hash('sha256', $sesionId);
        $inactivoMs = max(0, min((int) ($datos['inactivo_ms'] ?? 0), 86_400_000));
        $interaccion = $ahora->copy()->subMilliseconds($inactivoMs);

        $fila = UsuarioPresencia::query()->firstOrNew(['user_id' => $usuario->id, 'pestana' => $datos['pestana']]);
        $fila->fill([
            'sesion' => $sesion,
            'ruta' => self::nombreRuta($datos['ruta'] ?? null) ?? $fila->ruta,
            'en_simulacion' => $enSimulacion,
            // El uso más reciente que conocemos (nunca retrocede).
            'interaccion_at' => $fila->interaccion_at && $fila->interaccion_at->gt($interaccion) ? $fila->interaccion_at : $interaccion,
            'latido_at' => $ahora,
            'cerrada_at' => null,
        ])->save();

        // Limpieza: lo de más de 7 días no sirve para nada.
        UsuarioPresencia::query()->where('latido_at', '<', $ahora->copy()->subDays(7))->delete();

        // ¿Usó MobilPro en alguna pestaña de esta sesión dentro del tiempo de vida de la sesión?
        $ultimoUso = UsuarioPresencia::query()->where('user_id', $usuario->id)->where('sesion', $sesion)->whereNull('cerrada_at')->max('interaccion_at');

        return $ultimoUso === null || Carbon::parse($ultimoUso)->gt($ahora->copy()->subMinutes((int) config('session.lifetime', 120)));
    }

    public static function cerrarPestana(User $usuario, string $pestana): void
    {
        UsuarioPresencia::query()->where('user_id', $usuario->id)->where('pestana', $pestana)->update(['cerrada_at' => now()]);
    }

    /** Al cerrar sesión: todas las pestañas de ESA sesión quedan cerradas. */
    public static function cerrarSesion(User $usuario, ?string $sesionId = null): void
    {
        try {
            $sesionId ??= session()->getId();
            UsuarioPresencia::query()->where('user_id', $usuario->id)->where('sesion', hash('sha256', $sesionId))->whereNull('cerrada_at')->update(['cerrada_at' => now()]);
        } catch (Throwable) {
            // Sin sesión o sin base: la presencia vence sola.
        }
    }

    /**
     * Usuarios con presencia en las últimas 24 horas (no todos los registrados).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function lista(User $quienMira): array
    {
        $ahora = now();
        $filas = UsuarioPresencia::query()->where('latido_at', '>=', $ahora->copy()->subDay())->get()->groupBy('user_id');
        if ($filas->isEmpty()) {
            return [];
        }
        $usuarios = User::query()->whereIn('id', $filas->keys())->get(['id', 'name'])->keyBy('id');
        $roles = UsuarioRol::query()->whereIn('user_id', $filas->keys())->pluck('rol', 'user_id');
        $acciones = self::accionesRecientes($filas->keys(), $quienMira);

        $lista = [];
        foreach ($filas as $userId => $pestanas) {
            $usuario = $usuarios->get($userId);
            if ($usuario === null) {
                continue;
            }
            $abiertas = $pestanas->filter(fn (UsuarioPresencia $p) => $p->cerrada_at === null && $p->latido_at->gt($ahora->copy()->subSeconds(self::DESCONECTADO_TRAS)));
            $ultimoUso = $pestanas->map(fn (UsuarioPresencia $p) => $p->interaccion_at ?? $p->latido_at)->max();
            $principal = ($abiertas->isNotEmpty() ? $abiertas : $pestanas)->sortByDesc(fn (UsuarioPresencia $p) => ($p->interaccion_at ?? $p->latido_at)->getTimestamp())->first();

            $estado = 'desconectado';
            if ($abiertas->isNotEmpty()) {
                $usoAbiertas = $abiertas->map(fn (UsuarioPresencia $p) => $p->interaccion_at ?? $p->latido_at)->max();
                $estado = $usoAbiertas->gt($ahora->copy()->subSeconds(self::INACTIVO_TRAS)) ? 'conectado' : 'inactivo';
            }
            [$modulo, $haciendo] = self::pantalla($principal->ruta);
            $rol = $roles->get($userId);

            $lista[] = [
                'id' => (int) $userId,
                'nombre' => $usuario->name,
                'iniciales' => self::iniciales($usuario->name),
                'rol' => $rol,
                'rol_texto' => $rol ? (UsuarioRol::ROLES[$rol] ?? $rol) : 'Sin rol asignado',
                'estado' => $estado,
                'ultima_actividad' => $ultimoUso->toIso8601String(),
                'pestanas' => $abiertas->count(),
                'modulo' => $estado === 'desconectado' ? null : $modulo,
                'haciendo' => $estado === 'desconectado' ? null : $haciendo,
                'en_simulacion' => $estado !== 'desconectado' && (bool) $principal->en_simulacion,
                'accion_reciente' => $acciones[$userId] ?? null,
                'soy_yo' => (int) $userId === $quienMira->id,
            ];
        }
        $orden = ['conectado' => 0, 'inactivo' => 1, 'desconectado' => 2];
        usort($lista, fn ($a, $b) => [$orden[$a['estado']], $b['ultima_actividad']] <=> [$orden[$b['estado']], $a['ultima_actividad']]);

        return $lista;
    }

    /** [módulo, qué está haciendo] a partir del nombre de la ruta. */
    public static function pantalla(?string $ruta): array
    {
        if ($ruta === null) {
            return ['MobilPro', 'Navegando'];
        }
        if (isset(self::PANTALLAS[$ruta])) {
            return self::PANTALLAS[$ruta];
        }
        foreach (self::PANTALLAS as $prefijo => $texto) {
            if (str_ends_with($prefijo, '.') && str_starts_with($ruta, $prefijo)) {
                return $texto;
            }
        }

        return ['MobilPro', 'Navegando'];
    }

    public static function iniciales(string $nombre): string
    {
        $partes = preg_split('/\s+/', trim($nombre)) ?: [];

        return mb_strtoupper(collect($partes)->filter()->take(2)->map(fn ($p) => mb_substr($p, 0, 1))->implode('')) ?: '?';
    }

    /** Nombre de la ruta del panel para una dirección de la app (nunca se guarda la URL). */
    private static function nombreRuta(?string $ruta): ?string
    {
        if ($ruta === null || ! str_starts_with($ruta, '/') || strlen($ruta) > 300) {
            return null;
        }
        try {
            $nombre = Route::getRoutes()->match(request()->create($ruta, 'GET'))->getName();
        } catch (Throwable) {
            return null;
        }

        return $nombre !== null && (str_starts_with($nombre, 'panel') || str_starts_with($nombre, 'settings.')) ? Str::limit($nombre, 78, '') : null;
    }

    /**
     * Última acción registrada de cada usuario en la última media hora (base real).
     *
     * @param  Collection<int, int>  $ids
     * @return array<int, array{titulo: string, hace: string}>
     */
    private static function accionesRecientes(Collection $ids, User $quienMira): array
    {
        $admin = $quienMira->tieneCapacidad('auditoria.ver');
        $filas = Actividad::on(config('database.real'))
            ->whereIn('user_id', $ids)
            ->where('created_at', '>=', now()->subMinutes(30))
            ->when(! $admin, fn ($q) => $q->where('solo_admin', false))
            ->orderByDesc('id')->limit(200)->get(['user_id', 'titulo', 'created_at']);

        $acciones = [];
        foreach ($filas as $f) {
            $acciones[$f->user_id] ??= ['titulo' => $f->titulo, 'hace' => $f->created_at->toIso8601String()];
        }

        return $acciones;
    }
}
