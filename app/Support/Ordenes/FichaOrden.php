<?php

namespace App\Support\Ordenes;

use App\Models\Cliente;
use App\Models\ClienteContacto;
use App\Models\ClienteMovimiento;
use App\Models\Faltante;
use App\Models\InventarioMovimiento;
use App\Models\MedioPago;
use App\Models\OrdenAsignacion;
use App\Models\OrdenCambio;
use App\Models\OrdenCompraItem;
use App\Models\OrdenCosto;
use App\Models\OrdenCotizacion;
use App\Models\OrdenNota;
use App\Models\OrdenPago;
use App\Models\OrdenPausa;
use App\Models\OrdenPrueba;
use App\Models\OrdenReparacion;
use App\Models\OrdenRepuesto;
use App\Models\TipoTrabajo;
use App\Models\User;
use App\Models\UsuarioRol;
use App\Support\Ajustes\Negocio;
use App\Support\Catalogo\IdentidadEquipo;
use App\Support\Clientes\Contactos;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Clientes\Telefonos;
use App\Support\Compras\OrdenesCompra;
use App\Support\Esquema\Correcciones;
use App\Support\Esquema\Etapa22;
use App\Support\Esquema\MejorasOrdenes;
use App\Support\Esquema\OrdenesCompra as OrdenesCompraEsquema;
use App\Support\Esquema\P01Complemento;
use App\Support\Esquema\P01v3;
use App\Support\Esquema\PrestamosEquipo as PrestamosEsquema;
use App\Support\Finanzas\Costos;
use App\Support\Finanzas\FondoModulos;
use App\Support\Finanzas\Margen;
use App\Support\Finanzas\Transferencias;
use App\Support\Permisos\DatosEconomicos;
use App\Support\Permisos\Jerarquia;
use App\Support\Permisos\VistaPreviaRol;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Datos de una orden para mostrar: fila del listado, ficha, entrega y lo que se le envía al cliente.
 * Solo lee. Los importes y los costos se quitan acá, en el servidor, para quien no los puede ver.
 */
