/**
 * Pedidos JSON a Laravel fuera de Inertia (para respuestas que no deben pasar por las
 * props de la página, como la credencial de desbloqueo). Manda el token CSRF de la
 * cookie XSRF-TOKEN (siempre vigente) o, si no está, el de <meta name="csrf-token">.
 */
export function tokenCsrf(): Record<string, string> {
    const cookie = document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='));
    if (cookie) {
        return { 'X-XSRF-TOKEN': decodeURIComponent(cookie.slice('XSRF-TOKEN='.length)) };
    }
    return { 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '' };
}

export type RespuestaJson<T> = { ok: boolean; status: number; datos: T & { message?: string } };

export async function enviarJson<T = Record<string, unknown>>(
    url: string,
    metodo: 'POST' | 'PUT' | 'PATCH' | 'DELETE',
    cuerpo?: unknown,
): Promise<RespuestaJson<T>> {
    const r = await fetch(url, {
        method: metodo,
        credentials: 'same-origin',
        cache: 'no-store',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...tokenCsrf() },
        body: cuerpo === undefined ? undefined : JSON.stringify(cuerpo),
    });
    let datos = {} as T & { message?: string };
    try {
        datos = await r.json();
    } catch {
        // respuesta sin cuerpo JSON
    }
    return { ok: r.ok, status: r.status, datos };
}
