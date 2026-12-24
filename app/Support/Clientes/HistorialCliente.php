<?php

namespace App\Support\Clientes;

use App\Models\Cliente;
use App\Models\MedioPago;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Models\Venta;
use App\Support\Esquema\Correcciones;
use App\Support\Esquema\Etapa22;
use App\Support\Ordenes\Estrellas;
use App\Support\Permisos\VistaPreviaRol;
use App\Support\Ventas\Devoluciones;
use App\Support\Ventas\HistorialVentas;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Etapa 22 (D): historial comercial de un cliente para las pestañas de su ficha
 * (Órdenes, Compras, Pagos, Devoluciones). Cada pestaña solo se arma con el permiso que la
 * habilita (ordenes.ver / ventas.ver / cuentas.ver): sin permiso llega null y no se muestra.
 * Solo lectura; últimas 60 operaciones de cada tipo.
 */
final class HistorialCliente
{
    private const LIMITE = 60;

    /** @return array<string, mixed> */
    public static function paraMostrar(Cliente $cliente, User $usuario): array
    {
        $ordenes = VistaPreviaRol::muestra($usuario, 'ordenes.ver');
        $ventas = VistaPreviaRol::muestra($usuario, 'ventas.ver');

        $compras = $ventas ? self::compras($cliente) : null;
        $pagos = ($ordenes || $ventas) ? self::pagos($cliente, $ordenes, $ventas) : null;
        $devoluciones = $ventas ? self::devoluciones($cliente) : null;
        // Decisión del propietario: desde el perfil se abre toda venta del cliente. Las que el usuario no abriría por el
        // historial limitado (Caja, etapa D) llevan un enlace firmado que vale solo para esa venta de este cliente.
        $abribles = HistorialVentas::abribles(array_merge(array_column($compras ?? [], 'id'), array_column($devoluciones ?? [], 'venta_id'),
            array_column(array_filter($pagos ?? [], fn ($p) => $p['origen'] === 'venta'), 'origen_id')), $usuario);
        $enlace = fn (int $ventaId) => HistorialVentas::enlaceDesdeCliente($ventaId, $cliente->id, isset($abribles[$ventaId]));
        $marcar = fn (?array $filas, string $col, ?string $soloOrigen = null) => $filas === null ? null : array_map(
            fn ($f) => $f + ['abrible' => true]
                + (($soloOrigen === null || $f['origen'] === $soloOrigen) ? ['enlace' => $enlace((int) $f[$col])] : []), $filas);
        $saldoAplicado = VistaPreviaRol::muestra($usuario, 'cuentas.ver') && Etapa22::migrada() ? Devoluciones::aplicaciones($cliente->id) : null;
        if ($saldoAplicado !== null) {
            $abriblesSaldo = HistorialVentas::abribles(array_column($saldoAplicado, 'venta_id'), $usuario);
            $saldoAplicado = array_map(fn ($a) => $a + ['enlace' => $a['venta_id'] === null ? null
                : HistorialVentas::enlaceDesdeCliente((int) $a['venta_id'], $cliente->id, isset($abriblesSaldo[$a['venta_id']]))], $saldoAplicado);
        }

        return [
            'ordenes' => $ordenes ? self::ordenes($cliente) : null,
            'compras' => $marcar($compras, 'id'),
            'pagos' => $marcar($pagos, 'origen_id', 'venta'),
            'devoluciones' => $marcar($devoluciones, 'venta_id'),
            'saldo_aplicado' => $saldoAplicado,
        ];
    }

