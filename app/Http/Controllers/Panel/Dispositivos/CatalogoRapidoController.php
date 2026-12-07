<?php

namespace App\Http\Controllers\Panel\Dispositivos;

use App\Http\Controllers\Controller;
use App\Models\Dispositivo;
use App\Models\Marca;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;

/**
 * Alta rápida de marcas y modelos desde el formulario de artículo (JSON).
 *
 * El formulario pide CONFIRMACIÓN antes de llamar a estas rutas. Nunca duplican:
 * - marca: mismo nombre sin distinguir mayúsculas ni espacios ("samsung " = "SAMSUNG");
 * - modelo: misma clave dentro de la marca (Normalizador::clave: mayúsculas, espacios,
 *   guiones, puntos y la palabra de marca/serie no cuentan: "Galaxy A13" = "A13" = "a-13"),
 *   o la misma clave con "+" en lugar de "Plus".
 * Si ya existe, devuelven el existente con `creado: false` y no crean nada.
 * Los modelos nuevos nacen inactivos (se activan al usarlos en un artículo).
 */
#[Middleware('auth')]
#[Middleware('verified')]
class CatalogoRapidoController extends Controller
{
    public function crearMarca(Request $request): JsonResponse
    {
        $datos = $request->validate(['nombre' => ['required', 'string', 'max:100']]);
        $nombre = Marca::normalizar($datos['nombre']);

        $existente = Marca::where('nombre', $nombre)->first();
        $marca = $existente ?? Marca::create(['nombre' => $nombre]);

        return response()->json(['id' => $marca->id, 'nombre' => $marca->nombre, 'creado' => $existente === null],
            $existente === null ? 201 : 200);
    }

    public function crearDispositivo(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'marca_id' => ['required', 'integer', 'exists:marcas,id'],
            'modelo' => ['required', 'string', 'max:150'],
        ]);
        $marca = Marca::findOrFail($datos['marca_id']);
        $modelo = Dispositivo::normalizarModelo($datos['modelo']);
        $clave = Dispositivo::claveDe($marca->nombre, $modelo);

        $existente = Dispositivo::deMarcaYClave($marca->id, $clave)
            ?? Dispositivo::deMarcaYModelo($marca->id, $modelo)
            ?? Dispositivo::where('marca_id', $marca->id)->whereIn('clave', [
                str_replace('plus', '+', $clave), str_replace('+', 'plus', $clave),
            ])->first();

        $dispositivo = $existente ?? Dispositivo::create(['marca_id' => $marca->id, 'modelo' => $modelo, 'clave' => $clave]);

        return response()->json([
            'id' => $dispositivo->id, 'marca' => $marca->nombre, 'modelo' => $dispositivo->modelo,
            'creado' => $existente === null,
        ], $existente === null ? 201 : 200);
    }
}
