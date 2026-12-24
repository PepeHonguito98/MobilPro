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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * O4: lista de precios estándar de reparaciones. Cada tipo de trabajo tiene un precio general por categoría de cliente y,
 * si hace falta, uno para un modelo puntual, que manda sobre el general. Al cargar una orden se propone la suma de los
 * tipos de trabajo elegidos (se puede cambiar: es una sugerencia, no fija nada). La editan Programador y socios
 * (`inventario.valores`, decisión del propietario del 21/12/2026).
 *
 * Dos conceptos (decisión del 24/12/2026): «total» (lo que paga el cliente, repuesto incluido; es lo que se propone al
 * recibir la orden) y «mano de obra» sola (para cotizar: mano de obra + el repuesto a su precio de venta).
 */
final class PreciosReparacion
{
    public const CONCEPTOS = ['total' => 'precio de lista', 'mano_obra' => 'mano de obra'];

    /**
     * Guarda (o borra, con precio vacío) un precio de la lista.
     */
    public static function guardar(int $tipoTrabajoId, ?int $dispositivoId, string $categoria, ?string $precio, User $usuario, string $concepto = 'total'): void
    {
        Esquema::exigir();
        if (! array_key_exists($categoria, Cliente::CATEGORIAS)) {
            throw ValidationException::withMessages(['categoria' => 'Categoría no válida.']);
        }
        if (! array_key_exists($concepto, self::CONCEPTOS)) {
            throw ValidationException::withMessages(['concepto' => 'Concepto no válido.']);
        }
        if ($concepto === 'mano_obra' && ! Esquema::conManoObra()) {
            throw ValidationException::withMessages(['precio' => 'Esta base todavía no tiene la mano de obra en la lista de precios: falta aplicar la migración.']);
        }
        $tipo = TipoTrabajo::query()->findOrFail($tipoTrabajoId);
        $modelo = $dispositivoId !== null ? Dispositivo::query()->with('marca:id,nombre')->findOrFail($dispositivoId) : null;

        DB::transaction(function () use ($tipo, $modelo, $categoria, $precio, $usuario, $concepto) {
            // Una fila por tipo, modelo, categoría y concepto (el índice único no cubre el «general», con modelo vacío).
            $actual = self::delConcepto(PrecioReparacion::query(), $concepto)->where('tipo_trabajo_id', $tipo->id)->where('categoria', $categoria)
                ->when($modelo, fn ($q) => $q->where('dispositivo_id', $modelo->id), fn ($q) => $q->whereNull('dispositivo_id'))
                ->lockForUpdate()->first();
            $que = $concepto === 'mano_obra' ? 'Mano de obra de lista' : 'Precio de lista';
            $donde = $tipo->nombre.($modelo ? ' · '.Dispositivo::nombreVisible($modelo->marca?->nombre, $modelo->modelo) : ' · general').' · '.Cliente::CATEGORIAS[$categoria];

            if ($precio === null || trim($precio) === '') {
                if ($actual !== null) {
                    $actual->delete();
                    RegistroActividad::registrar('ordenes', 'precio_reparacion', 'info', "{$que} quitado: {$donde}", ['usuario' => $usuario]);
                }

                return;
            }
            $importe = Dinero::normalizar($precio);
            $actual === null
                ? PrecioReparacion::create(['tipo_trabajo_id' => $tipo->id, 'dispositivo_id' => $modelo?->id, 'categoria' => $categoria, 'precio' => $importe, 'user_id' => $usuario->id]
                    + (Esquema::conManoObra() ? ['concepto' => $concepto] : []))
                : $actual->update(['precio' => $importe, 'user_id' => $usuario->id]);
            RegistroActividad::registrar('ordenes', 'precio_reparacion', 'info', "{$que}: {$donde} = ".Dinero::formatear($importe), ['usuario' => $usuario]);
        });
    }

    /**
     * Precio vigente de un renglón (el guardado para ese modelo o, si es el general, el general), o null.
     */
    public static function actual(int $tipoTrabajoId, ?int $dispositivoId, string $categoria, string $concepto = 'total'): ?string
    {
        if (! Esquema::migrada() || ($concepto === 'mano_obra' && ! Esquema::conManoObra())) {
            return null;
        }
        $fila = self::delConcepto(PrecioReparacion::query(), $concepto)->where('tipo_trabajo_id', $tipoTrabajoId)->where('categoria', $categoria)
            ->when($dispositivoId, fn ($q) => $q->where('dispositivo_id', $dispositivoId), fn ($q) => $q->whereNull('dispositivo_id'))->first();

        return $fila ? Dinero::normalizar((string) $fila->getRawOriginal('precio')) : null;
    }

