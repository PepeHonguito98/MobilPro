<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\SignInRequest;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class LoginController extends Controller
{
    public function index(): Response
    {
        // Busca resources/js/pages/Login/Login.tsx.
        // Los mensajes "success" y "error" llegan por las props compartidas
        // (flash) de HandleInertiaRequests.
        return Inertia::render('Login/Login');
    }

    public function store(SignInRequest $request)
    {

        // dd($request->all());
        $data = $request->validated();

        // "Mantener la sesión iniciada" (checkbox remember del formulario).
        // Etapa 16A: solo cuentas activas. Una desactivada recibe el mismo mensaje que
        // una contraseña incorrecta.
        if (! Auth::attemptWhen($data, fn (User $usuario) => $usuario->estaActivo(), $request->boolean('remember'))) {
            return back()->with('error', 'El email o la contraseña no son correctos.');
        }

        return redirect()->route('panel')->with('success', 'Bienvenido de nuevo, '.Auth::user()->name.'!');

    }
}
