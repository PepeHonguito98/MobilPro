<?php

namespace App\Http\Controllers\Panel\Ordenes;

use App\Http\Controllers\Controller;
use App\Http\Requests\OrdenRequest;
use App\Models\Cliente;
use App\Models\ClienteContacto;
use App\Models\MedioPago;
use App\Models\OrdenCotizacion;
use App\Models\OrdenPrueba;
use App\Models\OrdenReparacion;
use App\Models\TipoTrabajo;
use App\Models\User;
use App\Support\Ajustes\Apariencia;
use App\Support\Ajustes\Negocio;
use App\Support\Clientes\Contactos;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\Correcciones;
use App\Support\Esquema\Estrellas as EsquemaEstrellas;
use App\Support\Esquema\MejorasOrdenes;
use App\Support\Finanzas\Transferencias;
use App\Support\Numerador;
use App\Support\Ordenes\Estrellas;
use App\Support\Ordenes\FichaOrden;
use App\Support\Ordenes\FiltroFallas;
use App\Support\Ordenes\RegistroOrden;
use App\Support\Ordenes\ReservaNumero;
use App\Support\Ordenes\TableroTaller;
use App\Support\Ordenes\Tecnicos;
use App\Support\Ordenes\TiposEquipo;
use App\Support\Permisos\DatosEconomicos;
use App\Support\Tesoreria\Cuentas;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Órdenes de reparación (/panel/ordenes): panel del taller, alta (recepción), ficha y
 * comprobantes. Las acciones sobre una orden (estado, diagnóstico, cotizaciones…) están
 * en OrdenAccionController; las reglas, en App\Support\Ordenes.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class OrdenController extends Controller
{
    private const ORDENES = ['atencion', 'recientes', 'antiguas', 'estimada'];

    /** Estados que ya no están en el taller: solo aparecen en la vista «Todas». */
    private const FUERA_DEL_TALLER = ['entregado', 'abandonada'];

    public function index(Request $request): Response
    {
        $filtros = [
            'buscar' => trim((string) $request->query('buscar', '')),
            // Dónde buscar: cliente, orden, equipo o todo (por defecto).
            'campo' => in_array($request->query('campo'), OrdenReparacion::CAMPOS_BUSQUEDA, true) ? $request->query('campo') : 'todo',
            'estado' => array_key_exists((string) $request->query('estado'), OrdenReparacion::ESTADOS) ? (string) $request->query('estado') : '',
            'vista' => in_array($request->query('vista'), ['abiertas', 'atrasadas', 'todas'], true) ? $request->query('vista') : 'abiertas',
            'tecnico' => (string) (int) $request->query('tecnico', 0) === '0' ? '' : (string) (int) $request->query('tecnico'),
            'desde' => self::fecha($request->query('desde')),
            'hasta' => self::fecha($request->query('hasta')),
            'orden' => in_array($request->query('orden'), self::ORDENES, true) ? $request->query('orden') : 'atencion',
            'grupo' => array_key_exists((string) $request->query('grupo'), OrdenReparacion::GRUPOS) ? (string) $request->query('grupo') : '',
            ...($fallas = FiltroFallas::desde($request))->valores(),
            // Etapa 22: accesos rápidos por responsabilidad.
            'cargo' => array_key_exists((string) $request->query('cargo'), self::CARGOS) ? (string) $request->query('cargo') : '',
        ];
        $hoy = now(CuentaCorriente::ZONA)->format('Y-m-d');
        // Etapa 16B: sin "ordenes.importes" el listado no lleva presupuesto, pagado ni pendiente.
        $importes = DatosEconomicos::mostrarImportes($request->user());

        $soloTaller = $filtros['estado'] === '' && $filtros['grupo'] === '' && $filtros['vista'] === 'abiertas';
        $ordenes = OrdenReparacion::query()
            ->with(['cliente:id,nombre,apellido,deleted_at', 'dispositivo.marca:id,nombre', 'tecnico:id,name', 'tiposTrabajo:id,nombre', 'cotizaciones', 'entrega',
                ...(MejorasOrdenes::migrada() ? ['pausaAbierta', 'informadoPor:id,name'] : [])])
            ->buscar($filtros['buscar'], $filtros['campo'])
            ->when($filtros['estado'] !== '', fn ($q) => $q->where('estado', $filtros['estado']))
            ->when($filtros['grupo'] !== '', fn ($q) => $q->whereIn('estado', OrdenReparacion::GRUPOS[$filtros['grupo']]['estados']))
            ->tap(fn ($q) => $fallas->aplicar($q))
            // «En el taller»: sin entregadas ni abandonadas, también al buscar (esas están en «Todas»).
            ->when($soloTaller, fn ($q) => $q->whereNotIn('estado', self::FUERA_DEL_TALLER))
            ->when($filtros['vista'] === 'atrasadas', fn ($q) => $q->atrasadas())
            ->when($filtros['tecnico'] !== '', fn ($q) => $q->where('tecnico_id', (int) $filtros['tecnico']))
            ->when($filtros['cargo'] !== '', fn ($q) => self::filtrarCargo($q, $filtros['cargo'], $request->user()))
            ->when($filtros['desde'] !== '', fn ($q) => $q->where('fecha_ingreso', '>=', $filtros['desde'].' 00:00:00'))
            ->when($filtros['hasta'] !== '', fn ($q) => $q->where('fecha_ingreso', '<=', $filtros['hasta'].' 23:59:59'))
            ->tap(fn ($q) => match ($filtros['orden']) {
                'antiguas' => $q->orderBy('fecha_ingreso')->orderBy('id'),
                // Primero las atrasadas, después las que llevan más tiempo en el taller.
                'atencion' => $q->orderByRaw("CASE WHEN fecha_estimada IS NOT NULL AND fecha_estimada < ? AND estado NOT IN ('entregado', 'sin_reparacion', 'cancelado', 'listo_para_retirar', 'abandonada') THEN 0 ELSE 1 END", [$hoy])
                    ->orderBy('fecha_ingreso')->orderBy('id'),
                'estimada' => $q->orderByRaw('CASE WHEN fecha_estimada IS NULL THEN 1 ELSE 0 END')->orderBy('fecha_estimada')->orderBy('id'),
                default => $q->orderByDesc('fecha_ingreso')->orderByDesc('id'),
            })
            ->paginate(24)
            ->withQueryString();
        $totales = $importes ? CuentaCorriente::totalesDeOrigenes($ordenes->getCollection()) : [];
        $estrellas = Estrellas::deOrdenes($ordenes->getCollection()->pluck('id')->all());
        $ordenes = $ordenes->through(fn (OrdenReparacion $o) => FichaOrden::fila($o, $importes, $totales[$o->id] ?? null, $request->user())
            + ['estrellas' => Estrellas::paraMostrar($o, $estrellas)]);

        $porEstado = OrdenReparacion::query()->selectRaw('estado, COUNT(*) AS cantidad')->groupBy('estado')->pluck('cantidad', 'estado');

        return Inertia::render('Ordenes/Index', [
            'ordenes' => $ordenes,
            'filtros' => $filtros,
            'indicadores' => collect(OrdenReparacion::GRUPOS)->map(fn ($g, $grupo) => [
                'grupo' => $grupo, 'texto' => $g['texto'],
                'cantidad' => collect($g['estados'])->sum(fn ($e) => (int) ($porEstado[$e] ?? 0)),
                'estados' => collect($g['estados'])->map(fn ($e) => OrdenReparacion::ESTADOS[$e])->values(),
            ])->values(),
            'opciones_fallas' => FiltroFallas::opciones(),
            // Buscando en «En el taller»: cuántas entregadas o abandonadas también coinciden (para verlas en el historial).
            'entregadas_coinciden' => $soloTaller && $filtros['buscar'] !== '' ? OrdenReparacion::query()->buscar($filtros['buscar'], $filtros['campo'])
                ->whereIn('estado', self::FUERA_DEL_TALLER)->tap(fn ($q) => $fallas->aplicar($q))
                ->when($filtros['tecnico'] !== '', fn ($q) => $q->where('tecnico_id', (int) $filtros['tecnico']))->count() : 0,
            'atrasadas' => OrdenReparacion::query()->atrasadas()->count(),
            'solicitudes_catalogo' => OrdenReparacion::where('solicitud_catalogo', 'pendiente')->count(),
            // Etapa 17A: técnicos actuales y quienes figuran en alguna orden (para filtrar el historial).
            'tecnicos' => User::query()->whereIn('id', Tecnicos::asignables()->pluck('id'))
                ->orWhereIn('id', OrdenReparacion::query()->whereNotNull('tecnico_id')->select('tecnico_id'))->orderBy('name')->get(['id', 'name']),
            'estados' => OrdenReparacion::ESTADOS,
            'ver_importes' => $importes,
            // Etapa 22: accesos rápidos con su cantidad (órdenes que siguen en el taller).
            'cargos' => collect(self::CARGOS)->map(fn ($texto, $clave) => [
                'valor' => $clave, 'texto' => $texto,
                'cantidad' => self::filtrarCargo(OrdenReparacion::query()->whereIn('estado', TableroTaller::estados()), $clave, $request->user())->count(),
            ])->values(),
        ]);
    }

    public function create(Request $request): Response
    {
        $cliente = $request->integer('cliente') ? Cliente::with('contactos')->find($request->integer('cliente')) : null;
        $recibida = $request->integer('recibida') ? OrdenReparacion::query()->with('cliente.contactos', 'tiposTrabajo')->find($request->integer('recibida')) : null;

        return Inertia::render('Ordenes/Create', [
            // Las de recepción primero: en la unión de arrays gana la clave de la izquierda
            // (tipos_trabajo con grupo y detalle).
            'opciones' => self::opcionesRecepcion() + self::opciones(),
            'ahora' => now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i'),
            'cliente' => $cliente ? self::clienteResumen($cliente) : null,
            // Etapa 15: la orden recién creada (panel de «¿y ahora?» e imagen para WhatsApp).
            'recibida' => $recibida ? FichaOrden::paraCliente($recibida, DatosEconomicos::mostrarImportes($request->user())) : null,
            // Etapa 16B: sin "ordenes.importes" no se carga precio en la recepción.
            'ver_importes' => DatosEconomicos::mostrarImportes($request->user()),
            'negocio' => ['nombre' => Negocio::nombreComercial(), 'logo' => Apariencia::logoUrl('comprobante') ?? Apariencia::logoUrl('menu')],
        ]);
    }

    public function store(OrdenRequest $request): RedirectResponse
    {
        $orden = RegistroOrden::crear($request->validated() + ['_ip' => $request->ip()], $request->user());

        // Etapa 15: vuelve al alta con el panel de la orden creada (otra orden, WhatsApp, ver ficha).
        return redirect()->route('panel.ordenes.create', ['recibida' => $orden->id])->with('success', "Orden {$orden->numero} creada.");
    }

    /**
     * Vista previa (etapa 15): valida todo como el alta y reserva el número que va a tener
     * la orden. No crea nada. Si se vuelve a corregir, el número se libera.
     */
    public function vistaPrevia(OrdenRequest $request): JsonResponse
    {
        // Etapa 16B: la serie depende de la categoría del cliente (OrdenRequest ya la validó).
        return response()->json(ReservaNumero::reservar($request->user(), Numerador::serieDeOrden($request->validated('categoria_cliente'))));
    }

    public function liberarReserva(Request $request): JsonResponse
    {
        $datos = $request->validate(['token' => ['required', 'string', 'size:40']]);
        ReservaNumero::liberar($datos['token'], $request->user());

        return response()->json(['liberada' => true]);
    }

    /** Opciones propias del alta rápida (etapa 15). */
    private static function opcionesRecepcion(): array
    {
        $lista = fn (array $v) => collect($v)->map(fn ($texto, $valor) => ['valor' => (string) $valor, 'texto' => $texto])->values()->all();

        return [
            'encendido_recepcion' => $lista(OrdenReparacion::ENCENDIDO_RECEPCION),
            'elementos' => $lista(OrdenReparacion::ELEMENTOS),
            'riesgo_apagado' => MejorasOrdenes::migrada(),
            // P01: «A cotizar» primero (no exige precio); se guarda sin precio informado.
            'precio_modalidades' => $lista([OrdenReparacion::PRECIO_A_COTIZAR => 'A cotizar (sin precio)'] + OrdenReparacion::PRECIO_MODALIDADES),
            // Seña o pago inicial al recibir (medios activos de Ajustes).
            'medios_pago' => $lista(MedioPago::opciones()),
            'grupos_trabajo' => $lista(TipoTrabajo::GRUPOS),
            'detalles_trabajo' => TipoTrabajo::DETALLES,
            'tipos_trabajo' => TipoTrabajo::query()->activos()->get(['id', 'nombre', 'grupo', 'detalle'])
                ->map(fn ($t) => ['valor' => (string) $t->id, 'texto' => $t->nombre, 'grupo' => $t->grupo ?? 'generales', 'detalle' => TipoTrabajo::claveDetalle($t->nombre, $t->detalle)])->values()->all(),
            'colores' => collect(config('taller.colores_equipo'))->map(fn ($hex, $nombre) => ['nombre' => $nombre, 'hex' => $hex])->values()->all(),
            'horarios' => Negocio::leer()['horarios'],
        ];
    }

    public function show(Request $request, OrdenReparacion $orden): Response
    {
        $importes = DatosEconomicos::mostrarImportes($request->user());

        return Inertia::render('Ordenes/Show', [
            'ver_importes' => $importes,
            // Etapa 18: con el pacto con el cliente, sus solicitudes y su historial.
            'orden' => FichaOrden::para($orden, $request->user()) + ['pacto' => PactadasController::pacto($orden, $request->user())],
            // Estrellas del taller (null sin la migración o con la orden fuera del taller).
            'estrellas' => EsquemaEstrellas::migrada() && ! in_array($orden->estado, Estrellas::FUERA_DEL_TALLER, true)
                ? Estrellas::deOrdenes([$orden->id])[$orden->id] ?? [] : null,
            'opciones' => self::opciones(),
            'ahora' => now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i'),
            'hoy' => now(CuentaCorriente::ZONA)->format('Y-m-d'),
            // Etapa 21.7: dirección de los términos y condiciones (Ajustes avanzados).
            'negocio' => ['nombre' => Negocio::nombreComercial(), 'logo' => Apariencia::logoUrl('comprobante') ?? Apariencia::logoUrl('menu'),
                'terminos_url' => Negocio::terminosUrl()],
        ]);
    }

    /** Comprobante imprimible (recepción o entrega). Se guarda como PDF desde «Imprimir». */
    public function comprobante(Request $request, OrdenReparacion $orden, string $tipo): Response
    {
        // Etapa 16B: sin "ordenes.importes" el comprobante sale sin precio, presupuesto ni pagos.
        $importes = DatosEconomicos::mostrarImportes($request->user());
        $si = fn ($valor) => $importes ? $valor : null;
        abort_unless(in_array($tipo, ['recepcion', 'entrega'], true), 404);
        abort_if($tipo === 'entrega' && $orden->entrega === null, 404);
        $orden->load(['accesorios', 'checklist', 'recibidoPor:id,name', 'cotizaciones.detalles', 'cotizaciones.autorizacion', 'entrega.entregadoPor:id,name', 'dispositivo.marca']);
        $cotizacion = $orden->cotizaciones->firstWhere('estado', 'aprobada') ?? $orden->cotizaciones->first();
        $checklist = $orden->checklist->keyBy('item');

        return Inertia::render('Ordenes/Comprobante', [
            'tipo' => $tipo,
            // Nombre comercial configurable (Ajustes); el resto de los datos, de config/taller.php.
            'taller' => array_merge((array) config('taller.datos'), ['nombre' => Negocio::nombreComercial()]),
            'logo' => Apariencia::logoUrl('comprobante'),
            'condiciones' => config('taller.condiciones_recepcion'),
            'terminos_url' => Negocio::terminosUrl(), // etapa 21.7
            'ver_importes' => $importes,
            'orden' => [
                'numero' => $orden->numero,
                'fecha_ingreso' => $orden->fecha_ingreso->format('d/m/Y H:i'),
                'recibido_por' => $orden->recibidoPor?->name,
                'cliente' => $orden->cliente_snapshot,
                'equipo' => $orden->nombreEquipo(),
                'tipo_dispositivo' => TiposEquipo::nombre($orden->tipo_dispositivo),
                'color' => $orden->color, 'imei1' => $orden->imei1, 'imei2' => $orden->imei2, 'serie' => $orden->serie,
                'encendido' => OrdenReparacion::ENCENDIDO[$orden->estado_encendido] ?? null,
                'elementos' => $orden->elementosRecibidos(),
                'acepta_riesgo_apagado' => MejorasOrdenes::migrada() && $orden->acepta_riesgo_apagado,
                'precio' => $si($orden->textoPrecio()),
                'codigo' => $orden->codigo_tecnico,
                'desbloqueo' => OrdenReparacion::DESBLOQUEO[$orden->desbloqueo] ?? null,
                'falla_declarada' => $orden->falla_declarada,
                'como_se_dano' => $orden->como_se_dano,
                'estado_general' => $orden->estado_general,
                'danos' => collect($orden->danos ?? [])->map(fn ($d) => config("taller.danos.{$d}", $d))->values(),
                'danos_observaciones' => $orden->danos_observaciones,
                'checklist' => collect(config('taller.checklist'))->map(fn ($texto, $item) => [
                    'texto' => $texto, 'resultado' => OrdenReparacion::RESULTADOS_CHECKLIST[$checklist[$item]->resultado ?? 'no_probado'],
                ])->values(),
                'accesorios' => $orden->accesorios->map->only(['nombre', 'cantidad', 'observacion'])->values(),
                'observaciones' => $orden->observaciones_recepcion,
                'fecha_estimada' => $orden->textoFechaEstimada(),
                'presupuesto' => $importes && $cotizacion ? ['version' => $cotizacion->version, 'estado' => OrdenCotizacion::ESTADOS[$cotizacion->estado],
                    'total' => Dinero::normalizar($cotizacion->getRawOriginal('total'))] : null,
                'pagado' => $si(CuentaCorriente::totalesDeOrigen($orden)['pagado']),
                'entrega' => FichaOrden::entrega($orden, $importes),
            ],
        ]);
    }

    private static function clienteResumen(Cliente $c): array
    {
        return [
            'id' => $c->id,
            'nombre' => $c->nombreCompleto(),
            'categoria' => $c->categoria ?? 'minorista',
            'contactos' => $c->contactos->map(fn (ClienteContacto $x) => Contactos::paraMostrar($x))->values(),
        ];
    }

    private static function fecha(mixed $v): string
    {
        return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : '';
    }

    /** Etapa 22: accesos rápidos del listado. */
    public const CARGOS = ['sin_asignar' => 'Sin asignar', 'mias' => 'A mi cargo', 'otros' => 'Asignadas a otros', 'intervencion' => 'Requieren intervención'];

    private static function filtrarCargo($q, string $cargo, User $usuario)
    {
        return match ($cargo) {
            'sin_asignar' => $q->whereNull('tecnico_id')->whereIn('estado', Tecnicos::ESTADOS_TOMABLES),
            'mias' => TableroTaller::aCargo($q, $usuario),
            'otros' => TableroTaller::deOtros($q, $usuario),
            'intervencion' => TableroTaller::requierenIntervencion($q, $usuario),
            default => $q,
        };
    }

    /** Opciones de los formularios (una sola fuente: modelos y config/taller.php). */
    public static function opciones(): array
    {
        $lista = fn (array $v) => collect($v)->map(fn ($texto, $valor) => ['valor' => (string) $valor, 'texto' => $texto])->values()->all();

        return [
            'estados' => $lista(OrdenReparacion::ESTADOS),
            // Etapa 22: tipos configurables (con su identificación y sus fallas).
            'tipos_dispositivo' => TiposEquipo::opciones(),
            'encendido' => $lista(OrdenReparacion::ENCENDIDO),
            'desbloqueo' => $lista(OrdenReparacion::METODOS_ACCESO),
            // P01d: con la clave de aclaración («otro» pide el trabajo detallado al editar en la ficha).
            'tipos_trabajo' => TipoTrabajo::query()->activos()->get(['id', 'nombre', 'detalle'])
                ->map(fn ($t) => ['valor' => (string) $t->id, 'texto' => $t->nombre, 'detalle' => TipoTrabajo::claveDetalle($t->nombre, $t->detalle)])->values()->all(),
            'medios_comunicacion' => $lista(OrdenReparacion::MEDIOS_COMUNICACION),
            'resultados_checklist' => $lista(OrdenReparacion::RESULTADOS_CHECKLIST),
            'checklist' => $lista(config('taller.checklist')),
            'danos' => $lista(config('taller.danos')),
            'accesorios' => config('taller.accesorios_sugeridos'),
            'tipos_linea' => $lista(OrdenCotizacion::TIPOS_LINEA),
            'medios_autorizacion' => $lista(OrdenCotizacion::MEDIOS_AUTORIZACION),
            'resultados_prueba' => $lista(OrdenPrueba::RESULTADOS),
            'medios_pago' => $lista(MedioPago::opciones()),
            // Cuenta financiera de cada cobro: se propone la del medio por defecto y se puede cambiar.
            'cuentas_cobro' => Cuentas::paraCobro(),
            'pide_llegada' => Transferencias::activa(),
            // Correcciones funcionales: recargo % de cada medio (para mostrarlo antes de cobrar).
            'recargos_medios' => Correcciones::migrada()
                ? MedioPago::query()->where('activo', true)->pluck('recargo_porcentaje', 'clave')->map(fn ($v) => Dinero::normalizar((string) $v))->all() : (object) [],
            'tecnicos' => Tecnicos::opciones(),
        ];
    }
}
