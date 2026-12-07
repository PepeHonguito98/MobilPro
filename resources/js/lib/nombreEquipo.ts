/**
 * Nombre «marca modelo» sin repetir la marca. El catálogo guarda muchos modelos con su
 * nombre comercial completo («Motorola Defy 2», «HONOR 70»): anteponer la marca los mostraba
 * dos veces. Solo afecta lo que se muestra. Misma regla que Dispositivo::nombreVisible (PHP).
 */
const escapar = (s: string) => s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

/** ¿El modelo ya empieza con la marca (palabra completa, sin distinguir mayúsculas)? */
export function marcaEnModelo(marca: string | null | undefined, modelo: string | null | undefined): boolean {
    const m = (marca ?? '').trim();
    const mod = (modelo ?? '').trim();
    return m !== '' && mod !== '' && new RegExp(`^${escapar(m)}(\\s|$)`, 'iu').test(mod);
}

export function nombreEquipo(marca: string | null | undefined, modelo: string | null | undefined): string {
    const mod = (modelo ?? '').trim().replace(/\s+/g, ' ');
    const m = (marca ?? '').trim();
    if (m === '' || marcaEnModelo(m, mod)) return mod;
    return `${m} ${mod}`.trim();
}
