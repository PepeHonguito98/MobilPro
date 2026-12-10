/** Notificación interna (tarea 23; Notificaciones::fila en Laravel). */
export type Notificacion = {
    id: number;
    orden_id: number;
    numero: string | null;
    /** Qué pasó, para leer después del número: «lista para retirar». */
    texto: string;
    cliente: string | null;
    equipo: string | null;
    leida: boolean;
    fecha: string | null;
    /** false: es de otra persona (solo las ve el programador). */
    propia: boolean;
    destinatario: string | null;
};
