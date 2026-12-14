<?php

namespace App\Http\Controllers\Panel\Finanzas;

use App\Http\Controllers\Controller;
use App\Models\GastoCategoria;
use App\Models\JornadaCaja;
use App\Models\JornadaCajaEvento;
use App\Models\JornadaCajaMedio;
use App\Models\MedioPago;
use App\Models\RetiroCaja;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Demo\ModoDemo;
use App\Support\Esquema\EtapaBCaja;
use App\Support\Finanzas\Transferencias;
use App\Support\Tesoreria\Jornadas;
use App\Support\Tesoreria\Retiros;
use Carbon\CarbonInterface;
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
 */
#[Middleware('auth')]
#[Middleware('verified')]
class JornadaController extends Controller
{
    public function index(Request $request): Response
    {
        $u = $request->user();
        $migrada = EtapaBCaja::migrada();
        $hoy = $migrada ? Jornadas::de(Jornadas::hoy()) : null;
        $supervisa = $u->can('caja.supervisar');
        $saldos = $migrada ? collect(MedioPago::claves())->mapWithKeys(fn ($m) => [$m => Jornadas::saldo($m)]) : collect();

        return Inertia::render('Finanzas/CajaDelDia', [
            'migrada' => $migrada,
            'hoy' => Jornadas::hoy(),
            'jornada' => $hoy ? self::jornada($hoy, $u->id) : null,
            'efectivo_esperado' => $saldos[Jornadas::EFECTIVO] ?? '0.00',
            'medios' => $saldos->except(Jornadas::EFECTIVO)->map(fn ($saldo, $m) => ['medio' => $m, 'nombre' => MedioPago::nombre($m), 'esperado' => $saldo])->values(),
            'retiros_hoy' => $migrada ? RetiroCaja::query()->with('responsable:id,name')->whereDate('fecha', Jornadas::hoy())->orderByDesc('fecha')->orderByDesc('id')->get()
                ->map(fn (RetiroCaja $r) => self::retiro($r))->values() : [],
            'pendientes' => $migrada && $supervisa ? RetiroCaja::query()->with('responsable:id,name')->whereNull('rendido_at')->whereNull('anulado_at')->orderBy('fecha')->limit(100)->get()
                ->map(fn (RetiroCaja $r) => self::retiro($r))->values() : [],
            'recientes' => $migrada ? JornadaCaja::query()->with(['medios', 'cerradaPor:id,name'])->orderByDesc('fecha')->limit(15)->get()->map(fn (JornadaCaja $j) => [
                'id' => $j->id, 'fecha' => $j->fecha->format('d/m/Y'), 'estado' => $j->estado, 'estado_texto' => JornadaCaja::ESTADOS[$j->estado] ?? $j->estado,
                'cerrada_por' => $j->cerradaPor?->name, 'efectivo_diferencia' => self::importe($j->getRawOriginal('efectivo_diferencia')),
                'medios' => $j->medios->map(fn (JornadaCajaMedio $m) => ['id' => $m->id, 'nombre' => MedioPago::nombre($m->medio), 'esperado' => self::importe($m->getRawOriginal('esperado')),
                    'contado' => self::importe($m->getRawOriginal('contado')), 'diferencia' => self::importe($m->getRawOriginal('diferencia')), 'estado' => $m->estado])->values(),
            ])->values() : [],
            // Transferencias que «llegan más tarde» y nadie confirmó todavía (de ventas y órdenes).
            'transferencias_pendientes' => $u->can('ventas.cobrar') || $u->can('ordenes.cobrar') ? Transferencias::lista(null, true) : [],
            'categorias' => $supervisa ? GastoCategoria::query()->where('activo', true)->orderBy('orden')->get(['id', 'nombre'])->map(fn ($c) => ['valor' => (string) $c->id, 'texto' => $c->nombre])->values() : [],
            'ahora' => now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i'),
            'demo' => ModoDemo::activo(),
        ]);
    }

