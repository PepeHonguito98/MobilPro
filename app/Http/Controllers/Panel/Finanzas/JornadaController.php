<?php

namespace App\Http\Controllers\Panel\Finanzas;

use App\Http\Controllers\Controller;
use App\Http\Requests\ArticuloInventarioRequest;
use App\Models\ArticuloInventario;
use App\Models\GastoCategoria;
use App\Models\JornadaCaja;
use App\Models\JornadaCajaEvento;
use App\Models\JornadaCajaMedio;
use App\Models\Marca;
use App\Models\MedioPago;
use App\Models\OrdenReparacion;
use App\Models\RetiroCaja;
use App\Models\RetiroRendicion;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Demo\Entorno;
use App\Support\Esquema\EtapaBCaja;
use App\Support\Esquema\P01Complemento;
use App\Support\Esquema\RetirosMercaderia;
use App\Support\Finanzas\Transferencias;
use App\Support\Inventario\AltaArticulo;
use App\Support\Inventario\Stock;
use App\Support\Ordenes\TallerOrden;
use App\Support\Tesoreria\Jornadas;
use App\Support\Tesoreria\Retiros;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Caja del día (caja, etapa B): apertura, cierre único por jornada con bloqueo y desbloqueo, retiros del personal y
 * su rendición. Las reglas están en App\Support\Tesoreria\Jornadas y Retiros; acá se valida y se delega.
 *
 * Entra quien abre y cierra la caja (caja.cerrar) y, para cargar lo que compró, quien tiene un retiro pendiente a su
 * nombre: esa persona ve solo «Mis retiros por rendir».
 */
