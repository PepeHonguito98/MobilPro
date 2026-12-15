<?php

namespace App\Http\Controllers\Panel\Finanzas;

use App\Http\Controllers\Controller;
use App\Models\GastoCategoria;
use App\Models\GastoRecurrente;
use App\Models\MedioPago;
use App\Models\Proveedor;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Demo\ModoDemo;
use App\Support\Esquema\Etapa2Compras;
use App\Support\Finanzas\CuentasPorPagar;
use App\Support\Finanzas\Divisas;
use App\Support\Finanzas\GastosRecurrentes;
use App\Support\Tesoreria\Cuentas;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Inertia\Inertia;
use Inertia\Response;

/** Cuentas por pagar y gastos recurrentes (plan maestro económico, etapa 2). */
#[Middleware('auth')]
#[Middleware('verified')]
class PorPagarController extends Controller
{
    public function index(): Response
    {
        $migrada = Etapa2Compras::migrada();
        $opcion = fn ($c, string $v, string $t) => $c->map(fn ($x) => ['valor' => (string) $x->{$v}, 'texto' => $x->{$t}])->values();

        return Inertia::render('Finanzas/PorPagar', [
            'tramos' => CuentasPorPagar::TRAMOS,
            'resumen' => CuentasPorPagar::resumen(),
            'recurrentes_disponible' => $migrada,
            'recurrentes' => $migrada ? GastoRecurrente::query()->with(['categoria:id,nombre', 'proveedor:id,nombre'])->orderByDesc('activo')->orderBy('proxima_fecha')->get()->map(fn ($g) => [
                'id' => $g->id, 'descripcion' => $g->descripcion, 'categoria' => $g->categoria?->nombre, 'proveedor' => $g->proveedor?->nombre,
                'importe' => $g->importe === null ? null : Dinero::normalizar((string) $g->getRawOriginal('importe')), 'medio' => $g->medio, 'periodicidad' => GastoRecurrente::PERIODICIDADES[$g->periodicidad] ?? $g->periodicidad,
                // Cuenta habitual y, si es en divisa, la cantidad habitual.
                'cuenta_id' => isset($g->getAttributes()['cuenta_financiera_id']) ? (string) $g->getAttributes()['cuenta_financiera_id'] : null,
                'moneda' => $g->getAttributes()['moneda'] ?? null,
                'importe_moneda' => isset($g->getAttributes()['importe_moneda']) ? Dinero::normalizar((string) $g->getAttributes()['importe_moneda']) : null,
                'proxima' => $g->proxima_fecha->format('Y-m-d'), 'proxima_texto' => $g->proxima_fecha->format('d/m/Y'), 'activo' => $g->activo,
                'toca' => $g->activo && $g->proxima_fecha->format('Y-m-d') <= now(CuentaCorriente::ZONA)->format('Y-m-d'),
            ])->values() : [],
            'categorias' => $opcion(GastoCategoria::query()->where('activo', true)->orderBy('nombre')->get(['id', 'nombre']), 'id', 'nombre'),
            'proveedores' => $opcion(Proveedor::query()->where('activo', true)->orderBy('nombre')->get(['id', 'nombre']), 'id', 'nombre'),
            'medios' => collect(MedioPago::opciones())->map(fn ($t, $v) => ['valor' => $v, 'texto' => $t])->values(),
            // Cuenta de la que sale el pago (en pesos o en divisa) y las divisas con su valor cargado.
            'cuentas' => Cuentas::paraPago(),
            'divisas' => Divisas::opciones(),
            'cuenta_habitual' => Etapa2Compras::conDivisa(),
            'periodicidades' => collect(GastoRecurrente::PERIODICIDADES)->map(fn ($t, $v) => ['valor' => $v, 'texto' => $t])->values(),
            'hoy' => now(CuentaCorriente::ZONA)->format('Y-m-d'),
            'demo' => ModoDemo::activo(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $d = $request->only('descripcion', 'categoria_id', 'proveedor_id', 'importe', 'medio', 'periodicidad', 'proxima_fecha', 'cuenta_financiera_id', 'importe_moneda');
        $d['importe_moneda'] = ($d['importe_moneda'] ?? '') === '' ? null : Dinero::desdeEntrada($d['importe_moneda']);
        $d['importe'] = ($d['importe'] ?? '') === '' ? null : Dinero::desdeEntrada($d['importe']);
        GastosRecurrentes::crear($d, $request->user());

        return back()->with('success', 'Gasto recurrente agregado. No se registra solo: cuando toque, lo confirmás vos.');
    }

    public function activar(Request $request, GastoRecurrente $gasto): RedirectResponse
    {
        GastosRecurrentes::activar($gasto, $request->boolean('activo'));

        return back()->with('success', 'Plantilla actualizada.');
    }

    public function registrar(Request $request, GastoRecurrente $gasto): RedirectResponse
    {
        $d = $request->validate(['importe' => ['nullable', 'string', 'max:20'], 'medio' => ['nullable', 'string'], 'omitir' => ['nullable', 'boolean'],
            'cuenta_financiera_id' => ['nullable', 'integer'], 'importe_moneda' => ['nullable', 'string', 'max:20'], 'cotizacion' => ['nullable', 'string', 'max:20']]);
        GastosRecurrentes::registrar($gasto, ['importe' => ($d['importe'] ?? '') === '' ? null : Dinero::desdeEntrada($d['importe']), 'medio' => ($d['medio'] ?? '') ?: null, 'omitir' => (bool) ($d['omitir'] ?? false)]
            + array_intersect_key($d, array_flip(['cuenta_financiera_id', 'importe_moneda', 'cotizacion'])), $request->user());

        return back()->with('success', ($d['omitir'] ?? false) ? 'Se salteó este vencimiento.' : 'Gasto registrado.');
    }
}
