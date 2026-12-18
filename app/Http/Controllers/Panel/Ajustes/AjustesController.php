<?php

namespace App\Http\Controllers\Panel\Ajustes;

use App\Http\Controllers\Controller;
use App\Models\Alicuota;
use App\Models\Falla;
use App\Models\MedioPago;
use App\Models\TipoEquipo;
use App\Models\TipoTrabajo;
use App\Models\User;
use App\Support\Ajustes\Apariencia;
use App\Support\Ajustes\Negocio;
use App\Support\Ajustes\Telefonia;
use App\Support\Demo\Entorno;
use App\Support\Demo\ModoDemo;
use App\Support\Esquema\Correcciones;
use App\Support\Esquema\Etapa22;
use App\Support\Esquema\Etapa3A;
use App\Support\Novedades\Novedades;
use App\Support\Ordenes\TiposEquipo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Ajustes del sistema (/panel/ajustes, etapa 13): apariencia (logos y colores), tipos de
 * trabajo y datos del negocio. Siempre trabaja sobre la base real (el modo simulación no
 * aplica acá).
 *
 * Etapa 16A: cada ruta exige su capacidad ("ajustes.sistema" para la apariencia,
 * "ajustes.negocio" para negocio y tipos de trabajo). Los usuarios, roles y permisos se
 * mudaron a Administración → Usuarios (UsuarioController).
 */
#[Middleware('auth')]
#[Middleware('verified')]
class AjustesController extends Controller
{
    public function index(Request $request): Response
    {
        $usuario = $request->user();
        $sistema = $usuario->can('ajustes.sistema');
        $negocio = $usuario->can('ajustes.negocio');
        $impuestos = $usuario->can('ajustes.impuestos');
        abort_unless($sistema || $negocio || $impuestos, 403, 'No tenés acceso a los ajustes.');

        return Inertia::render('Ajustes/Index', [
            'puede_sistema' => $sistema,
            'puede_negocio' => $negocio,
            // Etapa 3A: alícuotas del desglose impositivo (vacío si la base no está migrada).
            'puede_impuestos' => $impuestos,
            'alicuotas_disponible' => Etapa3A::migrada(),
            'alicuotas' => Etapa3A::migrada()
                ? Alicuota::query()->orderByDesc('activa')->orderBy('nombre')->get()->map(fn (Alicuota $a) => ['id' => $a->id, 'nombre' => $a->nombre,
                    'tasa' => number_format((float) $a->getRawOriginal('tasa'), 2, '.', ''), 'activa' => $a->activa])->values()
                : [],
            'puede_usuarios' => $usuario->can('usuarios.administrar'),
            'apariencia' => Apariencia::paraAjustes(),
            'tipos_trabajo' => TipoTrabajo::query()->withCount('ordenes')->orderBy('orden')->orderBy('nombre')->get()
                ->map(fn (TipoTrabajo $t) => ['id' => $t->id, 'nombre' => $t->nombre, 'activo' => $t->activo, 'orden' => $t->orden, 'ordenes' => $t->ordenes_count,
                    'grupo' => $t->grupo ?? 'generales'])->values(),
            'grupos_trabajo' => TipoTrabajo::GRUPOS,
            // Etapa 22: tipos de equipo y su catálogo de fallas (vacío si la base no está migrada).
            // Aislamiento: con la simulación activa, los de la base demo (los que usan sus órdenes).
            'tipos_equipo' => self::enBaseOperativa($usuario, fn () => TiposEquipo::paraAjustes()),
            'tipos_equipo_disponibles' => self::enBaseOperativa($usuario, fn () => Etapa22::migrada()),
            'identificaciones' => TipoEquipo::IDENTIFICACIONES,
            // Etapa 17A: medios de pago configurables (los de sistema no se desactivan).
            // Aislamiento: con la simulación activa se ven y editan los de la base demo.
            'medios_pago' => MedioPago::on($con = self::conexionMedios($usuario))->orderBy('orden')->orderBy('id')->get()
                ->map(fn (MedioPago $m) => ['id' => $m->id, 'clave' => $m->clave, 'nombre' => $m->nombre, 'activo' => $m->activo,
                    'sistema' => $m->sistema, 'orden' => $m->orden,
                    // Correcciones funcionales: recargo del medio (se suma al cobrar una orden).
                    'recargo_porcentaje' => Correcciones::migrada($con) ? (string) ($m->recargo_porcentaje ?? '0') : null])->values(),
            'recargos_disponibles' => Correcciones::migrada($con),
            'medios_base' => ($e = Entorno::de($usuario)) === Entorno::PRODUCCION ? 'real' : $e,
            // Etapa 15: Ajustes avanzados → datos y horarios del negocio.
            'negocio' => Negocio::leer(),
            // Correcciones funcionales: reglas para normalizar teléfonos y armar enlaces de WhatsApp.
            'telefonos' => Telefonia::leer() + ['paises' => Telefonia::PAISES],
            'demo_disponible' => ModoDemo::disponible(),
            // Novedades del sistema (capturas de lo que cambió): se activan acá. Solo con «ajustes.sistema». No se llama «novedades»: pisaría la compartida.
            'novedades_ajustes' => $sistema ? Novedades::paraAjustes() : null,
        ]);
    }

