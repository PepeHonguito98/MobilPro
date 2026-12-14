<?php

namespace App\Http\Controllers\Panel\Finanzas;

use App\Http\Controllers\Controller;
use App\Models\Divisa;
use App\Support\Esquema\Divisas as EsquemaDivisas;
use App\Support\Finanzas\Divisas;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Divisas (/panel/divisas): monedas y su valor en pesos argentinos, con historial. Ver con «divisas.ver»; crear,
 * editar, activar y cargar valores con «divisas.editar». La lógica está en App\Support\Finanzas\Divisas.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class DivisaController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Finanzas/Divisas', [
            'migrada' => EsquemaDivisas::migrada(),
            'principal' => Divisas::PRINCIPAL,
            'divisas' => Divisas::listar(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $d = Divisas::crear($request->only(['codigo', 'nombre', 'simbolo', 'valor']), $request->user());

        return back()->with('success', "Divisa {$d->codigo} agregada.");
    }

    public function update(Request $request, Divisa $divisa): RedirectResponse
    {
        $request->validate(['activa' => ['required', 'boolean']]);
        Divisas::actualizar($divisa, $request->only(['codigo', 'nombre', 'simbolo', 'activa']), $request->user());

        return back()->with('success', "Divisa {$divisa->codigo} guardada.");
    }

    public function cotizar(Request $request, Divisa $divisa): RedirectResponse
    {
        $request->validate(['nota' => ['nullable', 'string', 'max:255']], ['nota.max' => 'La nota admite hasta 255 caracteres.']);
        Divisas::cotizar($divisa, $request->input('valor'), $request->input('vigente_desde'), $request->input('nota'), $request->user());

        return back()->with('success', "Nuevo valor de {$divisa->codigo} guardado.");
    }
}
