/** Recepción: lectura y texto del precio informado. */

/** «15000», «15.000», «15.000,50» o «15000.5» → número (null si no se entiende). */
export function importe(texto: string): number | null {
    const t = texto.trim();
    if (t === '') {
        return null;
    }
    let normal = t;
    if (t.includes(',')) {
        normal = t.replace(/\./g, '').replace(',', '.');
    } else if (/^\d{1,3}(\.\d{3})+$/.test(t)) {
        normal = t.replace(/\./g, '');
    }
    const n = Number(normal);
    return Number.isFinite(n) ? n : null;
}

export const pesos = (n: number) => `$ ${n.toLocaleString('es-AR', { minimumFractionDigits: n % 1 ? 2 : 0, maximumFractionDigits: 2 })}`;

export function precioTexto(modalidad: string, desde: string, hasta: string): string {
    const d = importe(desde);
    const h = importe(hasta);
    if (modalidad === 'cotizar') {
        return 'A cotizar: sin precio hasta el diagnóstico';
    }
    if (modalidad === 'fijo' && d) {
        return pesos(d);
    }
    if (modalidad === 'rango' && d && h) {
        return `Entre ${pesos(d)} y ${pesos(h)}`;
    }
    if (modalidad === 'maximo' && h) {
        return `Hasta ${pesos(h)}`;
    }
    return '';
}