    public function colores(Request $request): RedirectResponse
    {
        $datos = $request->validate([
            'principal' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'secundario' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'acento' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'perfil' => IdentidadController::reglaPerfil(),
        ], ['regex' => 'Elegí un color válido (#RRGGBB).']);
        Apariencia::guardarColores($datos, $request->user(), $datos['perfil'] ?? null);

        return back()->with('success', 'Colores guardados.');
    }

    /**
     * Etapa 15: nombre comercial y horarios del negocio (Ajustes avanzados). Etapa 21.6:
     * un horario por día («semana»); el formato anterior (mismos días y una franja) se
     * sigue aceptando y se convierte. Etapa 21.7: dirección de los términos y condiciones.
     */
    public function negocio(Request $request): RedirectResponse
    {
        if (! $request->has('semana')) {
            $abiertos = $request->filled('apertura') ? array_map('intval', (array) $request->input('dias', [])) : [];
            $legado = $request->validate([
                'dias' => ['array', 'max:7', 'required_with:apertura'],
                'dias.*' => ['integer', 'between:1,7', 'distinct'],
                'apertura' => ['nullable', 'date_format:H:i', 'required_with:cierre'],
                'cierre' => ['nullable', 'date_format:H:i', 'required_with:apertura', 'after:apertura'],
            ], [
                'dias.required_with' => 'Elegí al menos un día de atención.', 'apertura.required_with' => 'Escribí la hora de apertura.',
                'cierre.required_with' => 'Escribí la hora de cierre.', 'cierre.after' => 'El cierre tiene que ser después de la apertura.',
                'apertura.date_format' => 'Escribí la hora como HH:MM.', 'cierre.date_format' => 'Escribí la hora como HH:MM.',
            ]);
            $request->merge(['semana' => collect(Negocio::DIAS)->map(fn ($_, $dia) => in_array($dia, $abiertos, true)
                ? ['abierto' => true, 'apertura' => $legado['apertura'] ?? null, 'cierre' => $legado['cierre'] ?? null]
                : ['abierto' => false, 'apertura' => null, 'cierre' => null])->all()]);
        }
        $datos = $request->validate(Negocio::reglas(), Negocio::mensajes());
        Negocio::guardar($datos, $request->user());

        return back()->with('success', 'Datos del negocio guardados.');
    }

    /** Correcciones funcionales: reglas de numeración telefónica (Ajustes → Teléfonos y WhatsApp). */
    public function telefonos(Request $request): RedirectResponse
    {
        $datos = $request->validate(Telefonia::reglas(), [
            'codigo_pais.regex' => 'El código de país tiene de 1 a 3 dígitos (Argentina: 54).',
            'digitos_nacionales.*' => 'La cantidad de dígitos del número nacional va de 6 a 13 (Argentina: 10).',
            '*.regex' => 'Escribí solo dígitos (hasta 2).',
            'whatsapp_url.*' => 'Escribí una dirección https válida (ej.: https://wa.me/).',
        ]);
        Telefonia::guardar($datos, $request->user());

        return back()->with('success', 'Reglas de teléfonos guardadas. Se aplican a los números nuevos y a los que se muestran sin normalizar.');
    }

    public function restaurarColores(Request $request): RedirectResponse
    {
        $datos = $request->validate(['perfil' => IdentidadController::reglaPerfil()]);
        Apariencia::restaurarColores($request->user(), $datos['perfil'] ?? null);

        return back()->with('success', 'Se restauraron los colores originales.');
    }

    public function logo(Request $request, string $tipo): RedirectResponse
    {
        abort_unless(array_key_exists($tipo, Apariencia::LOGOS), 404);
        $datos = $request->validate([
            'perfil' => IdentidadController::reglaPerfil(),
            'logo' => ['required', 'file', 'mimes:png,jpg,jpeg,webp', 'mimetypes:image/png,image/jpeg,image/webp', 'max:1024',
                'dimensions:min_width=16,min_height=16,max_width=2000,max_height=2000'],
        ], [
            'logo.mimes' => 'El logo tiene que ser PNG, JPG o WebP.',
            'logo.mimetypes' => 'El logo tiene que ser PNG, JPG o WebP.',
            'logo.max' => 'El logo no puede superar 1 MB.',
            'logo.dimensions' => 'El logo tiene que medir entre 16 y 2000 píxeles por lado.',
        ]);
        Apariencia::guardarLogo($tipo, $request->file('logo'), $request->user(), $datos['perfil'] ?? null);

        return back()->with('success', 'Logo actualizado.');
    }

