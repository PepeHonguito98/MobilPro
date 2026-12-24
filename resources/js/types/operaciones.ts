/**
 * Tipos de Órdenes de reparación y Ventas (OrdenController, VentaController).
 * Los importes llegan como texto decimal exacto ("15000.00"); acá solo se muestran.
 */
import type { TransferenciaFila } from '@/components/finanzas/LlegadaTransferencia';
import type { OrdenParaCliente } from '@/components/ordenes/recepcion/ImagenWhatsApp';
import type { Contacto, Cuenta, Opcion, ResumenBilletera } from '@/types/clientes';
import type { CuentaCobro } from '@/types/finanzas';

export type ClienteElegido = {
    id: number;
    nombre: string;
    contactos: Contacto[];
    cuenta?: Cuenta;
    /** La cuenta separada: a favor y lo que debe (null sin movimientos). */
    billetera?: ResumenBilletera | null;
    categoria?: 'minorista' | 'mayorista';
};

export type ProductoOpcion = {
    clave: string;
    tipo: 'articulo' | 'equipo';
    id: number;
    nombre: string;
    /** Complemento P01: Módulo, Glass, Batería, Subplaca, Tapa o Equipo. */
    categoria?: string;
    detalle: string;
    precio: string | null;
    ver_precio: boolean; // etapa 16B: false = sin permiso "inventario.precios" (el precio no se envía)
    stock: number | null;
    disponible: boolean;
    aviso: string | null;
    /** Recuento de stock en curso y artículo sin contar: al venderlo hay que cargar cuántos hay. */
    recuento_pendiente?: boolean;
    /** Solo artículos con más de un proveedor: stock y precio con cada uno (id null = «Sin proveedor»). */
    proveedores?: { id: number | null; nombre: string; preferido: boolean; stock: number; precio?: string | null }[];
};

export type OpcionesOrden = {
    estados: Opcion[];
    /** Etapa 22: cada tipo trae su identificación (IMEI o serie) y su catálogo de fallas. */
    tipos_dispositivo: (Opcion & { identificacion?: 'imei' | 'serie'; fallas?: Opcion[] })[];
    encendido: Opcion[];
    desbloqueo: Opcion[];
    medios_comunicacion: Opcion[];
    resultados_checklist: Opcion[];
    checklist: Opcion[];
    danos: Opcion[];
    accesorios: string[];
    tipos_linea: Opcion[];
    medios_autorizacion: Opcion[];
    resultados_prueba: Opcion[];
    medios_pago: Opcion[];
    /** Correcciones funcionales: recargo % por medio de pago (clave → «10.00»). */
    recargos_medios?: Record<string, string>;
    /** Cuentas financieras activas para elegir dónde entra cada cobro. */
    cuentas_cobro?: CuentaCobro[];
    /** Con transferencia hay que elegir «Ya llegó» o «Llega más tarde». */
    pide_llegada?: boolean;
    tecnicos: Opcion[];
    /** Etapa 13: tipos de trabajo activos (configurables en Ajustes). Etapa 15: con grupo y detalle. */
    tipos_trabajo: TipoTrabajoOpcion[];
};

/** Etapa 15: opciones del alta rápida de órdenes. */
export type OpcionesRecepcion = OpcionesOrden & {
    encendido_recepcion: Opcion[];
    /** La base admite «Acepta riesgos de apagado». */
    riesgo_apagado?: boolean;
    elementos: Opcion[];
    precio_modalidades: Opcion[];
    medios_pago?: Opcion[];
    grupos_trabajo: Opcion[];
    detalles_trabajo: Record<string, DetalleTrabajo>;
    colores: { nombre: string; hex: string }[];
    /** Etapa 21.6: «semana» trae la franja de cada día (1 = lunes … 7 = domingo; null = cerrado). */
    horarios: {
        configurado: boolean;
        semana?: Record<string, { apertura: string; cierre: string } | null>;
        dias: number[];
        apertura: string;
        cierre: string;
        no_laborables: string[];
    };
};

