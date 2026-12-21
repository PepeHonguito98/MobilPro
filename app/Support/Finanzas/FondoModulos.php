<?php

namespace App\Support\Finanzas;

use App\Models\ModuloApartado;
use App\Models\OrdenRepuesto;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Avatar\Papelera;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\MejorasOrdenes;
use App\Support\Esquema\PersonalHoras;
use App\Support\Tesoreria\Bolsillo;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Fondo de repuestos (antes, solo de módulos): la plata que el taller aparta por cada repuesto que usa en una
 * reparación, para reponerlo después.
 *
 * Cada repuesto del inventario (cualquier categoría) usado en una orden entra solo («por apartar»), por su precio de
 * venta al usarlo. Se marca
 * cuando se apartó la plata y cuando se repuso, con lo que se pagó.
 *
 * Apartar mueve el dinero (decisión del propietario, diciembre de 2026): pasa de una cuenta a otra, o lo pone un socio de
 * su bolsillo (Bolsillo). Deshacerlo genera el movimiento inverso. Reponer es solo una marca: la compra se paga desde
 * Proveedores. En una base sin la migración de PersonalHoras solo lleva la cuenta, como antes.
 *
 * Uno devuelto o dado de baja deja de contar; si su plata ya estaba apartada, queda avisado hasta deshacer la marca.
 */
final class FondoModulos
{
    public const SITUACIONES = ['por_apartar' => 'Por apartar', 'apartado' => 'Apartado', 'repuesto' => 'Repuesto', 'revisar' => 'Para revisar'];

    /** Filas por pantalla: lo más viejo primero en lo pendiente, lo último primero en lo repuesto. */
    private const LIMITE = 300;

    /**
     * @return array{filas: list<array<string, mixed>>, totales: array<string, array{cantidad: int, importe: string}>, fondo: string, recortado: bool}
     */
    public static function paraMostrar(string $situacion): array
    {
        $totales = [];
        foreach (array_keys(self::SITUACIONES) as $s) {
            $importe = $s === 'por_apartar' ? '('.Costos::SQL_REPUESTO.') * orden_repuestos.cantidad' : 'orden_repuestos.apartado_importe';
            $t = self::en($s)->selectRaw("COUNT(*) AS cantidad, COALESCE(SUM({$importe}), 0) AS importe")->first();
            $totales[$s] = ['cantidad' => (int) $t->cantidad, 'importe' => Dinero::normalizar((string) $t->importe)];
        }
        $pagado = Dinero::normalizar((string) (self::en('repuesto')->sum('orden_repuestos.repuesto_importe') ?: '0'));
        // Lo apartado menos lo que se pagó al reponer. Lo «para revisar» sigue adentro hasta que se saca.
        $apartado = Dinero::sumar($totales['apartado']['importe'], Dinero::sumar($totales['repuesto']['importe'], $totales['revisar']['importe']));

        $filas = self::en($situacion)
            ->when($situacion === 'repuesto', fn (Builder $q) => $q->orderByDesc('orden_repuestos.repuesto_at'), fn (Builder $q) => $q->orderBy('orden_repuestos.created_at'))
            ->orderBy('orden_repuestos.id')->limit(self::LIMITE + 1)
            ->get(['orden_repuestos.*', 'ordenes_reparacion.numero', 'ordenes_reparacion.equipo_snapshot', 'ordenes_reparacion.equipo_no_catalogado']);
        $usuarios = User::query()->whereIn('id', $filas->pluck('apartado_por')->merge($filas->pluck('repuesto_por'))->filter()->unique())->pluck('name', 'id');

        return [
            'filas' => $filas->take(self::LIMITE)->map(fn (object $r) => [
                'id' => (int) $r->id, 'orden_id' => (int) $r->orden_id, 'numero' => $r->numero, 'modulo' => $r->descripcion, 'cantidad' => (int) $r->cantidad,
                'fecha' => self::fecha($r->created_at), 'valor' => $r->apartado_importe !== null ? Dinero::normalizar((string) $r->apartado_importe) : self::valor($r),
                'estado' => $r->estado, 'motivo' => $r->motivo_devolucion,
                'apartado' => self::fecha($r->apartado_at), 'apartado_por' => $usuarios[$r->apartado_por] ?? null,
                'repuesto' => self::fecha($r->repuesto_at), 'repuesto_por' => $usuarios[$r->repuesto_por] ?? null,
                'pagado' => $r->repuesto_importe === null ? null : Dinero::normalizar((string) $r->repuesto_importe),
            ])->values()->all(),
            'totales' => $totales,
            'fondo' => Dinero::restar($apartado, $pagado),
            'recortado' => $filas->count() > self::LIMITE,
        ];
    }