    public function quitarLogo(Request $request, string $tipo): RedirectResponse
    {
        abort_unless(array_key_exists($tipo, Apariencia::LOGOS), 404);
        $datos = $request->validate(['perfil' => IdentidadController::reglaPerfil()]);
        Apariencia::quitarLogo($tipo, $request->user(), $datos['perfil'] ?? null);

        return back()->with('success', 'Se volvió al logo predeterminado.');
    }

    public function tipoStore(Request $request): RedirectResponse
    {
        $datos = $request->validate([
            'nombre' => ['required', 'string', 'min:3', 'max:80', Rule::unique('tipos_trabajo', 'nombre')],
            'grupo' => ['nullable', Rule::in(array_keys(TipoTrabajo::GRUPOS))],
        ], ['nombre.unique' => 'Ya existe un tipo de trabajo con ese nombre.']);
        TipoTrabajo::create(['nombre' => trim($datos['nombre']), 'activo' => true, 'orden' => (int) TipoTrabajo::max('orden') + 10,
            'grupo' => $datos['grupo'] ?? 'generales']);

        return back()->with('success', 'Tipo de trabajo agregado.');
    }

    public function tipoUpdate(Request $request, TipoTrabajo $tipo): RedirectResponse
    {
        $datos = $request->validate([
            'nombre' => ['required', 'string', 'min:3', 'max:80', Rule::unique('tipos_trabajo', 'nombre')->ignore($tipo->id)],
            'activo' => ['required', 'boolean'],
            'orden' => ['required', 'integer', 'min:0', 'max:9999'],
            'grupo' => ['nullable', Rule::in(array_keys(TipoTrabajo::GRUPOS))],
        ], ['nombre.unique' => 'Ya existe un tipo de trabajo con ese nombre.']);
        // No se borran: un tipo usado por órdenes se desactiva y deja de ofrecerse.
        $tipo->update(['nombre' => trim($datos['nombre']), 'activo' => $datos['activo'], 'orden' => $datos['orden']]
            + (isset($datos['grupo']) ? ['grupo' => $datos['grupo']] : []));

        return back()->with('success', 'Tipo de trabajo actualizado.');
    }

    /**
     * Etapa 22: agrega un tipo de equipo (la clave sale del nombre y no cambia).
     * Aislamiento: igual que los medios de pago, con la simulación activa se trabaja sobre
     * los tipos de la base demo (son los que usan sus órdenes); si no, sobre los reales.
     */
    public function equipoStore(Request $request): RedirectResponse
    {
        return self::enBaseOperativa($request->user(), function () use ($request) {
            Etapa22::exigir();
            $datos = $request->validate([
                'nombre' => ['required', 'string', 'min:3', 'max:60'],
                'identificacion' => ['required', Rule::in(array_keys(TipoEquipo::IDENTIFICACIONES))],
            ]);
            TiposEquipo::crearTipo($datos['nombre'], $datos['identificacion']);

            return back()->with('success', 'Tipo de equipo agregado.');
        });
    }

    /** Etapa 22: los tipos no se borran; desactivado deja de ofrecerse y las órdenes viejas lo siguen mostrando. */
    public function equipoUpdate(Request $request, int $tipo): RedirectResponse
    {
        return self::enBaseOperativa($request->user(), function () use ($request, $tipo) {
            Etapa22::exigir();
            $tipo = TipoEquipo::query()->findOrFail($tipo);
            $datos = $request->validate([
                'nombre' => ['required', 'string', 'min:3', 'max:60', Rule::unique('tipos_equipo', 'nombre')->ignore($tipo->id)],
                'identificacion' => ['required', Rule::in(array_keys(TipoEquipo::IDENTIFICACIONES))],
                'activo' => ['required', 'boolean'],
                'orden' => ['required', 'integer', 'min:0', 'max:9999'],
            ], ['nombre.unique' => 'Ya existe un tipo de equipo con ese nombre.']);
            if (! $datos['activo'] && TipoEquipo::query()->where('activo', true)->whereKeyNot($tipo->id)->doesntExist()) {
                return back()->withErrors(['activo' => 'Tiene que quedar al menos un tipo de equipo activo.']);
            }
            $tipo->update(['nombre' => trim($datos['nombre']), 'identificacion' => $datos['identificacion'], 'activo' => $datos['activo'], 'orden' => $datos['orden']]);

            return back()->with('success', 'Tipo de equipo actualizado.');
        });
    }

