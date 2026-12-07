<?php

namespace App\Http\Controllers\Panel\Reseteo;

use App\Http\Controllers\Controller;
use App\Support\Reseteo\ReseteoDatos;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Administración → Reseteo de datos. Solo admin_programador (ReseteoDatos::autorizado), sin
 * importar lo que muestre el menú: cada acción vuelve a controlar el rol en el servidor.
 *
 * Contra dobles ejecuciones: cada carga de la página emite un token de un solo uso (sesión);
 * el POST lo consume aunque falle, y el servicio además toma un candado.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class ReseteoDatosController extends Controller
{
    private const TOKEN = 'reseteo_datos_token';

    public function index(Request $request): Response
    {
        $this->autorizar($request);
        $token = Str::random(40);
        $request->session()->put(self::TOKEN, $token);

        $conjuntos = [];
        foreach (ReseteoDatos::CONJUNTOS as $clave => $c) {
            $conjuntos[] = [
                'clave' => $clave,
                'nombre' => $c['nombre'],
                'borra' => $c['borra'],
                'arrastra' => $c['arrastra'],
                'tablas' => ReseteoDatos::vistaPrevia([$clave]),
            ];
        }

        return Inertia::render('Reseteo/Index', [
            'entorno' => ReseteoDatos::entorno(),
            'conjuntos' => $conjuntos,
            'conserva' => ReseteoDatos::CONSERVA,
            'palabra' => ReseteoDatos::PALABRA,
            'token' => $token,
            'resultado' => $request->session()->get('reseteo_resultado'),
        ]);
    }

    public function ejecutar(Request $request): RedirectResponse
    {
        $this->autorizar($request);
        // El token se consume siempre: un segundo envío del mismo formulario no hace nada.
        $esperado = $request->session()->pull(self::TOKEN);

        $datos = $request->validate([
            'conjuntos' => ['required', 'array', 'min:1'],
            'conjuntos.*' => ['string', Rule::in(array_keys(ReseteoDatos::CONJUNTOS))],
            'confirmacion' => ['required', 'string'],
            'base' => ['required', 'string'],
            'token' => ['required', 'string'],
        ], [
            'conjuntos.required' => 'Elegí al menos un conjunto de datos.',
            'conjuntos.min' => 'Elegí al menos un conjunto de datos.',
        ]);

        if (! is_string($esperado) || ! hash_equals($esperado, $datos['token'])) {
            throw ValidationException::withMessages(['token' => 'Esta confirmación ya se usó o venció. Revisá la pantalla y volvé a confirmar.']);
        }
        if ($datos['confirmacion'] !== ReseteoDatos::PALABRA) {
            throw ValidationException::withMessages(['confirmacion' => 'Escribí exactamente '.ReseteoDatos::PALABRA.' para confirmar.']);
        }
        // La base que vio la persona tiene que ser la misma sobre la que se va a operar
        // (por ejemplo, si cambió el modo simulación en otra pestaña).
        if ($datos['base'] !== ReseteoDatos::entorno()['base']) {
            throw ValidationException::withMessages(['base' => 'La base de datos cambió desde que abriste la pantalla. Revisala y volvé a confirmar.']);
        }

        try {
            $resultado = ReseteoDatos::ejecutar(array_values(array_unique($datos['conjuntos'])), $request->user());
        } catch (RuntimeException $e) {
            return redirect()->route('panel.reseteo.index')->with('error', $e->getMessage());
        }

        $total = array_sum($resultado['borrados']);
        $nombres = implode(', ', array_map(fn ($c) => ReseteoDatos::CONJUNTOS[$c]['nombre'], $resultado['conjuntos']));

        return redirect()->route('panel.reseteo.index')
            ->with('success', "Reseteo terminado en la base {$resultado['base']}: {$nombres}. Se borraron {$total} registros.")
            ->with('reseteo_resultado', $resultado);
    }

    private function autorizar(Request $request): void
    {
        abort_unless(ReseteoDatos::autorizado($request->user()), 403, 'Solo el admin programador puede resetear datos.');
    }
}