    /**
     * Se apartó la plata de estos módulos (por su valor).
     *
     * @param  list<int>  $ids
     * @param  array{origen?: ?string, cuenta_origen_id?: int|string|null, cuenta_destino_id?: int|string|null, socio_id?: int|string|null, modo?: ?string}  $plata  origen: cuenta | bolsillo (con modo aporte | devolver)
     */
    public static function apartar(array $ids, User $usuario, array $plata = []): int
    {
        return self::cambiar($ids, 'por_apartar', $usuario, 'Plata apartada', function (OrdenRepuesto $r) use ($usuario): array {
            $valor = self::valor($r);
            if ($valor === null || ! Dinero::esPositivo($valor)) {
                throw ValidationException::withMessages(['ids' => "«{$r->descripcion}» no tiene precio de venta: no hay importe para apartar."]);
            }

            return ['apartado_at' => now(), 'apartado_por' => $usuario->id, 'apartado_importe' => $valor];
        }, despues: function (Collection $filas) use ($plata, $usuario): void {
            if (PersonalHoras::migrada()) {
                self::enlazar($filas, self::moverPlata($filas, $plata, $usuario));
            }
        });
    }

    /**
     * Se compró el reemplazo con la plata apartada.
     *
     * @param  array<int, ?string>  $pagos  id => lo que se pagó (null = lo apartado)
     */
    public static function reponer(array $pagos, User $usuario): int
    {
        return self::cambiar(array_keys($pagos), 'apartado', $usuario, 'Módulos repuestos', fn (OrdenRepuesto $r): array => [
            'repuesto_at' => now(), 'repuesto_por' => $usuario->id,
            'repuesto_importe' => $pagos[$r->id] ?? Dinero::normalizar((string) $r->apartado_importe),
        ]);
    }

    /**
     * Deshace la última marca: lo repuesto vuelve a «apartado» y lo apartado (o para revisar) sale del fondo.
     *
     * @param  list<int>  $ids
     */
    public static function deshacer(array $ids, string $situacion, User $usuario): int
    {
        return self::cambiar($ids, $situacion, $usuario, 'Marca deshecha ('.mb_strtolower(self::SITUACIONES[$situacion] ?? '').')', fn (): array => $situacion === 'repuesto'
            ? ['repuesto_at' => null, 'repuesto_por' => null, 'repuesto_importe' => null]
            : ['apartado_at' => null, 'apartado_por' => null, 'apartado_importe' => null] + (PersonalHoras::migrada() ? ['apartado_id' => null] : []),
            antes: function (Collection $filas) use ($situacion, $usuario): void {
                if ($situacion !== 'repuesto') {
                    self::devolverPlata($filas, $usuario);
                }
            });
    }

    /** MODO AVATAR: corrige lo que se apartó (mueve el dinero de nuevo por el importe correcto) o lo que se pagó al reponer. */
    public static function corregir(OrdenRepuesto $repuesto, string $importe, User $usuario): void
    {
        if (! Dinero::esPositivo($importe)) {
            throw ValidationException::withMessages(['importe' => 'El importe tiene que ser mayor que cero.']);
        }
        $situacion = self::situacion($repuesto);
        if (! in_array($situacion, ['apartado', 'revisar', 'repuesto'], true)) {
            throw ValidationException::withMessages(['importe' => 'Ese módulo no tiene plata apartada.']);
        }
        $apartado = null;
        self::cambiar([$repuesto->id], $situacion, $usuario, 'Importe corregido', fn (): array => [$situacion === 'repuesto' ? 'repuesto_importe' : 'apartado_importe' => $importe],
            antes: function (Collection $filas) use ($situacion, $usuario, &$apartado): void {
                if ($situacion !== 'repuesto' && PersonalHoras::migrada() && $filas->first()->apartado_id !== null) {
                    $apartado = ModuloApartado::query()->findOrFail($filas->first()->apartado_id);
                    self::devolverPlata($filas, $usuario);
                }
            },
            despues: function (Collection $filas) use ($usuario, &$apartado): void {
                if ($apartado !== null) {
                    $bolsillo = $apartado->origen !== 'cuenta';
                    self::enlazar($filas, self::moverPlata($filas, ['origen' => $bolsillo ? 'bolsillo' : 'cuenta', 'modo' => $bolsillo ? $apartado->origen : null,
                        'cuenta_origen_id' => $apartado->cuenta_origen_id, 'cuenta_destino_id' => $apartado->cuenta_destino_id, 'socio_id' => $apartado->socio_id], $usuario));
                }
            });
    }