    public function fallaStore(Request $request, int $tipo): RedirectResponse
    {
        return self::enBaseOperativa($request->user(), function () use ($request, $tipo) {
            Etapa22::exigir();
            $tipo = TipoEquipo::query()->findOrFail($tipo);
            $datos = $request->validate(['nombre' => ['required', 'string', 'min:3', 'max:80']]);
            TiposEquipo::crearFalla($tipo, $datos['nombre']);

            return back()->with('success', 'Falla agregada.');
        });
    }

    /** Las fallas tampoco se borran: las órdenes que ya la tienen la conservan. */
    public function fallaUpdate(Request $request, int $falla): RedirectResponse
    {
        return self::enBaseOperativa($request->user(), function () use ($request, $falla) {
            Etapa22::exigir();
            $falla = Falla::query()->findOrFail($falla);
            $datos = $request->validate([
                'nombre' => ['required', 'string', 'min:3', 'max:80',
                    Rule::unique('fallas', 'nombre')->where('tipo_equipo_id', $falla->tipo_equipo_id)->ignore($falla->id)],
                'activo' => ['required', 'boolean'],
            ], ['nombre.unique' => 'Ese tipo de equipo ya tiene esa falla.']);
            $falla->update(['nombre' => trim($datos['nombre']), 'activo' => $datos['activo']]);

            return back()->with('success', 'Falla actualizada.');
        });
    }

    /**
     * Etapa 22: ejecuta sobre la base de las operaciones de la persona (la demo si trabaja en
     * simulación; si no, la real). Ajustes no cambia de base por sí solo (ver AplicarModoSimulacion).
     *
     * @template T
     *
     * @param  callable(): T  $accion
     * @return T
     */
    private static function enBaseOperativa(?User $usuario, callable $accion): mixed
    {
        $entorno = Entorno::de($usuario);

        return $entorno === Entorno::PRODUCCION ? $accion() : ModoDemo::usar($accion, $entorno);
    }

    /** Etapa 17A: agrega un medio de pago. La clave se genera del nombre y no cambia nunca. */
    public function medioStore(Request $request): RedirectResponse
    {
        $con = self::conexionMedios($request->user());
        $datos = $request->validate([
            'nombre' => ['required', 'string', 'min:3', 'max:60', Rule::unique($con.'.medios_pago', 'nombre')],
        ], ['nombre.unique' => 'Ya existe un medio de pago con ese nombre.']);
        $nombre = trim($datos['nombre']);
        $base = substr(Str::slug($nombre, '_'), 0, 16) ?: 'medio';
        $clave = $base;
        for ($i = 2; MedioPago::on($con)->where('clave', $clave)->exists(); $i++) {
            $clave = substr($base, 0, 16).'_'.$i;
        }
        MedioPago::on($con)->create(['clave' => $clave, 'nombre' => $nombre, 'activo' => true, 'orden' => (int) MedioPago::on($con)->max('orden') + 10]);

        return back()->with('success', 'Medio de pago agregado.');
    }

    /** Cambia nombre, posición o estado. Los medios de sistema no se desactivan; ninguno se borra. */
    public function medioUpdate(Request $request, int $medio): RedirectResponse
    {
        // Se busca en la base activa (real, o demo con la simulación activa): nunca se cruza.
        $con = self::conexionMedios($request->user());
        $medio = MedioPago::on($con)->findOrFail($medio);
        $datos = $request->validate([
            'nombre' => ['required', 'string', 'min:3', 'max:60', Rule::unique($con.'.medios_pago', 'nombre')->ignore($medio->id)],
            'activo' => ['required', 'boolean'],
            'orden' => ['required', 'integer', 'min:0', 'max:9999'],
            'recargo_porcentaje' => ['nullable', 'numeric', 'min:0', 'max:100', 'regex:/^\d{1,3}(\.\d{1,2})?$/'],
        ], ['nombre.unique' => 'Ya existe un medio de pago con ese nombre.', 'recargo_porcentaje.*' => 'El recargo va de 0 a 100 % (hasta 2 decimales).']);
        if ($medio->sistema && ! $datos['activo']) {
            return back()->withErrors(['activo' => 'Los medios de pago del sistema no se pueden desactivar.']);
        }
        $cambios = ['nombre' => trim($datos['nombre']), 'activo' => $datos['activo'], 'orden' => $datos['orden']];
        if (($datos['recargo_porcentaje'] ?? null) !== null && Correcciones::migrada($con)) {
            $cambios['recargo_porcentaje'] = $datos['recargo_porcentaje'];
        }
        $medio->update($cambios);

        return back()->with('success', 'Medio de pago actualizado.');
    }

    /**
     * Conexión de los medios de pago: la de la base en la que trabaja la persona (DEMO y PRUEBA usan
     * su propia configuración y no tocan los recargos reales).
     */
    private static function conexionMedios(?User $usuario): string
    {
        // Con la base elegida caída no se llega hasta acá (AplicarModoSimulacion).
        return Entorno::conexion(Entorno::de($usuario));
    }
}
