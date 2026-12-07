<?php

namespace App\Http\Controllers\Panel\Operaciones;

use App\Http\Controllers\Controller;
use App\Support\Demo\FotosDemo;
use App\Support\Demo\ModoDemo;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Sirve las fotos ilustrativas de la demo (etapa 14): solo con sesión, solo en modo
 * simulación y solo archivos del manifiesto.
 */
#[Middleware('auth')]
class FotosDemoController extends Controller
{
    public function mostrar(string $archivo): BinaryFileResponse
    {
        abort_unless(ModoDemo::activo(), 404);
        $ruta = FotosDemo::ruta($archivo);
        abort_if($ruta === null, 404);

        return response()->file($ruta, ['Cache-Control' => 'private, max-age=86400', 'X-Content-Type-Options' => 'nosniff']);
    }
}