export type TipoTrabajoOpcion = Opcion & { grupo?: string; detalle?: string | null };

/** Aclaración que pide un tipo de trabajo: opciones fijas o texto libre (opciones null). */
export type DetalleTrabajo = { texto: string; opciones: Record<string, string> | null };

export type { Opcion };

/** Pausa abierta de una orden (App\Support\Ordenes\Pausas). */
export type PausaOrden = { motivo: string; texto: string; detalle: string | null; desde: string };

/** Marca «Cliente informado» (null = no corresponde en el estado de la orden). */
/** `etapa`: de qué se le avisa, del presupuesto que espera su respuesta o de que puede retirar el equipo. */
export type ClienteInformado = { puede: boolean; etapa: 'presupuesto' | 'retiro'; fecha: string | null; usuario: string | null };

export type OrdenFila = {
    id: number;
    /** Estrellas del taller (null sin la migración o con la orden fuera del taller). */
    estrellas?: { user_id: number; nombre: string; fecha: string | null; fecha_iso: string | null }[] | null;
    numero: string;
    /** Etapa 16B: número que tenía antes de la renumeración (OR-2026-000001), si lo hubo. */
    numero_anterior: string | null;
    /** Etapa 16B: «Minorista» o «Mayorista», guardada al recibir (null = pendiente de clasificar). */
    categoria: string | null;
    fecha_ingreso: string;
    cliente: string;
    equipo: string;
    no_catalogado: boolean;
    falla: string;
    estado: string;
    estado_texto: string;
    tecnico: string | null;
    cotizacion: { estado: string; total: string | null } | null;
    pendiente: string | null; // null = sin permiso "ordenes.importes" (etapa 16B)
    pagado: string | null;
    fecha_estimada: string | null;
    atrasada: boolean;
    tipos_trabajo: string[];
    /** "Hoy", "Ayer", "Hace 2 días"… */
    antiguedad: string;
    /** P01 v2: precio informado (null sin «ordenes.importes») y resumen de la entrega. */
    precio?: string | null;
    /** P01 v3: sin_reparacion = se entregó sin reparar (venía de «Sin reparación» o «Cancelado»). */
    entregada?: { fecha: string; medios: string[]; sin_reparacion?: boolean } | null;
    puede_liberar?: boolean;
    pausa?: PausaOrden | null;
    cliente_informado?: ClienteInformado | null;
    /** null = la base todavía no lo tiene. */
    acepta_riesgo_apagado?: boolean | null;
};

/** Indicador del panel de órdenes (etapa 13: exactamente cuatro grupos). */
export type IndicadorOrdenes = { grupo: 'pendientes' | 'en_espera' | 'en_reparacion' | 'listos'; texto: string; cantidad: number; estados: string[] };

/** Credencial de desbloqueo de una orden: nunca trae el dato, solo su estado. */
export type CredencialOrden = {
    metodo: 'pin' | 'patron' | 'contrasena';
    metodo_texto: string;
    disponible: boolean;
    registrada_por: string | null;
    registrada_el: string | null;
    eliminada_el: string | null;
    motivo_eliminacion: string | null;
    puede_ver: boolean;
    accesos: { accion: string; usuario: string; fecha: string | null }[];
};

/** P01: trabajo del técnico en la ficha. */
export type ComprobacionTecnico = {
    id: number;
    texto: string;
    hecho: boolean;
    agregado_por: string | null;
    agregado_el: string | null;
    marcado_por: string | null;
    marcado_el: string | null;
};

export type Urgencia = 'vencida' | 'proxima' | 'en_termino' | 'sin_fecha';

