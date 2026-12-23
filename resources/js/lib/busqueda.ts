/**
 * Búsqueda en Laravel mientras se escribe: espera 300 ms después de la última tecla y cancela el pedido anterior.
 * `url` es null cuando todavía no hay nada para buscar (se vacían los resultados).
 */
import { useEffect, useRef, useState } from 'react';

const ESPERA_MS = 300;

export function useBusqueda<T>(url: string | null) {
    const [resultados, setResultados] = useState<T[]>([]);
    const [buscando, setBuscando] = useState(false);
    const [buscado, setBuscado] = useState(false);

    useEffect(() => {
        if (url === null) {
            setResultados([]);
            setBuscado(false);
            return;
        }
        const control = new AbortController();
        const t = setTimeout(async () => {
            setBuscando(true);
            try {
                const r = await fetch(url, { headers: { Accept: 'application/json' }, signal: control.signal });
                setResultados(r.ok ? await r.json() : []);
                setBuscado(true);
            } catch {
                // cancelada por una tecla nueva
            } finally {
                setBuscando(false);
            }
        }, ESPERA_MS);
        return () => {
            clearTimeout(t);
            control.abort();
        };
    }, [url]);

    return { resultados, buscando, buscado };
}

/** Buscador de un listado: llama a `buscar` cuando se deja de escribir (no al abrir la página). */
export function useAlEscribir(texto: string, buscar: () => void, espera = 400) {
    const primeraVez = useRef(true);
    useEffect(() => {
        if (primeraVez.current) {
            primeraVez.current = false;
            return;
        }
        const t = setTimeout(buscar, espera);
        return () => clearTimeout(t);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [texto]);
}

/** Texto para comparar al buscar en la pantalla: mayúsculas, sin acentos ni eñes (como Normalizador::plano en Laravel). */
export function sinAcentos(texto: string): string {
    return texto.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toUpperCase();
}
