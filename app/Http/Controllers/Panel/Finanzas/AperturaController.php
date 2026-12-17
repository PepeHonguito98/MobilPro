<?php

namespace App\Http\Controllers\Panel\Finanzas;

use App\Http\Controllers\Controller;
use App\Models\CuentaContable;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Demo\Entorno;
use App\Support\Esquema\Etapa0Contable;
use App\Support\Finanzas\Apertura;
use App\Support\Finanzas\Contabilidad;
use App\Support\Tesoreria\Cuentas;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Puesta en marcha contable (plan maestro económico, hito H): fecha de inicio y asiento de apertura.
 * Los dos pasos se hacen una sola vez y con importes cargados por una persona. Exige
 * «contabilidad.administrar».
 */
#[Middleware('auth')]
#[Middleware('verified')]
class AperturaController extends Controller
{
    public function index(Request $request): Response
    {
        $disponible = Etapa0Contable::migrada();
        $inicio = $disponible ? Contabilidad::fechaInicio() : null;
        $fecha = (string) $request->query('fecha', $inicio ?? now(CuentaCorriente::ZONA)->format('Y-m-d'));
        $apertura = $disponible ? Apertura::existente() : null;

        return Inertia::render('Finanzas/Apertura', [
            'disponible' => $disponible,
            'inicio' => $inicio,
            'impacto' => $disponible && $inicio === null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) ? Contabilidad::impactoDeInicio($fecha) : null,
            'fecha' => $fecha,
            'apertura' => $apertura === null ? null : ['numero' => $apertura->numero, 'total' => Dinero::normalizar((string) $apertura->getRawOriginal('total')), 'fecha' => $apertura->fecha->format('d/m/Y')],
            'cuentas_financieras' => $inicio === null || $apertura !== null ? [] : collect(Cuentas::listar(true))->filter(fn ($c) => $c['moneda'] === 'ARS')->map(fn ($c) => ['valor' => (string) $c['id'], 'texto' => "{$c['nombre']} ({$c['medio_texto']})"])->values(),
            'cuentas' => $inicio === null || $apertura !== null ? [] : CuentaContable::query()->where('imputable', true)->where('activa', true)->where('codigo', 'not like', '1.1%')
                ->orderBy('codigo')->get(['id', 'codigo', 'nombre'])->map(fn ($c) => ['valor' => (string) $c->id, 'texto' => "{$c->codigo} · {$c->nombre}"])->values(),
            'demo' => Entorno::dePrueba(),
        ]);
    }

    public function inicio(Request $request): RedirectResponse
    {
        $d = $request->validate(['fecha' => ['required', 'date_format:Y-m-d'], 'observaciones' => ['nullable', 'string', 'max:500'], 'confirmo' => ['accepted']],
            ['confirmo.accepted' => 'Confirmá que entendés que la fecha de inicio no se puede cambiar.']);
        Contabilidad::fijarInicio($d['fecha'], $request->user(), $d['observaciones'] ?? null);

        return back()->with('success', 'Fecha de inicio fijada.');
    }

    public function store(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'observaciones' => ['nullable', 'string', 'max:500'], 'confirmo' => ['accepted'],
            'dinero' => ['array', 'max:50'], 'dinero.*.cuenta_financiera_id' => ['required', 'integer'], 'dinero.*.importe' => ['nullable', 'string', 'max:20'],
            'otras' => ['array', 'max:100'], 'otras.*.cuenta_id' => ['required', 'integer'], 'otras.*.debe' => ['nullable', 'string', 'max:20'],
            'otras.*.haber' => ['nullable', 'string', 'max:20'], 'otras.*.detalle' => ['nullable', 'string', 'max:255'],
        ], ['confirmo.accepted' => 'Confirmá que los saldos están verificados: el asiento de apertura no se modifica.']);
        $num = fn (?string $v) => Dinero::desdeEntrada((string) $v) ?? '0';
        Apertura::registrar(
            array_map(fn ($l) => ['cuenta_financiera_id' => $l['cuenta_financiera_id'], 'importe' => $num($l['importe'] ?? null)], $d['dinero'] ?? []),
            array_map(fn ($l) => ['cuenta_id' => $l['cuenta_id'], 'debe' => $num($l['debe'] ?? null), 'haber' => $num($l['haber'] ?? null), 'detalle' => $l['detalle'] ?? null], $d['otras'] ?? []),
            $d['observaciones'] ?? null,
            $request->user(),
        );

        return back()->with('success', 'Asiento de apertura registrado.');
    }
}
