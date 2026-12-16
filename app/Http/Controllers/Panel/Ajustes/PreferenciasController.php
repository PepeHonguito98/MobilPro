<?php

namespace App\Http\Controllers\Panel\Ajustes;

use App\Http\Controllers\Controller;
use App\Models\Auditoria;
use App\Support\Ajustes\LocalCerrado;
use App\Support\Demo\ComparacionDemo;
use App\Support\Demo\Entorno;
use App\Support\Demo\ModoDemo;
use App\Support\Demo\PreparadorDemo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as RespuestaHttp;

/**
 * Preferencias del usuario (/panel/ajustes/preferencias) y selector de entorno de trabajo
 * (PRODUCCIÓN o DEMO), exclusivo del Programador: solo quien lo cambia pasa a la base demo.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class PreferenciasController extends Controller
{
    public function index(Request $request): Response
    {
        $disponible = ModoDemo::disponible();

        return Inertia::render('Ajustes/Preferencias', [
            'modo_simulacion' => [
                'activa' => $request->user()->enSimulacion(),
                'disponible' => $disponible,
                // Solo para el Programador: con migraciones sin aplicar, la demo no tiene las funciones nuevas de la real.
                'migraciones_pendientes' => $disponible && Entorno::puedeCambiar($request->user()) ? count(ComparacionDemo::migracionesPendientes()) : 0,
            ],
        ]);
    }

    /** Cierra o abre el local: cerrado, solo socios y programadores usan el sistema. */
    public function local(Request $request): RedirectResponse
    {
        abort_unless(LocalCerrado::puedePasar($request->user()), 403, 'Solo un socio o el Programador cierra o abre el local.');
        $cerrar = (bool) $request->validate(['cerrado' => ['required', 'boolean']])['cerrado'];
        $cambio = LocalCerrado::cambiar($cerrar, $request->user());

        return back()->with('success', ($cambio ? '' : 'Ya estaba así. ').($cerrar ? 'Local cerrado: solo entran socios y programadores.' : 'Local abierto: todos pueden volver a entrar.'));
    }

    /** Cambia de entorno: renueva la sesión y recarga la aplicación entera en el entorno nuevo. */
    public function simulacion(Request $request): RespuestaHttp
    {
        $usuario = $request->user();
        abort_unless(Entorno::puedeCambiar($usuario), 403, 'El entorno de trabajo lo elige solo el Programador.');
        $activa = $request->validate(['activa' => ['required', 'boolean']])['activa'];
        if ($activa && ! Entorno::demoVerificada()) {
            return back()->withErrors(['activa' => 'La base de demostración no está preparada. Ejecutá: php artisan demo:preparar']);
        }
        if ($activa) {
            // Usuarios y tipos de trabajo al día en la demo (solo agrega o actualiza).
            PreparadorDemo::sincronizar();
        }
        $anterior = Entorno::de($usuario);
        $usuario->forceFill(['preferencias' => array_merge((array) $usuario->preferencias, ['simulacion' => (bool) $activa])])->save();

        if ($anterior !== Entorno::de($usuario)) {
            Auditoria::registrar('entorno.cambio', $usuario, ['entorno' => $anterior], ['entorno' => Entorno::de($usuario)]);
        }
        $request->session()->regenerate();
        $request->session()->flash('success', $activa
            ? 'Entorno DEMO: trabajás con datos ficticios. Los datos reales no se tocan.'
            : 'Entorno PRODUCCIÓN: volviste a los datos reales.');

        return Inertia::location(route('panel.ajustes.preferencias'));
    }
}
