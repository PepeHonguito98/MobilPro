/**
 * Entorno de trabajo (PRODUCCIÓN o DEMO). Cada pestaña manda en sus pedidos el entorno que
 * está mostrando: si cambió en otra pestaña o equipo, Laravel no opera y la recarga.
 */
import { router } from '@inertiajs/react';

const ENCABEZADO = 'X-MobilPro-Entorno';
let actual: string | null = null;

export function vigilarEntorno(): void {
    if (typeof window === 'undefined') return;

    router.on('navigate', (e) => {
        actual = (e.detail.page.props.entorno as { clave: string } | undefined)?.clave ?? null;
    });
    router.on('before', (e) => {
        if (actual) e.detail.visit.headers[ENCABEZADO] = actual;
    });

    const original = window.fetch.bind(window);
    window.fetch = (recurso, opciones) => {
        const url = new URL(recurso instanceof Request ? recurso.url : String(recurso), window.location.href);
        if (!actual || url.origin !== window.location.origin) return original(recurso, opciones);
        const headers = new Headers(opciones?.headers ?? (recurso instanceof Request ? recurso.headers : undefined));
        headers.set(ENCABEZADO, actual);
        return original(recurso, { ...opciones, headers });
    };
}
