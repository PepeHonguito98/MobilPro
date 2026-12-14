<?php

namespace App\Http\Controllers\Panel\Ordenes;

use App\Http\Controllers\Controller;
use App\Http\Requests\OrdenRequest;
use App\Models\Cliente;
use App\Models\ClienteContacto;
use App\Models\ClienteMovimiento;
use App\Models\InventarioMovimiento;
use App\Models\MedioPago;
use App\Models\OrdenAsignacion;
use App\Models\OrdenCambio;
use App\Models\OrdenCosto;
use App\Models\OrdenCotizacion;
use App\Models\OrdenNota;
use App\Models\OrdenPago;
use App\Models\OrdenPrueba;
use App\Models\OrdenReparacion;
use App\Models\TipoTrabajo;
use App\Models\User;
use App\Models\UsuarioRol;
use App\Support\Ajustes\Apariencia;
use App\Support\Ajustes\Negocio;
use App\Support\Catalogo\IdentidadEquipo;
use App\Support\Clientes\Contactos;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Clientes\Telefonos;
use App\Support\Esquema\Correcciones;
use App\Support\Esquema\Etapa22;
use App\Support\Esquema\P01Complemento;
use App\Support\Esquema\P01v3;
use App\Support\Finanzas\Costos;
use App\Support\Finanzas\Transferencias;
use App\Support\Numerador;
use App\Support\Ordenes\ControlCalidad;
use App\Support\Ordenes\Cotizaciones;
use App\Support\Ordenes\CredencialesEquipo;
use App\Support\Ordenes\Cronometro;
use App\Support\Ordenes\DatosProtegidos;
use App\Support\Ordenes\Finalizacion;
use App\Support\Ordenes\FlujoOrden;
use App\Support\Ordenes\MensajeRetiro;
use App\Support\Ordenes\MensajesCliente;
use App\Support\Ordenes\Pactos;
use App\Support\Ordenes\PagosOrden;
use App\Support\Ordenes\Participantes;
use App\Support\Ordenes\RegistroOrden;
use App\Support\Ordenes\Reingresos;
use App\Support\Ordenes\RelojOrden;
use App\Support\Ordenes\ReservaNumero;
use App\Support\Ordenes\SectoresTaller;
use App\Support\Ordenes\TableroTaller;
use App\Support\Ordenes\Tecnicos;
use App\Support\Ordenes\TiposEquipo;
use App\Support\Ordenes\TrabajoTecnico;
use App\Support\Ordenes\VerificacionEquipo;
use App\Support\Permisos\DatosEconomicos;
use App\Support\Permisos\Jerarquia;
use App\Support\Permisos\VistaPreviaRol;
use App\Support\Tesoreria\Cuentas;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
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

    public function index(Request $request): Response
    {
        $filtros = [
            'buscar' => trim((string) $request->query('buscar', '')),
            'estado' => array_key_exists((string) $request->query('estado'), OrdenReparacion::ESTADOS) ? (string) $request->query('estado') : '',
            'vista' => in_array($request->query('vista'), ['abiertas', 'atrasadas', 'todas'], true) ? $request->query('vista') : 'abiertas',
            'tecnico' => (string) (int) $request->query('tecnico', 0) === '0' ? '' : (string) (int) $request->query('tecnico'),
            'desde' => self::fecha($request->query('desde')),
            'hasta' => self::fecha($request->query('hasta')),
            'orden' => in_array($request->query('orden'), self::ORDENES, true) ? $request->query('orden') : 'atencion',
            'grupo' => array_key_exists((string) $request->query('grupo'), OrdenReparacion::GRUPOS) ? (string) $request->query('grupo') : '',
            'tipo' => (string) (int) $request->query('tipo', 0) === '0' ? '' : (string) (int) $request->query('tipo'),
            // Etapa 22: accesos rápidos por responsabilidad.
            'cargo' => array_key_exists((string) $request->query('cargo'), self::CARGOS) ? (string) $request->query('cargo') : '',
        ];
        $hoy = now(CuentaCorriente::ZONA)->format('Y-m-d');
        // Etapa 16B: sin "ordenes.importes" el listado no lleva presupuesto, pagado ni pendiente.
        $importes = DatosEconomicos::mostrarImportes($request->user());

        $ordenes = OrdenReparacion::query()
            ->with(['cliente:id,nombre,apellido,deleted_at', 'dispositivo.marca:id,nombre', 'tecnico:id,name', 'tiposTrabajo:id,nombre'])
            ->buscar($filtros['buscar'])
            ->when($filtros['estado'] !== '', fn ($q) => $q->where('estado', $filtros['estado']))
            ->when($filtros['grupo'] !== '', fn ($q) => $q->whereIn('estado', OrdenReparacion::GRUPOS[$filtros['grupo']]['estados']))
            ->when($filtros['tipo'] !== '', fn ($q) => $q->whereHas('tiposTrabajo', fn ($t) => $t->where('tipos_trabajo.id', (int) $filtros['tipo'])))
            // Al buscar se encuentra la orden en cualquier estado (entregada, abandonada…).
            ->when($filtros['estado'] === '' && $filtros['grupo'] === '' && $filtros['vista'] === 'abiertas' && $filtros['buscar'] === '', fn ($q) => $q->whereNotIn('estado', ['entregado', 'abandonada']))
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
            ->withQueryString()
            ->through(fn (OrdenReparacion $o) => self::fila($o, $importes));

        $porEstado = OrdenReparacion::query()->selectRaw('estado, COUNT(*) AS cantidad')->groupBy('estado')->pluck('cantidad', 'estado');

        return Inertia::render('Ordenes/Index', [
            'ordenes' => $ordenes,
            'filtros' => $filtros,
            'indicadores' => collect(OrdenReparacion::GRUPOS)->map(fn ($g, $grupo) => [
                'grupo' => $grupo, 'texto' => $g['texto'],
                'cantidad' => collect($g['estados'])->sum(fn ($e) => (int) ($porEstado[$e] ?? 0)),
                'estados' => collect($g['estados'])->map(fn ($e) => OrdenReparacion::ESTADOS[$e])->values(),
            ])->values(),
            'tipos_trabajo' => TipoTrabajo::query()->orderBy('orden')->get(['id', 'nombre', 'activo'])->map(fn ($t) => ['valor' => (string) $t->id, 'texto' => $t->nombre.($t->activo ? '' : ' (inactivo)')])->values(),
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
            'recibida' => $recibida ? self::paraCliente($recibida, DatosEconomicos::mostrarImportes($request->user())) : null,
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

    /**
     * Lo que se le muestra o envía al cliente (imagen para WhatsApp): nunca credenciales,
     * diagnóstico ni datos internos del taller.
     */
    public static function paraCliente(OrdenReparacion $o, bool $importes = false): array
    {
        $contactos = $o->cliente?->contactos ?? collect();
        $whatsapp = $contactos->sortByDesc('principal')->first(fn (ClienteContacto $c) => $c->tipo === 'whatsapp')
            ?? $contactos->sortByDesc('principal')->first(fn (ClienteContacto $c) => $c->tipo === 'telefono');

        return [
            'id' => $o->id,
            'numero' => $o->numero,
            'cliente_id' => $o->cliente_id,
            'cliente' => $o->cliente_snapshot['nombre'] ?? $o->cliente?->nombreCompleto(),
            'telefono' => $whatsapp?->valor,
            // Solo dígitos con código de país (para wa.me), según las reglas de Ajustes → Teléfonos;
            // null si el número no es válido (sin enlace).
            // WhatsApp solo con un contacto de WhatsApp o un teléfono celular (nunca un fijo).
            'whatsapp' => ($n = $whatsapp?->numeroNormalizado()) !== null && ($whatsapp->tipo === 'whatsapp' || Telefonos::esMovil($n)) ? substr($n, 1) : null,
            'equipo' => $o->nombreEquipo(),
            'falla' => $o->falla_declarada,
            'elementos' => collect($o->elementosRecibidos())->filter(fn ($e) => $e['recibido'] === true)->pluck('texto')->values(),
            'trabajos' => $o->tiposTrabajo->map(fn (TipoTrabajo $t) => $t->nombreConDetalle($t->pivot->detalle))->values(),
            'entrega' => $o->textoFechaEstimada(),
            'precio' => $importes ? $o->textoPrecio() : null,
            'ingreso' => $o->fecha_ingreso->format('d/m/Y H:i'),
            'estado' => $o->estado,
            // Lista para retirar (reparada o sin reparación): aviso al cliente en lugar del comprobante de recepción.
            'mensaje_retiro' => MensajeRetiro::texto($o, Negocio::nombreComercial()),
        ];
    }

    /** Opciones propias del alta rápida (etapa 15). */
    private static function opcionesRecepcion(): array
    {
        $lista = fn (array $v) => collect($v)->map(fn ($texto, $valor) => ['valor' => (string) $valor, 'texto' => $texto])->values()->all();

        return [
            'encendido_recepcion' => $lista(OrdenReparacion::ENCENDIDO_RECEPCION),
            'elementos' => $lista(OrdenReparacion::ELEMENTOS),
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
        $orden->load(['cliente.contactos', 'cliente.datosFiscales', 'dispositivo.marca', 'dispositivo.codigos', 'recibidoPor:id,name', 'tecnico:id,name',
            'historial.usuario:id,name', 'checklist', 'accesorios', 'diagnosticos.tecnico:id,name', 'cotizaciones.detalles',
            'cotizaciones.autorizacion.usuario:id,name', 'cotizaciones.usuario:id,name', 'repuestos.usuario:id,name', ...(P01Complemento::migrada() ? ['repuestos.proveedor:id,nombre'] : []), 'pruebas.usuario:id,name',
            'adjuntos', 'entrega.entregadoPor:id,name', 'tiposTrabajo:id,nombre,activo,detalle']);
        // Etapa 16B: sin "ordenes.importes" no se envían precio, presupuestos, pagos ni
        // importes de entrega (se quitan acá, no en la pantalla).
        $importes = DatosEconomicos::mostrarImportes($request->user());
        $si = fn ($valor) => $importes ? $valor : null;
        $verCostos = $importes || VistaPreviaRol::muestra($request->user(), 'finanzas.costos');
        $totales = CuentaCorriente::totalesDeOrigen($orden);
        $checklist = $orden->checklist->keyBy('item');

        return Inertia::render('Ordenes/Show', [
            'ver_importes' => $importes,
            'orden' => self::fila($orden, $importes) + [
                'cliente_id' => $orden->cliente_id,
                'cliente_dado_de_baja' => $orden->cliente->trashed(),
                'contactos' => $orden->cliente->contactos->map(fn (ClienteContacto $c) => Contactos::paraMostrar($c))->values(),
                'cliente_snapshot' => $orden->cliente_snapshot,
                'dispositivo' => $orden->dispositivo ? [
                    'id' => $orden->dispositivo->id, 'marca' => $orden->dispositivo->marca->nombre,
                    'modelo' => IdentidadEquipo::etiqueta($orden->dispositivo->modelo, $orden->variante),
                    'variante' => $orden->variante, 'codigo' => $orden->codigo_tecnico,
                    'codigos' => $orden->dispositivo->codigos->pluck('codigo')->take(8)->values(),
                ] : null,
                'equipo_no_catalogado' => $orden->equipo_no_catalogado,
                'solicitud_catalogo' => $orden->solicitud_catalogo,
                'unidad' => [
                    'tipo' => TiposEquipo::nombre($orden->tipo_dispositivo),
                    'color' => $orden->color, 'imei1' => $orden->imei1, 'imei2' => $orden->imei2, 'serie' => $orden->serie,
                    'identificacion_adicional' => $orden->identificacion_adicional,
                    'encendido' => OrdenReparacion::ENCENDIDO[$orden->estado_encendido] ?? $orden->estado_encendido,
                    'elementos' => $orden->elementosRecibidos(),
                    'observaciones' => $orden->observaciones_identificacion,
                    'desbloqueo' => OrdenReparacion::DESBLOQUEO[$orden->desbloqueo] ?? $orden->desbloqueo,
                ],
                'recepcion' => [
                    'fecha' => $orden->fecha_ingreso->format('d/m/Y H:i'),
                    'recibido_por' => $orden->recibidoPor?->name,
                    'falla_declarada' => $orden->falla_declarada,
                    'como_se_dano' => $orden->como_se_dano,
                    'falla_desde' => $orden->falla_desde,
                    'antecedentes' => $orden->antecedentes,
                    'estado_general' => $orden->estado_general,
                    'observaciones' => $orden->observaciones_recepcion,
                    'medio_comunicacion' => $orden->medio_comunicacion ? OrdenReparacion::MEDIOS_COMUNICACION[$orden->medio_comunicacion] : null,
                    'danos' => collect($orden->danos ?? [])->map(fn ($d) => config("taller.danos.{$d}", $d))->values(),
                    'danos_observaciones' => $orden->danos_observaciones,
                    'checklist' => collect(config('taller.checklist'))->map(fn ($texto, $item) => [
                        'item' => $item, 'texto' => $texto,
                        'resultado' => $checklist[$item]->resultado ?? 'no_probado',
                        'observacion' => $checklist[$item]->observacion ?? null,
                    ])->values(),
                    'checklist_observaciones' => $orden->checklist_observaciones,
                    'accesorios' => $orden->accesorios->map->only(['nombre', 'cantidad', 'observacion'])->values(),
                    'autorizacion_previa' => $importes && $orden->autorizacion_previa_importe !== null
                        ? ['importe' => Dinero::normalizar($orden->getRawOriginal('autorizacion_previa_importe')), 'detalle' => $orden->autorizacion_previa_detalle] : null,
                    'precio' => $si($orden->textoPrecio()),
                ],
                'fecha_estimada_valor' => $orden->fecha_estimada?->format('Y-m-d\TH:i'),
                'para_cliente' => self::paraCliente($orden, $importes),
                'tecnico_id' => $orden->tecnico_id,
                // Etapa 17A: una asignación anterior a alguien que hoy no es técnico activo se informa (no se cambia sola).
                'tecnico_valido' => $orden->tecnico_id === null ? null : Tecnicos::puedeTomar($orden->tecnico),
                'asignaciones' => $orden->asignaciones()->with(['tecnico:id,name', 'tecnicoAnterior:id,name', 'usuario:id,name'])->latest('id')->limit(20)->get()
                    ->map(fn ($a) => [
                        'id' => $a->id, 'accion' => OrdenAsignacion::ACCIONES[$a->accion] ?? $a->accion, 'tecnico' => $a->tecnico?->name,
                        'anterior' => $a->tecnicoAnterior?->name, 'usuario' => $a->usuario?->name, 'motivo' => $a->motivo,
                        'fecha' => $a->created_at->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'),
                    ])->values(),
                // Etapa 17D: cronómetro de quien mira y tiempo calendario/efectivo por etapa.
                'tiempos' => Cronometro::resumen($orden, $request->user()),
                // Etapa 18: pacto con el cliente, solicitudes y su historial.
                'pacto' => PactadasController::pacto($orden, $request->user()),
                // Etapa 19C: costos y margen de la reparación (solo con permiso de costos).
                'costos' => VistaPreviaRol::muestra($request->user(), 'finanzas.costos') ? [
                    'lineas' => OrdenCosto::query()->with('usuario:id,name')->where('orden_id', $orden->id)->orderBy('id')->get()
                        ->map(fn ($c) => ['id' => $c->id, 'tipo' => OrdenCosto::TIPOS[$c->tipo] ?? $c->tipo, 'descripcion' => $c->descripcion,
                            'importe' => Dinero::normalizar((string) $c->getRawOriginal('importe')), 'usuario' => $c->usuario?->name,
                            'fecha' => $c->created_at->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'), 'revierte_id' => $c->revierte_id])->values(),
                    'margen' => Costos::margenOrden($orden->id),
                    'entregada' => $orden->estado === 'entregado',
                    'tipos' => collect(OrdenCosto::TIPOS)->map(fn ($t, $v) => ['valor' => $v, 'texto' => $t])->values(),
                ] : null,
                'diagnosticos' => $orden->diagnosticos->map(fn ($d) => $d->only(['id', 'diagnostico', 'falla_encontrada', 'causa_probable', 'mediciones', 'procedimiento', 'repuestos_necesarios', 'observaciones'])
                    + ['tecnico' => $d->tecnico?->name, 'fecha' => $d->created_at->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i')])->values(),
                'cotizaciones' => $orden->cotizaciones->map(fn (OrdenCotizacion $c) => [
                    'id' => $c->id, 'version' => $c->version, 'estado' => $c->estado, 'estado_texto' => OrdenCotizacion::ESTADOS[$c->estado],
                    'reemplaza_id' => $c->reemplaza_id, 'fecha' => $c->fecha->format('Y-m-d'), 'vencimiento' => $c->vencimiento?->format('Y-m-d'),
                    'cotizo' => $c->usuario?->name, 'observaciones' => $c->observaciones,
                    'subtotal' => $si(Dinero::normalizar($c->getRawOriginal('subtotal'))), 'descuento' => $si(Dinero::normalizar($c->getRawOriginal('descuento'))),
                    'total' => $si(Dinero::normalizar($c->getRawOriginal('total'))), 'sena' => $si(Dinero::normalizar($c->getRawOriginal('sena'))),
                    'lineas' => $c->detalles->map(fn ($d) => [
                        'tipo' => $d->tipo, 'descripcion' => $d->descripcion, 'cantidad' => Dinero::normalizar($d->getRawOriginal('cantidad')),
                        'precio_unitario' => $si(Dinero::normalizar($d->getRawOriginal('precio_unitario'))), 'subtotal' => $si(Dinero::normalizar($d->getRawOriginal('subtotal'))),
                    ])->values(),
                    'autorizacion' => $c->autorizacion ? [
                        'decision' => $c->autorizacion->decision, 'fecha' => $c->autorizacion->fecha->format('d/m/Y H:i'),
                        'medio' => OrdenCotizacion::MEDIOS_AUTORIZACION[$c->autorizacion->medio] ?? $c->autorizacion->medio,
                        'usuario' => $c->autorizacion->usuario?->name, 'observaciones' => $c->autorizacion->observaciones,
                        'importe' => $importes && $c->autorizacion->importe_autorizado !== null ? Dinero::normalizar($c->autorizacion->getRawOriginal('importe_autorizado')) : null,
                    ] : null,
                ])->values(),
                'reparacion' => [
                    'trabajo' => $orden->reparacion_trabajo, 'inicio' => $orden->reparacion_inicio?->format('Y-m-d\TH:i'),
                    'fin' => $orden->reparacion_fin?->format('Y-m-d\TH:i'), 'minutos' => $orden->reparacion_minutos,
                    'observaciones' => $orden->reparacion_observaciones, 'tecnico_id' => $orden->reparacion_tecnico_id,
                    // P01b: lo que el sistema ya registró, para mostrarlo sin pedirlo (hora del negocio).
                    'inicio_texto' => $orden->reparacion_inicio?->copy()->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'),
                    'fin_texto' => $orden->reparacion_fin?->copy()->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'),
                    'tecnico' => $orden->reparacion_tecnico_id ? User::query()->whereKey($orden->reparacion_tecnico_id)->value('name') : null,
                    // P01 v3: mensaje con el que se informó el trabajo y si el trabajo realizado cambió respecto de él.
                    'mensaje_id' => P01v3::migrada() ? $orden->reparacion_mensaje_id : null,
                    'modificado_respecto_mensaje' => TrabajoTecnico::modificadoRespectoMensaje($orden),
                ],
                // Complemento P01: ¿se puede indicar el proveedor del repuesto?
                'proveedor_repuesto' => P01Complemento::migrada(),
                // Costo de los repuestos registrados (solo «usado»; los en prueba o dados de baja no cuentan). Solo para
                // quien ve importes o costos; "completo" = todos tenían costo.
                'costo_repuestos' => $verCostos ? [
                    'total' => $orden->repuestos->where('estado', 'usado')->reduce(fn ($a, $r) => $r->getRawOriginal('costo_unitario') === null ? $a
                        : Dinero::sumar($a, Dinero::multiplicar(Dinero::normalizar((string) $r->getRawOriginal('costo_unitario')), (string) $r->cantidad)), '0.00'),
                    'completo' => $orden->repuestos->where('estado', 'usado')->every(fn ($r) => $r->getRawOriginal('costo_unitario') !== null),
                ] : null,
                'repuestos' => $orden->repuestos->map(fn ($r) => [
                    'id' => $r->id, 'descripcion' => $r->descripcion, 'cantidad' => $r->cantidad, 'estado' => $r->estado,
                    'inventario' => $r->articulo_inventario_id !== null, 'usuario' => $r->usuario?->name,
                    // P01 v3: fuera del inventario (no descontó stock) y su costo (solo para quien ve importes o costos).
                    'externo' => $r->articulo_inventario_id === null,
                    'costo_unitario' => $verCostos && $r->getRawOriginal('costo_unitario') !== null ? Dinero::normalizar((string) $r->getRawOriginal('costo_unitario')) : null,
                    'fecha' => $r->created_at->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'), 'motivo_devolucion' => $r->motivo_devolucion,
                    // Complemento P01: proveedor del repuesto (null si no se indicó o la base no tiene la migración).
                    'proveedor' => $r->getAttribute('proveedor_id') ? $r->proveedor?->nombre : null,
                ])->values(),
                'pruebas' => $orden->pruebas->map(fn ($p) => [
                    'id' => $p->id, 'prueba' => $p->prueba, 'resultado' => $p->resultado, 'resultado_texto' => OrdenPrueba::RESULTADOS[$p->resultado],
                    'observacion' => $p->observacion, 'usuario' => $p->usuario?->name, 'fecha' => $p->fecha->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'),
                ])->values(),
                'adjuntos' => $orden->adjuntos->map(fn ($a) => [
                    'id' => $a->id, 'nombre' => $a->nombre_original, 'etapa' => $a->etapa,
                    'url' => route('panel.ordenes.adjuntos.show', [$orden, $a]), 'imagen' => str_starts_with($a->mime, 'image/'),
                ])->values(),
                'movimientos' => ! $importes ? [] : $orden->movimientos()->with('usuario:id,name')->get()->map(fn (ClienteMovimiento $m) => [
                    'id' => $m->id, 'fecha' => $m->fecha->format('d/m/Y H:i'), 'tipo' => ClienteMovimiento::textoTipo($m->tipo),
                    'concepto' => $m->concepto, 'observaciones' => $m->observaciones, 'signo' => $m->signo,
                    'importe' => Dinero::normalizar($m->getRawOriginal('importe')), 'revertido' => $m->reversion()->exists(),
                    'puede_revertir' => $m->tipo !== 'reversion' && ! $m->reversion()->exists(),
                ])->values(),
                'totales' => $importes ? $totales + ['aprobado' => Cotizaciones::totalAprobado($orden)] : null,
                'historial' => $orden->historial->map(fn ($h) => [
                    'id' => $h->id, 'anterior' => $h->estado_anterior ? OrdenReparacion::ESTADOS[$h->estado_anterior] : null,
                    'nuevo' => OrdenReparacion::ESTADOS[$h->estado_nuevo], 'usuario' => $h->usuario?->name, 'observacion' => $h->observacion,
                    'excepcion' => $h->excepcion, 'fecha' => $h->created_at->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'),
                ])->values(),
                'entrega' => $orden->entrega ? [
                    'fecha' => $orden->entrega->fecha->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'), 'entregado_por' => $orden->entrega->entregadoPor?->name,
                    'retirado_por' => $orden->entrega->retirado_por, 'retirado_documento' => $orden->entrega->retirado_documento,
                    'estado_final' => $orden->entrega->estado_final, 'trabajos_realizados' => $orden->entrega->trabajos_realizados,
                    'importe_final' => $si(Dinero::normalizar($orden->entrega->getRawOriginal('importe_final'))),
                    'importe_pagado' => $si(Dinero::normalizar($orden->entrega->getRawOriginal('importe_pagado'))),
                    'saldo_pendiente' => $si(Dinero::normalizar($orden->entrega->getRawOriginal('saldo_pendiente'))),
                    'garantia_dias' => $orden->entrega->garantia_dias, 'garantia_alcance' => $orden->entrega->garantia_alcance,
                    'observaciones' => $orden->entrega->observaciones, 'conformidad' => $orden->entrega->conformidad,
                    // P01 v3: se entregó sin reparar (venía de «Sin reparación» o «Cancelado»).
                    'sin_reparacion' => $orden->entregadaSinReparacion(),
                ] : null,
                // P01 v3: mensajes armados para el cliente, más nuevo primero.
                'mensajes_cliente' => MensajesCliente::paraMostrar($orden, $request->user()),
                'transiciones' => FlujoOrden::disponibles($orden, $request->user()),
                'tipos_trabajo_ids' => $orden->tiposTrabajo->pluck('id')->map(fn ($id) => (string) $id)->values(),
                // Con nombre y estado: un tipo desactivado después sigue visible (y se puede quitar).
                'tipos_trabajo_asignados' => $orden->tiposTrabajo->map(fn ($t) => ['valor' => (string) $t->id, 'texto' => $t->nombre.($t->activo ? '' : ' (inactivo)'),
                    'clave' => TipoTrabajo::claveDetalle($t->nombre, $t->detalle),
                    'detalle' => $t->pivot->detalle !== null ? (TipoTrabajo::DETALLES[$t->detalle]['opciones'][$t->pivot->detalle] ?? $t->pivot->detalle) : null])->values(),
                'credencial' => CredencialesEquipo::paraMostrar($orden, $request->user()),
                'desbloqueo_metodo' => $orden->desbloqueo,
                'entregable' => in_array($orden->estado, OrdenReparacion::ENTREGABLES, true),
                // Reingreso por garantía sobre la misma orden (Support\Ordenes\Reingresos).
                'reingresos' => Reingresos::paraFicha($orden),
                'reingreso' => [
                    'disponible' => Reingresos::migrada(),
                    'abierto' => Reingresos::abierto($orden) !== null,
                    'puede' => Reingresos::migrada() && $orden->estado === 'entregado' && $orden->entrega !== null && VistaPreviaRol::muestra($request->user(), 'ordenes.crear'),
                    'garantia' => $orden->estado === 'entregado' ? Reingresos::garantia($orden) : null,
                ],
                'stock_movimientos' => InventarioMovimiento::query()->where('origen_type', 'orden_repuesto')
                    ->whereIn('origen_id', $orden->repuestos->pluck('id'))->count(),
                // Correcciones funcionales.
                'pagos_resumen' => $importes ? PagosOrden::resumen($orden) : null,
                // Transferencias cobradas: llegó al cobrar, sin confirmar, confirmada o no llegó (con importes: técnico no las ve).
                'transferencias' => $importes ? Transferencias::lista($orden) : [],
                'reloj' => RelojOrden::resumen($orden),
                'verificacion_equipo' => VerificacionEquipo::paraMostrar($orden),
                'control_calidad' => ControlCalidad::paraMostrar($orden),
                'requisitos' => Finalizacion::paraMostrar($orden),
                // Etapa 22: participantes, datos protegidos, cambios, observaciones internas y fallas.
                'etapa22' => Etapa22::migrada() ? self::etapa22($orden, $request->user(), $importes) : null,
                'responsable' => $orden->responsable_id ? User::query()->whereKey($orden->responsable_id)->value('name') : null,
                'puede_tomar' => $orden->tecnico_id === null && in_array($orden->estado, Tecnicos::ESTADOS_TOMABLES, true)
                    && VistaPreviaRol::muestra($request->user(), 'ordenes.tomar') && Tecnicos::puedeTomar($request->user()),
                // P01: vista de trabajo del técnico (cierre, espera de repuesto, checklist) y compromiso con el cliente.
                'p01' => TrabajoTecnico::paraMostrar($orden, $request->user()) + [
                    'etiqueta' => SectoresTaller::etiqueta($orden->loadMissing('tiposTrabajo'), $orden->cotizaciones()->where('estado', '!=', 'reemplazada')
                        ->orderByDesc('version')->orderByDesc('id')->value('estado')),
                    'urgencia' => SectoresTaller::urgencia($orden),
                    'compromiso' => ($fe = Pactos::fechaEfectiva($orden))[0]?->copy()->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'),
                    'compromiso_origen' => $fe[1],
                    'modelo_a_confirmar' => $orden->solicitud_catalogo === OrdenReparacion::SOLICITUD_A_CONFIRMAR && $orden->dispositivo_id === null,
                    // P01c: precio fijo informado al recibir (se aprueba sin otra cotización) y equipo confirmado.
                    'precio_fijo' => $importes && $orden->precio_modalidad === 'fijo' && $orden->getRawOriginal('precio_desde') !== null
                        ? Dinero::normalizar((string) $orden->getRawOriginal('precio_desde')) : null,
                    'equipo_verificado' => ! Correcciones::migrada() || VerificacionEquipo::verificado($orden),
                    // P01d: lo escrito en «Otro» (Detallar trabajo a realizar) es la descripción principal.
                    'trabajo_detallado' => $orden->trabajoDetallado(),
                ],
            ],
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
                'entrega' => $orden->entrega ? [
                    'fecha' => $orden->entrega->fecha->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'), 'entregado_por' => $orden->entrega->entregadoPor?->name,
                    'retirado_por' => $orden->entrega->retirado_por, 'retirado_documento' => $orden->entrega->retirado_documento,
                    'estado_final' => $orden->entrega->estado_final, 'trabajos_realizados' => $orden->entrega->trabajos_realizados,
                    'importe_final' => $si(Dinero::normalizar($orden->entrega->getRawOriginal('importe_final'))),
                    'importe_pagado' => $si(Dinero::normalizar($orden->entrega->getRawOriginal('importe_pagado'))),
                    'saldo_pendiente' => $si(Dinero::normalizar($orden->entrega->getRawOriginal('saldo_pendiente'))),
                    'garantia_dias' => $orden->entrega->garantia_dias, 'garantia_alcance' => $orden->entrega->garantia_alcance,
                    'observaciones' => $orden->entrega->observaciones, 'conformidad' => $orden->entrega->conformidad,
                ] : null,
            ],
        ]);
    }

    /** Fila del listado (y encabezado de la ficha). */
    private static function fila(OrdenReparacion $o, bool $importes = false): array
    {
        $totales = $importes ? CuentaCorriente::totalesDeOrigen($o) : ['pendiente' => null, 'pagado' => null];
        $ultima = $o->relationLoaded('cotizaciones') ? $o->cotizaciones->first() : $o->cotizaciones()->first();

        return [
            'id' => $o->id,
            'numero' => $o->numero,
            // Etapa 16B: número previo a la renumeración y categoría guardada en la orden.
            'numero_anterior' => $o->numero_anterior,
            'categoria' => $o->categoria_cliente !== null ? (Cliente::CATEGORIAS[$o->categoria_cliente] ?? $o->categoria_cliente) : null,
            'fecha_ingreso' => $o->fecha_ingreso->format('d/m/Y H:i'),
            'cliente' => $o->cliente?->nombreCompleto() ?? ($o->cliente_snapshot['nombre'] ?? ''),
            'equipo' => $o->nombreEquipoActual(),
            'no_catalogado' => $o->dispositivo_id === null,
            'falla' => Str::limit($o->falla_declarada, 90),
            'estado' => $o->estado,
            'estado_texto' => OrdenReparacion::ESTADOS[$o->estado],
            'tecnico' => $o->tecnico?->name,
            'cotizacion' => $ultima ? ['estado' => OrdenCotizacion::ESTADOS[$ultima->estado], 'total' => $importes ? Dinero::normalizar($ultima->getRawOriginal('total')) : null] : null,
            'pendiente' => $totales['pendiente'],
            'pagado' => $totales['pagado'],
            'tipos_trabajo' => $o->tiposTrabajo->pluck('nombre')->values()->all(),
            'antiguedad' => self::antiguedad($o),
            'fecha_estimada' => $o->textoFechaEstimada(),
            'atrasada' => $o->atrasada(),
            // P01 v2: precio a la vista en el listado, y lo importante de una orden entregada.
            'precio' => $importes ? $o->textoPrecio() : null,
            'entregada' => $o->estado === 'entregado' ? self::resumenEntrega($o, $importes) : null,
        ];
    }

    /** P01 v2: fecha de entrega y medios de cobro (sin tocar los registros: solo se leen). */
    private static function resumenEntrega(OrdenReparacion $o, bool $importes): ?array
    {
        $entrega = $o->relationLoaded('entrega') ? $o->entrega : $o->entrega()->first();
        if (! $entrega) {
            return null;
        }
        $medios = $importes
            ? OrdenPago::query()->where('orden_id', $o->id)->pluck('medio')->unique()->map(fn ($m) => MedioPago::nombre($m))->values()->all()
            : [];

        return ['fecha' => $entrega->fecha->copy()->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'), 'medios' => $medios,
            // P01 v3: entregada sin reparar.
            'sin_reparacion' => $o->entregadaSinReparacion()];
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

    /** "Hoy", "Ayer", "Hace 3 días"… desde el ingreso. */
    private static function antiguedad(OrdenReparacion $o): string
    {
        // fecha_ingreso guarda la hora local del taller: se comparan solo las fechas.
        $ingreso = Carbon::createFromFormat('Y-m-d', $o->fecha_ingreso->format('Y-m-d'), CuentaCorriente::ZONA)->startOfDay();
        $dias = (int) round($ingreso->diffInDays(now(CuentaCorriente::ZONA)->startOfDay()));

        return match (true) {
            $dias <= 0 => 'Hoy',
            $dias === 1 => 'Ayer',
            default => "Hace {$dias} días",
        };
    }

    private static function fecha(mixed $v): string
    {
        return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : '';
    }

    /** @return array<string, mixed> datos de la etapa 22 para la ficha de la orden */
    private static function etapa22(OrdenReparacion $orden, User $usuario, bool $importes): array
    {
        $fmt = fn ($f) => $f?->copy()->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i');
        $tipo = collect(TiposEquipo::opciones())->firstWhere('valor', $orden->tipo_dispositivo);

        return [
            'participantes' => Participantes::paraMostrar($orden),
            'datos' => DatosProtegidos::paraMostrar($orden, $usuario),
            'mi_nivel' => Jerarquia::nivel($usuario),
            'cambios' => OrdenCambio::query()->with('usuario:id,name')->where('orden_id', $orden->id)->orderByDesc('id')->limit(60)->get()
                ->map(fn (OrdenCambio $c) => [
                    'id' => $c->id, 'campo' => DatosProtegidos::etiqueta($c->campo), 'clave' => $c->campo,
                    'anterior' => $c->campo === 'precio' && ! $importes ? 'Importe reservado' : $c->anterior,
                    'nuevo' => $c->campo === 'precio' && ! $importes ? 'Importe reservado' : $c->nuevo,
                    'usuario' => $c->usuario?->name, 'nivel' => $c->nivel, 'motivo' => $c->motivo, 'solicitud_id' => $c->solicitud_id,
                    'fecha' => $fmt($c->created_at),
                ])->values(),
            'notas' => OrdenNota::query()->with('usuario:id,name')->where('orden_id', $orden->id)->orderByDesc('id')->limit(100)->get()
                ->map(fn (OrdenNota $n) => ['id' => $n->id, 'texto' => $n->texto, 'usuario' => $n->usuario?->name, 'fecha' => $fmt($n->created_at)])->values(),
            'puede_nota' => $usuario->can('ordenes.editar') || $usuario->can('ordenes.trabajar'),
            'fallas' => TiposEquipo::fallasDe($orden),
            'fallas_opciones' => $tipo['fallas'] ?? [],
            'identificacion' => TiposEquipo::identificacion($orden->tipo_dispositivo),
            'responsables' => VistaPreviaRol::muestra($usuario, 'ordenes.pactar') || VistaPreviaRol::muestra($usuario, 'ordenes.editar')
                ? User::query()->where('activo', true)->whereIn('id', UsuarioRol::query()->pluck('user_id')->all())->orderBy('name')->get(['id', 'name'])
                    ->filter(fn (User $u) => Jerarquia::puedeAsignarA($usuario, $u))
                    ->map(fn (User $u) => ['valor' => (string) $u->id, 'texto' => $u->name.' · nivel '.Jerarquia::nivel($u)])->values()->all()
                : [],
        ];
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