export type TrabajoTecnicoOrden = {
    /** Complemento P01: la base admite el proveedor de cada repuesto. */
    proveedor_repuesto?: boolean;
    puede_cerrar_ok: boolean;
    puede_cerrar_no: boolean;
    puede_falta_repuesto: boolean;
    puede_retomar: boolean;
    /** Cerrar con control de calidad la orden que tomó otro técnico (null = no corresponde). */
    cierre_con_control?: { tecnico: string | null; puede_quedarsela: boolean } | null;
    autorizada: boolean;
    material_faltante: string | null;
    cierre: { fecha: string; tecnico: string | null; trabajo: string | null } | null;
    checklist_disponible: boolean;
    checklist: ComprobacionTecnico[];
    notas_disponibles: boolean;
    responsable_otro: boolean;
    etiqueta: string;
    urgencia: Urgencia;
    compromiso: string | null;
    compromiso_origen: 'pactada' | 'estimada' | null;
    modelo_a_confirmar: boolean;
    /** P01c: precio fijo de la recepción (normalizado, «85000.00») y equipo confirmado. */
    precio_fijo?: string | null;
    equipo_verificado?: boolean;
    /** P01d: lo escrito al elegir «Otro» (descripción principal del trabajo). */
    trabajo_detallado?: string | null;
};

export type Totales = { cargado: string; pagado: string; pendiente: string; a_favor: string };

export type LineaCotizacion = { tipo: string; descripcion: string; cantidad: string; precio_unitario: string; subtotal?: string };

export type Cotizacion = {
    id: number;
    version: number;
    estado: string;
    estado_texto: string;
    reemplaza_id: number | null;
    fecha: string;
    vencimiento: string | null;
    cotizo: string | null;
    observaciones: string | null;
    // Etapa 16B: sin "ordenes.importes" los importes llegan en null.
    subtotal: string | null;
    descuento: string | null;
    total: string | null;
    sena: string | null;
    lineas: (Omit<LineaCotizacion, 'precio_unitario' | 'subtotal'> & { precio_unitario: string | null; subtotal: string | null })[];
    autorizacion: {
        decision: 'aprobada' | 'rechazada';
        fecha: string;
        medio: string;
        usuario: string | null;
        observaciones: string | null;
        importe: string | null;
    } | null;
};

/** Datos del cliente tal como estaban al recibir el equipo. */
export type FotoCliente = { nombre: string; contactos: { tipo: string; valor: string; principal: boolean }[]; identificacion: string | null };

export type TiemposOrden = {
    estado: 'sin_iniciar' | 'en_curso' | 'pausado' | 'finalizado';
    desde: string | null;
    mis_segundos_cerrados: number;
    total_segundos: number;
    por_persona: { nombre: string; segundos: number; corriendo: boolean }[];
    etapas: { estado: string; texto: string; calendario: number; efectivo: number }[];
};

/** Correcciones funcionales: resumen de señas y pagos de la orden. */
export type ResumenPagos = {
    total: string | null;
    total_origen: string | null;
    cargado_base: string;
    senado: string;
    pagado: string;
    saldo: string | null;
    a_favor: string;
    recargos: string;
    total_cobrado: string;
    anteriores_sin_detalle: string;
    por_medio: { medio: string; texto: string; cantidad: number; importe: string; recargo: string; total: string }[];
    historial: {
        id: number;
        tipo: 'sena' | 'pago';
        tipo_texto: string;
        medio: string;
        importe: string;
        recargo_porcentaje: string;
        recargo: string;
        total: string;
        recibio: string | null;
        fecha: string;
        observaciones: string | null;
    }[];
    tipo_sugerido: 'sena' | 'pago';
};

export type VerificacionEquipo = {
    disponible: boolean;
    estado: 'pendiente' | 'verificado' | 'modificado';
    estado_texto: string;
    por: string | null;
    fecha: string | null;
    revalidar: boolean;
    datos: Record<string, string | null>;
    valores: {
        dispositivo_id: number | null;
        equipo_no_catalogado: string | null;
        variante: string | null;
        codigo_tecnico: string | null;
        imei1: string | null;
        imei2: string | null;
        serie: string | null;
        identificacion_adicional: string | null;
    };
    cambios: { accion: string; campo: string | null; anterior: string | null; nuevo: string | null; usuario: string | null; fecha: string | null }[];
};

export type ItemControlCalidad = { item: string; texto: string; obligatorio: boolean; no_corresponde: boolean };

