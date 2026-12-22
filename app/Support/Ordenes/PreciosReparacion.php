<?php

namespace App\Support\Ordenes;

use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\PrecioReparacion;
use App\Models\TipoTrabajo;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\PreciosReparacion as Esquema;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * O4: lista de precios estándar de reparaciones. Cada tipo de trabajo tiene un precio general por categoría de cliente y,
 * si hace falta, uno para un modelo puntual, que manda sobre el general. Al cargar una orden se propone la suma de los
 * tipos de trabajo elegidos (se puede cambiar: es una sugerencia, no fija nada). La editan Programador y socios
 * (`inventario.valores`, decisión del propietario del 21/12/2026).
 */
final class PreciosReparacion
{
    /**
     * Guarda (o borra, con precio vacío) un precio de la lista.
     */
    public static function guardar(int $tipoTrabajoId, ?int $dispositivoId, string $categoria, ?string $precio, User $usuario): void
    {
        Esquema::exigir();
        if (! array_key_exists($categoria, Cliente::CATEGORIAS)) {
            throw ValidationException::withMessages(['categoria' => 'Categoría no válida.']);
        }
        $tipo = TipoTrabajo::query()->findOrFail($tipoTrabajoId);
        $modelo = $dispositivoId !== null ? Dispositivo::query()->with('marca:id,nombre')->findOrFail($dispositivoId) : null;

        DB::transaction(function () use ($tipo, $modelo, $categoria, $precio, $usuario) {
            // Una fila por tipo, modelo y categoría (el índice único no cubre el «general», con modelo vacío).
            $actual = PrecioReparacion::query()->where('tipo_trabajo_id', $tipo->id)->where('categoria', $categoria)
                ->when($modelo, fn ($q) => $q->where('dispositivo_id', $modelo->id), fn ($q) => $q->whereNull('dispositivo_id'))
                ->lockForUpdate()->first();
            $donde = $tipo->nombre.($modelo ? ' · '.Dispositivo::nombreVisible($modelo->marca?->nombre, $modelo->modelo) : ' · general').' · '.Cliente::CATEGORIAS[$categoria];

            if ($precio === null || trim($precio) === '') {
                if ($actual !== null) {
                    $actual->delete();
                    RegistroActividad::registrar('ordenes', 'precio_reparacion', 'info', "Precio de lista quitado: {$donde}", ['usuario' => $usuario]);
                }

                return;
            }
            $importe = Dinero::normalizar($precio);
            $actual === null
                ? PrecioReparacion::create(['tipo_trabajo_id' => $tipo->id, 'dispositivo_id' => $modelo?->id, 'categoria' => $categoria, 'precio' => $importe, 'user_id' => $usuario->id])
                : $actual->update(['precio' => $importe, 'user_id' => $usuario->id]);
            RegistroActividad::registrar('ordenes', 'precio_reparacion', 'info', "Precio de lista: {$donde} = ".Dinero::formatear($importe), ['usuario' => $usuario]);
        });
    }

    /**
     * Precio sugerido para una orden: por cada tipo de trabajo, el del modelo o, si no hay, el general. Null si ningún
     * tipo tiene precio.
     *
     * @param  list<int>  $tipos
     * @return array{total: string, detalle: list<array{tipo: string, precio: string, del_modelo: bool}>, sin_precio: list<string>}|null
     */
    public static function sugerido(array $tipos, ?int $dispositivoId, string $categoria): ?array
    {
        if ($tipos === [] || ! Esquema::migrada() || ! array_key_exists($categoria, Cliente::CATEGORIAS)) {
            return null;
        }
        $precios = PrecioReparacion::query()->whereIn('tipo_trabajo_id', $tipos)->where('categoria', $categoria)
            ->where(fn ($q) => $q->whereNull('dispositivo_id')->when($dispositivoId, fn ($q) => $q->orWhere('dispositivo_id', $dispositivoId)))
            ->get();
        $nombres = TipoTrabajo::query()->whereIn('id', $tipos)->pluck('nombre', 'id');

        $detalle = [];
        $sinPrecio = [];
        $total = '0.00';
        foreach ($tipos as $id) {
            $delTipo = $precios->where('tipo_trabajo_id', $id);
            $elegido = $delTipo->firstWhere('dispositivo_id', '!==', null) ?? $delTipo->firstWhere('dispositivo_id', null);
            if ($elegido === null) {
                $sinPrecio[] = (string) ($nombres[$id] ?? '');

                continue;
            }
            $precio = Dinero::normalizar((string) $elegido->getRawOriginal('precio'));
            $detalle[] = ['tipo' => (string) ($nombres[$id] ?? ''), 'precio' => $precio, 'del_modelo' => $elegido->dispositivo_id !== null];
            $total = Dinero::sumar($total, $precio);
        }

        return $detalle === [] ? null : ['total' => $total, 'detalle' => $detalle, 'sin_precio' => $sinPrecio];
    }

    /**
     * La lista para la pantalla: los precios generales por tipo y los de cada modelo.
     *
     * @return array{tipos: list<array{id: int, nombre: string, minorista: ?string, mayorista: ?string}>,
     *     modelos: list<array{dispositivo_id: int, modelo: string, precios: list<array{tipo_trabajo_id: int, minorista: ?string, mayorista: ?string}>}>}
     */
    public static function lista(): array
    {
        $todos = PrecioReparacion::query()->with('dispositivo')->get();
        $precio = fn ($fila) => $fila ? Dinero::normalizar((string) $fila->getRawOriginal('precio')) : null;
        $generales = $todos->whereNull('dispositivo_id');

        $tipos = TipoTrabajo::query()->where('activo', true)->orderBy('orden')->orderBy('id')->get(['id', 'nombre'])
            ->map(fn (TipoTrabajo $t) => [
                'id' => $t->id, 'nombre' => $t->nombre,
                'minorista' => $precio($generales->first(fn ($p) => $p->tipo_trabajo_id === $t->id && $p->categoria === 'minorista')),
                'mayorista' => $precio($generales->first(fn ($p) => $p->tipo_trabajo_id === $t->id && $p->categoria === 'mayorista')),
            ])->values()->all();

        $modelos = $todos->whereNotNull('dispositivo_id')->groupBy('dispositivo_id')->map(function ($filas, $id) use ($precio) {
            $d = $filas->first()->dispositivo;

            return [
                'dispositivo_id' => (int) $id,
                'modelo' => $d ? Dispositivo::nombreVisible($d->marca?->nombre, $d->modelo) : 'Modelo',
                'precios' => $filas->groupBy('tipo_trabajo_id')->map(fn ($p, $tipo) => [
                    'tipo_trabajo_id' => (int) $tipo,
                    'minorista' => $precio($p->firstWhere('categoria', 'minorista')),
                    'mayorista' => $precio($p->firstWhere('categoria', 'mayorista')),
                ])->values()->all(),
            ];
        })->sortBy('modelo')->values()->all();

        return ['tipos' => $tipos, 'modelos' => $modelos];
    }
}