#[Middleware('auth')]
#[Middleware('verified')]
class JornadaController extends Controller
{
    public function index(Request $request): Response
    {
        $u = $request->user();
        $migrada = EtapaBCaja::migrada();
        $cajero = $u->can('caja.cerrar');
        $mios = $migrada ? RetiroCaja::query()->with(['responsable:id,name', 'rendiciones.articulo'])->where('user_id', $u->id)
            ->whereNull('rendido_at')->whereNull('anulado_at')->orderBy('fecha')->limit(50)->get() : collect();
        abort_unless($cajero || $mios->isNotEmpty(), 403);
        $compras = RetirosMercaderia::migrada();
        $extra = [
            'mis_retiros' => $mios->map(fn (RetiroCaja $r) => self::retiro($r, $u))->values(),
            'compras' => $compras,
            'compras_proveedor' => RetirosMercaderia::conProveedor(),
            'personal' => $cajero ? Retiros::personal() : [],
            // Para «Cargar lo comprado»: órdenes donde se pueden usar repuestos y marcas del alta rápida.
            'ordenes_taller' => $compras && $u->can('ordenes.trabajar') ? OrdenReparacion::query()->whereIn('estado', TallerOrden::ESTADOS_REPUESTOS)
                ->orderByDesc('id')->limit(300)->get()->map(fn (OrdenReparacion $o) => ['id' => $o->id, 'numero' => $o->numero, 'equipo' => $o->nombreEquipo()])->values() : [],
            'marcas' => $compras ? Marca::orderBy('nombre')->get(['id', 'nombre']) : [],
            'categorias_articulo' => $compras && P01Complemento::migrada() ? ArticuloInventario::CATEGORIAS : null,
        ];
        if (! $cajero) {
            // Sin caja.cerrar: solo sus retiros pendientes (para cargar lo comprado).
            return Inertia::render('Finanzas/CajaDelDia', $extra + [
                'solo_mis_retiros' => true, 'migrada' => $migrada, 'hoy' => Jornadas::hoy(), 'jornada' => null, 'efectivo_esperado' => '0.00', 'cuentas_efectivo' => [], 'medios' => [],
                'retiros_hoy' => [], 'pendientes' => [], 'recientes' => [], 'transferencias_pendientes' => [], 'categorias' => [],
                'ahora' => now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i'), 'demo' => Entorno::dePrueba(),
            ]);
        }
        // La de hoy o la que se está cerrando pasada la medianoche.
        $hoy = Jornadas::vigente();
        $supervisa = $u->can('caja.supervisar');
        $saldos = $migrada ? collect(MedioPago::claves())->mapWithKeys(fn ($m) => [$m => Jornadas::saldo($m)]) : collect();

        return Inertia::render('Finanzas/CajaDelDia', $extra + [
            'solo_mis_retiros' => false,
            'migrada' => $migrada,
            'hoy' => Jornadas::hoy(),
            'jornada' => $hoy ? self::jornada($hoy, $u) : null,
            'efectivo_esperado' => $saldos[Jornadas::EFECTIVO] ?? '0.00',
            // Cuentas de efectivo que se cuentan al abrir y al cerrar.
            'cuentas_efectivo' => $migrada ? Jornadas::cuentasEfectivo() : [],
            // Transferencias y tarjetas: solo para quien supervisa (los demás no acceden a esos saldos).
            'medios' => ! $supervisa ? [] : $saldos->except(Jornadas::EFECTIVO)->map(fn ($saldo, $m) => ['medio' => $m, 'nombre' => MedioPago::nombre($m), 'esperado' => $saldo])->values(),
            'retiros_hoy' => $migrada ? RetiroCaja::query()->with(['responsable:id,name', 'rendiciones.articulo'])->whereDate('fecha', Jornadas::hoy())->orderByDesc('fecha')->orderByDesc('id')->get()
                ->map(fn (RetiroCaja $r) => self::retiro($r, $u))->values() : [],
            'pendientes' => $migrada && $supervisa ? RetiroCaja::query()->with(['responsable:id,name', 'rendiciones.articulo'])->whereNull('rendido_at')->whereNull('anulado_at')->orderBy('fecha')->limit(100)->get()
                ->map(fn (RetiroCaja $r) => self::retiro($r, $u))->values() : [],
            'recientes' => $migrada ? JornadaCaja::query()->with(['medios', 'cerradaPor:id,name'])->orderByDesc('fecha')->limit(15)->get()->map(fn (JornadaCaja $j) => [
                'id' => $j->id, 'fecha' => $j->fecha->format('d/m/Y'), 'estado' => $j->estado, 'estado_texto' => JornadaCaja::ESTADOS[$j->estado] ?? $j->estado,
                'cerrada_por' => $j->cerradaPor?->name, 'efectivo_diferencia' => self::importe($j->getRawOriginal('efectivo_diferencia')),
                'medios' => ! $supervisa ? [] : $j->medios->map(fn (JornadaCajaMedio $m) => ['id' => $m->id, 'nombre' => MedioPago::nombre($m->medio), 'esperado' => self::importe($m->getRawOriginal('esperado')),
                    'contado' => self::importe($m->getRawOriginal('contado')), 'diferencia' => self::importe($m->getRawOriginal('diferencia')), 'estado' => $m->estado])->values(),
            ])->values() : [],
            // Transferencias que «llegan más tarde» y nadie confirmó todavía (de ventas y órdenes).
            'transferencias_pendientes' => $u->can('ventas.cobrar') || $u->can('ordenes.cobrar') ? Transferencias::lista(null, true) : [],
            'categorias' => $supervisa ? GastoCategoria::query()->where('activo', true)->orderBy('orden')->get(['id', 'nombre'])->map(fn ($c) => ['valor' => (string) $c->id, 'texto' => $c->nombre])->values() : [],
            'ahora' => now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i'),
            'demo' => Entorno::dePrueba(),
        ]);
    }

    public function abrir(Request $request): RedirectResponse
    {
        $d = $request->validate([
            // Contado por cuenta de efectivo (con una sola, alcanza «contado»).
            'cuentas' => ['array'], 'cuentas.*' => ['nullable', 'string', 'max:20'],
            'contado' => ['required_without:cuentas', 'nullable', 'string', 'max:20'],
            'observaciones' => ['nullable', 'string', 'max:500'],
        ], ['contado.required_without' => 'Escribí el efectivo contado.']);
        Jornadas::abrir($d, $request->user());

        return back()->with('success', 'Caja abierta.');
    }

    public function iniciarCierre(Request $request): RedirectResponse
    {
        Jornadas::iniciarCierre($request->user());

        return back()->with('success', 'Cierre iniciado: la caja quedó bloqueada para los demás hasta que lo termines.');
    }