    /**
     * Mueve el dinero de un apartado y lo deja registrado.
     *
     * @param  Collection<int, OrdenRepuesto>  $filas
     */
    private static function moverPlata(Collection $filas, array $plata, User $u): ModuloApartado
    {
        $importe = self::suma($filas);
        $concepto = 'Plata apartada para módulos: '.self::detalle($filas);
        $destino = Bolsillo::exigirPesos((int) ($plata['cuenta_destino_id'] ?? 0), 'cuenta_destino_id');
        $datos = ['cuenta_destino_id' => $destino->id, 'importe' => $importe, 'user_id' => $u->id];
        if (($plata['origen'] ?? null) === 'bolsillo') {
            $modo = (string) ($plata['modo'] ?? '');
            $socio = (int) ($plata['socio_id'] ?? 0);
            $op = Caja::nuevaOperacion();
            Bolsillo::poner($socio, $modo, $destino->id, $importe, $concepto, $u, $op);

            return ModuloApartado::create($datos + ['origen' => $modo, 'socio_id' => $socio, 'operacion' => $op]);
        }
        $origen = Bolsillo::exigirPesos((int) ($plata['cuenta_origen_id'] ?? 0), 'cuenta_origen_id');
        $op = Tesoreria::transferencia(['cuenta_origen_id' => $origen->id, 'cuenta_destino_id' => $destino->id, 'importe' => $importe, 'observaciones' => $concepto], $u);

        return ModuloApartado::create($datos + ['origen' => 'cuenta', 'cuenta_origen_id' => $origen->id, 'operacion' => $op]);
    }

    /**
     * Movimiento inverso de lo apartado por estos módulos, uno por cada apartado. Lo marcado antes de que apartar moviera
     * dinero no tiene nada que devolver.
     *
     * @param  Collection<int, OrdenRepuesto>  $filas
     */
    private static function devolverPlata(Collection $filas, User $u): void
    {
        if (! PersonalHoras::migrada()) {
            return;
        }
        foreach ($filas->whereNotNull('apartado_id')->groupBy('apartado_id') as $id => $grupo) {
            $a = ModuloApartado::query()->findOrFail($id);
            $importe = self::suma($grupo);
            $concepto = 'Se deshizo la plata apartada para módulos: '.self::detalle($grupo);
            if ($a->origen === 'cuenta') {
                Tesoreria::transferencia(['cuenta_origen_id' => $a->cuenta_destino_id, 'cuenta_destino_id' => $a->cuenta_origen_id, 'importe' => $importe, 'observaciones' => $concepto], $u);
            } else {
                Bolsillo::sacar((int) $a->socio_id, $a->origen, (int) $a->cuenta_destino_id, $importe, $concepto, $u);
            }
        }
    }

    /** @param  Collection<int, OrdenRepuesto>  $filas */
    private static function enlazar(Collection $filas, ModuloApartado $a): void
    {
        $filas->each(fn (OrdenRepuesto $r) => $r->update(['apartado_id' => $a->id]));
    }

    /** @param  Collection<int, OrdenRepuesto>  $filas */
    private static function suma(Collection $filas): string
    {
        return $filas->reduce(fn (string $s, OrdenRepuesto $r) => Dinero::sumar($s, Dinero::normalizar($r->getAttributes()['apartado_importe'])), '0.00');
    }

    /** @param  Collection<int, OrdenRepuesto>  $filas */
    private static function detalle(Collection $filas): string
    {
        return mb_strimwidth($filas->map(fn (OrdenRepuesto $r) => $r->orden->numero)->unique()->implode(', '), 0, 400, '…');
    }

