<?php

namespace App\Http\Controllers\Panel\Finanzas;

use App\Http\Controllers\Controller;
use App\Models\CajaMovimiento;
use App\Models\CuentaFinanciera;
use App\Models\Extracto;
use App\Models\ExtractoLinea;
use App\Support\Clientes\Dinero;
use App\Support\Demo\Entorno;
use App\Support\Esquema\Etapa1Tesoreria;
use App\Support\Tesoreria\Conciliacion;
use App\Support\Tesoreria\Cuentas;
use App\Support\Tesoreria\Extractos;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Extractos y conciliación bancaria (plan maestro económico, etapa 1). Importador CSV genérico con
 * vista previa y conciliación manual línea por línea. Exige «tesoreria.conciliar» para operar.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class ConciliacionController extends Controller
{
    private const REGLAS_ARCHIVO = ['archivo' => ['required', 'file', 'mimes:csv,txt', 'max:5120']];

    public function index(Request $request): Response
    {
        $migrada = Etapa1Tesoreria::migrada();
        $cuentas = Cuentas::listar();
        $cuenta = $migrada ? CuentaFinanciera::query()->find((int) $request->query('cuenta')) ?? CuentaFinanciera::query()->where('activa', true)->orderBy('orden')->orderBy('nombre')->first() : null;
        $estado = in_array($request->query('estado'), ['pendientes', 'conciliadas', 'todas'], true) ? (string) $request->query('estado') : 'pendientes';

        $lineas = null;
        if ($cuenta !== null) {
            $lineas = ExtractoLinea::query()->where('cuenta_financiera_id', $cuenta->id)
                ->when($estado === 'pendientes', fn ($q) => $q->whereNull('caja_movimiento_id'))
                ->when($estado === 'conciliadas', fn ($q) => $q->whereNotNull('caja_movimiento_id'))
                ->orderByDesc('fecha')->orderByDesc('id')->paginate(40)->withQueryString()
                ->through(fn (ExtractoLinea $l) => [
                    'id' => $l->id, 'fecha' => $l->fecha->format('d/m/Y'), 'descripcion' => $l->descripcion, 'referencia' => $l->referencia,
                    'importe' => Dinero::normalizar($l->getRawOriginal('importe')), 'saldo' => $l->saldo === null ? null : Dinero::normalizar($l->getRawOriginal('saldo')),
                    'conciliada' => $l->caja_movimiento_id !== null, 'movimiento_id' => $l->caja_movimiento_id,
                    'candidatos' => $l->caja_movimiento_id === null ? Conciliacion::candidatos($l) : [],
                ]);
        }

        return Inertia::render('Finanzas/Conciliacion', [
            'disponible' => $migrada,
            'cuentas' => collect($cuentas)->map(fn ($c) => ['valor' => (string) $c['id'], 'texto' => $c['nombre']])->values(),
            'cuenta' => $cuenta?->id,
            'estado' => $estado,
            'lineas' => $lineas,
            'resumen' => $cuenta === null ? null : Conciliacion::resumen($cuenta),
            'extractos' => $cuenta === null ? [] : Extracto::query()->where('cuenta_financiera_id', $cuenta->id)->orderByDesc('id')->limit(10)->get()
                ->map(fn ($e) => ['id' => $e->id, 'archivo' => $e->nombre_archivo, 'lineas' => $e->lineas, 'desde' => $e->desde?->format('d/m/Y'), 'hasta' => $e->hasta?->format('d/m/Y'), 'fecha' => $e->created_at?->format('d/m/Y H:i')])->values(),
            'vista_previa' => session('vista_previa'),
            'formatos_fecha' => collect(Extractos::FORMATOS_FECHA)->map(fn ($t, $v) => ['valor' => $v, 'texto' => $t])->values(),
            'delimitadores' => collect(Extractos::DELIMITADORES)->map(fn ($t, $v) => ['valor' => (string) $v, 'texto' => $t])->values(),
            'demo' => Entorno::dePrueba(),
        ]);
    }

    public function previsualizar(Request $request): RedirectResponse
    {
        $request->validate(self::REGLAS_ARCHIVO + ['cuenta_financiera_id' => ['required', 'integer']]);
        $lectura = Extractos::leer((string) $request->file('archivo')->get(), $request->input('mapeo', []));

        return back()->with('vista_previa', ['encabezado' => $lectura['encabezado'], 'filas' => array_slice($lectura['filas'], 0, 15), 'total' => count($lectura['filas']),
            'errores' => $lectura['errores'], 'columnas' => $lectura['columnas']]);
    }

    public function importar(Request $request): RedirectResponse
    {
        $d = $request->validate(self::REGLAS_ARCHIVO + ['cuenta_financiera_id' => ['required', 'integer'], 'observaciones' => ['nullable', 'string', 'max:500']]);
        $cuenta = CuentaFinanciera::query()->where('activa', true)->findOrFail((int) $d['cuenta_financiera_id']);
        $archivo = $request->file('archivo');
        $e = Extractos::importar($cuenta, $archivo->getClientOriginalName(), (string) $archivo->get(), $request->input('mapeo', []), $d['observaciones'] ?? null, $request->user());

        return back()->with('success', "Extracto importado: {$e->lineas} línea(s) nuevas.");
    }

    public function conciliar(Request $request, ExtractoLinea $linea): RedirectResponse
    {
        $d = $request->validate(['movimiento_id' => ['required', 'integer']]);
        Conciliacion::conciliar($linea, CajaMovimiento::query()->findOrFail((int) $d['movimiento_id']), $request->user());

        return back()->with('success', 'Línea conciliada.');
    }

    public function deshacer(Request $request, ExtractoLinea $linea): RedirectResponse
    {
        Conciliacion::deshacer($linea, $request->user());

        return back()->with('success', 'Conciliación deshecha.');
    }
}
