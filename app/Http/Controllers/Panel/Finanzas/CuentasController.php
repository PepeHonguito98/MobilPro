<?php

namespace App\Http\Controllers\Panel\Finanzas;

use App\Http\Controllers\Controller;
use App\Models\CuentaContable;
use App\Models\CuentaFinanciera;
use App\Models\EntidadFinanciera;
use App\Models\MedioPago;
use App\Models\Socio;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Demo\ModoDemo;
use App\Support\Esquema\Etapa1Tesoreria;
use App\Support\Finanzas\Tesoreria;
use App\Support\Tesoreria\Acreditaciones;
use App\Support\Tesoreria\Cierres;
use App\Support\Tesoreria\Cuentas;
use App\Support\Tesoreria\Socios;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Tesorería (plan maestro económico, etapa 1): entidades y cuentas financieras, medios por defecto,
 * transferencias entre cuentas, acreditaciones, aportes y retiros de socios y cierres de caja.
 * Cada acción exige su capacidad en la ruta y los servicios vuelven a validar. Nada viene precargado.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class CuentasController extends Controller
{
    public function index(): Response
    {
        $migrada = Etapa1Tesoreria::migrada();
        $opciones = fn ($coleccion, string $v, string $t) => collect($coleccion)->map(fn ($x) => ['valor' => (string) $x[$v], 'texto' => $x[$t]])->values();

        return Inertia::render('Finanzas/Cuentas', [
            'disponible' => $migrada,
            'entidades' => $migrada ? EntidadFinanciera::query()->orderByDesc('activa')->orderBy('nombre')->get()
                ->map(fn ($e) => ['id' => $e->id, 'nombre' => $e->nombre, 'tipo' => $e->tipo, 'activa' => $e->activa])->values() : [],
            'entidad_tipos' => collect(EntidadFinanciera::TIPOS)->map(fn ($t, $v) => ['valor' => $v, 'texto' => $t])->values(),
            'cuentas' => Cuentas::listar(),
            'cuenta_tipos' => collect(Cuentas::TIPOS)->map(fn ($t, $v) => ['valor' => $v, 'texto' => $t['texto']])->values(),
            'medios' => collect(MedioPago::opciones())->map(function ($texto, $clave) use ($migrada) {
                return ['clave' => $clave, 'texto' => $texto, 'cuenta_id' => $migrada ? DB::table('medio_cuenta')->where('medio', $clave)->value('cuenta_financiera_id') : null];
            })->values(),
            'socios' => $migrada ? Socio::query()->orderByDesc('activo')->orderBy('nombre')->get()->map(fn ($s) => ['id' => $s->id, 'nombre' => $s->nombre, 'activo' => $s->activo])->values() : [],
            'contrapartidas' => $migrada ? Socios::contrapartidas() : [],
            'cuentas_cargo' => $opciones(CuentaContable::query()->where('imputable', true)->where('activa', true)->whereIn('tipo', ['egreso', 'activo', 'pasivo'])
                ->where('codigo', 'not like', '1.1%')->orderBy('codigo')->get(['id', 'codigo', 'nombre'])->map(fn ($c) => ['id' => $c->id, 'texto' => "{$c->codigo} · {$c->nombre}"]), 'id', 'texto'),
            'recientes' => $migrada ? $this->recientes() : ['acreditaciones' => [], 'socios' => [], 'cierres' => []],
            'ahora' => now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i'),
            'demo' => ModoDemo::activo(),
        ]);
    }

    /** @return array{acreditaciones: list<array<string, mixed>>, socios: list<array<string, mixed>>, cierres: list<array<string, mixed>>} */
    private function recientes(): array
    {
        $nombres = CuentaFinanciera::query()->pluck('nombre', 'id');

        return [
            'acreditaciones' => DB::table('acreditaciones')->orderByDesc('id')->limit(15)->get()->map(fn ($a) => [
                'id' => $a->id, 'fecha' => substr((string) $a->fecha, 0, 16), 'origen' => $nombres[$a->cuenta_origen_id] ?? '', 'destino' => $nombres[$a->cuenta_destino_id] ?? '',
                'bruto' => Dinero::normalizar((string) $a->bruto), 'comision' => Dinero::normalizar((string) $a->comision), 'retenciones' => Dinero::normalizar((string) $a->retenciones),
                'neto' => Dinero::normalizar((string) $a->neto),
                'anulable' => ! DB::table('caja_movimientos as r')->join('caja_movimientos as o', 'o.id', '=', 'r.revierte_id')->where('o.operacion', $a->operacion)->exists(),
                'caja_id' => DB::table('caja_movimientos')->where('operacion', $a->operacion)->where('tipo', 'acreditacion')->orderBy('id')->value('id'),
            ])->all(),
            'socios' => DB::table('movimientos_socios as ms')->join('caja_movimientos as c', 'c.id', '=', 'ms.caja_movimiento_id')->join('socios as s', 's.id', '=', 'ms.socio_id')
                ->join('cuentas_contables as cc', 'cc.id', '=', 'ms.cuenta_contrapartida_id')->orderByDesc('c.id')->limit(15)
                ->get(['c.id', 'c.fecha', 'c.importe', 'ms.tipo', 's.nombre as socio', 'cc.codigo', 'cc.nombre as cuenta', 'c.cuenta_financiera_id'])->map(fn ($m) => [
                    'id' => $m->id, 'fecha' => substr((string) $m->fecha, 0, 16), 'tipo' => $m->tipo, 'socio' => $m->socio, 'importe' => Dinero::normalizar((string) $m->importe),
                    'contrapartida' => "{$m->codigo} · {$m->cuenta}", 'cuenta' => $nombres[$m->cuenta_financiera_id] ?? '',
                    'anulable' => ! DB::table('caja_movimientos')->where('revierte_id', $m->id)->exists(),
                ])->all(),
            'cierres' => DB::table('cierres_caja')->orderByDesc('id')->limit(15)->get()->map(fn ($c) => [
                'id' => $c->id, 'fecha' => substr((string) $c->fecha, 0, 16), 'cuenta' => $nombres[$c->cuenta_financiera_id] ?? '', 'sistema' => Dinero::normalizar((string) $c->saldo_sistema),
                'contado' => Dinero::normalizar((string) $c->saldo_contado), 'diferencia' => Dinero::normalizar((string) $c->diferencia), 'observaciones' => $c->observaciones,
            ])->all(),
        ];
    }

    public function entidadStore(Request $request): RedirectResponse
    {
        Cuentas::crearEntidad($request->only('nombre', 'tipo'), $request->user());

        return back()->with('success', 'Entidad agregada.');
    }

    public function entidadUpdate(Request $request, EntidadFinanciera $entidad): RedirectResponse
    {
        Cuentas::actualizarEntidad($entidad, $request->only('nombre', 'tipo', 'activa'), $request->user());

        return back()->with('success', 'Entidad guardada.');
    }

    public function cuentaStore(Request $request): RedirectResponse
    {
        Cuentas::crearCuenta($request->only('nombre', 'tipo', 'entidad_id', 'medio', 'identificador', 'orden'), $request->user());

        return back()->with('success', 'Cuenta agregada. Todavía no tiene saldo: se carga con el inicio de la contabilidad.');
    }

    public function cuentaUpdate(Request $request, CuentaFinanciera $cuenta): RedirectResponse
    {
        Cuentas::actualizarCuenta($cuenta, $request->only('nombre', 'entidad_id', 'identificador', 'orden', 'activa'), $request->user());

        return back()->with('success', 'Cuenta guardada.');
    }

    public function medioAsignar(Request $request): RedirectResponse
    {
        $d = $request->validate(['medio' => ['required', 'string'], 'cuenta_id' => ['nullable', 'integer']]);
        Cuentas::asignarMedio($d['medio'], $d['cuenta_id'] ?? null, $request->user());

        return back()->with('success', 'Cuenta por defecto guardada.');
    }

    public function socioStore(Request $request): RedirectResponse
    {
        Socios::crear((string) $request->input('nombre'), $request->user());

        return back()->with('success', 'Socio agregado.');
    }

    public function socioUpdate(Request $request, Socio $socio): RedirectResponse
    {
        Socios::actualizar($socio, (string) $request->input('nombre'), $request->boolean('activo'), $request->user());

        return back()->with('success', 'Socio guardado.');
    }

    public function transferir(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'cuenta_origen_id' => ['required', 'integer'], 'cuenta_destino_id' => ['required', 'integer'], 'importe' => ['required', 'string', 'max:20'],
            'observaciones' => ['nullable', 'string', 'max:500'], 'fecha' => ['nullable', 'date_format:Y-m-d\TH:i'],
        ]);
        $d['importe'] = Dinero::desdeEntrada($d['importe']) ?? '0';
        Tesoreria::transferencia($d, $request->user());

        return back()->with('success', 'Transferencia registrada.');
    }

    public function acreditar(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'cuenta_origen_id' => ['required', 'integer'], 'cuenta_destino_id' => ['required', 'integer'], 'bruto' => ['required', 'string', 'max:20'],
            'comision' => ['nullable', 'string', 'max:20'], 'retenciones' => ['nullable', 'string', 'max:20'],
            'cuenta_comision_id' => ['nullable', 'integer'], 'cuenta_retencion_id' => ['nullable', 'integer'],
            'observaciones' => ['nullable', 'string', 'max:500'], 'fecha' => ['nullable', 'date_format:Y-m-d\TH:i'],
        ]);
        foreach (['bruto', 'comision', 'retenciones'] as $k) {
            $d[$k] = Dinero::desdeEntrada((string) ($d[$k] ?? '')) ?? '0';
        }
        Acreditaciones::registrar($d, $request->user());

        return back()->with('success', 'Acreditación registrada.');
    }

    public function socioMovimiento(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'tipo' => ['required', 'in:aporte,retiro'], 'socio_id' => ['required', 'integer'], 'cuenta_financiera_id' => ['required', 'integer'],
            'cuenta_contrapartida_id' => ['required', 'integer'], 'importe' => ['required', 'string', 'max:20'], 'concepto' => ['nullable', 'string', 'max:190'],
            'observaciones' => ['nullable', 'string', 'max:500'], 'fecha' => ['nullable', 'date_format:Y-m-d\TH:i'],
        ]);
        $d['importe'] = Dinero::desdeEntrada($d['importe']) ?? '0';
        Socios::mover($d, $request->user());

        return back()->with('success', $d['tipo'] === 'aporte' ? 'Aporte registrado.' : 'Retiro registrado.');
    }

    public function cierre(Request $request, CuentaFinanciera $cuenta): RedirectResponse
    {
        $d = $request->validate(['saldo_contado' => ['required', 'string', 'max:20'], 'observaciones' => ['nullable', 'string', 'max:500'], 'ajustar' => ['nullable', 'boolean']]);
        Cierres::registrar($cuenta, Dinero::desdeEntrada($d['saldo_contado']) ?? '0', $d['observaciones'] ?? null, (bool) ($d['ajustar'] ?? false), $request->user());

        return back()->with('success', 'Cierre de caja registrado.');
    }
}