export type ControlCalidadOrden = {
    disponible: boolean;
    ronda: number | null;
    items: ItemControlCalidad[];
    controles: {
        id: number;
        numero: number;
        vigente: boolean;
        usuario: string | null;
        rol: string | null;
        resultado: 'aprobado' | 'rechazado';
        resultado_texto: string;
        observaciones: string | null;
        fecha: string | null;
        items: { item: string; texto: string; resultado: string; resultado_texto: string; observacion: string | null }[];
    }[];
};

export type OrdenDetalle = OrdenFila & {
    /** Correcciones funcionales. */
    pagos_resumen?: ResumenPagos | null;
    /** Transferencias cobradas en la orden (sin importes: vacío). */
    transferencias?: TransferenciaFila[];
    reloj?: import('./tablero').RelojOrden;
    verificacion_equipo?: VerificacionEquipo;
    control_calidad?: ControlCalidadOrden;
    requisitos?: { lista: string[]; cotizar: string[]; sin_reparacion_posible: boolean };
    puede_tomar?: boolean;
    /** Pausar, retomar, pasar a otro técnico y riesgo de apagado (null = la base todavía no lo tiene). */
    seguimiento?: {
        puede_pausar: boolean;
        puede_retomar: boolean;
        puede_traspasar: boolean;
        puede_riesgo: boolean;
        motivos: { valor: string; texto: string }[];
    } | null;
    /** P01. */
    p01?: TrabajoTecnicoOrden;
    /** Etapa 22 (null si la base no está migrada). */
    etapa22?: import('./etapa22').Etapa22Orden | null;
    responsable?: string | null;
    cliente_id: number;
    cliente_dado_de_baja: boolean;
    contactos: Contacto[];
    cliente_snapshot: FotoCliente | null;
    dispositivo: { id: number; marca: string; modelo: string; codigos: string[]; variante?: string | null; codigo?: string | null } | null;
    equipo_no_catalogado: string | null;
    solicitud_catalogo: 'pendiente' | 'resuelta' | null;
    unidad: {
        tipo: string;
        color: string | null;
        imei1: string | null;
        imei2: string | null;
        serie: string | null;
        identificacion_adicional: string | null;
        encendido: string;
        /** Etapa 15: porta SIM, chip y memoria, funda (recibido null = orden anterior, sin el dato). */
        elementos: { clave: string; texto: string; recibido: boolean | null }[];
        observaciones: string | null;
        desbloqueo: string;
    };
    recepcion: {
        fecha: string;
        recibido_por: string | null;
        falla_declarada: string;
        /** Correcciones funcionales: cómo se dañó (distinto de la falla y del diagnóstico). */
        como_se_dano?: string | null;
        falla_desde: string | null;
        antecedentes: string | null;
        estado_general: string | null;
        observaciones: string | null;
        medio_comunicacion: string | null;
        danos: string[];
        danos_observaciones: string | null;
        checklist: { item: string; texto: string; resultado: string; observacion: string | null }[];
        checklist_observaciones: string | null;
        accesorios: { nombre: string; cantidad: number; observacion: string | null }[];
        autorizacion_previa: { importe: string; detalle: string | null } | null;
        /** Etapa 15: «$ 15.000,00», «Entre … y …», «Hasta …» o null. */
        precio: string | null;
    };
    fecha_estimada_valor: string | null;
    para_cliente: OrdenParaCliente;
    tecnico_id: number | null;
    /** Etapa 17A: false = el técnico asignado hoy no es un técnico activo (asignación anterior). */
    tecnico_valido: boolean | null;
    asignaciones: {
        id: number;
        accion: string;
        tecnico: string | null;
        anterior: string | null;
        usuario: string | null;
        motivo: string | null;
        fecha: string;
    }[];
    /** Etapa 17D: cronómetro de quien mira y tiempos por etapa (segundos). */
    tiempos: TiemposOrden;
    /** Etapa 18: pacto con el cliente. */
    pacto: import('./pactos').Pacto;
    /** Etapa 19C: costos y margen (solo con permiso de costos). */
    costos: import('./finanzas').CostosOrden | null;
    diagnosticos: {
        id: number;
        diagnostico: string;
        falla_encontrada: string | null;
        causa_probable: string | null;
        mediciones: string | null;
        procedimiento: string | null;
        repuestos_necesarios: string | null;
        observaciones: string | null;
        tecnico: string | null;
        fecha: string;
    }[];
    cotizaciones: Cotizacion[];
    reparacion: {
        trabajo: string | null;
        inicio: string | null;
        fin: string | null;
        minutos: number | null;
        observaciones: string | null;
        tecnico_id: number | null;
        inicio_texto?: string | null;
        fin_texto?: string | null;
        tecnico?: string | null;
        /** P01 v3: mensaje al cliente usado como referencia del trabajo y si el texto cambió respecto de él. */
        mensaje_id?: number | null;
        modificado_respecto_mensaje?: boolean;
    };
    /** P01 v3: mensajes estructurados al cliente (más nuevo primero). */
    mensajes_cliente?: MensajeClienteOrden[];
    /** Complemento P01: la base admite el proveedor de cada repuesto. */
    proveedor_repuesto?: boolean;
    /** Costo de los repuestos registrados (solo «usado»); null para quien no ve importes ni costos. */
    costo_repuestos?: { total: string; completo: boolean } | null;
    /** Costo de la orden y aviso con su precio vigente; null para quien no ve importes. */
    margen?: { costo: string | null; faltan: string[]; vigente: AvisoDeMargen | null } | null;
    repuestos: {
        id: number;
        descripcion: string;
        cantidad: number;
        /** prueba: pedido para pruebas (salió del stock, no cuenta en el costo hasta confirmarlo); baja: falló, no vuelve. */
        estado: 'usado' | 'devuelto' | 'prueba' | 'baja';
        inventario: boolean;
        usuario: string | null;
        fecha: string;
        motivo_devolucion: string | null;
        /** Complemento P01: proveedor indicado al registrarlo (null si no se indicó). */
        proveedor?: string | null;
        /** P01 v3: repuesto que no salió del inventario (no descuenta stock) y su costo unitario. */
        externo?: boolean;
        /** Lo que cuenta en la orden: precio de venta si es del inventario, costo si se compró afuera. */
        costo_unitario?: string | null;
        /** Plata apartada para reponer el módulo (solo con «modulos.apartar»). */
        fondo?: 'por_apartar' | 'apartado' | 'repuesto' | 'revisar' | null;
    }[];
    /** Repuestos pedidos desde la orden para salir a comprar, y en qué quedaron. */
    pedidos_compra?: {
        id: number;
        descripcion: string;
        cantidad: number;
        estado: string;
        texto: string;
        /** Comprado pero quedó en el inventario: renglón de la orden de compra para «Cargar a la orden». */
        falta_cargar?: number | null;
    }[];
    /** Órdenes de compra en curso, para sumarles lo que se pide (alguien ya salió a comprar). */
    compras_en_curso?: { id: number; numero: string; tiene: string | null }[];
    pruebas: {
        id: number;
        prueba: string;
        resultado: string;
        resultado_texto: string;
        observacion: string | null;
        usuario: string | null;
        fecha: string;
    }[];
    adjuntos: { id: number; nombre: string; etapa: string; url: string; imagen: boolean }[];
    movimientos: {
        id: number;
        fecha: string;
        tipo: string;
        concepto: string;
        observaciones: string | null;
        signo: 1 | -1;
        importe: string;
        revertido: boolean;
        puede_revertir: boolean;
    }[];
    totales: (Totales & { aprobado: string | null }) | null; // null = sin permiso "ordenes.importes" (etapa 16B)
    historial: {
        id: number;
        anterior: string | null;
        nuevo: string;
        usuario: string | null;
        observacion: string | null;
        excepcion: boolean;
        fecha: string;
    }[];
    entrega: Entrega | null;
    transiciones: { estado: string; texto: string; bloqueo: string | null }[];
    entregable: boolean;
    /** O3: equipos de «Equipos en venta» prestados al cliente de esta orden (más reciente primero). */
    prestamos?: {
        disponible: boolean;
        lista: { id: number; equipo: string; equipo_id: number; estado: 'prestado' | 'devuelto'; nota: string | null; nota_devolucion: string | null; prestado: string | null; devuelto: string | null }[];
    };
    /** Reingresos por garantía de esta misma orden (más reciente primero). */
    reingresos?: ReingresoOrden[];
    reingreso?: {
        /** La base tiene la tabla de reingresos. */
        disponible: boolean;
        /** Hay un reingreso abierto: la próxima entrega lo cierra. */
        abierto: boolean;
        /** Se puede reabrir ahora (orden entregada y permiso). */
        puede: boolean;
        garantia: { dias: number | null; vence: string | null; vigente: boolean | null } | null;
    };
    stock_movimientos: number;
    tipos_trabajo_ids: string[];
    tipos_trabajo_asignados: (Opcion & { detalle?: string | null; clave?: string | null })[];
    credencial: CredencialOrden | null;
    desbloqueo_metodo: string;
};