    /**
     * Origen de cada movimiento de cuenta corriente como texto y enlace a su orden, venta o pedido (con el permiso de cada
     * uno). Un pago de orden o de venta lleva a esa orden o venta. Las ventas usan el enlace desde el perfil.
     */
    public static function enlazarOrigenes(LengthAwarePaginator $movimientos, Cliente $cliente, User $usuario): LengthAwarePaginator
    {
        $filas = collect($movimientos->items());
        $ids = fn (string $tipo) => $filas->where('origen_tipo', $tipo)->pluck('origen_id')->filter()->unique()->values()->all();
        // Pagos: a qué orden o venta pertenecen.
        $deOrdenPago = $ids('orden_pago') === [] ? [] : DB::table('orden_pagos')->whereIn('id', $ids('orden_pago'))->pluck('orden_id', 'id')->all();
        $deVentaPago = $ids('venta_pago') === [] ? [] : DB::table('venta_pagos')->whereIn('id', $ids('venta_pago'))->pluck('venta_id', 'id')->all();
        $destino = fn (array $m): ?array => match ($m['origen_tipo'] ?? null) {
            'orden' => ['orden', $m['origen_id']],
            'orden_pago' => isset($deOrdenPago[$m['origen_id']]) ? ['orden', (int) $deOrdenPago[$m['origen_id']]] : null,
            'venta' => ['venta', $m['origen_id']],
            'venta_pago' => isset($deVentaPago[$m['origen_id']]) ? ['venta', (int) $deVentaPago[$m['origen_id']]] : null,
            'pedido' => ['pedido', $m['origen_id']],
            default => null,
        };
        $destinos = $filas->map(fn ($m) => $destino($m));
        $de = fn (string $tipo) => $destinos->filter(fn ($d) => $d !== null && $d[0] === $tipo)->pluck(1)->unique()->values()->all();
        $verOrdenes = VistaPreviaRol::muestra($usuario, 'ordenes.ver');
        $verVentas = VistaPreviaRol::muestra($usuario, 'ventas.ver');
        $numeros = [
            'orden' => $verOrdenes && $de('orden') !== [] ? DB::table('ordenes_reparacion')->whereIn('id', $de('orden'))->pluck('numero', 'id')->all() : [],
            'venta' => $verVentas && $de('venta') !== [] ? DB::table('ventas')->whereIn('id', $de('venta'))->pluck('numero', 'id')->all() : [],
            'pedido' => $verVentas && $de('pedido') !== [] ? DB::table('pedidos')->whereIn('id', $de('pedido'))->pluck('numero', 'id')->all() : [],
        ];
        $abribles = HistorialVentas::abribles($de('venta'), $usuario);

        return $movimientos->through(function (array $m) use ($destino, $numeros, $abribles, $cliente) {
            $d = $destino($m);
            $numero = $d === null ? null : ($numeros[$d[0]][$d[1]] ?? null);
            if ($numero === null) {
                return $m + ['origen_texto' => null, 'origen_enlace' => null];
            }
            [$tipo, $id] = $d;

            return $m + [
                'origen_texto' => ['orden' => 'Orden', 'venta' => 'Venta', 'pedido' => 'Pedido'][$tipo].' '.$numero,
                'origen_enlace' => match ($tipo) {
                    'orden' => route('panel.ordenes.show', $id, false),
                    'venta' => HistorialVentas::enlaceDesdeCliente($id, $cliente->id, isset($abribles[$id])),
                    'pedido' => route('panel.pedidos.show', $id, false),
                },
            ];
        });
    }

    private static function fecha(mixed $v): ?string
    {
        return $v ? Carbon::parse($v)->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y') : null;
    }

    private static function ordenes(Cliente $cliente): array
    {
        $ordenes = OrdenReparacion::query()->where('cliente_id', $cliente->id)->with('dispositivo.marca:id,nombre')
            ->orderByDesc('id')->limit(self::LIMITE)->get();
        $estrellas = Estrellas::deOrdenes($ordenes->pluck('id')->all());

        return $ordenes->map(fn (OrdenReparacion $o) => [
            'id' => $o->id, 'numero' => $o->numero, 'fecha' => self::fecha($o->created_at), 'equipo' => $o->nombreEquipo(),
            'estado' => $o->estado, 'estado_texto' => OrdenReparacion::ESTADOS[$o->estado] ?? $o->estado,
            'estrellas' => Estrellas::paraMostrar($o, $estrellas),
        ])->all();
    }

