/**
 * Colores de la marca en el navegador (etapa 13). Misma escala que
 * App\Support\Ajustes\Apariencia::ESCALA: los tonos brand-50…950 se derivan del color
 * principal con color-mix(), así que alcanza con un color para toda la paleta.
 *
 * El servidor ya imprime los colores guardados en <style id="mobilpro-tema">; esto
 * sirve para la vista previa (antes de guardar) y para que un cambio guardado se vea
 * sin recargar la página. Los colores de estado (correcto, advertencia, error,
 * información) nunca se tocan.
 */
export type Colores = { principal: string; secundario: string; acento: string };

const ESCALA: [number, number, 'white' | 'black'][] = [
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

export const esColor = (c: string) => /^#[0-9a-fA-F]{6}$/.test(c);

export function variablesTema(c: Colores, originales: Colores): Record<string, string> {
    const vars: Record<string, string> = {};
    if (esColor(c.principal) && c.principal.toLowerCase() !== originales.principal.toLowerCase()) {
        vars['--color-brand-500'] = c.principal;
        for (const [tono, porcentaje, con] of ESCALA) {
            vars[`--color-brand-${tono}`] = `color-mix(in oklab, ${c.principal} ${porcentaje}%, ${con})`;
        }
    }
    if (esColor(c.secundario) && c.secundario.toLowerCase() !== originales.secundario.toLowerCase()) {
        vars['--color-secundario'] = c.secundario;
    }
    if (esColor(c.acento) && c.acento.toLowerCase() !== originales.acento.toLowerCase()) {
        vars['--color-acento'] = c.acento;
    }
    return vars;
}

const TODAS = ['--color-brand-500', ...ESCALA.map(([t]) => `--color-brand-${t}`), '--color-secundario', '--color-acento'];

/**
 * Aplica los colores sobre <html>: quedan en línea exactamente los que difieren de los
 * originales. El <style> que imprimió el servidor al cargar se desactiva, porque desde
 * ese momento la fuente es esta (si no, un color restaurado seguiría en ese <style>).
 */
export function aplicarTema(c: Colores, originales: Colores): void {
    const raiz = document.documentElement.style;
    const vars = variablesTema(c, originales);
    for (const nombre of TODAS) {
        if (vars[nombre]) {
            raiz.setProperty(nombre, vars[nombre]);
        } else {
            raiz.removeProperty(nombre);
        }
    }
    const delServidor = document.getElementById('mobilpro-tema') as HTMLStyleElement | null;
    if (delServidor) {
        delServidor.disabled = true;
    }
}