    public function cerrar(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'cuentas' => ['array'], 'cuentas.*' => ['nullable', 'string', 'max:20'],
            'efectivo_contado' => ['required_without:cuentas', 'nullable', 'string', 'max:20'],
            'observaciones' => ['nullable', 'string', 'max:500'],
            'ajustar' => ['boolean'],
            'medios' => ['array'],
            'medios.*' => ['nullable', 'string', 'max:20'],
        ], ['efectivo_contado.required_without' => 'El cierre del efectivo es obligatorio: escribí lo contado.']);
        Jornadas::cerrar($d, $request->user());

        return back()->with('success', 'Caja cerrada.');
    }

    public function anularApertura(Request $request, JornadaCaja $jornada): RedirectResponse
    {
        $d = $request->validate(['motivo' => ['required', 'string', 'max:500']]);
        Jornadas::anularApertura($jornada, $d['motivo'], $request->user());

        return back()->with('success', 'Apertura cancelada: podés volver a abrir la caja.');
    }

    public function desbloquear(Request $request, JornadaCaja $jornada): RedirectResponse
    {
        $d = $request->validate(['motivo' => ['required', 'string', 'max:500']]);
        $propio = (int) $jornada->cierre_iniciado_por === $request->user()->id;
        Jornadas::desbloquear($jornada, $d['motivo'], $request->user());

        return back()->with('success', $propio ? 'Cierre cancelado: la caja volvió a operar.' : 'Caja desbloqueada.');
    }

    public function reabrir(Request $request, JornadaCaja $jornada): RedirectResponse
    {
        $d = $request->validate(['motivo' => ['required', 'string', 'max:500']]);
        $ajuste = $jornada->ajuste_movimiento_id !== null;
        Jornadas::reabrir($jornada, $d['motivo'], $request->user());

        return back()->with('success', 'Día reabierto: el cierre anterior quedó en el historial'.($ajuste ? ' y su ajuste de caja se revirtió.' : '.'));
    }

    public function conciliarMedio(Request $request, JornadaCajaMedio $medio): RedirectResponse
    {
        $d = $request->validate(['contado' => ['required', 'string', 'max:20'], 'observaciones' => ['nullable', 'string', 'max:500']]);
        Jornadas::conciliarMedio($medio, $d['contado'], $d['observaciones'] ?? null, $request->user());

        return back()->with('success', 'Medio conciliado.');
    }

    public function retirar(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'importe' => ['required', 'string', 'max:20'],
            'motivo' => ['required', 'string', 'max:255'],
            'fecha' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'comprobante' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:5120'],
            'responsable_id' => ['nullable', 'integer'],
        ]);
        Retiros::registrar($d, $request->file('comprobante'), $request->user());

        return back()->with('success', 'Retiro registrado.');
    }

    public function anularRetiro(Request $request, RetiroCaja $retiro): RedirectResponse
    {
        $d = $request->validate(['motivo' => ['required', 'string', 'max:255']]);
        Retiros::anular($retiro, $d['motivo'], $request->user());

        return back()->with('success', 'Retiro anulado: el dinero volvió a la caja con una reversión.');
    }

    public function rendirRetiro(Request $request, RetiroCaja $retiro): RedirectResponse
    {
        $d = $request->validate([
            // Sin líneas: lo comprado ya cubrió todo el retiro.
            'lineas' => ['present', 'array', 'max:10'],
            'lineas.*.tipo' => ['required', 'string'],
            'lineas.*.importe' => ['required', 'string', 'max:20'],
            'lineas.*.categoria_id' => ['nullable'],
        ]);
        Retiros::rendir($retiro, $d['lineas'], $request->user());

        return back()->with('success', 'Retiro rendido.');
    }

    /** Quien se llevó el dinero (o un socio) carga lo que compró: entra al inventario y, si va en una orden, se usa ahí. */
    public function compra(Request $request, RetiroCaja $retiro): RedirectResponse
    {
        $d = $request->validate([
            'lineas' => ['present', 'array', 'max:20'],
            'vuelto' => ['nullable', 'string', 'max:20'],
            'sobrante' => ['nullable', 'boolean'],
            'lineas.*.articulo_inventario_id' => ['required', 'integer'],
            'lineas.*.cantidad' => ['required', 'integer'],
            'lineas.*.importe' => ['required', 'string', 'max:20'],
            'lineas.*.orden_id' => ['nullable', 'integer'],
            'lineas.*.prueba' => ['nullable', 'boolean'],
            'lineas.*.proveedor_id' => ['nullable', 'integer'],
            'lineas.*.precio_venta' => ['nullable', 'string', 'max:20'],
        ], ['lineas.*.articulo_inventario_id.required' => 'Elegí el artículo comprado.', 'lineas.*.importe.required' => 'Escribí cuánto se pagó.']);
        Retiros::registrarCompra($retiro, $d['lineas'], $request->user(), $d['vuelto'] ?? null, false, (bool) ($d['sobrante'] ?? false));
        $rendido = $retiro->fresh()->estado() === 'rendido';

        return back()->with('success', ($d['lineas'] === [] ? 'Vuelto registrado: volvió a la caja.' : 'Compra cargada: entró al inventario.')
            .($rendido ? ' El retiro quedó rendido.' : ''));
    }

    /** Socio: revierte un vuelto devuelto a la caja por error. */
    public function revertirDevolucion(Request $request, RetiroRendicion $devolucion): RedirectResponse
    {
        $d = $request->validate(['motivo' => ['required', 'string', 'max:255']]);
        Retiros::revertirDevolucion($devolucion, $d['motivo'], $request->user());

        return back()->with('success', 'Vuelto revertido: salió otra vez de la caja y el retiro queda con eso por rendir.');
    }

    /** Alta rápida del artículo comprado (mismas reglas que el alta del inventario; nace con stock 0). */
    public function articuloNuevo(ArticuloInventarioRequest $request, RetiroCaja $retiro): JsonResponse
    {
        Retiros::exigirResponsable($retiro, $request->user());
        abort_unless(RetirosMercaderia::migrada(), 422, 'Esta base todavía no admite compras con retiros.');
        $a = AltaArticulo::crearRapido($request);

        return response()->json(['id' => $a->id, 'nombre' => Stock::nombre($a->fresh())]);
    }

    public function revertirCompra(Request $request, RetiroRendicion $compra): RedirectResponse
    {
        $d = $request->validate(['motivo' => ['required', 'string', 'max:255']]);
        Retiros::revertirCompra($compra, $d['motivo'], $request->user());

        return back()->with('success', 'Compra revertida: salió del inventario (y de la orden, si se había usado).');
    }

    public function comprobante(RetiroCaja $retiro): StreamedResponse
    {
        abort_if($retiro->comprobante === null || ! Storage::disk('local')->exists($retiro->comprobante), 404);

        return Storage::disk('local')->response($retiro->comprobante, 'comprobante-retiro-'.$retiro->id.'.'.pathinfo($retiro->comprobante, PATHINFO_EXTENSION));
    }

    /** @return array<string, mixed> */
    private static function jornada(JornadaCaja $j, User $u): array
    {
        $yo = $u->id;
        $supervisa = $u->can('caja.supervisar');
        // Un cierre en curso se cancela aunque ya haya pasado la medianoche.
        $deHoy = $j->estado === 'cerrando' || $j->fecha->format('Y-m-d') === Jornadas::hoy();
        $autor = fn (?int $id) => $supervisa || ($deHoy && $id !== null && (int) $id === $yo);
        $j->load(['abiertaPor:id,name', 'iniciadaPor:id,name', 'desbloqueadaPor:id,name', 'cerradaPor:id,name']);

        return [
            'id' => $j->id, 'fecha' => $j->fecha->format('d/m/Y'), 'de_hoy' => $j->fecha->format('Y-m-d') === Jornadas::hoy(),
            'estado' => $j->estado, 'estado_texto' => JornadaCaja::ESTADOS[$j->estado] ?? $j->estado,
            'apertura' => $j->apertura_at === null ? null : ['hora' => self::hora($j->apertura_at), 'por' => $j->abiertaPor?->name,
                'esperado' => self::importe($j->getRawOriginal('apertura_esperado')), 'contado' => self::importe($j->getRawOriginal('apertura_contado')),
                'diferencia' => self::importe($j->getRawOriginal('apertura_diferencia')), 'observaciones' => $j->apertura_observaciones] + self::detalle($j, 'apertura'),
            'cierre_iniciado' => $j->cierre_iniciado_at === null ? null : ['hora' => self::hora($j->cierre_iniciado_at), 'por' => $j->iniciadaPor?->name, 'soy_yo' => (int) $j->cierre_iniciado_por === $yo],
            'desbloqueo' => $j->desbloqueado_at === null ? null : ['hora' => self::hora($j->desbloqueado_at), 'por' => $j->desbloqueadaPor?->name],
            'cierre' => $j->cerrada_at === null ? null : ['hora' => self::hora($j->cerrada_at), 'por' => $j->cerradaPor?->name,
                'esperado' => self::importe($j->getRawOriginal('efectivo_esperado')), 'contado' => self::importe($j->getRawOriginal('efectivo_contado')),
                'diferencia' => self::importe($j->getRawOriginal('efectivo_diferencia')), 'observaciones' => $j->cierre_observaciones] + self::detalle($j, 'cierre'),
            // Cancelar lo hecho por error: quien lo hizo, el mismo día, o un socio.
            'puede_anular_apertura' => $j->apertura_at !== null && $j->estado === 'abierta' && $autor($j->apertura_por),
            'puede_cancelar_cierre' => $j->estado === 'cerrando' && $autor($j->cierre_iniciado_por),
            'puede_reabrir' => $j->estado === 'cerrada' && $autor($j->cerrada_por),
            'cierre_propio' => (int) $j->cierre_iniciado_por === $yo || (int) $j->cerrada_por === $yo,
            'con_ajuste' => $j->ajuste_movimiento_id !== null,
            'eventos' => $j->eventos()->with('usuario:id,name')->orderByDesc('id')->get()->map(fn (JornadaCajaEvento $e) => [
                'id' => $e->id, 'hora' => self::hora($e->created_at), 'accion' => JornadaCajaEvento::ACCIONES[$e->accion] ?? $e->accion,
                'usuario' => $e->usuario?->name, 'motivo' => $e->motivo,
            ])->values(),
        ];
    }

    /**
     * Detalle por cuenta de efectivo y si la diferencia quedó registrada como ajuste.
     *
     * @return array{cuentas: list<array<string, string>>, ajustado: bool}
     */
    private static function detalle(JornadaCaja $j, string $accion): array
    {
        $datos = Jornadas::ultimoEvento($j, $accion)?->datos ?? [];

        return ['cuentas' => $datos['cuentas'] ?? [], 'ajustado' => ($datos['ajustes'] ?? []) !== [] || ($datos['ajuste_movimiento_id'] ?? null) !== null];
    }

    /** @return array<string, mixed> */
    private static function retiro(RetiroCaja $r, User $u): array
    {
        $cargadoPor = $r->movimiento()->value('user_id');
        $importe = self::importe($r->getRawOriginal('importe'));

        return [
            'id' => $r->id, 'fecha' => $r->fecha->format('d/m/Y H:i'), 'responsable' => $r->responsable?->name, 'importe' => $importe,
            'cargado_por' => $cargadoPor !== null && (int) $cargadoPor !== (int) $r->user_id ? User::query()->whereKey($cargadoPor)->value('name') : null,
            'motivo' => $r->motivo, 'comprobante' => $r->comprobante !== null, 'estado' => $r->estado(),
            'puede_cargar_compra' => $r->estado() === 'pendiente' && ((int) $r->user_id === $u->id || $u->can('caja.supervisar')),
        ] + Retiros::resumen($r);
    }

    private static function importe(mixed $valor): ?string
    {
        return $valor === null ? null : Dinero::normalizar((string) $valor);
    }

    private static function hora(CarbonInterface $fecha): string
    {
        return $fecha->copy()->setTimezone(CuentaCorriente::ZONA)->format('d/m H:i');
    }
}
