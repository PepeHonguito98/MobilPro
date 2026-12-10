/**
 * Marcar notificaciones como leídas (tarea 23). El servidor devuelve cuántas propias quedan
 * pendientes y con eso se actualiza el número de la campanita, sin esperar al próximo latido.
 */
import { route } from 'ziggy-js';
import { enviarJson } from '@/lib/http';
import { publicarNotificaciones } from '@/lib/presencia';

async function marcar(url: string): Promise<boolean> {
    try {
        const r = await enviarJson<{ sin_leer: number }>(url, 'POST');
        if (r.ok) {
            publicarNotificaciones(r.datos.sin_leer);
        }
        return r.ok;
    } catch {
        return false; // sin conexión: queda pendiente
    }
}

export const marcarLeida = (id: number): Promise<boolean> => marcar(route('panel.notificaciones.leida', id));

export const marcarTodasLeidas = (): Promise<boolean> => marcar(route('panel.notificaciones.leidas'));
