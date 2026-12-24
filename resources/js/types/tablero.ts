/** Tablero del taller (etapa 17B): una tarjeta por orden, sin importes. */
export type TarjetaOrden = {
    id: number;
    numero: string;
    equipo: string;
    falla: string;
    tipos_trabajo: string[];
    fecha_ingreso: string;
    dias: number;
    tecnico: { id: number; nombre: string } | null;
    estado: string;
    estado_texto: string;
    prioridad: 'urgente' | 'alta' | 'normal' | 'baja';
    columna: 'pendientes' | 'cotizadas' | 'espera' | 'reparacion' | 'listas';
    atrasada: boolean;
    fecha_estimada: string | null;
    /** Etapa 18: pacto con el cliente. */
    fecha_pactada: string | null;
    estado_pacto: import('./pactos').EstadoPacto;
    posicion: number | null;
    mia: boolean;
    disponible: boolean;
    origen?: 'asignar' | 'tomar' | null;
    /** Correcciones funcionales: fecha comprometida (pactada o entrega estimada) y su origen. */
    fecha_compromiso?: string | null;
    fecha_compromiso_origen?: 'pactada' | 'estimada' | null;
    reloj?: RelojOrden;
    /** Etapa 22: responsable o supervisor (distinto del técnico), situación y motivos de intervención. */
    responsable?: { id: number; nombre: string | null } | null;
    situacion?: string;
    motivos?: string[];
    /** P01: tablero único. */
    sector?: 'disponibles' | 'espera' | 'listos' | 'entregados';
    etiqueta?: string;
    urgencia?: 'vencida' | 'proxima' | 'en_termino' | 'sin_fecha';
    autorizada?: boolean;
    /** Presupuesto enviado que espera la respuesta del cliente. */
    cotizada?: boolean;
    material?: string | null;
    entregada_a_las?: string;
    entregada_por?: string | null;
    /** P01 v3 (opcionales; se muestran si el servidor los manda): entregada sin reparar y situación de pago. */
    sin_reparacion?: boolean;
    pago?: 'pagada' | 'parcial' | 'deuda' | null;
    puede_liberar?: boolean;
    pausa?: import('./operaciones').PausaOrden | null;
    cliente_informado?: import('./operaciones').ClienteInformado | null;
    /** Estrellas del taller: quiénes la marcaron y para cuándo. */
    estrellas?: import('@/components/ordenes/Estrellas').EstrellaOrden[] | null;
};

/** Estrellas que usó quien mira el taller, de su límite. */
export type MisEstrellas = { usadas: number; limite: number; hoy: string };

export type SectoresTaller = Record<'disponibles' | 'en_trabajo' | 'espera' | 'listos' | 'entregados', TarjetaOrden[]>;

/** Correcciones funcionales: reloj automático de la orden (segundos). */
export type RelojOrden = {
    toma: string | null;
    toma_iso: string | null;
    responsable?: string | null;
    corriendo: boolean;
    en_espera: boolean;
    transcurrido: number;
    trabajado: number;
    desde_iso: string | null;
    en_vivo: boolean;
    automatico: boolean;
    por_persona?: { nombre: string; segundos: number }[];
    responsables?: { fecha: string; accion: string; tecnico: string | null; anterior: string | null; usuario: string | null }[];
};

export type MisOrdenes =
    | {
          asignadas: TarjetaOrden[];
          tomadas: TarjetaOrden[];
          en_proceso: TarjetaOrden[];
          pendientes: TarjetaOrden[];
          finalizadas: TarjetaOrden[];
          /** Etapa 22: órdenes que supervisa (es responsable y repara otra persona). */
          supervisadas?: TarjetaOrden[];
      }
    | { recibidas: TarjetaOrden[]; /** Las que tomó o le asignaron. */ a_cargo?: TarjetaOrden[]; supervisadas?: TarjetaOrden[] };
