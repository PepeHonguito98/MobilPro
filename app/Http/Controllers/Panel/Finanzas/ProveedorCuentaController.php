<?php

namespace App\Http\Controllers\Panel\Finanzas;

use App\Http\Controllers\Controller;
use App\Models\InventarioMovimiento;
use App\Models\MedioPago;
use App\Models\Proveedor;
use App\Models\ProveedorMovimiento;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\EtapaCCompras;
use App\Support\Finanzas\Costos;
use App\Support\Finanzas\Tesoreria;
use App\Support\Impuestos\Desglose;
use App\Support\Tesoreria\Compras;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Cuentas de proveedores (etapa 19D): compras, facturas, pagos, devoluciones y notas de
 * crédito. La deuda y lo vencido se calculan de los movimientos (no hay saldos editables).
 */
#[Middleware('auth')]
#[Middleware('verified')]
class ProveedorCuentaController extends Controller
{
    public function index(Request $request): Response
    {
        $solo = $request->query('solo') === 'deuda';
        $proveedores = Proveedor::query()->orderBy('nombre')->get(['id', 'nombre', 'activo']);
        $saldos = Tesoreria::saldosProveedores($proveedores->pluck('id')->all());
        $filas = $proveedores->map(fn (Proveedor $p) => ['id' => $p->id, 'nombre' => $p->nombre, 'activo' => (bool) $p->activo] + $saldos[$p->id]);
        if ($solo) {
            $filas = $filas->filter(fn ($p) => Dinero::esPositivo($p['deuda']))->values();
        }

        return Inertia::render('Finanzas/Proveedores', [
            'filtros' => ['solo' => $solo ? 'deuda' : ''],
            'proveedores' => $filas->values(),
            'totales' => [
                'deuda' => $filas->reduce(fn ($a, $p) => Dinero::esPositivo($p['deuda']) ? Dinero::sumar($a, $p['deuda']) : $a, '0.00'),
                'vencido' => $filas->reduce(fn ($a, $p) => Dinero::sumar($a, $p['vencido']), '0.00'),
            ],
        ]);
    }

    public function show(Proveedor $proveedor): Response
    {
        $movs = ProveedorMovimiento::query()->with(['usuario:id,name', 'reversion:id,revierte_id'])->where('proveedor_id', $proveedor->id)
            ->orderByDesc('fecha')->orderByDesc('id')->paginate(40)->withQueryString();
        // Caja, etapa C: estado de cada compra, a qué compras se aplicó cada pago y qué compras ingresaron stock.
        $ids = collect($movs->items())->pluck('id')->all();
        $vinculos = Compras::vinculos($ids);
        $estados = Compras::pendientes($proveedor->id)->keyBy('id');
        $conStock = InventarioMovimiento::query()->where('origen_type', (new ProveedorMovimiento)->getMorphClass())->whereIn('origen_id', $ids)
            ->where('tipo', 'ingreso_mercaderia')->distinct()->pluck('origen_id')->flip();
        $imputa = EtapaCCompras::migrada();

        return Inertia::render('Finanzas/ProveedorCuenta', [
            'proveedor' => ['id' => $proveedor->id, 'nombre' => $proveedor->nombre] + Tesoreria::saldoProveedor($proveedor->id),
            'movimientos' => $movs->through(fn (ProveedorMovimiento $m) => [
                'id' => $m->id, 'fecha' => $m->fecha->format('d/m/Y'), 'tipo' => $m->tipo, 'tipo_texto' => ProveedorMovimiento::TIPOS[$m->tipo]['texto'] ?? $m->tipo,
                'efecto' => $m->efecto, 'importe' => Dinero::normalizar((string) $m->getRawOriginal('importe')), 'descripcion' => $m->descripcion,
                'comprobante' => trim((ProveedorMovimiento::COMPROBANTES[$m->comprobante_tipo] ?? '').' '.($m->comprobante_numero ?? '')) ?: null,
                'vencimiento' => $m->vencimiento?->format('d/m/Y'), 'vencido' => $m->tipo === 'compra' && $m->vencimiento !== null
                    && $m->vencimiento->format('Y-m-d') < now(CuentaCorriente::ZONA)->format('Y-m-d'),
                'medio' => $m->medio ? MedioPago::nombre($m->medio) : null, 'lineas' => $m->lineas ?? [], 'usuario' => $m->usuario?->name,
                'revertido' => $m->reversion !== null, 'revertible' => $m->tipo !== 'reversion' && $m->reversion === null,
                'vinculos' => $vinculos[$m->id] ?? [],
                'compra' => $m->tipo === 'compra' && $m->reversion === null && $imputa && isset($estados[$m->id])
                    ? ['pagado' => $estados[$m->id]['pagado'], 'pendiente' => $estados[$m->id]['pendiente'], 'estado' => $estados[$m->id]['estado']] : null,
                'sin_aplicar' => $imputa && $m->efecto < 0 && $m->tipo !== 'reversion' && $m->reversion === null
                    ? Dinero::restar(Dinero::normalizar((string) $m->getRawOriginal('importe')), Compras::aplicado($m)) : null,
                'stock_ingresado' => isset($conStock[$m->id]),
            ]),
            'compras_pendientes' => $imputa ? Compras::pendientes($proveedor->id, true)->values() : [],
            'imputa' => $imputa,
            'opciones' => [
                'tipos' => collect(ProveedorMovimiento::TIPOS)->except('reversion')->map(fn ($t, $v) => ['valor' => $v, 'texto' => $t['texto']])->values(),
                'comprobantes' => collect(ProveedorMovimiento::COMPROBANTES)->map(fn ($t, $v) => ['valor' => $v, 'texto' => $t])->values(),
                'medios' => collect(MedioPago::opciones())->map(fn ($t, $v) => ['valor' => $v, 'texto' => $t])->values(),
                'tipos_item' => collect(Costos::TIPOS)->map(fn ($t, $v) => ['valor' => $v, 'texto' => $t])->values(),
            ],
            'ahora' => now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i'),
            'alicuotas' => Desglose::opciones(),
        ]);
    }

