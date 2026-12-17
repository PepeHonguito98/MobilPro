/** Recepción: datos del formulario de una orden nueva y lo que comparten sus recuadros. */
import type { Accesorio, Inicial } from '@/components/ordenes/recepcion/recordado';
import type { OpcionesRecepcion } from '@/types/operaciones';

export function datosIniciales(inicial: Inicial, ahora: string, opciones: OpcionesRecepcion) {
    return {
        cliente_id: inicial.cliente?.id ?? (null as number | null),
        // Correcciones funcionales: el tipo de cliente es el de su ficha (no se elige en la orden).
        categoria_cliente: (inicial.cliente?.categoria ?? '') as '' | 'minorista' | 'mayorista',
        dispositivo_id: null as number | null,
        codigo_tecnico: '',
        equipo_no_catalogado: '',
        tipo_dispositivo: '',
        color: '',
        imei1: '',
        imei2: '',
        serie: '',
        identificacion_adicional: '',
        estado_encendido: '',
        acepta_riesgo_apagado: false,
        observaciones_identificacion: '',
        porta_sim: '',
        chip_memoria: '',
        funda: '',
        desbloqueo: 'no_informado',
        credencial_valor: '',
        credencial_consentimiento: false,
        tipos_trabajo: inicial.tipos_trabajo ?? ([] as string[]),
        tipos_detalle: inicial.tipos_detalle ?? ({} as Record<string, string>),
        fecha_ingreso: ahora,
        falla_declarada: inicial.falla_declarada ?? '',
        // Etapa 22: fallas del catálogo del tipo de equipo (varias; no reemplazan el texto del cliente).
        fallas: [] as string[],
        // Correcciones funcionales: cómo se dañó (distinto de la falla declarada).
        como_se_dano: '',
        falla_desde: '',
        antecedentes: '',
        estado_general: '',
        observaciones_recepcion: '',
        fecha_estimada: inicial.fecha_estimada ?? '',
        medio_comunicacion: inicial.medio_comunicacion ?? '',
        danos: [] as string[],
        danos_observaciones: '',
        checklist: opciones.checklist.map((c) => ({ item: c.valor, resultado: 'no_probado', observacion: '' })),
        checklist_observaciones: '',
        accesorios: [] as Accesorio[],
        autorizacion_previa_importe: '',
        autorizacion_previa_detalle: '',
        tecnico_id: inicial.tecnico_id ?? '',
        // P01: «A cotizar» (sin precio) predeterminado; elegir una modalidad sigue siendo obligatorio.
        precio_modalidad: inicial.precio_modalidad || 'cotizar',
        precio_desde: inicial.precio_desde ?? '',
        precio_hasta: inicial.precio_hasta ?? '',
        // Seña o pago inicial (dinero real; vacío o 0 = no paga al recibir).
        pago_inicial_importe: '',
        pago_inicial_medio: '',
    };
}

export type Datos = ReturnType<typeof datosIniciales>;

/** Lo que cada recuadro necesita para leer y cambiar los datos. */
export type CamposRecepcion = {
    opciones: OpcionesRecepcion;
    data: Datos;
    cambiar: (cambio: (d: Datos) => Datos) => void;
    /** Cambia un campo y borra su error. */
    poner: <K extends keyof Datos>(campo: K, valor: Datos[K]) => void;
    clearErrors: (...campos: (keyof Datos)[]) => void;
    err: Record<string, string | undefined>;
    /** Clases de un campo al que se puede llevar al usuario (resaltado si está pendiente). */
    marca: (ancla: string, extra?: string) => string;
};
