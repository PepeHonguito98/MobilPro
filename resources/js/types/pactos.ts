/** Órdenes pactadas (etapa 18). */
export type EstadoPacto = 'sin_pactar' | 'en_termino' | 'proxima' | 'vencida' | 'cumplida';

export type Solicitud = {
    id: number;
    orden_id: number;
    numero: string | null;
    tipo: string;
    tipo_texto: string;
    valor_texto: string;
    motivo: string;
    estado: 'pendiente' | 'aclaracion' | 'aprobada' | 'rechazada';
    estado_texto: string;
    respuesta: string | null;
    aclaracion_respuesta: string | null;
    usuario: string | null;
    resolvio: string | null;
    mia: boolean;
    fecha: string;
    /** Etapa 22: bandeja única (pactos y datos protegidos). */
    ambito?: 'pacto' | 'dato';
    valor_anterior?: string | null;
    clase?: string | null;
    autor_original?: string | null;
    autor_nivel?: number | null;
    solicitante_nivel?: number | null;
    puede_resolver?: boolean;
    resuelto?: string | null;
};

export type OpcionesPacto = {
    prioridades: Record<string, string>;
    tipos: Record<string, string>;
    responsables: { valor: string; texto: string }[];
};

export type Pacto = {
    fecha_pactada: string | null;
    fecha_pactada_texto: string | null;
    fecha_estimada: string | null;
    prioridad: string;
    posicion: number | null;
    responsable_id: number | null;
    responsable: string | null;
    observaciones: string | null;
    estado: EstadoPacto;
    opciones: OpcionesPacto;
    solicitudes: Solicitud[];
    historial: { id: number; campo: string; anterior: string | null; nuevo: string | null; motivo: string | null; usuario: string | null; fecha: string }[];
};

/** Semáforo del pacto: color de apoyo + texto (nunca solo color). */
export const ESTADO_PACTO: Record<EstadoPacto, { texto: string; clase: string }> = {
    sin_pactar: { texto: 'Sin pactar', clase: 'bg-gray-100 text-gray-600' },
    en_termino: { texto: 'En término', clase: 'bg-emerald-100 text-emerald-800' },
    proxima: { texto: 'Vence pronto', clase: 'bg-amber-100 text-amber-900' },
    vencida: { texto: 'Vencida', clase: 'bg-red-100 text-red-800' },
    cumplida: { texto: 'Cumplida', clase: 'bg-sky-100 text-sky-800' },
};
