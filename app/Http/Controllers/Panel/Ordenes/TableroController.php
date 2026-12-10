<?php

namespace App\Http\Controllers\Panel\Ordenes;

use App\Http\Controllers\Controller;
use App\Models\OrdenReparacion;
use App\Support\Demo\ModoDemo;
use App\Support\Ordenes\SectoresTaller;
use App\Support\Ordenes\TableroTaller;
use App\Support\Ordenes\Tecnicos;
use App\Support\Permisos\VistaPreviaRol;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Tablero del taller (etapa 17B): /panel/tablero.
 *
 * Vistas: «tablero» (todo lo que sigue en el taller, en columnas), «disponibles» (sin
 * técnico, para tomar) y «mias» (las órdenes del técnico, o las que recibió quien no es
 * técnico) y «otros» (etapa 21.4: con otro responsable). Tomar y liberar son acciones del técnico (capacidad ordenes.tomar) y pasan por
 * Tecnicos::tomar/liberar (atómico y con historial). Lee la base en uso (demo si la
 * simulación está activa).
 */
#[Middleware('auth')]
#[Middleware('verified')]
class TableroController extends Controller
{
    /** P01: «taller» (tablero único en cuatro sectores) es la vista principal; las demás siguen por URL. */
    public const VISTAS = ['taller', 'tablero', 'disponibles', 'mias', 'otros', 'intervencion'];

