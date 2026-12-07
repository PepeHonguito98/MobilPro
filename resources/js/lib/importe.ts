/**
 * Campos monetarios: una sola regla para todos los importes y precios.
 *
 * - soloImporte: mientras se escribe, deja solo dígitos y UN separador decimal (coma o punto,
 *   formato argentino «15000,50» o «15000.50») con hasta 2 decimales. No deja escribir
 *   letras, signos ni separadores repetidos.
 * - normalizarImporte: «15000,5» → «15000.50» para enviar al backend («» si no es válido).
 *
 * El backend vuelve a validar siempre (Dinero::desdeEntrada y las reglas de cada formulario).
 * No usar en teléfonos, PIN ni cantidades con reglas propias.
 */
export function soloImporte(texto: string): string {
    let limpio = '';
    let separador = false;
    let decimales = 0;
    for (const c of texto) {
        if (c >= '0' && c <= '9') {
            if (separador) {
                if (decimales >= 2) {
                    continue;
                }
                decimales++;
            }
            limpio += c;
        } else if ((c === ',' || c === '.') && !separador) {
            separador = true;
            limpio += limpio === '' ? '0' + c : c;
        }
    }
    return limpio.slice(0, 16);
}

export function normalizarImporte(texto: string): string {
    const t = soloImporte(texto.trim()).replace(',', '.');
    if (t === '' || !/^\d+(\.\d{0,2})?$/.test(t)) {
        return '';
    }
    const [entero, dec = ''] = t.split('.');
    return `${entero}.${dec.padEnd(2, '0')}`;
}