export type Entrega = {
    fecha: string;
    entregado_por: string | null;
    retirado_por: string;
    retirado_documento: string | null;
    estado_final: string;
    trabajos_realizados: string | null;
    // Etapa 16B: null sin permiso "ordenes.importes".
    importe_final: string | null;
    importe_pagado: string | null;
    saldo_pendiente: string | null;
    garantia_dias: number | null;
    garantia_alcance: string | null;
    observaciones: string | null;
    conformidad: boolean;
    /** P01 v3: se entregó sin reparar. */
    sin_reparacion?: boolean;
};

/** P01 v3: contenido del mensaje estructurado al cliente (todas strings; trabajo es obligatorio). */
export type ContenidoMensajeCliente = {
    equipo: string;
    falla: string;
    diagnostico: string;
    trabajo: string;
    precio: string;
    adicional: string;
};

export type MensajeClienteOrden = {
    id: number;
    estado: 'preparado' | 'enviado';
    contenido: ContenidoMensajeCliente;
    texto: string;
    autor: string | null;
    /** d/m/Y H:i (ART). */
    fecha: string;
    enviado_at: string | null;
    enviado_por: string | null;
};

/** Estilo de cada estado de orden: color + texto (nunca solo color). */
export const CLASE_ESTADO: Record<string, string> = {
    recibido: 'bg-gray-100 text-gray-700',
    pendiente_diagnostico: 'bg-gray-100 text-gray-700',
    en_diagnostico: 'bg-blue-50 text-blue-700',
    esperando_aprobacion: 'bg-amber-50 text-amber-800',
    esperando_repuesto: 'bg-amber-50 text-amber-800',
    pendiente_reparacion: 'bg-blue-50 text-blue-700',
    en_reparacion: 'bg-brand-50 text-brand-700',
    en_control_calidad: 'bg-purple-50 text-purple-700',
    listo_para_retirar: 'bg-green-50 text-green-700',
    entregado: 'bg-gray-50 text-gray-500',
    sin_reparacion: 'bg-red-50 text-red-700',
    cancelado: 'bg-red-50 text-red-700',
    abandonada: 'bg-orange-100 text-orange-900',
};