    /**
     * Precio sugerido para una orden (el total, repuesto incluido): por cada tipo de trabajo, el del modelo o, si no hay,
     * el general. Null si ningún tipo tiene precio.
     *
     * @param  list<int>  $tipos
     * @return array{total: string, detalle: list<array{tipo: string, precio: string, del_modelo: bool}>, sin_precio: list<string>}|null
     */
    public static function sugerido(array $tipos, ?int $dispositivoId, string $categoria): ?array
    {
        return self::sumar($tipos, $dispositivoId, $categoria, 'total');
    }

    /**
     * Mano de obra de lista para cotizar, con la misma regla que sugerido() (el del modelo manda).
     *
     * @param  list<int>  $tipos
     * @return array{total: string, detalle: list<array{tipo: string, precio: string, del_modelo: bool}>, sin_precio: list<string>}|null
     */
    public static function manoObra(array $tipos, ?int $dispositivoId, string $categoria): ?array
    {
        return Esquema::conManoObra() ? self::sumar($tipos, $dispositivoId, $categoria, 'mano_obra') : null;
    }

    /**
     * La lista para la pantalla: los precios generales por tipo y los de cada modelo (total y mano de obra).
     *
     * @return array{tipos: list<array{id: int, nombre: string, minorista: ?string, mayorista: ?string, mano_minorista: ?string, mano_mayorista: ?string}>,
     *     modelos: list<array{dispositivo_id: int, modelo: string, precios: list<array{tipo_trabajo_id: int, minorista: ?string, mayorista: ?string, mano_minorista: ?string, mano_mayorista: ?string}>}>}
     */
    public static function lista(): array
    {
        $todos = PrecioReparacion::query()->with('dispositivo')->get();
        $generales = $todos->whereNull('dispositivo_id');

        $tipos = TipoTrabajo::query()->where('activo', true)->orderBy('orden')->orderBy('id')->get(['id', 'nombre'])
            ->map(fn (TipoTrabajo $t) => ['id' => $t->id, 'nombre' => $t->nombre] + self::valores($generales->where('tipo_trabajo_id', $t->id)))
            ->values()->all();

        $modelos = $todos->whereNotNull('dispositivo_id')->groupBy('dispositivo_id')->map(function ($filas, $id) {
            $d = $filas->first()->dispositivo;

            return [
                'dispositivo_id' => (int) $id,
                'modelo' => $d ? Dispositivo::nombreVisible($d->marca?->nombre, $d->modelo) : 'Modelo',
                'precios' => $filas->groupBy('tipo_trabajo_id')->map(fn ($p, $tipo) => ['tipo_trabajo_id' => (int) $tipo] + self::valores($p))->values()->all(),
            ];
        })->sortBy('modelo')->values()->all();

        return ['tipos' => $tipos, 'modelos' => $modelos];
    }

    /**
     * Los cuatro importes de un tipo (y modelo): total y mano de obra, minorista y mayorista.
     *
     * @param  Collection<int, PrecioReparacion>  $filas
     * @return array{minorista: ?string, mayorista: ?string, mano_minorista: ?string, mano_mayorista: ?string}
     */
    private static function valores(Collection $filas): array
    {
        $precio = function (string $categoria, string $concepto) use ($filas): ?string {
            $fila = $filas->first(fn (PrecioReparacion $p) => $p->categoria === $categoria && self::concepto($p) === $concepto);

            return $fila ? Dinero::normalizar((string) $fila->getRawOriginal('precio')) : null;
        };

        return ['minorista' => $precio('minorista', 'total'), 'mayorista' => $precio('mayorista', 'total'),
            'mano_minorista' => $precio('minorista', 'mano_obra'), 'mano_mayorista' => $precio('mayorista', 'mano_obra')];
    }

    /**
     * @param  list<int>  $tipos
     * @return array{total: string, detalle: list<array{tipo: string, precio: string, del_modelo: bool}>, sin_precio: list<string>}|null
     */
    private static function sumar(array $tipos, ?int $dispositivoId, string $categoria, string $concepto): ?array
    {
        if ($tipos === [] || ! Esquema::migrada() || ! array_key_exists($categoria, Cliente::CATEGORIAS)) {
            return null;
        }
        $precios = self::delConcepto(PrecioReparacion::query(), $concepto)->whereIn('tipo_trabajo_id', $tipos)->where('categoria', $categoria)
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
     * Solo las filas de un concepto. Sin la columna (base sin migrar) todas son «total».
     *
     * @param  Builder<PrecioReparacion>  $q
     * @return Builder<PrecioReparacion>
     */
    private static function delConcepto(Builder $q, string $concepto): Builder
    {
        return Esquema::conManoObra() ? $q->where('concepto', $concepto) : $q;
    }

    private static function concepto(PrecioReparacion $p): string
    {
        return (string) ($p->getAttributes()['concepto'] ?? 'total');
    }
}
