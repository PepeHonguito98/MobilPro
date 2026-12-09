<?php

namespace App\Http\Controllers\Panel\Ajustes;

use App\Http\Controllers\Controller;
use App\Support\Ajustes\Apariencia;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Validation\Rule;

/**
 * P02: identidad visual (Ajustes → Apariencia). Logos oficiales de la marca, tamaño de los
 * logos y configuraciones de marca guardadas (crear, duplicar, renombrar, activar, eliminar
 * y volver a una versión anterior). Todo vive en la tabla ajustes (clave "apariencia").
 * Cada ruta exige "ajustes.sistema" (el programador la tiene siempre).
 */
#[Middleware('auth')]
#[Middleware('verified')]
class IdentidadController extends Controller
{
    public function logoOficial(Request $request, string $tipo): RedirectResponse
    {
        abort_unless(array_key_exists($tipo, Apariencia::LOGOS), 404);
        $marca = (string) $request->input('marca', Apariencia::MARCA_OFICIAL_PREDETERMINADA);
        $catalogo = Apariencia::MARCAS_OFICIALES[$marca] ?? null;
        $datos = $request->validate([
            'marca' => ['nullable', Rule::in(array_keys(Apariencia::MARCAS_OFICIALES))],
            'forma' => ['required', Rule::in(array_keys($catalogo['formas'] ?? []))],
            'variante' => ['required', Rule::in(array_keys($catalogo['variantes'] ?? []))],
            'perfil' => self::reglaPerfil(),
        ], ['marca.in' => 'Elegí una de las marcas.', 'forma.in' => 'Elegí una de las formas del logo.', 'variante.in' => 'Elegí una de las variantes del logo.']);
        Apariencia::elegirLogoOficial($tipo, $datos['forma'], $datos['variante'], $request->user(), $datos['perfil'] ?? null, $marca);

        return back()->with('success', 'Logo actualizado.');
    }

    public function tamano(Request $request, string $tipo): RedirectResponse
    {
        abort_unless(array_key_exists($tipo, Apariencia::LOGOS), 404);
        $datos = $request->validate([
            'tamano' => ['required', 'integer', 'between:'.Apariencia::TAMANO_MINIMO.','.Apariencia::TAMANO_MAXIMO],
            'perfil' => self::reglaPerfil(),
        ], ['tamano.between' => 'El tamaño va de '.Apariencia::TAMANO_MINIMO.' % a '.Apariencia::TAMANO_MAXIMO.' %.']);
        Apariencia::guardarTamano($tipo, (int) $datos['tamano'], $request->user(), $datos['perfil'] ?? null);

        return back()->with('success', 'Tamaño del logo guardado.');
    }

    /** Crea una configuración nueva (predeterminada) o duplica una existente. */
    public function store(Request $request): RedirectResponse
    {
        $datos = $request->validate([
            'nombre' => ['required', 'string', 'min:2', 'max:60'],
            'copiar_de' => self::reglaPerfil(),
            'plantilla' => ['nullable', 'prohibits:copiar_de', Rule::in(array_keys(Apariencia::PLANTILLAS))],
        ]);
        $nombre = trim($datos['nombre']);
        if (Apariencia::nombreEnUso($nombre)) {
            return back()->withErrors(['nombre' => 'Ya hay una configuración con ese nombre.']);
        }
        $id = Apariencia::crearPerfil($nombre, $request->user(), $datos['copiar_de'] ?? null, $datos['plantilla'] ?? null);

        $mensaje = match (true) {
            isset($datos['copiar_de']) => "Se duplicó la configuración como «{$nombre}».",
            isset($datos['plantilla']) => "Se creó «{$nombre}» desde la identidad ".Apariencia::PLANTILLAS[$datos['plantilla']]['nombre']
                .'. No está activa: revisala y activala cuando quieras.',
            default => "Se creó la configuración «{$nombre}».",
        };

        return back()->with('success', $mensaje)
            ->with('perfil_creado', $id);
    }

    public function renombrar(Request $request, string $perfil): RedirectResponse
    {
        abort_unless(Apariencia::existePerfil($perfil), 404);
        $datos = $request->validate(['nombre' => ['required', 'string', 'min:2', 'max:60']]);
        $nombre = trim($datos['nombre']);
        if (Apariencia::nombreEnUso($nombre, $perfil)) {
            return back()->withErrors(['nombre' => 'Ya hay una configuración con ese nombre.']);
        }
        Apariencia::renombrarPerfil($perfil, $nombre, $request->user());

        return back()->with('success', 'Nombre guardado.');
    }

    /** Nombre comercial propio de la configuración (vacío: se usa el de Ajustes → Negocio). */
    public function nombreComercial(Request $request, string $perfil): RedirectResponse
    {
        abort_unless(Apariencia::existePerfil($perfil), 404);
        $datos = $request->validate(['nombre_comercial' => ['nullable', 'string', 'max:80']]);
        Apariencia::guardarNombreComercial(trim((string) ($datos['nombre_comercial'] ?? '')) ?: null, $request->user(), $perfil);

        return back()->with('success', 'Nombre comercial guardado.');
    }

    public function activar(Request $request, string $perfil): RedirectResponse
    {
        abort_unless(Apariencia::existePerfil($perfil), 404);
        Apariencia::activarPerfil($perfil, $request->user());

        return back()->with('success', 'Configuración activada: el sistema ya usa sus logos y colores.');
    }

    public function destroy(Request $request, string $perfil): RedirectResponse
    {
        abort_unless(Apariencia::existePerfil($perfil), 404);
        if (Apariencia::estado()['activo'] === $perfil) {
            return back()->withErrors(['perfil' => 'No se puede eliminar la configuración activa: primero activá otra.']);
        }
        Apariencia::eliminarPerfil($perfil, $request->user());

        return back()->with('success', 'Configuración eliminada.');
    }

    public function restaurarVersion(Request $request, string $version): RedirectResponse
    {
        Apariencia::restaurarVersion($version, $request->user());

        return back()->with('success', 'Se volvió a la versión elegida (la anterior quedó en el historial).');
    }

    /** @return list<mixed> */
    public static function reglaPerfil(): array
    {
        return ['nullable', 'string', function (string $atributo, mixed $valor, \Closure $falla) {
            if (! is_string($valor) || ! Apariencia::existePerfil($valor)) {
                $falla('La configuración elegida no existe.');
            }
        }];
    }
}