    public function store(Request $request, Proveedor $proveedor): RedirectResponse
    {
        $d = $request->validate([
            'tipo' => ['required', Rule::in(['compra', 'pago', 'devolucion', 'nota_credito'])],
            'fecha' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'vencimiento' => ['nullable', 'date_format:Y-m-d'],
            'comprobante_tipo' => ['nullable', Rule::in(array_keys(ProveedorMovimiento::COMPROBANTES))],
            'comprobante_numero' => ['nullable', 'string', 'max:60'],
            'descripcion' => ['nullable', 'string', 'max:255'],
            'importe' => ['required_without:importe_moneda', 'nullable', 'string', 'max:20'],
            'medio' => ['nullable', 'string', Rule::requiredIf($request->input('tipo') === 'pago' && ! $request->filled('cuenta_financiera_id'))],
            // Pago desde una cuenta (en divisa, con su cantidad y cotización) y, desde Por pagar, la compra que se paga.
            'cuenta_financiera_id' => ['nullable', 'integer'],
            'importe_moneda' => ['nullable', 'string', 'max:20'],
            'cotizacion' => ['nullable', 'string', 'max:20'],
            'compra_id' => ['nullable', 'integer'],
            'lineas' => ['nullable', 'array', 'max:50'],
            'lineas.*.tipo' => ['required', Rule::in(array_keys(Costos::TIPOS))],
            'lineas.*.id' => ['required', 'integer'],
            'lineas.*.descripcion' => ['nullable', 'string', 'max:120'],
            'lineas.*.cantidad' => ['required', 'integer', 'min:1', 'max:100000'],
            'lineas.*.costo_unitario' => ['required', 'string', 'max:20'],
            'lineas.*.precio_venta' => ['nullable', 'string', 'max:20'],
            'ingresar_stock' => ['boolean'],
            'pagar_ahora' => ['nullable', 'string', 'max:30'],
            'imputaciones' => ['nullable', 'array', 'max:100'],
            'imputaciones.*.compra_id' => ['required', 'integer'],
            'imputaciones.*.importe' => ['nullable', 'string', 'max:20'],
        ] + Desglose::REGLAS, ['medio.required' => 'Elegí con qué medio se pagó.', 'importe.required_without' => 'Indicá el importe.']);
        $d['importe'] = Dinero::desdeEntrada($d['importe'] ?? '') ?? '0';
        Tesoreria::movimientoProveedor($proveedor, $d, $request->user());

        return back()->with('success', match (true) {
            $d['tipo'] === 'pago' => 'Pago registrado: salió de la caja.',
            $d['tipo'] === 'compra' && ! empty($d['pagar_ahora']) => 'Compra registrada y pagada: el pago salió de la caja.',
            default => 'Movimiento registrado en la cuenta del proveedor.',
        });
    }

    public function revertir(Request $request, ProveedorMovimiento $movimiento): RedirectResponse
    {
        $d = $request->validate(['motivo' => ['required', 'string', 'max:500']]);
        Tesoreria::revertirProveedor($movimiento, $d['motivo'], $request->user());

        return back()->with('success', 'Movimiento revertido.');
    }
}