export type VentaFila = {
    id: number;
    numero: string;
    numero_anterior: string | null; // etapa 16B
    fecha: string;
    cliente: { id: number; nombre: string; baja: boolean } | null;
    vendedor: string | null;
    total: string;
    estado: 'pagada' | 'pendiente' | 'anulada';
    estado_texto: string;
    productos: number;
    resumen: string;
    medios: string[];
};

/** Aviso de costo (App\Support\Finanzas\Margen). Costo y margen en null: sin registro o sin permiso para verlos. */
export type AvisoDeMargen = {
    estado: 'rojo' | 'verde' | 'justo' | 'sin_registro';
    costo: string | null;
    margen: string | null;
    faltan: string[];
};

export type VentaDetalle = VentaFila & {
    /** Aviso con el costo guardado en la venta (null = anulada o devuelta por completo). */
    margen?: AvisoDeMargen | null;
    /** Transferencias cobradas en la venta (llegó, sin confirmar, confirmada, no llegó). */
    transferencias?: TransferenciaFila[];
    /** Etapa 3A: desglose neto / impuesto / total (vacío = no discriminado). */
    desglose?: { alicuota: string; tasa: string; neto: string; impuesto: string; total: string }[];
    subtotal: string;
    descuento: string;
    descuento_motivo: string | null;
    descuento_autorizado_por: string | null;
    observaciones: string | null;
    anulada: { fecha: string | null; por: string | null; motivo: string | null } | null;
    detalles: {
        id: number;
        /** Complemento P01: «otro» = línea escrita a mano, sin producto del inventario. */
        tipo: 'articulo' | 'equipo' | 'otro';
        producto_id: number | null;
        descripcion: string;
        condicion: string | null;
        cantidad: number;
        cantidad_devuelta: number;
        precio_unitario: string;
        subtotal: string;
    }[];
    pagos: { id: number; medio: string; importe: string; fecha: string | null; usuario: string | null }[];
    devoluciones: {
        id: number;
        fecha: string | null;
        motivo: string;
        importe: string;
        usuario: string | null;
        /** Etapa 22 (null en bases sin migrar). */
        modalidad?: string | null;
        estado?: string | null;
        estado_texto?: string | null;
        venta_cambio?: { id: number; numero: string | null } | null;
        items: {
            id?: number;
            descripcion: string | null;
            cantidad: number;
            destino: string;
            importe?: string;
            estado?: string | null;
            pendiente?: boolean;
            resolucion?: string | null;
        }[];
    }[];
    totales: Totales | null;
    movimientos_stock: { id: number; tipo: string; cantidad: number; stock_anterior: number | null; stock_posterior: number; fecha: string | null }[];
    movimientos_cuenta: { id: number; tipo: string; concepto: string; importe: string; signo: 1 | -1 }[];
};

