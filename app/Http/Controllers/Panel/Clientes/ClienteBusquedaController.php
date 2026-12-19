<?php

namespace App\Http\Controllers\Panel\Clientes;

use App\Http\Controllers\Controller;
use App\Models\Cliente;
use App\Models\ClienteContacto;
use App\Support\Clientes\Billetera;
use App\Support\Clientes\CategoriaCliente;
use App\Support\Clientes\Contactos;
use App\Support\Clientes\CuentaCorriente;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Búsqueda de clientes (JSON) para elegirlos desde órdenes y ventas, y alta rápida
 * (nombre, apellido y un teléfono) sin salir del formulario en curso.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class ClienteBusquedaController extends Controller
{
    public function buscar(Request $request): JsonResponse
    {
        $texto = trim((string) $request->query('q', ''));
        if (mb_strlen($texto) < 2) {
            return response()->json([]);
        }

        return response()->json(Cliente::query()->select('clientes.*')->conCuenta()->with('contactos')->buscar($texto)
            ->orderBy('apellido')->orderBy('nombre')->limit(15)->get()->map(fn (Cliente $c) => self::resumen($c)));
    }

    /** Billetera del cliente. Solo para quien vende, cobra órdenes o ve cuentas (son importes). */
    public function billetera(Request $request, Cliente $cliente): JsonResponse
    {
        $u = $request->user();
        abort_unless($u->can('ventas.crear') || $u->can('ordenes.cobrar') || $u->can('cuentas.ver'), 403);

        return response()->json(Billetera::de($cliente->id));
    }

    public function rapido(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'nombre' => ['required', 'string', 'max:80'],
            'apellido' => ['required', 'string', 'max:80'],
            'telefono' => ['nullable', 'string', 'max:40'],
            'tipo_contacto' => ['nullable', 'in:telefono,whatsapp'],
            // Correcciones funcionales: la clasificación se elige al crear el cliente.
            'categoria' => ['required', 'in:'.implode(',', array_keys(Cliente::CATEGORIAS))],
        ], [
            'nombre.required' => 'Escribí el nombre.',
            'apellido.required' => 'Escribí el apellido.',
            'categoria.*' => 'Elegí si el cliente es minorista o mayorista.',
        ]);
        $telefono = trim((string) ($datos['telefono'] ?? ''));
        $tipo = $datos['tipo_contacto'] ?? 'whatsapp';
        if ($telefono !== '' && ($error = ClienteContacto::errorDeValor($tipo, $telefono))) {
            throw ValidationException::withMessages(['telefono' => $error]);
        }

        $usuario = $request->user();
        $cliente = DB::transaction(function () use ($datos, $telefono, $tipo, $usuario) {
            $cliente = Cliente::create(['nombre' => trim($datos['nombre']), 'apellido' => trim($datos['apellido']), 'categoria' => $datos['categoria']]);
            CategoriaCliente::inicial($cliente, $usuario);
            if ($telefono !== '') {
                Contactos::crearIniciales($cliente, [['tipo' => $tipo, 'valor' => $telefono, 'principal' => true]]);
            }

            return $cliente;
        });

        return response()->json(self::resumen(Cliente::query()->select('clientes.*')->conCuenta()->with('contactos')->findOrFail($cliente->id)), 201);
    }

    private static function resumen(Cliente $c): array
    {
        return [
            'id' => $c->id,
            'nombre' => $c->nombreCompleto(),
            'categoria' => $c->categoria ?? 'minorista',
            'contactos' => $c->contactos->map(fn (ClienteContacto $x) => Contactos::paraMostrar($x))->values(),
            'cuenta' => CuentaCorriente::resumen($c->saldo ?? 0, (int) ($c->cantidad_movimientos ?? 0)),
            // La cuenta separada: lo que tiene a favor y lo que debe, sin descontar uno del otro.
            'billetera' => (int) ($c->cantidad_movimientos ?? 0) > 0 ? Billetera::resumen($c->id) : null,
        ];
    }
}
