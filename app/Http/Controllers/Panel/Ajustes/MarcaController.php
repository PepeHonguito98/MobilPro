<?php

namespace App\Http\Controllers\Panel\Ajustes;

use App\Http\Controllers\Controller;
use App\Support\Ajustes\Apariencia;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Sirve los logos subidos (disco privado, con sesión iniciada). */
#[Middleware('auth')]
class MarcaController extends Controller
{
    /** P02: con ?perfil= se sirve el logo subido de otra configuración guardada (vista previa). */
    public function logo(Request $request, string $tipo): StreamedResponse
    {
        $perfil = $request->query('perfil');
        abort_if($perfil !== null && (! is_string($perfil) || ! Apariencia::existePerfil($perfil)), 404);
        $ruta = Apariencia::rutaLogo($tipo, $perfil);
        abort_if($ruta === null || ! Storage::disk('local')->exists($ruta), 404);

        return Storage::disk('local')->response($ruta, null, [
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
