<?php

namespace App\Http\Controllers\Panel\Ajustes;

use App\Http\Controllers\Controller;
use App\Support\Ajustes\Apariencia;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Sirve los logos subidos (disco privado, con sesión iniciada). */
#[Middleware('auth')]
class MarcaController extends Controller
{
    public function logo(string $tipo): StreamedResponse
    {
        $ruta = Apariencia::rutaLogo($tipo);
        abort_if($ruta === null || ! Storage::disk('local')->exists($ruta), 404);

        return Storage::disk('local')->response($ruta, null, [
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