    public function abrir(Request $request): RedirectResponse
    {
        $d = $request->validate(['contado' => ['required', 'string', 'max:20'], 'observaciones' => ['nullable', 'string', 'max:500']]);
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
            'efectivo_contado' => ['required', 'string', 'max:20'],
            'observaciones' => ['nullable', 'string', 'max:500'],
            'ajustar' => ['boolean'],
            'medios' => ['array'],
            'medios.*' => ['nullable', 'string', 'max:20'],
        ], ['efectivo_contado.required' => 'El cierre del efectivo es obligatorio: escribí lo contado.']);
        Jornadas::cerrar($d, $request->user());

        return back()->with('success', 'Caja cerrada.');
    }

    public function desbloquear(Request $request, JornadaCaja $jornada): RedirectResponse
    {
        $d = $request->validate(['motivo' => ['required', 'string', 'max:500']]);
        Jornadas::desbloquear($jornada, $d['motivo'], $request->user());

        return back()->with('success', 'Caja desbloqueada.');
    }

    public function reabrir(Request $request, JornadaCaja $jornada): RedirectResponse
    {
        $d = $request->validate(['motivo' => ['required', 'string', 'max:500']]);
        Jornadas::reabrir($jornada, $d['motivo'], $request->user());

        return back()->with('success', 'Día reabierto: el cierre anterior quedó en el historial.');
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
            'lineas' => ['required', 'array', 'min:1', 'max:10'],
            'lineas.*.tipo' => ['required', 'string'],
            'lineas.*.importe' => ['required', 'string', 'max:20'],
            'lineas.*.categoria_id' => ['nullable'],
        ]);
        Retiros::rendir($retiro, $d['lineas'], $request->user());

        return back()->with('success', 'Retiro rendido.');
    }

    public function comprobante(RetiroCaja $retiro): StreamedResponse
    {
        abort_if($retiro->comprobante === null || ! Storage::disk('local')->exists($retiro->comprobante), 404);

        return Storage::disk('local')->response($retiro->comprobante, 'comprobante-retiro-'.$retiro->id.'.'.pathinfo($retiro->comprobante, PATHINFO_EXTENSION));
    }

    /** @return array<string, mixed> */
    private static function jornada(JornadaCaja $j, int $yo): array
    {
        $j->load(['abiertaPor:id,name', 'iniciadaPor:id,name', 'desbloqueadaPor:id,name', 'cerradaPor:id,name']);

        return [
            'id' => $j->id, 'estado' => $j->estado, 'estado_texto' => JornadaCaja::ESTADOS[$j->estado] ?? $j->estado,
            'apertura' => $j->apertura_at === null ? null : ['hora' => self::hora($j->apertura_at), 'por' => $j->abiertaPor?->name,
                'esperado' => self::importe($j->getRawOriginal('apertura_esperado')), 'contado' => self::importe($j->getRawOriginal('apertura_contado')),
                'diferencia' => self::importe($j->getRawOriginal('apertura_diferencia')), 'observaciones' => $j->apertura_observaciones],
            'cierre_iniciado' => $j->cierre_iniciado_at === null ? null : ['hora' => self::hora($j->cierre_iniciado_at), 'por' => $j->iniciadaPor?->name, 'soy_yo' => (int) $j->cierre_iniciado_por === $yo],
            'desbloqueo' => $j->desbloqueado_at === null ? null : ['hora' => self::hora($j->desbloqueado_at), 'por' => $j->desbloqueadaPor?->name],
            'cierre' => $j->cerrada_at === null ? null : ['hora' => self::hora($j->cerrada_at), 'por' => $j->cerradaPor?->name,
                'esperado' => self::importe($j->getRawOriginal('efectivo_esperado')), 'contado' => self::importe($j->getRawOriginal('efectivo_contado')),
                'diferencia' => self::importe($j->getRawOriginal('efectivo_diferencia')), 'observaciones' => $j->cierre_observaciones],
            'eventos' => $j->eventos()->with('usuario:id,name')->orderByDesc('id')->get()->map(fn (JornadaCajaEvento $e) => [
                'id' => $e->id, 'hora' => self::hora($e->created_at), 'accion' => JornadaCajaEvento::ACCIONES[$e->accion] ?? $e->accion,
                'usuario' => $e->usuario?->name, 'motivo' => $e->motivo,
            ])->values(),
        ];
    }

    /** @return array<string, mixed> */
    private static function retiro(RetiroCaja $r): array
    {
        return [
            'id' => $r->id, 'fecha' => $r->fecha->format('d/m/Y H:i'), 'responsable' => $r->responsable?->name, 'importe' => self::importe($r->getRawOriginal('importe')),
            'motivo' => $r->motivo, 'comprobante' => $r->comprobante !== null, 'estado' => $r->estado(),
        ];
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
