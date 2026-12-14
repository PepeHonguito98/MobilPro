<?php

namespace App\Support\Clientes;

use App\Models\Cliente;
use App\Models\MedioPago;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Models\Venta;
use App\Support\Esquema\Correcciones;
use App\Support\Esquema\Etapa22;
use App\Support\Permisos\VistaPreviaRol;
use App\Support\Ventas\Devoluciones;
use App\Support\Ventas\HistorialVentas;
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
        // Caja, etapa D: sin el historial completo, las ventas viejas se listan pero no se abren (darían 403).
        $abribles = HistorialVentas::abribles(array_merge(array_column($compras ?? [], 'id'), array_column($devoluciones ?? [], 'venta_id'),
            array_column(array_filter($pagos ?? [], fn ($p) => $p['origen'] === 'venta'), 'origen_id')), $usuario);
        $marcar = fn (?array $filas, string $col, ?string $soloOrigen = null) => $filas === null ? null : array_map(
            fn ($f) => $f + ['abrible' => ($soloOrigen !== null && $f['origen'] !== $soloOrigen) || isset($abribles[$f[$col]])], $filas);

        return [
            'ordenes' => $ordenes ? self::ordenes($cliente) : null,
            'compras' => $marcar($compras, 'id'),
            'pagos' => $marcar($pagos, 'origen_id', 'venta'),
            'devoluciones' => $marcar($devoluciones, 'venta_id'),
            'saldo_aplicado' => VistaPreviaRol::muestra($usuario, 'cuentas.ver') && Etapa22::migrada() ? Devoluciones::aplicaciones($cliente->id) : null,
        ];
    }

    private static function fecha(mixed $v): ?string
    {
        return $v ? Carbon::parse($v)->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y') : null;
    }

    private static function ordenes(Cliente $cliente): array
    {
        return OrdenReparacion::query()->where('cliente_id', $cliente->id)->with('dispositivo.marca:id,nombre')
            ->orderByDesc('id')->limit(self::LIMITE)->get()
            ->map(fn (OrdenReparacion $o) => [
                'id' => $o->id, 'numero' => $o->numero, 'fecha' => self::fecha($o->created_at), 'equipo' => $o->nombreEquipo(),
                'estado' => $o->estado, 'estado_texto' => OrdenReparacion::ESTADOS[$o->estado] ?? $o->estado,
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