    private static function compras(Cliente $cliente): array
    {
        return Venta::query()->where('cliente_id', $cliente->id)->withCount('detalles')->orderByDesc('id')->limit(self::LIMITE)->get()
            ->map(fn (Venta $v) => [
                'id' => $v->id, 'numero' => $v->numero, 'fecha' => $v->fecha?->format('d/m/Y'), 'productos' => $v->detalles_count,
                'total' => Dinero::normalizar($v->getRawOriginal('total')), 'estado' => $v->estado, 'estado_texto' => Venta::ESTADOS[$v->estado] ?? $v->estado,
            ])->all();
    }

    private static function pagos(Cliente $cliente, bool $ordenes, bool $ventas): array
    {
        $filas = collect();
        if ($ventas) {
            $filas = $filas->concat(DB::table('venta_pagos as p')->join('ventas as v', 'v.id', '=', 'p.venta_id')
                ->where('v.cliente_id', $cliente->id)->orderByDesc('p.id')->limit(self::LIMITE)
                ->get(['p.id', 'p.medio', 'p.importe', 'p.created_at', 'v.id as venta_id', 'v.numero'])
                ->map(fn ($p) => ['clave' => "v{$p->id}", 'origen' => 'venta', 'origen_id' => $p->venta_id, 'numero' => $p->numero,
                    'medio' => MedioPago::nombre($p->medio), 'importe' => Dinero::normalizar((string) $p->importe), 'fecha' => self::fecha($p->created_at), 'orden' => $p->created_at]));
        }
        if ($ordenes && Correcciones::migrada()) {
            $filas = $filas->concat(DB::table('orden_pagos as p')->join('ordenes_reparacion as o', 'o.id', '=', 'p.orden_id')
                ->where('o.cliente_id', $cliente->id)->orderByDesc('p.id')->limit(self::LIMITE)
                ->get(['p.id', 'p.tipo', 'p.medio', 'p.importe', 'p.created_at', 'o.id as orden_id', 'o.numero'])
                ->map(fn ($p) => ['clave' => "o{$p->id}", 'origen' => 'orden', 'origen_id' => $p->orden_id, 'numero' => $p->numero,
                    'medio' => MedioPago::nombre($p->medio).($p->tipo === 'sena' ? ' (seña)' : ''), 'importe' => Dinero::normalizar((string) $p->importe),
                    'fecha' => self::fecha($p->created_at), 'orden' => $p->created_at]));
        }

        return $filas->sortByDesc('orden')->take(self::LIMITE)->map(fn ($f) => collect($f)->except('orden')->all())->values()->all();
    }

    private static function devoluciones(Cliente $cliente): array
    {
        $migrada = Etapa22::migrada();
        $cols = ['d.id', 'd.importe', 'd.motivo', 'd.created_at', 'v.id as venta_id', 'v.numero'];
        if ($migrada) {
            $cols = [...$cols, 'd.modalidad', 'd.estado'];
        }

        return DB::table('venta_devoluciones as d')->join('ventas as v', 'v.id', '=', 'd.venta_id')
            ->where('v.cliente_id', $cliente->id)->orderByDesc('d.id')->limit(self::LIMITE)->get($cols)
            ->map(fn ($d) => [
                'id' => $d->id, 'venta_id' => $d->venta_id, 'numero' => $d->numero, 'fecha' => self::fecha($d->created_at),
                'motivo' => $d->motivo, 'importe' => Dinero::normalizar((string) $d->importe),
                'modalidad' => $migrada && $d->modalidad ? (Devoluciones::MODALIDADES[$d->modalidad] ?? $d->modalidad) : null,
                'estado_texto' => $migrada && $d->estado ? (Devoluciones::ESTADOS[$d->estado] ?? $d->estado) : null,
            ])->all();
    }
}
