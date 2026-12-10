<?php

namespace App\Http\Controllers\Panel\Usuarios;

use App\Http\Controllers\Controller;
use App\Models\Ajuste;
use App\Models\Auditoria;
use App\Models\User;
use App\Support\Notificaciones\TiposNotificacion;
use App\Support\Permisos\Permisos;
use App\Support\Permisos\VistasPorRol;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Administración → Usuarios → Configuración de roles: vistas que puede elegir cada rol y qué
 * notificaciones recibe. Todas las rutas exigen "usuarios.administrar" (permiso real: la vista de
 * trabajo elegida no cuenta). No cambia roles ni permisos. Siempre sobre la base real y auditado.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class ConfiguracionRolesController extends Controller
{
    public function index(): Response
    {
        $nombre = fn (string $r) => ['valor' => $r, 'texto' => Permisos::ROLES[$r][0]];

        return Inertia::render('Usuarios/Configuracion', [
            'roles' => array_map(fn (string $r) => $nombre($r) + ['inferiores' => VistasPorRol::inferiores($r)], array_keys(Permisos::ROLES)),
            // Los que se pueden modificar: los demás se muestran fijos (el programador, siempre con todas).
            'vistas' => VistasPorRol::configuracion(),
            'tipos' => collect(TiposNotificacion::TIPOS)->map(fn (array $t, string $clave) => ['valor' => $clave, 'texto' => $t[0], 'descripcion' => $t[1]])->values(),
            'destinatarios' => array_map($nombre, TiposNotificacion::rolesElegibles()),
            'notificaciones' => TiposNotificacion::configuracion(),
        ]);
    }

    public function vistas(Request $request): RedirectResponse
    {
        $roles = VistasPorRol::configurables();
        $reglas = ['vistas' => ['required', 'array:'.implode(',', $roles)]];
        foreach ($roles as $rol) {
            $reglas["vistas.{$rol}"] = ['present', 'array'];
            $reglas["vistas.{$rol}.*"] = ['string', Rule::in(VistasPorRol::inferiores($rol))];
        }
        $vistas = $request->validate($reglas, ['vistas.*.*.in' => 'Un rol no puede tener una vista superior a su jerarquía.'])['vistas'];
        $this->guardar(VistasPorRol::AJUSTE, $vistas, 'config.vistas', VistasPorRol::configuracion(...), $request->user());

        return back()->with('success', 'Vistas por rol actualizadas.');
    }

    public function notificaciones(Request $request): RedirectResponse
    {
        $tipos = array_keys(TiposNotificacion::TIPOS);
        $reglas = ['tipos' => ['required', 'array:'.implode(',', $tipos)]];
        foreach ($tipos as $tipo) {
            $reglas["tipos.{$tipo}"] = ['required', 'array:activa,roles,sonido'];
            $reglas["tipos.{$tipo}.activa"] = ['required', 'boolean'];
            $reglas["tipos.{$tipo}.sonido"] = ['required', 'boolean'];
            $reglas["tipos.{$tipo}.roles"] = ['present', 'array'];
            $reglas["tipos.{$tipo}.roles.*"] = ['string', Rule::in(TiposNotificacion::rolesElegibles())];
        }
        $datos = $request->validate($reglas)['tipos'];
        $this->guardar(TiposNotificacion::AJUSTE, $datos, 'config.notificaciones', TiposNotificacion::configuracion(...), $request->user());

        return back()->with('success', 'Notificaciones por rol actualizadas.');
    }

    /**
     * Guarda el ajuste y deja en la auditoría solo lo que cambió.
     *
     * @param  array<string, mixed>  $valor
     * @param  callable(): array<string, array<mixed>>  $leer
     */
    private function guardar(string $clave, array $valor, string $accion, callable $leer, User $usuario): void
    {
        DB::connection(config('database.real'))->transaction(function () use ($clave, $valor, $accion, $leer, $usuario) {
            $antes = $leer();
            Ajuste::guardar($clave, $valor, $usuario);
            $despues = array_filter($leer(), fn ($v, $k) => $v !== $antes[$k], ARRAY_FILTER_USE_BOTH);
            if ($despues !== []) {
                Auditoria::registrar($accion, $usuario, array_intersect_key($antes, $despues), $despues, null, $usuario);
            }
        });
    }
}
