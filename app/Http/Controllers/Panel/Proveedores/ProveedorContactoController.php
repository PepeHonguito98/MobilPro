<?php

namespace App\Http\Controllers\Panel\Proveedores;

use App\Http\Controllers\Controller;
use App\Http\Requests\ContactoRequest;
use App\Models\Proveedor;
use App\Models\ProveedorContacto;
use App\Support\Proveedores\ContactosProveedor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Routing\Attributes\Controllers\Middleware;

/** Contactos de un proveedor, desde su ficha. Un contacto de otro proveedor da 404 (scopeBindings). */
#[Middleware('auth')]
#[Middleware('verified')]
class ProveedorContactoController extends Controller
{
    public function store(ContactoRequest $request, Proveedor $proveedor): RedirectResponse
    {
        ContactosProveedor::guardar($proveedor, $request->validated());

        return back()->with('success', 'Contacto agregado.');
    }

    public function update(ContactoRequest $request, Proveedor $proveedor, ProveedorContacto $contacto): RedirectResponse
    {
        ContactosProveedor::guardar($proveedor, $request->validated(), $contacto);

        return back()->with('success', 'Contacto actualizado.');
    }

    public function destroy(Proveedor $proveedor, ProveedorContacto $contacto): RedirectResponse
    {
        ContactosProveedor::eliminar($proveedor, $contacto);

        return back()->with('success', 'Contacto eliminado.');
    }
}
