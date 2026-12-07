<?php

namespace App\Http\Controllers\Panel\Clientes;

use App\Http\Controllers\Controller;
use App\Http\Requests\ContactoRequest;
use App\Models\Cliente;
use App\Models\ClienteContacto;
use App\Support\Clientes\Contactos;
use Illuminate\Http\RedirectResponse;
use Illuminate\Routing\Attributes\Controllers\Middleware;

/**
 * Contactos de un cliente, desde su ficha. Las rutas usan scopeBindings():
 * un contacto de otro cliente da 404 aunque se manipule la URL.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class ClienteContactoController extends Controller
{
    public function store(ContactoRequest $request, Cliente $cliente): RedirectResponse
    {
        Contactos::guardar($cliente, $request->validated());

        return back()->with('success', 'Contacto agregado.');
    }

    public function update(ContactoRequest $request, Cliente $cliente, ClienteContacto $contacto): RedirectResponse
    {
        Contactos::guardar($cliente, $request->validated(), $contacto);

        return back()->with('success', 'Contacto actualizado.');
    }

    public function principal(Cliente $cliente, ClienteContacto $contacto): RedirectResponse
    {
        Contactos::marcarPrincipal($cliente, $contacto);

        return back()->with('success', 'Contacto principal actualizado.');
    }

    public function destroy(Cliente $cliente, ClienteContacto $contacto): RedirectResponse
    {
        Contactos::eliminar($cliente, $contacto);

        return back()->with('success', 'Contacto eliminado.');
    }
}
