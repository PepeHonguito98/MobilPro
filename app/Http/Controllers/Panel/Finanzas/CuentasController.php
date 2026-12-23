<?php

namespace App\Http\Controllers\Panel\Finanzas;

use App\Http\Controllers\Controller;
use App\Models\CajaMovimiento;
use App\Models\CuentaContable;
use App\Models\CuentaFinanciera;
use App\Models\EntidadFinanciera;
use App\Models\MedioPago;
use App\Models\Socio;
use App\Models\User;
use App\Support\Avatar\CuentasFinancieras;
use App\Support\Avatar\ModoAvatar;
use App\Support\Avatar\Socios as SociosAvatar;
use App\Support\Clientes\Billetera;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Demo\Entorno;
use App\Support\Esquema\DivisasDinero;
use App\Support\Esquema\Etapa1Tesoreria;
use App\Support\Finanzas\Divisas;
use App\Support\Finanzas\Informes;
use App\Support\Finanzas\SeleccionCuentas;
use App\Support\Finanzas\Tesoreria;
use App\Support\Tesoreria\Acreditaciones;
use App\Support\Tesoreria\Bolsillo;
use App\Support\Tesoreria\Cierres;
use App\Support\Tesoreria\CuentaDesconocida;
use App\Support\Tesoreria\Cuentas;
use App\Support\Tesoreria\CuentasPorCategoria;
use App\Support\Tesoreria\Socios;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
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
    public function index(Request $request): Response
    {
        $migrada = Etapa1Tesoreria::migrada();
        $periodo = $request->validate(['flujo' => ['nullable', Rule::in(array_keys(Informes::PERIODOS_FLUJO))]])['flujo'] ?? 'mes';
        // MODO AVATAR: eliminar y cambiar tipo/medio solo sin uso; desactivar aunque tenga saldo.
        $avatar = $migrada && ModoAvatar::activo($request->user());
        $usos = $avatar ? CuentaFinanciera::query()->get()->mapWithKeys(fn (CuentaFinanciera $c) => [$c->id => CuentasFinancieras::enUso($c)]) : collect();
        $opciones = fn ($coleccion, string $v, string $t) => collect($coleccion)->map(fn ($x) => ['valor' => (string) $x[$v], 'texto' => $x[$t]])->values();

        return Inertia::render('Finanzas/Cuentas', [
            'disponible' => $migrada,
            'entidades' => $migrada ? EntidadFinanciera::query()->orderByDesc('activa')->orderBy('nombre')->get()
                ->map(fn ($e) => ['id' => $e->id, 'nombre' => $e->nombre, 'tipo' => $e->tipo, 'activa' => $e->activa])->values() : [],
            'entidad_tipos' => collect(EntidadFinanciera::TIPOS)->map(fn ($t, $v) => ['valor' => $v, 'texto' => $t])->values(),
            'cuentas' => collect(Cuentas::listar())->map(fn (array $c) => $avatar ? $c + ['en_uso' => $usos[$c['id']] ?? null] : $c)->values()->all(),
            'cuenta_tipos' => collect(Cuentas::TIPOS)->map(fn ($t, $v) => ['valor' => $v, 'texto' => $t['texto']])->values(),
            'medios' => collect(MedioPago::opciones())->map(function ($texto, $clave) use ($migrada) {
                return ['clave' => $clave, 'texto' => $texto, 'cuenta_id' => $migrada ? DB::table('medio_cuenta')->where('medio', $clave)->value('cuenta_financiera_id') : null];
            })->values(),
            // Cuenta preferida para cobrar cada categoría del inventario con cada medio (ventas).
            'cuentas_por_categoria' => $migrada ? CuentasPorCategoria::configuracion() : [],
            // MODO AVATAR: cuántos aportes o retiros tiene cada socio (eliminarlo pide a qué socio pasarlos).
            'socios' => $migrada ? Socio::query()->orderByDesc('activo')->orderBy('nombre')->get()
                ->map(fn ($s) => ['id' => $s->id, 'nombre' => $s->nombre, 'activo' => $s->activo] + ($avatar ? ['movimientos' => SociosAvatar::movimientos($s)] : []))->values() : [],
            'contrapartidas' => $migrada ? Socios::contrapartidas() : [],
            // Lo que cada socio puso de su bolsillo y hay que devolverle.
            'deudas_socios' => collect(Bolsillo::deudas())->map(fn (string $importe, int $id) => ['id' => $id, 'nombre' => (string) Socio::query()->whereKey($id)->value('nombre'), 'importe' => $importe])->values(),
            // Lo que los clientes tienen a favor (su billetera): plata de ellos, no se le agrega ni se transfiere.
            'a_favor_clientes' => Billetera::aFavorDeClientes(),
            // En qué cuentas está esa plata, por los últimos cobros de cada cliente (solo para marcarlas).
            'a_favor_cuentas' => Billetera::repartoPorCuentas(),
            'usuarios_socio' => $migrada ? self::usuariosParaSocio() : [],
            'cuentas_cargo' => $opciones(CuentaContable::query()->where('imputable', true)->where('activa', true)->whereIn('tipo', ['egreso', 'activo', 'pasivo'])
                ->where('codigo', 'not like', '1.1%')->orderBy('codigo')->get(['id', 'codigo', 'nombre'])->map(fn ($c) => ['id' => $c->id, 'texto' => "{$c->codigo} · {$c->nombre}"]), 'id', 'texto'),
            'recientes' => $migrada ? $this->recientes() : ['acreditaciones' => [], 'socios' => [], 'cierres' => []],
            'ahora' => now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i'),
            'demo' => Entorno::dePrueba(),
            // Tarjeta «Flujo de efectivo»: dinero que entró y salió (mismo criterio que Informes).
            'flujo' => $migrada ? Informes::flujoComparado($periodo, now(CuentaCorriente::ZONA), SeleccionCuentas::filtro($request->user())) : null,
            // Cuentas marcadas o no para los gráficos (Cuentas, Balances e Informes), con su color.
            'seleccion' => SeleccionCuentas::opciones($request->user()),
            // Saldo sin cuenta asignada por medio, para pasarlo a las cuentas del sistema.
            'sin_asignar' => CuentaDesconocida::sinAsignar(),
            'paleta' => Cuentas::PALETA,
            // Divisas activas: moneda de una cuenta nueva y cotización propuesta al transferir.
            'divisas' => $migrada && DivisasDinero::migrada() ? Divisas::opciones() : [],
        ]);
    }

    /**
     * Nombres de los usuarios activos que todavía no figuran como socios.
     *
     * @return list<string>
     */
    private static function usuariosParaSocio(): array
    {
        $socios = Socio::query()->pluck('nombre')->map(fn ($n) => mb_strtolower(trim($n)))->all();

        return User::query()->where('activo', true)->orderBy('name')->pluck('name')
            ->reject(fn ($n) => in_array(mb_strtolower(trim($n)), $socios, true))->unique()->values()->all();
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
                    'anulable' => ! DB::table('caja_movimientos')->where('revierte_id', $m->id)->exists() && Bolsillo::bloqueo(CajaMovimiento::query()->findOrFail($m->id)) === null,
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

    /** Cuentas que no se muestran en los gráficos (preferencia del usuario). */
    public function seleccion(Request $request): RedirectResponse
    {
        $datos = $request->validate(['ocultas' => ['present', 'array'], 'ocultas.*' => ['integer', Rule::in(SeleccionCuentas::validas())]],
            ['ocultas.*.in' => 'Esa cuenta no existe.']);
        SeleccionCuentas::guardar($request->user(), $datos['ocultas']);

        return back();
    }

    public function cuentaStore(Request $request): RedirectResponse
    {
        Cuentas::crearCuenta($request->only('nombre', 'tipo', 'entidad_id', 'medio', 'identificador', 'orden', 'alias', 'cbu', 'titular', 'color', 'moneda'), $request->user());

        return back()->with('success', 'Cuenta agregada. Todavía no tiene saldo: se carga con el inicio de la contabilidad.');
    }

    public function cuentaUpdate(Request $request, CuentaFinanciera $cuenta): RedirectResponse
    {
        Cuentas::actualizarCuenta($cuenta, $request->only('nombre', 'entidad_id', 'identificador', 'orden', 'activa', 'alias', 'cbu', 'titular', 'color', 'moneda'), $request->user());

        return back()->with('success', 'Cuenta guardada.');
    }

    public function medioAsignar(Request $request): RedirectResponse
    {
        $d = $request->validate(['medio' => ['required', 'string'], 'cuenta_id' => ['nullable', 'integer']]);
        Cuentas::asignarMedio($d['medio'], $d['cuenta_id'] ?? null, $request->user());

        return back()->with('success', 'Cuenta por defecto guardada.');
    }

    /** Cuenta preferida para cobrar una categoría con un medio de pago (vacía = la por defecto del medio). */
    public function categoriaAsignar(Request $request): RedirectResponse
    {
        $d = $request->validate(['categoria' => ['required', 'string'], 'medio' => ['required', 'string'], 'cuenta_id' => ['nullable', 'integer']]);
        CuentasPorCategoria::asignar($d['categoria'], $d['medio'], isset($d['cuenta_id']) ? (int) $d['cuenta_id'] : null, $request->user());

        return back()->with('success', 'Cuenta de la categoría guardada.');
    }

    /** El socio se elige entre los usuarios activos del sistema (se guarda con el nombre del usuario). */
    public function socioStore(Request $request): RedirectResponse
    {
        $request->validate(['nombre' => ['required', 'string', Rule::in(self::usuariosParaSocio())]],
            ['nombre.required' => 'Elegí el usuario.', 'nombre.in' => 'Elegí un usuario activo del sistema que todavía no sea socio.']);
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
            'cuenta_origen_id' => ['required', 'integer'], 'cuenta_destino_id' => ['required', 'integer'], 'importe' => ['nullable', 'string', 'max:20'],
            // Divisas: cantidad que sale (cuenta de origen en divisa) y que entra (cuenta de destino en otra moneda).
            'cantidad_origen' => ['nullable', 'string', 'max:20'], 'cantidad_destino' => ['nullable', 'string', 'max:20'],
            'observaciones' => ['nullable', 'string', 'max:500'], 'fecha' => ['nullable', 'date_format:Y-m-d\TH:i'],
        ]);
        $d['importe'] = Dinero::desdeEntrada($d['importe'] ?? '') ?? '0';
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

    /** Retiro de quien lo registra (Programador o Socio) desde una cuenta del sistema («Cuenta desconocida» por defecto). */
    public function retiroDesconocida(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'importe' => ['required', 'string', 'max:20'], 'observaciones' => ['required', 'string', 'max:500'], 'fecha' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'cuenta_financiera_id' => ['nullable', 'integer', Rule::in(CuentaDesconocida::ids())],
        ], ['cuenta_financiera_id.in' => 'Elegí una cuenta del sistema.']);
        $d['importe'] = Dinero::desdeEntrada($d['importe']) ?? '0';
        CuentaDesconocida::retirar($d, $request->user());

        return back()->with('success', 'Retiro registrado.');
    }

    /** Pasa el saldo sin cuenta asignada a las cuentas del sistema («Efectivo desconocido» y «Cuenta desconocida»). */
    public function traspasoSistema(Request $request): RedirectResponse
    {
        $request->validate(['confirmo' => ['accepted']], ['confirmo.accepted' => 'Confirmá el traspaso.']);
        $pasado = collect(CuentaDesconocida::traspasarSinAsignar($request->user()))
            ->reject(fn (string $importe) => Dinero::comparar($importe, '0') === 0)
            ->map(fn (string $importe, string $medio) => CuentaDesconocida::SISTEMA[$medio][0].': '.Dinero::formatear($importe));

        return back()->with('success', $pasado->isEmpty() ? 'No había saldo sin cuenta asignada.' : 'Saldo pasado. '.$pasado->implode(' · ').'.');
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

    /** Devuelve a un socio lo que puso de su bolsillo y el negocio le debe. */
    public function socioDevolver(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'socio_id' => ['required', 'integer'], 'cuenta_financiera_id' => ['required', 'integer'], 'importe' => ['required', 'string', 'max:20'], 'observaciones' => ['nullable', 'string', 'max:500'],
        ], ['cuenta_financiera_id.required' => 'Elegí de qué cuenta sale.', 'importe.required' => 'Escribí el importe.']);
        Bolsillo::devolver((int) $d['socio_id'], (int) $d['cuenta_financiera_id'], Dinero::desdeEntrada($d['importe']) ?? '0.00', $d['observaciones'] ?? null, $request->user());

        return back()->with('success', 'Devolución registrada.');
    }

    public function cierre(Request $request, CuentaFinanciera $cuenta): RedirectResponse
    {
        $d = $request->validate(['saldo_contado' => ['required', 'string', 'max:20'], 'observaciones' => ['nullable', 'string', 'max:500'], 'ajustar' => ['nullable', 'boolean']]);
        Cierres::registrar($cuenta, Dinero::desdeEntrada($d['saldo_contado']) ?? '0', $d['observaciones'] ?? null, (bool) ($d['ajustar'] ?? false), $request->user());

        return back()->with('success', 'Cierre de caja registrado.');
    }
}