    /**
     * Situación de un repuesto de la orden, o null si no es un artículo del inventario. Cuenta todo repuesto del
     * inventario (decisión del propietario, diciembre de 2026: antes solo los módulos), también los comprados con una
     * orden de compra para esa orden, que entran al stock y salen para ella.
     */
    public static function situacion(OrdenRepuesto $r): ?string
    {
        if (! MejorasOrdenes::migrada() || $r->articulo_inventario_id === null) {
            return null;
        }

        return match (true) {
            $r->repuesto_at !== null => 'repuesto',
            $r->estado === 'usado' => $r->apartado_at !== null ? 'apartado' : 'por_apartar',
            default => $r->apartado_at !== null ? 'revisar' : null,
        };
    }

    /**
     * @param  list<int>  $ids
     * @param  callable(OrdenRepuesto): array<string, mixed>  $datos
     * @param  (callable(Collection<int, OrdenRepuesto>): void)|null  $antes  con los datos anteriores, dentro de la transacción
     * @param  (callable(Collection<int, OrdenRepuesto>): void)|null  $despues  con los datos ya guardados
     */
    private static function cambiar(array $ids, string $situacion, User $usuario, string $titulo, callable $datos, ?callable $antes = null, ?callable $despues = null): int
    {
        MejorasOrdenes::exigir();

        return DB::transaction(function () use ($ids, $situacion, $usuario, $titulo, $datos, $antes, $despues) {
            $filas = OrdenRepuesto::query()->with(['articulo', 'orden:id,numero'])->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()
                ->filter(fn (OrdenRepuesto $r) => self::situacion($r) === $situacion);
            if ($filas->isEmpty()) {
                throw ValidationException::withMessages(['ids' => 'Esos módulos ya cambiaron de situación: actualizá la página.']);
            }
            if ($antes !== null) {
                $antes($filas);
            }
            foreach ($filas as $r) {
                $r->update($datos($r));
            }
            if ($despues !== null) {
                $despues($filas);
            }
            RegistroActividad::registrar('finanzas', 'fondo_modulos', 'info', "{$titulo} ({$filas->count()})", [
                'usuario' => $usuario, 'descripcion' => mb_substr($filas->map(fn (OrdenRepuesto $r) => "{$r->orden->numero}: {$r->descripcion}")->implode(', '), 0, 1000),
            ]);

            return $filas->count();
        });
    }

    /** Repuestos del inventario en una situación (misma regla que situacion()). */
    private static function en(string $situacion): Builder
    {
        $q = DB::table('orden_repuestos')
            ->join('articulos_inventario', 'articulos_inventario.id', '=', 'orden_repuestos.articulo_inventario_id')
            ->join('ordenes_reparacion', 'ordenes_reparacion.id', '=', 'orden_repuestos.orden_id')
            ->tap(Papelera::sin('ordenes_reparacion'));

        return match ($situacion) {
            'por_apartar' => $q->where('orden_repuestos.estado', 'usado')->whereNull('orden_repuestos.apartado_at')->whereNull('orden_repuestos.repuesto_at'),
            'apartado' => $q->where('orden_repuestos.estado', 'usado')->whereNotNull('orden_repuestos.apartado_at')->whereNull('orden_repuestos.repuesto_at'),
            'repuesto' => $q->whereNotNull('orden_repuestos.repuesto_at'),
            default => $q->where('orden_repuestos.estado', '!=', 'usado')->whereNotNull('orden_repuestos.apartado_at')->whereNull('orden_repuestos.repuesto_at'),
        };
    }

    private static function valor(object $r): ?string
    {
        $unitario = $r instanceof OrdenRepuesto ? Costos::deRepuesto($r->articulo_inventario_id, $r->getRawOriginal('precio_unitario'), $r->getRawOriginal('costo_unitario'))
            : Costos::deRepuesto($r->articulo_inventario_id, $r->precio_unitario, $r->costo_unitario);

        return $unitario === null ? null : Dinero::multiplicar((string) $r->cantidad, $unitario);
    }

    private static function fecha(?string $utc): ?string
    {
        return $utc === null ? null : Carbon::parse($utc, config('app.timezone'))->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y');
    }
}
