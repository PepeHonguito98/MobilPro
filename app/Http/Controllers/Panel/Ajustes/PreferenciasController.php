<?php

namespace App\Http\Controllers\Panel\Ajustes;

use App\Http\Controllers\Controller;
use App\Models\Auditoria;
use App\Models\User;
use App\Support\Ajustes\LocalCerrado;
use App\Support\Demo\ComparacionDemo;
use App\Support\Demo\CopiaReal;
use App\Support\Demo\Entorno;
use App\Support\Demo\ModoDemo;
use App\Support\Demo\PreparadorDemo;
use App\Support\Ordenes\Estrellas;
use App\Support\Permisos\Permisos;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response as RespuestaHttp;

/**
 * Preferencias del usuario (/panel/ajustes/preferencias) y selector de entorno de trabajo
 * (PRODUCCIÓN, DEMO o PRUEBA), exclusivo del Programador: para todo el sistema o solo para su cuenta.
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
            'bases' => Entorno::puedeCambiar($request->user()) ? self::bases($request->user(), $disponible) : null,
            // Límite de estrellas del taller por persona: lo ajusta solo el Programador.
            'estrellas' => self::esProgramador($request->user()) ? ['limite' => Estrellas::limite(), 'maximo' => Estrellas::LIMITE_MAXIMO] : null,
        ]);
    }

    /** Cuántas órdenes puede marcar con estrella cada persona a la vez. Solo el Programador. */
    public function estrellas(Request $request): RedirectResponse
    {
        abort_unless(self::esProgramador($request->user()), 403, 'Solo el Programador cambia el límite de estrellas.');
        $limite = (int) $request->validate(['limite' => ['required', 'integer', 'min:1', 'max:'.Estrellas::LIMITE_MAXIMO]])['limite'];
        Estrellas::cambiarLimite($limite, $request->user());

        return back()->with('success', "Cada persona puede marcar hasta {$limite} órdenes con estrella.");
    }

    private static function esProgramador(User $usuario): bool
    {
        return $usuario->estaActivo() && Permisos::rol($usuario) === 'admin_programador';
    }

    /** Cierra o abre el local: cerrado, solo socios y programadores usan el sistema. */
    public function local(Request $request): RedirectResponse
    {
        abort_unless(LocalCerrado::puedePasar($request->user()), 403, 'Solo un socio o el Programador cierra o abre el local.');
        $cerrar = (bool) $request->validate(['cerrado' => ['required', 'boolean']])['cerrado'];
        $cambio = LocalCerrado::cambiar($cerrar, $request->user());

        return back()->with('success', ($cambio ? '' : 'Ya estaba así. ').($cerrar ? 'Local cerrado: solo entran socios y programadores.' : 'Local abierto: todos pueden volver a entrar.'));
    }

    /**
     * Cambia de base: para todo el sistema o solo para la cuenta (sin entorno: la del sistema). Renueva la sesión y recarga
     * la aplicación entera; las pestañas de los demás se recargan solas en su próximo pedido.
     */
    public function simulacion(Request $request): RespuestaHttp
    {
        $usuario = $request->user();
        abort_unless(Entorno::puedeCambiar($usuario), 403, 'La base de trabajo la elige solo el Programador.');
        $datos = $request->validate([
            'alcance' => ['required', Rule::in(['propio', 'sistema'])],
            'entorno' => ['nullable', 'required_if:alcance,sistema', Rule::in(array_keys(Entorno::ENTORNOS))],
        ]);
        $elegido = $datos['entorno'] ?? null;
        $destino = $elegido ?? Entorno::delSistema();
        if (! Entorno::verificada($destino)) {
            return back()->withErrors(['entorno' => $destino === Entorno::DEMO
                ? 'La base de demostración no está preparada. Ejecutá: php artisan demo:preparar'
                : 'La base '.Entorno::ENTORNOS[$destino].' no está disponible. Creá primero la copia.']);
        }
        if ($destino === Entorno::DEMO) {
            // Usuarios y tipos de trabajo al día en la demo (solo agrega o actualiza).
            PreparadorDemo::sincronizar();
        }
        $nombre = Entorno::ENTORNOS[$destino];
        if ($datos['alcance'] === 'sistema') {
            Entorno::elegirDelSistema($destino, $usuario);
            $mensaje = "Todo el sistema trabaja ahora en {$nombre}."
                .(($propio = Entorno::propio($usuario)) !== null && $propio !== $destino ? ' Vos seguís en '.Entorno::ENTORNOS[$propio].'.' : '');
        } else {
            $anterior = Entorno::de($usuario);
            Entorno::elegirPropio($usuario, $elegido);
            if ($anterior !== $destino) {
                Auditoria::registrar('entorno.cambio', $usuario, ['entorno' => $anterior], ['entorno' => $destino]);
            }
            $mensaje = "Ahora trabajás en {$nombre}.".($destino === Entorno::PRODUCCION ? '' : ' Los datos reales no se tocan.');
        }
        $request->session()->regenerate();
        $request->session()->flash('success', $mensaje);

        return Inertia::location(route('panel.ajustes.preferencias'));
    }

    /** Crea la base PRUEBA como copia de la real, o reemplaza la anterior. */
    public function copiar(Request $request): RedirectResponse
    {
        abort_unless(Entorno::puedeCambiar($request->user()), 403, 'La copia la hace solo el Programador.');
        try {
            $r = CopiaReal::copiar($request->user());
        } catch (RuntimeException $e) {
            report($e);

            return back()->withErrors(['copia' => $e->getMessage()]);
        }

        return back()->with('success', 'Base PRUEBA lista: '.number_format($r['filas'], 0, ',', '.')." registros y {$r['archivos']} archivos copiados.");
    }

    /** @return array{sistema: string, propia: ?string, opciones: list<array{clave: string, nombre: string, disponible: bool, pendientes: int}>, copia: ?string} */
    private static function bases(User $usuario, bool $demo): array
    {
        $copia = CopiaReal::fechaTexto();
        $disponible = [Entorno::PRODUCCION => true, Entorno::DEMO => $demo, Entorno::PRUEBA => $copia !== null];

        return [
            'sistema' => Entorno::delSistema(),
            'propia' => Entorno::propio($usuario),
            'opciones' => array_map(fn (string $clave) => [
                'clave' => $clave,
                'nombre' => Entorno::ENTORNOS[$clave],
                'disponible' => $disponible[$clave],
                // Con migraciones sin aplicar, la base no tiene las funciones nuevas de la real.
                'pendientes' => $clave !== Entorno::PRODUCCION && $disponible[$clave] ? count(ComparacionDemo::migracionesPendientes(Entorno::conexion($clave))) : 0,
            ], array_keys(Entorno::ENTORNOS)),
            'copia' => $copia,
        ];
    }
}
