/**
 * Utilidades compartidas por los selectores del catálogo (marca, modelo principal y
 * compatibles) del formulario de artículo.
 *
 * - useBusquedaDispositivos: busca en Laravel mientras se escribe (300 ms después de la
 *   última tecla), por modelo comercial o código técnico; opcionalmente solo de una marca.
 * - enviarJson: POST con el token CSRF de Laravel (alta rápida de marcas y modelos).
 */
import { useEffect, useState } from 'react';
import { route } from 'ziggy-js';
import { tokenCsrf } from '@/lib/http';
import type { DispositivoOpcion } from '@/types/inventario';

export const inputClase =
    'h-10 w-full rounded-lg border border-gray-300 bg-white px-3 text-sm text-gray-700 shadow-theme-xs focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 focus:outline-none disabled:bg-gray-50 disabled:text-gray-400';

/** Etapa 15: `tipo` filtra por tipo de equipo y `detalle` agrega variante 4G/5G y código técnico. */
export function useBusquedaDispositivos(texto: string, marcaId?: number | null, extra?: { tipo?: string; detalle?: boolean }) {
    const tipo = extra?.tipo ?? '';
    const detalle = extra?.detalle ?? false;
    const [resultados, setResultados] = useState<DispositivoOpcion[]>([]);
    const [buscando, setBuscando] = useState(false);
    const [buscado, setBuscado] = useState(false);

    useEffect(() => {
        const termino = texto.trim();
        if (termino === '') {
            setResultados([]);
            setBuscado(false);
            return;
        }

        const control = new AbortController();
        const t = setTimeout(async () => {
            setBuscando(true);
            try {
                const parametros: Record<string, string | number> = { q: termino };
                if (marcaId) {
                    parametros.marca_id = marcaId;
                }
                if (tipo) {
                    parametros.tipo = tipo;
                }
                if (detalle) {
                    parametros.detalle = 1;
                }
                const respuesta = await fetch(route('panel.dispositivos.buscar', parametros), {
                    headers: { Accept: 'application/json' },
                    signal: control.signal,
                });
                setResultados(respuesta.ok ? await respuesta.json() : []);
                setBuscado(true);
            } catch {
                // búsqueda cancelada por una tecla nueva
            } finally {
                setBuscando(false);
            }
        }, 300);

        return () => {
            clearTimeout(t);
            control.abort();
        };
    }, [texto, marcaId, tipo, detalle]);

    return { resultados, buscando, buscado };
}

/**
 * POST JSON a Laravel. Devuelve el cuerpo y si respondió bien.
 *
 * Etapa 15: el token CSRF sale de la cookie XSRF-TOKEN (siempre vigente). Antes salía de
 * <meta name="csrf-token">, que se dibuja una sola vez al abrir el login: después de
 * iniciar sesión Laravel regenera la sesión, el meta quedaba viejo y toda alta rápida
 * (cliente, marca, modelo) respondía 419 con el mensaje genérico «No se pudo guardar».
 */
export async function enviarJson<T>(url: string, datos: object): Promise<{ ok: boolean; status: number; cuerpo: T }> {
    let respuesta: Response;
    try {
        respuesta = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...tokenCsrf() },
            body: JSON.stringify(datos),
        });
    } catch {
        return { ok: false, status: 0, cuerpo: { message: 'No hay conexión con el servidor. Revisá la red y volvé a intentar.' } as T };
    }
    let cuerpo = {} as T;
    try {
        cuerpo = (await respuesta.json()) as T;
    } catch {
        // respuesta sin JSON (por ejemplo, una página de error)
    }
    if (!respuesta.ok) {
        cuerpo = { ...(cuerpo as object), status: respuesta.status } as T;
    }

    return { ok: respuesta.ok, status: respuesta.status, cuerpo };
}

/** Respuesta de las altas rápidas: `creado: false` = ya existía y se usa el existente. */
export type MarcaCreada = { id: number; nombre: string; creado: boolean };
export type DispositivoCreado = DispositivoOpcion & { creado: boolean };

/**
 * Motivo real del error: el primer error de validación (422), el mensaje del servidor, o
 * una explicación según el código (sesión vencida, sin permiso, error interno).
 */
export function mensajeError(cuerpo: unknown): string {
    const c = (cuerpo ?? {}) as { errors?: Record<string, string[]>; message?: string; status?: number };
    const primero = c.errors ? Object.values(c.errors)[0]?.[0] : undefined;
    if (primero) {
        return primero;
    }
    switch (c.status) {
        case 419:
            return 'La sesión se renovó y el pedido no se pudo validar. Recargá la página (F5) y volvé a intentar.';
        case 401:
            return 'La sesión terminó. Volvé a iniciar sesión.';
        case 403:
            return 'No tenés permiso para hacer esto.';
        case 429:
            return 'Demasiados intentos seguidos. Esperá un momento y volvé a intentar.';
    }
    if (c.message && c.status !== 500) {
        return c.message;
    }
    if (c.status && c.status >= 500) {
        return `Error del servidor (${c.status}). No se guardó nada; volvé a intentar o revisá el registro de errores.`;
    }
    return c.message ?? 'No se pudo guardar.';
}