    public function index(Request $request): Response
    {
        $usuario = $request->user();
        $esTecnico = Tecnicos::veComoTecnico($usuario);
        $vista = in_array($request->query('vista'), self::VISTAS, true) ? $request->query('vista') : 'taller';
        $tecnico = (int) $request->query('tecnico', 0);
        $prioridad = array_key_exists((string) $request->query('prioridad'), OrdenReparacion::PRIORIDADES) ? (string) $request->query('prioridad') : '';
        $filtro = in_array($request->query('filtro'), SectoresTaller::FILTROS, true) ? (string) $request->query('filtro') : 'todas';

        if ($vista === 'taller') {
            $armado = SectoresTaller::armar($usuario, $filtro, $tecnico > 0 ? $tecnico : null);

            return Inertia::render('Tablero/Index', [
                'vista' => 'taller',
                'filtros' => ['tecnico' => $tecnico === 0 ? '' : (string) $tecnico, 'prioridad' => $prioridad, 'filtro' => $filtro],
                'sectores' => $armado['sectores'],
                'sectores_textos' => SectoresTaller::SECTORES,
                'columnas' => [],
                'tarjetas' => [],
                'recortado' => $armado['recortado'],
                'mias' => null,
                'es_tecnico' => $esTecnico,
                'puede_tomar' => VistaPreviaRol::muestra($usuario, 'ordenes.tomar') && Tecnicos::puedeTomar($usuario),
                'disponibles' => TableroTaller::disponibles(OrdenReparacion::query())->count(),
                'de_otros' => TableroTaller::deOtros(TableroTaller::consulta(), $usuario)->reorder()->count(),
                'a_cargo' => TableroTaller::aCargo(TableroTaller::consulta(), $usuario)->reorder()->count(),
                'intervencion' => TableroTaller::requierenIntervencion(TableroTaller::consulta(), $usuario)->reorder()->count(),
                'supervisa' => TableroTaller::muestraSupervision($usuario),
                'tecnicos' => Tecnicos::opciones(),
                'prioridades' => OrdenReparacion::PRIORIDADES,
                'demo' => ModoDemo::activo(),
                'puede_pactar' => VistaPreviaRol::muestra($usuario, 'ordenes.pactar'),
            ]);
        }

        $base = TableroTaller::consulta()
            ->when($tecnico > 0, fn ($q) => $q->where('tecnico_id', $tecnico))
            ->when($tecnico === -1, fn ($q) => $q->whereNull('tecnico_id'))
            ->when($prioridad !== '', fn ($q) => $q->where('prioridad', $prioridad));

        $tarjetas = [];
        $mias = null;
        if ($vista === 'mias') {
            // Etapa 22: «A mi cargo» también para quien no repara (responsable/supervisor) y lo que recibió.
            $mias = $esTecnico ? TableroTaller::misOrdenes($usuario) : ['recibidas' => TableroTaller::recibidasPor($usuario)->all()];
            if (! $esTecnico) {
                // Quien recibe equipos también puede tomarlos (asistente): los que tiene a su nombre.
                $mias['a_cargo'] = TableroTaller::consulta()->where('tecnico_id', $usuario->id)
                    ->limit(TableroTaller::LIMITE)->get()->map(fn (OrdenReparacion $o) => TableroTaller::tarjeta($o, $usuario))->all();
            }
            $mias['supervisadas'] = TableroTaller::consulta()->where('responsable_id', $usuario->id)
                ->where(fn ($q) => $q->whereNull('tecnico_id')->orWhere('tecnico_id', '!=', $usuario->id))
                ->limit(TableroTaller::LIMITE)->get()->map(fn (OrdenReparacion $o) => TableroTaller::tarjeta($o, $usuario))->all();
        } else {
            // Etapa 21.4: «De otros» = órdenes del taller que ya tienen otro responsable.
            $q = match ($vista) {
                'disponibles' => TableroTaller::disponibles($base),
                'otros' => TableroTaller::deOtros($base, $usuario),
                'intervencion' => TableroTaller::requierenIntervencion($base, $usuario),
                default => $base,
            };
            $filas = $q->limit(TableroTaller::LIMITE + 1)->get();
            $motivos = $vista === 'intervencion' ? TableroTaller::motivosIntervencion($filas->pluck('id')->all()) : [];
            $tarjetas = $filas->map(fn (OrdenReparacion $o) => TableroTaller::tarjeta($o, $usuario)
                + ($vista === 'intervencion' ? ['motivos' => array_values(array_filter([...($motivos[$o->id] ?? []), $o->atrasada() ? 'Atrasada' : null]))] : []))->all();
        }
        $recortado = count($tarjetas) > TableroTaller::LIMITE;

        return Inertia::render('Tablero/Index', [
            'vista' => $vista,
            'filtros' => ['tecnico' => $tecnico === 0 ? '' : (string) $tecnico, 'prioridad' => $prioridad],
            'columnas' => collect(TableroTaller::COLUMNAS)->map(fn ($t, $c) => ['clave' => $c, 'texto' => $t])->values(),
            'tarjetas' => array_slice($tarjetas, 0, TableroTaller::LIMITE),
            'recortado' => $recortado,
            'mias' => $mias,
            'es_tecnico' => $esTecnico,
            'puede_tomar' => VistaPreviaRol::muestra($usuario, 'ordenes.tomar') && Tecnicos::puedeTomar($usuario),
            'disponibles' => TableroTaller::disponibles(OrdenReparacion::query())->count(),
            'de_otros' => TableroTaller::deOtros(TableroTaller::consulta(), $usuario)->reorder()->count(),
            'a_cargo' => TableroTaller::aCargo(TableroTaller::consulta(), $usuario)->reorder()->count(),
            'intervencion' => TableroTaller::requierenIntervencion(TableroTaller::consulta(), $usuario)->reorder()->count(),
            'supervisa' => TableroTaller::muestraSupervision($usuario),
            'tecnicos' => Tecnicos::opciones(),
            'prioridades' => OrdenReparacion::PRIORIDADES,
            'demo' => ModoDemo::activo(),
        ]);
    }

    public function tomar(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        Tecnicos::tomar($orden, $request->user());

        // P01c: al tomarla se abre la orden para trabajarla (queda en «En trabajo» del tablero).
        return redirect()->route('panel.ordenes.show', $orden)->with('success', "Tomaste la orden {$orden->numero}: el reloj ya corre.");
    }

    public function liberar(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        // P01d: el motivo es opcional (si se escribe, queda en el historial).
        $datos = $request->validate(['motivo' => ['nullable', 'string', 'max:255']]);
        Tecnicos::liberar($orden, $request->user(), $datos['motivo'] ?? null);

        return back()->with('success', "Liberaste la orden {$orden->numero}: queda disponible para otro técnico.");
    }
}
