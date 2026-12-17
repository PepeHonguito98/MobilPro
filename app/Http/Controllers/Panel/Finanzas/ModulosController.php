<?php

namespace App\Http\Controllers\Panel\Finanzas;

use App\Http\Controllers\Controller;
use App\Support\Clientes\Dinero;
use App\Support\Demo\Entorno;
use App\Support\Esquema\MejorasOrdenes;
use App\Support\Esquema\PersonalHoras;
use App\Support\Finanzas\FondoModulos;
use App\Support\Tesoreria\Bolsillo;
use App\Support\Tesoreria\Cuentas;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Módulos usados en órdenes: qué plata falta apartar y cuáles ya se repusieron. Exige «modulos.apartar». Apartar mueve dinero (FondoModulos). */
#[Middleware('auth')]
#[Middleware('verified')]
class ModulosController extends Controller
{
    public function index(Request $request): Response
    {
        $situacion = array_key_exists((string) $request->query('situacion'), FondoModulos::SITUACIONES) ? (string) $request->query('situacion') : 'por_apartar';

        return Inertia::render('Finanzas/Modulos', [
            'situacion' => $situacion,
            'situaciones' => FondoModulos::SITUACIONES,
            'fondo' => MejorasOrdenes::migrada() ? FondoModulos::paraMostrar($situacion) : null,
            // Con qué plata se aparta. Null: la base no tiene la migración y apartar es solo una marca.
            'plata' => PersonalHoras::migrada() ? ['cuentas' => Cuentas::enPesos(), 'socios' => Bolsillo::socios($request->user())] : null,
            'demo' => Entorno::dePrueba(),
        ]);
    }

    public function apartar(Request $request): RedirectResponse
    {
        $n = FondoModulos::apartar(self::ids($request), $request->user(), $request->only('origen', 'cuenta_origen_id', 'cuenta_destino_id', 'socio_id', 'modo'));

        return back()->with('success', $n === 1 ? 'Plata apartada para 1 módulo.' : "Plata apartada para {$n} módulos.");
    }

    public function reponer(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'pagos' => ['required', 'array', 'min:1', 'max:300'],
            'pagos.*.id' => ['required', 'integer'],
            'pagos.*.importe' => ['nullable', 'string', 'max:20'],
        ]);
        $pagos = [];
        foreach ($d['pagos'] as $i => $p) {
            $importe = trim((string) ($p['importe'] ?? ''));
            // «15.000» y «15.000,50», como en los repuestos comprados afuera.
            if (preg_match('/^\d{1,3}(\.\d{3})+(,\d{1,2})?$/', $importe)) {
                $importe = str_replace('.', '', $importe);
            }
            $pagos[(int) $p['id']] = $importe === '' ? null : Dinero::desdeEntrada($importe);
            if ($importe !== '' && ($pagos[(int) $p['id']] === null || Dinero::comparar($pagos[(int) $p['id']], '0') < 0)) {
                throw ValidationException::withMessages(["pagos.{$i}.importe" => 'Escribí cuánto se pagó, por ejemplo 15000 o 15000,50.']);
            }
        }
        $n = FondoModulos::reponer($pagos, $request->user());

        return back()->with('success', $n === 1 ? '1 módulo repuesto.' : "{$n} módulos repuestos.");
    }

    public function deshacer(Request $request): RedirectResponse
    {
        $situacion = $request->validate(['situacion' => ['required', Rule::in(['apartado', 'repuesto', 'revisar'])]])['situacion'];
        $n = FondoModulos::deshacer(self::ids($request), $situacion, $request->user());

        return back()->with('success', $n === 1 ? 'Marca deshecha en 1 módulo.' : "Marca deshecha en {$n} módulos.");
    }

    /** @return list<int> */
    private static function ids(Request $request): array
    {
        return array_map('intval', $request->validate(['ids' => ['required', 'array', 'min:1', 'max:300'], 'ids.*' => ['integer']])['ids']);
    }
}
