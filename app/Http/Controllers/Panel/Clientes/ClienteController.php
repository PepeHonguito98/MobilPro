<?php

namespace App\Http\Controllers\Panel\Clientes;

use App\Http\Controllers\Controller;
use App\Http\Requests\ClienteRequest;
use App\Models\Cliente;
use App\Models\ClienteContacto;
use App\Models\ClienteDatosFiscales;
use App\Models\ClienteMovimiento;
use App\Models\MedioPago;
use App\Support\Clientes\AvisosIngreso;
use App\Support\Clientes\Billetera;
use App\Support\Clientes\CategoriaCliente;
use App\Support\Clientes\Contactos;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\HistorialCliente;
use App\Support\Esquema\AvisosIngreso as AvisosIngresoEsquema;
use App\Support\Permisos\VistaPreviaRol;
use App\Support\Tesoreria\Cuentas;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Clientes (/panel/clientes): listado, alta, ficha, edición y baja lógica.
 *
 * Contactos: ClienteContactoController. Cuenta corriente: ClienteMovimientoController
 * (reglas en App\Support\Clientes\CuentaCorriente). Dar de baja no borra nada:
 * contactos, datos fiscales y movimientos se conservan y el cliente se puede restaurar.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class ClienteController extends Controller
{
    private const ORDENES = ['apellido', 'nombre', 'deuda', 'a_favor', 'recientes'];

    private const POR_PAGINA = [10, 25, 50, 100];

    public function index(Request $request): Response
    {
        // Etapa 16A: saldos y filtros de cuenta corriente solo con "cuentas.ver".
        $verCuentas = VistaPreviaRol::muestra($request->user(), 'cuentas.ver');
        $filtros = [
            'buscar' => trim((string) $request->query('buscar', '')),
            'cuenta' => $verCuentas && array_key_exists((string) $request->query('cuenta'), CuentaCorriente::ESTADOS) ? (string) $request->query('cuenta') : '',
            'baja' => in_array($request->query('baja'), ['baja', 'todos'], true) ? $request->query('baja') : '',
            'orden' => in_array($request->query('orden'), self::ORDENES, true) && ($verCuentas || ! in_array($request->query('orden'), ['deuda', 'a_favor'], true)) ? $request->query('orden') : 'apellido',
            'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc',
            'por_pagina' => in_array((int) $request->query('por_pagina'), self::POR_PAGINA, true) ? (int) $request->query('por_pagina') : 50,
        ];
        $saldo = CuentaCorriente::SALDO_SQL;

        $clientes = Cliente::query()
            ->select('clientes.*')
            ->conCuenta()
            ->with('contactoPrincipal')
            ->when($filtros['baja'] === 'baja', fn ($q) => $q->onlyTrashed())
            ->when($filtros['baja'] === 'todos', fn ($q) => $q->withTrashed())
            ->buscar($filtros['buscar'])
            ->when($filtros['cuenta'] !== '', fn ($q) => $q->estadoCuenta($filtros['cuenta']))
            ->tap(fn ($q) => match ($filtros['orden']) {
                'apellido' => $q->orderBy('apellido', $filtros['dir'])->orderBy('nombre', $filtros['dir']),
                'nombre' => $q->orderBy('nombre', $filtros['dir'])->orderBy('apellido', $filtros['dir']),
                'deuda' => $q->orderByRaw("{$saldo} ASC")->orderBy('apellido'), // la deuda más grande primero
                'a_favor' => $q->orderByRaw("{$saldo} DESC")->orderBy('apellido'), // más dinero a favor primero
                'recientes' => $q->orderByDesc('clientes.created_at')->orderByDesc('clientes.id'),
            })
            ->orderBy('clientes.id')
            ->paginate($filtros['por_pagina'])
            ->withQueryString()
            ->through(fn (Cliente $c) => [
                'id' => $c->id,
                'nombre_completo' => $c->nombreCompleto(),
                'contacto' => $c->contactoPrincipal ? Contactos::paraMostrar($c->contactoPrincipal) : null,
                'cuenta' => $verCuentas ? CuentaCorriente::resumen($c->saldo, (int) $c->cantidad_movimientos) : null,
                // Separada: a favor y lo que debe (solo si tiene movimientos).
                'billetera' => $verCuentas && (int) $c->cantidad_movimientos > 0 ? Billetera::resumen($c->id) : null,
                'dado_de_baja' => $c->trashed(),
            ]);

        return Inertia::render('Clientes/Index', [
            'clientes' => $clientes,
            'filtros' => $filtros,
            'estados' => CuentaCorriente::ESTADOS,
            'totales' => $verCuentas ? [
                'con_deuda' => Cliente::query()->estadoCuenta('deuda')->count(),
                'a_favor' => Cliente::query()->estadoCuenta('a_favor')->count(),
            ] : null,
        ]);
    }

    public function create(Request $request): Response
    {
        return Inertia::render('Clientes/Form', [
            'cliente' => null,
            'opciones' => self::opciones(),
        ]);
    }

    public function store(ClienteRequest $request): RedirectResponse
    {
        $datos = $request->validated();
        $usuario = $request->user();
        $cliente = DB::transaction(function () use ($datos, $usuario) {
            // Correcciones funcionales: la clasificación se elige en el alta (obligatoria).
            $cliente = Cliente::create(collect($datos)->only(['nombre', 'apellido', 'fecha_nacimiento', 'observaciones'])->all()
                + ['categoria' => $datos['categoria']]);
            CategoriaCliente::inicial($cliente, $usuario);
            $this->guardarFiscales($cliente, $datos['fiscal'] ?? []);
            Contactos::crearIniciales($cliente, $datos['contactos'] ?? []);

            return $cliente;
        });

        return redirect()->route('panel.clientes.show', $cliente)->with('success', "Cliente «{$cliente->nombreCompleto()}» creado.");
    }

    public function show(Request $request, Cliente $cliente): Response
    {
        $filtros = [
            'desde' => self::fechaFiltro($request->query('desde')),
            'hasta' => self::fechaFiltro($request->query('hasta')),
            'tipo' => array_key_exists((string) $request->query('tipo'), ClienteMovimiento::TIPOS) ? (string) $request->query('tipo') : '',
        ];
        $cliente->load(['contactos', 'datosFiscales']);

        return Inertia::render('Clientes/Show', [
            // K1: avisos de nuevo ingreso del cliente (null sin la migración).
            'avisos_ingreso' => AvisosIngresoEsquema::migrada() ? AvisosIngreso::deCliente($cliente) : null,
            'cliente' => [
                'id' => $cliente->id,
                'nombre' => $cliente->nombre,
                'apellido' => $cliente->apellido,
                'nombre_completo' => $cliente->nombreCompleto(),
                'fecha_nacimiento' => $cliente->fecha_nacimiento?->format('d/m/Y'),
                'edad' => $cliente->fecha_nacimiento?->age,
                'observaciones' => $cliente->observaciones,
                'categoria' => $cliente->categoria ?? 'minorista',
                'categoria_historial' => CategoriaCliente::historial($cliente),
                'alta' => $cliente->created_at?->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y'),
                'dado_de_baja' => $cliente->trashed(),
            ],
            'contactos' => $cliente->contactos->map(fn (ClienteContacto $c) => Contactos::paraMostrar($c))->values(),
            'fiscal' => $cliente->datosFiscales ? self::fiscalParaMostrar($cliente->datosFiscales) : null,
            // Etapa 16A: la cuenta corriente solo con "cuentas.ver".
            'cuenta' => VistaPreviaRol::muestra($request->user(), 'cuentas.ver') ? CuentaCorriente::resumenDe($cliente) : null,
            // Billetera: dinero a favor para pagar, con lo pendiente y las señas aparte.
            'billetera' => VistaPreviaRol::muestra($request->user(), 'cuentas.ver') ? Billetera::de($cliente->id) : null,
            'movimientos' => VistaPreviaRol::muestra($request->user(), 'cuentas.ver')
                ? HistorialCliente::enlazarOrigenes(CuentaCorriente::historial($cliente, $filtros), $cliente, $request->user()) : null,
            'filtros' => $filtros,
            'ahora' => now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i'),
            // Etapa 17A: medios de pago para cobros y devoluciones de dinero en cuenta corriente.
            'medios_pago' => collect(MedioPago::opciones())->map(fn ($texto, $valor) => ['valor' => $valor, 'texto' => $texto])->values(),
            // Cuenta en la que entra un pago o de la que sale una devolución (vacío = la cuenta por defecto del medio).
            'cuentas_cobro' => VistaPreviaRol::muestra($request->user(), 'cuentas.ver') ? Cuentas::paraCobro() : [],
            'opciones' => self::opciones(),
            // Etapa 22: pestañas Órdenes, Compras, Pagos y Devoluciones (cada una según su permiso).
            'historial' => HistorialCliente::paraMostrar($cliente, $request->user()),
        ]);
    }

    public function edit(Cliente $cliente): Response
    {
        $fiscal = $cliente->datosFiscales;

        return Inertia::render('Clientes/Form', [
            'cliente' => [
                'id' => $cliente->id,
                'nombre' => $cliente->nombre,
                'apellido' => $cliente->apellido,
                'fecha_nacimiento' => $cliente->fecha_nacimiento?->format('Y-m-d'),
                'observaciones' => $cliente->observaciones,
                'categoria' => $cliente->categoria ?? 'minorista',
                'fiscal' => collect(ClienteDatosFiscales::CAMPOS)->mapWithKeys(fn ($campo) => [$campo => $fiscal?->{$campo}])->all(),
            ],
            'opciones' => self::opciones(),
        ]);
    }

    public function update(ClienteRequest $request, Cliente $cliente): RedirectResponse
    {
        $datos = $request->validated();
        $usuario = $request->user();
        DB::transaction(function () use ($cliente, $datos, $usuario) {
            $cliente->update(collect($datos)->only(['nombre', 'apellido', 'fecha_nacimiento', 'observaciones'])->all());
            // Correcciones funcionales: el cambio de clasificación queda registrado.
            if (isset($datos['categoria'])) {
                CategoriaCliente::cambiar($cliente, $datos['categoria'], $usuario, $datos['categoria_motivo'] ?? null);
            }
            $this->guardarFiscales($cliente, $datos['fiscal'] ?? []);
        });

        return redirect()->route('panel.clientes.show', $cliente)->with('success', 'Datos del cliente actualizados.');
    }

    /** Baja lógica: el cliente deja de aparecer, pero conserva contactos, datos fiscales e historial. */
    public function destroy(Cliente $cliente): RedirectResponse
    {
        $cliente->delete();

        return redirect()->route('panel.clientes.index')
            ->with('success', "«{$cliente->nombreCompleto()}» quedó dado de baja. Su historial se conserva y se puede restaurar.");
    }

    /**
     * Etapa 15: minorista o mayorista desde la ficha. Correcciones funcionales: es el único
     * lugar donde cambia (las órdenes la toman de acá); el cambio queda registrado con
     * usuario, fecha y motivo, y no altera las órdenes ya creadas.
     */
    public function categoria(Request $request, Cliente $cliente): RedirectResponse
    {
        $datos = $request->validate([
            'categoria' => ['required', Rule::in(array_keys(Cliente::CATEGORIAS))],
            'motivo' => ['nullable', 'string', 'max:250'],
        ], ['categoria.*' => 'Elegí minorista o mayorista.']);
        $cambio = CategoriaCliente::cambiar($cliente, $datos['categoria'], $request->user(), $datos['motivo'] ?? null);

        return back()->with('success', $cambio
            ? 'Clasificación: '.Cliente::CATEGORIAS[$datos['categoria']].'. Se aplica a las órdenes nuevas; las anteriores conservan la suya.'
            : 'La clasificación ya era '.mb_strtolower(Cliente::CATEGORIAS[$datos['categoria']]).'.');
    }

    public function restore(Cliente $cliente): RedirectResponse
    {
        $cliente->restore();

        return redirect()->route('panel.clientes.show', $cliente)->with('success', "«{$cliente->nombreCompleto()}» restaurado.");
    }

    /** Guarda los datos fiscales; si quedaron todos vacíos, no se guarda ninguna fila. */
    private function guardarFiscales(Cliente $cliente, array $fiscal): void
    {
        $fiscal = collect(ClienteDatosFiscales::CAMPOS)->mapWithKeys(fn ($campo) => [$campo => $fiscal[$campo] ?? null])->all();
        if (collect($fiscal)->filter(fn ($v) => $v !== null)->isEmpty()) {
            $cliente->datosFiscales()->delete();

            return;
        }
        $cliente->datosFiscales()->updateOrCreate([], $fiscal);
    }

    private static function fiscalParaMostrar(ClienteDatosFiscales $f): array
    {
        return collect(ClienteDatosFiscales::CAMPOS)->mapWithKeys(fn ($campo) => [$campo => $f->{$campo}])->all() + [
            'tipo_identificacion_texto' => $f->tipo_identificacion ? (ClienteDatosFiscales::TIPOS_IDENTIFICACION[$f->tipo_identificacion] ?? $f->tipo_identificacion) : null,
            'condicion_iva_texto' => $f->condicion_iva ? (ClienteDatosFiscales::CONDICIONES_IVA[$f->condicion_iva] ?? $f->condicion_iva) : null,
        ];
    }

    private static function fechaFiltro(mixed $valor): string
    {
        return is_string($valor) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $valor) && checkdate((int) substr($valor, 5, 2), (int) substr($valor, 8, 2), (int) substr($valor, 0, 4))
            ? $valor : '';
    }

    /** Listas de opciones para los formularios (una sola fuente: los modelos). */
    private static function opciones(): array
    {
        $lista = fn (array $valores) => collect($valores)->map(fn ($texto, $valor) => ['valor' => $valor, 'texto' => $texto])->values()->all();

        return [
            'tipos_contacto' => $lista(ClienteContacto::TIPOS),
            'tipos_identificacion' => $lista(ClienteDatosFiscales::TIPOS_IDENTIFICACION),
            'condiciones_iva' => $lista(ClienteDatosFiscales::CONDICIONES_IVA),
            'tipos_movimiento' => collect(ClienteMovimiento::TIPOS)->map(fn ($t, $valor) => ['valor' => $valor, 'texto' => $t['texto'], 'signo' => $t['signo']])->values()->all(),
        ];
    }
}