final class FichaOrden
{
    /**
     * Datos de la ficha de una orden, según lo que puede ver quien la mira.
     *
     * @return array<string, mixed>
     */
    public static function para(OrdenReparacion $orden, User $usuario): array
    {
        $orden->load(['cliente.contactos', 'cliente.datosFiscales', 'dispositivo.marca', 'dispositivo.codigos', 'recibidoPor:id,name', 'tecnico:id,name',
            'historial.usuario:id,name', 'checklist', 'accesorios', 'diagnosticos.tecnico:id,name', 'cotizaciones.detalles',
            'cotizaciones.autorizacion.usuario:id,name', 'cotizaciones.usuario:id,name', 'repuestos.usuario:id,name', 'repuestos.articulo', ...(P01Complemento::migrada() ? ['repuestos.proveedor:id,nombre'] : []), 'pruebas.usuario:id,name',
            'adjuntos', 'entrega.entregadoPor:id,name', 'tiposTrabajo:id,nombre,activo,detalle']);
        // Etapa 16B: sin "ordenes.importes" no se envían precio, presupuestos, pagos ni
        // importes de entrega (se quitan acá, no en la pantalla).
        $importes = DatosEconomicos::mostrarImportes($usuario);
        $si = fn ($valor) => $importes ? $valor : null;
        $verCostos = $importes || VistaPreviaRol::muestra($usuario, 'finanzas.costos');
        $verFondo = VistaPreviaRol::muestra($usuario, 'modulos.apartar');
        $totales = CuentaCorriente::totalesDeOrigen($orden);
        $checklist = $orden->checklist->keyBy('item');

        return self::fila($orden, $importes, $totales, $usuario) + [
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
            'tiempos' => Cronometro::resumen($orden, $usuario),
            // Etapa 19C: costos y margen de la reparación (solo con permiso de costos).
            'costos' => VistaPreviaRol::muestra($usuario, 'finanzas.costos') ? [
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
            // Valor de los repuestos registrados, a precio de venta (Costos::deRepuesto; solo «usado»; los en prueba o dados de baja no cuentan). Solo para
            // quien ve importes o costos; "completo" = todos tenían costo.
            'costo_repuestos' => $verCostos ? [
                'total' => $orden->repuestos->where('estado', 'usado')->reduce(fn ($a, $r) => ($valor = self::valorRepuesto($r)) === null ? $a
                    : Dinero::sumar($a, Dinero::multiplicar($valor, (string) $r->cantidad)), '0.00'),
                'completo' => $orden->repuestos->where('estado', 'usado')->every(fn ($r) => self::valorRepuesto($r) !== null),
            ] : null,
            // Aviso de costo y margen de contribución, con el precio vigente de la orden.
            'margen' => $importes ? Margen::deOrden($orden, $totales) : null,
            'repuestos' => $orden->repuestos->map(fn ($r) => [
                'id' => $r->id, 'descripcion' => $r->descripcion, 'cantidad' => $r->cantidad, 'estado' => $r->estado,
                'inventario' => $r->articulo_inventario_id !== null, 'usuario' => $r->usuario?->name,
                // P01 v3: fuera del inventario (no descontó stock) y su costo (solo para quien ve importes o costos).
                'externo' => $r->articulo_inventario_id === null,
                'costo_unitario' => $verCostos ? self::valorRepuesto($r) : null,
                // Plata apartada para reponer el módulo (FondoModulos); solo para quien lleva esa cuenta.
                'fondo' => $verFondo ? FondoModulos::situacion($r) : null,
                'fecha' => $r->created_at->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'), 'motivo_devolucion' => $r->motivo_devolucion,
                // Complemento P01: proveedor del repuesto (null si no se indicó o la base no tiene la migración).
                'proveedor' => $r->getAttribute('proveedor_id') ? $r->proveedor?->nombre : null,
            ])->values(),
            // Repuestos pedidos desde la orden para salir a comprar (la lista de compras).
            'pedidos_compra' => self::pedidosCompra($orden),
            // Órdenes de compra en curso, para sumarles lo que se pide (alguien ya salió a comprar).
            'compras_en_curso' => OrdenesCompra::enCurso(),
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
            // P01 v3: se entregó sin reparar (venía de «Sin reparación» o «Cancelado»).
            'entrega' => $orden->entrega ? self::entrega($orden, $importes) + ['sin_reparacion' => $orden->entregadaSinReparacion()] : null,
            // P01 v3: mensajes armados para el cliente, más nuevo primero.
            'mensajes_cliente' => MensajesCliente::paraMostrar($orden, $usuario),
            'transiciones' => FlujoOrden::disponibles($orden, $usuario),
            'tipos_trabajo_ids' => $orden->tiposTrabajo->pluck('id')->map(fn ($id) => (string) $id)->values(),
            // Con nombre y estado: un tipo desactivado después sigue visible (y se puede quitar).
            'tipos_trabajo_asignados' => $orden->tiposTrabajo->map(fn ($t) => ['valor' => (string) $t->id, 'texto' => $t->nombre.($t->activo ? '' : ' (inactivo)'),
                'clave' => TipoTrabajo::claveDetalle($t->nombre, $t->detalle),
                'detalle' => $t->pivot->detalle !== null ? (TipoTrabajo::DETALLES[$t->detalle]['opciones'][$t->pivot->detalle] ?? $t->pivot->detalle) : null])->values(),
            'credencial' => CredencialesEquipo::paraMostrar($orden, $usuario),
            'desbloqueo_metodo' => $orden->desbloqueo,
            'entregable' => in_array($orden->estado, OrdenReparacion::ENTREGABLES, true),
            // O3: equipos de «Equipos en venta» prestados al cliente de esta orden.
            'prestamos' => ['disponible' => PrestamosEsquema::migrada(), 'lista' => PrestamosEquipo::deOrden($orden)],
            // Reingreso por garantía sobre la misma orden (Support\Ordenes\Reingresos).
            'reingresos' => Reingresos::paraFicha($orden),
            'reingreso' => [
                'disponible' => Reingresos::migrada(),
                'abierto' => Reingresos::abierto($orden) !== null,
                'puede' => Reingresos::migrada() && $orden->estado === 'entregado' && $orden->entrega !== null && VistaPreviaRol::muestra($usuario, 'ordenes.crear'),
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
            'etapa22' => Etapa22::migrada() ? self::etapa22($orden, $usuario, $importes) : null,
            'responsable' => $orden->responsable_id ? User::query()->whereKey($orden->responsable_id)->value('name') : null,
            // Pausar y retomar la orden, y anotar que el cliente acepta el riesgo de que el equipo no vuelva a encender.
            'seguimiento' => MejorasOrdenes::migrada() ? [
                'puede_pausar' => $orden->tecnico_id !== null && Pausas::pausable($orden->estado) && Pausas::abierta($orden) === null && Pausas::puede($orden, $usuario),
                'puede_retomar' => Pausas::abierta($orden) !== null && Pausas::puede($orden, $usuario),
                'puede_traspasar' => in_array($orden->estado, Tecnicos::ESTADOS_TOMABLES, true) && Tecnicos::muestraLiberar($orden, $usuario),
                'motivos' => collect(OrdenPausa::MOTIVOS)->map(fn ($texto, $valor) => ['valor' => $valor, 'texto' => $texto])->values()->all(),
                'puede_riesgo' => $usuario->can('ordenes.editar') || $usuario->can('ordenes.trabajar'),
            ] : null,
            'puede_tomar' => $orden->tecnico_id === null && in_array($orden->estado, Tecnicos::ESTADOS_TOMABLES, true)
                && VistaPreviaRol::muestra($usuario, 'ordenes.tomar') && Tecnicos::puedeTomar($usuario),
            // P01: vista de trabajo del técnico (cierre, espera de repuesto, checklist) y compromiso con el cliente.
            'p01' => TrabajoTecnico::paraMostrar($orden, $usuario) + [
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
        ];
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

    /**
     * Fila del listado (y encabezado de la ficha).
     *
     * @param  array{pagado: string, pendiente: string}|null  $totales  ya calculados (null = se calculan)
     * @param  ?User  $usuario  quien la mira: decide qué acciones se le ofrecen
     */
    public static function fila(OrdenReparacion $o, bool $importes = false, ?array $totales = null, ?User $usuario = null): array
    {
        $totales = $importes ? ($totales ?? CuentaCorriente::totalesDeOrigen($o)) : ['pendiente' => null, 'pagado' => null];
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
            'puede_liberar' => $usuario !== null && Tecnicos::muestraLiberar($o, $usuario),
            'pausa' => Pausas::paraMostrar($o),
            'cliente_informado' => $usuario !== null ? ClienteInformado::paraMostrar($o, $usuario) : null,
            'acepta_riesgo_apagado' => MejorasOrdenes::migrada() ? (bool) $o->acepta_riesgo_apagado : null,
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

    /**
     * Datos de la entrega para la ficha y el comprobante (los importes, solo si los puede ver).
     *
     * @return array<string, mixed>|null
     */
    public static function entrega(OrdenReparacion $orden, bool $importes): ?array
    {
        $e = $orden->entrega;
        $si = fn (string $importe) => $importes ? $importe : null;

        return $e === null ? null : [
            'fecha' => $e->fecha->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'), 'entregado_por' => $e->entregadoPor?->name,
            'retirado_por' => $e->retirado_por, 'retirado_documento' => $e->retirado_documento,
            'estado_final' => $e->estado_final, 'trabajos_realizados' => $e->trabajos_realizados,
            'importe_final' => $si(Dinero::normalizar($e->getRawOriginal('importe_final'))),
            'importe_pagado' => $si(Dinero::normalizar($e->getRawOriginal('importe_pagado'))),
            'saldo_pendiente' => $si(Dinero::normalizar($e->getRawOriginal('saldo_pendiente'))),
            'garantia_dias' => $e->garantia_dias, 'garantia_alcance' => $e->garantia_alcance,
            'observaciones' => $e->observaciones, 'conformidad' => $e->conformidad,
        ];
    }

    private static function valorRepuesto(OrdenRepuesto $r): ?string
    {
        return Costos::deRepuesto($r->articulo_inventario_id, $r->getRawOriginal('precio_unitario'), $r->getRawOriginal('costo_unitario'));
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
                    ->tap(fn ($c) => Jerarquia::precargar($c))
                    ->filter(fn (User $u) => Jerarquia::puedeAsignarA($usuario, $u))
                    ->map(fn (User $u) => ['valor' => (string) $u->id, 'texto' => $u->name.' · nivel '.Jerarquia::nivel($u)])->values()->all()
                : [],
        ];
    }

    /**
     * Repuestos pedidos para esta orden en la lista de compras y en qué quedaron: en la lista, en curso (con su orden
     * de compra), comprado o no conseguido (vuelve a la lista). Los descartados no se muestran.
     *
     * @return list<array{id: int, descripcion: string, cantidad: int, estado: string, texto: string}>
     */
    private static function pedidosCompra(OrdenReparacion $orden): array
    {
        if (! MejorasOrdenes::migrada()) {
            return [];
        }
        $faltantes = Faltante::query()->where('orden_id', $orden->id)->where('estado', '!=', 'descartado')->orderBy('id')->get();
        $ultimos = OrdenesCompraEsquema::migrada() && $faltantes->isNotEmpty()
            ? OrdenCompraItem::query()->with('ordenCompra:id,numero')->whereIn('faltante_id', $faltantes->pluck('id'))->orderBy('id')->get()->keyBy('faltante_id')
            : collect();

        return $faltantes->map(function (Faltante $f) use ($ultimos) {
            $item = $ultimos->get($f->id);
            $oc = $item?->ordenCompra?->numero;
            // Comprado: si quedó en el inventario (y no en la orden), falta cargarlo a la orden.
            $enInventario = $f->estado === 'recibido' && $item?->resultado === 'comprado' && $item->destino === 'inventario';
            $texto = match (true) {
                $enInventario => 'Comprado, quedó en el inventario'.($oc ? " ({$oc})" : '').': falta cargarlo a la orden',
                $f->estado === 'recibido' && $item?->destino === 'orden' => 'Comprado y cargado en la orden'.($oc ? " ({$oc})" : ''),
                $f->estado === 'recibido' => 'Comprado'.($oc ? " ({$oc})" : ''),
                $f->estado === 'pedido' => 'Salieron a comprarlo'.($oc ? " ({$oc})" : ''),
                $item?->resultado === 'no_comprado' => "No se consiguió en {$oc}: sigue en la lista de compras",
                default => 'En la lista de compras',
            };

            return ['id' => $f->id, 'descripcion' => $f->descripcion, 'cantidad' => $f->cantidad, 'estado' => $f->estado, 'texto' => $texto,
                // Renglón de la orden de compra para «Cargar a la orden» (solo si quedó en el inventario).
                'falta_cargar' => $enInventario ? $item->id : null];
        })->values()->all();
    }
}
