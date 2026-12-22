import { route } from 'ziggy-js';

/** Notificación interna (tarea 23; Notificaciones::fila en Laravel). */
export type Notificacion = {
    id: number;
    /** Orden de reparación (null en los avisos de una orden de compra). */
    orden_id: number | null;
    /** Orden de compra: «OC-… la tomó Juan». */
    orden_compra_id?: number | null;
    /** K1: entró lo que un cliente esperaba (lleva a «Clientes para avisar» del Inicio). */
    aviso_ingreso?: boolean;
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

/**
 * A dónde lleva una notificación: la orden de reparación o la orden de compra. Esta última solo con permiso de compras;
 * si no, al listado de notificaciones.
 */
export function destinoNotificacion(n: Notificacion, puedeCompras: boolean): string {
    if (n.aviso_ingreso) {
        return `${route('panel')}#avisar`;
    }
    if (n.orden_compra_id) {
        return puedeCompras ? route('panel.compras.ordenes.show', n.orden_compra_id) : route('panel.notificaciones.index');
    }

    return n.orden_id ? route('panel.ordenes.show', n.orden_id) : route('panel.notificaciones.index');
}
