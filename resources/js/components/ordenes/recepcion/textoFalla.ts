/** Recepción: texto de la falla según los tipos de trabajo marcados. */
import type { TipoTrabajoOpcion } from '@/types/operaciones';

/**
 * Lugares de la pantalla a los que se lleva al usuario, en el orden en que aparecen. Varios
 * campos comparten un lugar (el código técnico va con el modelo; el IMEI y la serie con la
 * identificación…). Los de «Opciones avanzadas» abren esa sección antes de desplazarse.
 */
/** P01b: respuestas rápidas de «¿Cómo se dañó?» (cualquier otra va con «Otro»). */
export const COMO_SE_DANO = ['No sabe', 'Caída', 'Golpe', 'Contacto con líquido', 'Desgaste por uso', 'Dejó de funcionar solo'];

/** Agrega un texto a la falla (separado por coma) si todavía no está. */
function agregarSegmento(falla: string, texto: string): string {
    const t = texto.trim();
    if (t === '' || falla.toLowerCase().includes(t.toLowerCase())) return falla;
    return falla.trim() === '' ? t : `${falla.trimEnd()}, ${t}`;
}

/** Quita un texto agregado por un tipo de trabajo (con su coma), sin tocar el resto. */
function quitarSegmento(falla: string, texto: string): string {
    const t = texto.trim();
    if (t === '') return falla;
    const partes = falla.split(',').map((x) => x.trim());
    const i = partes.findIndex((x) => x.toLowerCase() === t.toLowerCase());
    if (i === -1) return falla;
    partes.splice(i, 1);
    return partes.filter((x) => x !== '').join(', ');
}

export function cambiarSegmento(falla: string, viejo: string, nuevo: string): string {
    return agregarSegmento(quitarSegmento(falla, viejo), nuevo);
}

/** P01 v2: «Otro» usa su aclaración como texto de la falla (su clave de detalle es 'otro'). */
export function esOtroDe(tipos: TipoTrabajoOpcion[], id: string): boolean {
    return tipos.find((t) => t.valor === id)?.detalle === 'otro';
}

/** Texto de la falla al marcar o desmarcar tipos de trabajo. */
export function fallaConTiposDe(tipos: TipoTrabajoOpcion[], falla: string, antes: string[], despues: string[], detalle: Record<string, string>): string {
    const texto = (id: string) => (esOtroDe(tipos, id) ? (detalle[id] ?? '') : (tipos.find((t) => t.valor === id)?.texto ?? ''));
    let f = falla;
    antes.filter((id) => !despues.includes(id)).forEach((id) => (f = quitarSegmento(f, texto(id))));
    despues.filter((id) => !antes.includes(id)).forEach((id) => (f = agregarSegmento(f, texto(id))));
    return f;
}