export const CLASE_VENTA: Record<string, string> = {
    pagada: 'bg-green-50 text-green-700',
    pendiente: 'bg-amber-50 text-amber-800',
    anulada: 'bg-red-50 text-red-700',
};

/** Suma de importes decimales en centavos (sin errores de coma flotante). */
export const centavos = (importe: string | null | undefined): number => {
    const limpio = (importe ?? '').trim();
    if (limpio === '') {
        return 0;
    }
    const [entero, dec = ''] = limpio.split('.');
    const signo = entero.startsWith('-') ? -1 : 1;
    return signo * (Math.abs(parseInt(entero, 10) || 0) * 100 + (parseInt((dec + '00').slice(0, 2), 10) || 0));
};

export const desdeCentavos = (c: number): string => {
    const signo = c < 0 ? '-' : '';
    const abs = Math.abs(c);
    return `${signo}${Math.floor(abs / 100)}.${String(abs % 100).padStart(2, '0')}`;
};

/**
 * Texto que escribe el usuario → "15000.50"; null si no es válido. Mismas reglas que
 * Laravel (Dinero::desdeEntrada): "15000", "15000,5" o "15000.50", sin puntos de miles.
 */
export const importeDesdeEntrada = (texto: string): string | null => {
    let t = texto.replace(/\s/g, '');
    if (/^\d+,\d{1,2}$/.test(t)) {
        t = t.replace(',', '.');
    }
    if (!/^\d{1,12}(\.\d{1,2})?$/.test(t)) {
        return null;
    }
    const [e, d = ''] = t.split('.');
    return `${parseInt(e, 10)}.${(d + '00').slice(0, 2)}`;
};

export type ReingresoOrden = {
    id: number;
    numero: number;
    fecha: string;
    motivo: string;
    en_garantia: boolean | null;
    garantia_vence: string | null;
    reabrio: string | null;
    abierto: boolean;
    entregado: string | null;
    entrego: string | null;
    retirado_por: string | null;
    estado_final: string | null;
    trabajos_realizados: string | null;
};
