/**
 * Colores de la marca en el navegador (etapa 13, P02). Mismo criterio que
 * App\Support\Ajustes\Apariencia::variables() y ColorMarca (PHP): si se cambia uno, se cambia
 * el otro (tests/Feature/P02IdentidadVisualTest.php fija valores de referencia).
 *
 * - Modo claro: los tonos brand-50…950 se derivan del principal con color-mix().
 * - Modo oscuro (P02): escala propia, con el principal aclarado si es muy oscuro, para que
 *   se distinga del fondo y siga llevando texto blanco (antes quedaba la escala azul fija).
 * - El acento como texto se ajusta para leerse (4,5:1) en cada modo: --color-acento-texto.
 *
 * El servidor imprime el tema guardado en <style id="mobilpro-tema">; esto reescribe ese
 * mismo <style> para la vista previa y para que un cambio guardado se vea sin recargar.
 * Los colores de estado (correcto, advertencia, error, información) nunca se tocan.
 */
export type Colores = { principal: string; secundario: string; acento: string };

const ESCALA: [number, number, string][] = [
    [50, 8, 'white'],
    [100, 15, 'white'],
    [200, 28, 'white'],
    [300, 45, 'white'],
    [400, 70, 'white'],
    [600, 88, 'black'],
    [700, 76, 'black'],
    [800, 62, 'black'],
    [900, 50, 'black'],
    [950, 32, 'black'],
];

const ESCALA_OSCURA: [number, number, string][] = [
    [50, 32, 'var(--color-gray-50)'],
    [100, 45, 'var(--color-gray-50)'],
    [200, 58, 'var(--color-gray-50)'],
    [300, 70, 'var(--color-gray-50)'],
    [400, 78, 'white'],
    [600, 88, 'black'],
    [700, 55, 'white'],
    [800, 40, 'white'],
    [900, 25, 'white'],
    [950, 12, 'white'],
];

/** Fondo de tarjetas en modo oscuro (--color-superficie). */
export const SUPERFICIE_OSCURA = '#101828';
const LUMINANCIA_MINIMA_OSCURO = 0.135;

export const esColor = (c: string) => /^#[0-9a-fA-F]{6}$/.test(c);

const rgb = (hex: string): [number, number, number] => [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16)) as [number, number, number];
const hex = (c: number[]) => '#' + c.map((v) => v.toString(16).padStart(2, '0')).join('');

export function luminancia(color: string): number {
    const canal = (v: number) => {
        const c = v / 255;
        return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
    };
    const [r, g, b] = rgb(color);
    return 0.2126 * canal(r) + 0.7152 * canal(g) + 0.0722 * canal(b);
}

export function contraste(a: string, b: string): number {
    const [la, lb] = [luminancia(a), luminancia(b)];
    return (Math.max(la, lb) + 0.05) / (Math.min(la, lb) + 0.05);
}

export function mezclar(color: string, destino: string, t: number): string {
    const [a, b] = [rgb(color), rgb(destino)];
    return hex(a.map((v, i) => Math.round(v + (b[i] - v) * t)));
}

export function principalOscuro(color: string): string {
    for (let paso = 0; paso <= 25; paso++) {
        const c = mezclar(color, '#ffffff', paso * 0.04);
        if (luminancia(c) >= LUMINANCIA_MINIMA_OSCURO) return c;
    }
    return '#ffffff';
}

export function textoLegible(color: string, fondo: string): string {
    const hacia = luminancia(fondo) > 0.18 ? '#000000' : '#ffffff';
    for (let paso = 0; paso <= 25; paso++) {
        const c = mezclar(color, hacia, paso * 0.04);
        if (contraste(c, fondo) >= 4.5) return c;
    }
    return hacia;
}

export function variablesTema(colores: Colores, originales: Colores): { claro: Record<string, string>; oscuro: Record<string, string> } {
    const c = { principal: colores.principal.toLowerCase(), secundario: colores.secundario.toLowerCase(), acento: colores.acento.toLowerCase() };
    const claro: Record<string, string> = {};
    const oscuro: Record<string, string> = {};
    if (esColor(c.principal) && c.principal !== originales.principal.toLowerCase()) {
        claro['--color-brand-500'] = c.principal;
        for (const [tono, porcentaje, con] of ESCALA) claro[`--color-brand-${tono}`] = `color-mix(in oklab, ${c.principal} ${porcentaje}%, ${con})`;
        const p = principalOscuro(c.principal);
        oscuro['--color-brand-500'] = p;
        for (const [tono, porcentaje, con] of ESCALA_OSCURA) oscuro[`--color-brand-${tono}`] = `color-mix(in oklab, ${p} ${porcentaje}%, ${con})`;
    }
    if (esColor(c.secundario) && c.secundario !== originales.secundario.toLowerCase()) {
        claro['--color-secundario'] = c.secundario;
    }
    if (esColor(c.acento) && c.acento !== originales.acento.toLowerCase()) {
        claro['--color-acento'] = c.acento;
        claro['--color-acento-texto'] = textoLegible(c.acento, '#ffffff');
        oscuro['--color-acento-texto'] = textoLegible(c.acento, SUPERFICIE_OSCURA);
    }
    return { claro, oscuro };
}

/** Hoja de estilo del tema: la misma que arma Apariencia::css() en el servidor. */
export function cssTema(c: Colores, originales: Colores): string {
    const { claro, oscuro } = variablesTema(c, originales);
    const bloque = (v: Record<string, string>) =>
        Object.entries(v)
            .map(([k, valor]) => `${k}:${valor}`)
            .join(';');
    return (Object.keys(claro).length ? `:root{${bloque(claro)}}` : '') + (Object.keys(oscuro).length ? `html.dark{${bloque(oscuro)}}` : '');
}

/** Aplica los colores reescribiendo el <style id="mobilpro-tema"> (lo crea si no existe). */
export function aplicarTema(c: Colores, originales: Colores): void {
    let estilo = document.getElementById('mobilpro-tema') as HTMLStyleElement | null;
    if (!estilo) {
        estilo = document.createElement('style');
        estilo.id = 'mobilpro-tema';
        document.head.appendChild(estilo);
    }
    estilo.disabled = false;
    estilo.textContent = cssTema(c, originales);
}
