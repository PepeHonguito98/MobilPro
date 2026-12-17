/**
 * Presencia (etapa 14): latido periódico de esta pestaña.
 *
 * - Un solo latido por pestaña aunque se cambie de página (el módulo vive mientras la
 *   pestaña esté abierta; Inertia no lo vuelve a cargar al navegar).
 * - Cada 20 s con la pestaña visible, cada 55 s oculta, y enseguida al cambiar de
 *   pantalla o al volver a la pestaña. Informa la pantalla actual y cuánto hace que
 *   se usó el teclado, el mouse o la pantalla táctil (no qué se escribió).
 * - Al cerrar la pestaña avisa que se fue. Si la sesión venció, lleva al login.
 * - Los contadores que devuelve (alertas sin leer, personas conectadas) los usa el
 *   botón «En vivo» del encabezado.
 */
import { router } from '@inertiajs/react';
import { enviarJson, tokenCsrf } from '@/lib/http';
import { avisarConSonido } from '@/lib/sonido';
import type { RespuestaSonora } from '@/lib/sonido';

export type Contadores = { alertas_sin_leer: number; ultimo_id: number; conectados: number; demo: boolean };

const VISIBLE_MS = 20_000;
const OCULTA_MS = 55_000;

let iniciado = false;
let temporizador: ReturnType<typeof setTimeout> | null = null;
let ultimoUso = Date.now();
let ultimo: Contadores | null = null;
let enviando = false;
let parado = false;
const oyentes = new Set<(c: Contadores) => void>();
// Tarea 23: canal aparte, porque publicarContadores() lo pisaría con un objeto sin este dato.
let sinLeer = 0;
let publicaciones = 0;
const oyentesNotificaciones = new Set<(n: number) => void>();
// Mensajes sin leer del Chat Global (número del menú lateral).
let chatSinLeer = 0;
const oyentesChat = new Set<(n: number) => void>();

function idPestana(): string {
    let id = sessionStorage.getItem('mobilpro.pestana');
    if (!id) {
        id = (crypto.randomUUID?.() ?? `${Date.now()}-${Math.random()}`).replace(/[^A-Za-z0-9_-]/g, '').slice(0, 36);
        sessionStorage.setItem('mobilpro.pestana', id);
    }
    return id;
}

async function latir(): Promise<void> {
    if (enviando) {
        return;
    }
    // Fuera del panel (por ejemplo, después de cerrar sesión) no hay latido.
    if (!/^\/(panel|settings)(\/|$)/.test(window.location.pathname)) {
        detener();
        return;
    }
    parado = false;
    enviando = true;
    const antes = publicaciones;
    try {
        const r = await enviarJson<Contadores & { sesion_vencida?: boolean; notificaciones_sin_leer?: number; notificacion_sonora?: number; respuesta_sonora?: RespuestaSonora; chat_sin_leer?: number }>('/panel/presencia/latido', 'POST', {
            pestana: idPestana(),
            ruta: window.location.pathname,
            inactivo_ms: Math.max(0, Date.now() - ultimoUso),
        });
        if (r.status === 401 || r.status === 419) {
            // Sesión vencida (por inactividad o por tiempo): al login, como antes.
            detener();
            router.visit('/auth/login');
            return;
        }
        if (r.ok) {
            ultimo = r.datos;
            oyentes.forEach((f) => f(r.datos));
            chatSinLeer = r.datos.chat_sin_leer ?? 0;
            oyentesChat.forEach((f) => f(chatSinLeer));
            void avisarConSonido(r.datos.notificacion_sonora ?? 0, r.datos.demo ? 'demo' : 'real', r.datos.respuesta_sonora);
            // Si mientras tanto se marcó alguna como leída, el dato de este latido ya es viejo.
            if (antes === publicaciones) {
                publicarNotificaciones(r.datos.notificaciones_sin_leer ?? 0);
            }
        }
    } catch {
        // Sin conexión: el servidor lo verá como desconectado cuando venza el latido.
    } finally {
        enviando = false;
        if (!parado) {
            programar();
        }
    }
}

function programar(): void {
    if (temporizador) {
        clearTimeout(temporizador);
    }
    temporizador = setTimeout(latir, document.visibilityState === 'visible' ? VISIBLE_MS : OCULTA_MS);
}

function detener(): void {
    parado = true;
    if (temporizador) {
        clearTimeout(temporizador);
    }
    temporizador = null;
}

/** Arranca el latido (una sola vez por pestaña). */
export function iniciarPresencia(): void {
    if (iniciado || typeof window === 'undefined') {
        return;
    }
    iniciado = true;
    const uso = () => {
        ultimoUso = Date.now();
    };
    for (const evento of ['pointerdown', 'keydown', 'wheel', 'touchstart']) {
        window.addEventListener(evento, uso, { passive: true });
    }
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') {
            void latir();
        } else {
            programar();
        }
    });
    // Al cambiar de pantalla: latido enseguida (la nueva pantalla se ve en el panel).
    router.on('navigate', () => {
        ultimoUso = Date.now();
        void latir();
    });
    window.addEventListener('pagehide', () => {
        detener();
        void fetch('/panel/presencia/salir', {
            method: 'POST',
            keepalive: true,
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...tokenCsrf() },
            body: JSON.stringify({ pestana: idPestana() }),
        }).catch(() => undefined);
    });
    void latir();
}

/** Recibe los contadores de cada latido. Devuelve la función para dejar de escuchar. */
export function escucharContadores(f: (c: Contadores) => void): () => void {
    oyentes.add(f);
    if (ultimo) {
        f(ultimo);
    }
    return () => {
        oyentes.delete(f);
    };
}

/** Actualiza los contadores desde otra pantalla (por ejemplo, al marcar alertas leídas). */
export function publicarContadores(c: Contadores): void {
    ultimo = c;
    oyentes.forEach((f) => f(c));
}

/** Recibe cuántas notificaciones hay sin leer. Devuelve la función para dejar de escuchar. */
export function escucharNotificaciones(f: (n: number) => void): () => void {
    oyentesNotificaciones.add(f);
    f(sinLeer);
    return () => {
        oyentesNotificaciones.delete(f);
    };
}

/** Recibe cuántos mensajes del Chat Global hay sin leer. Devuelve la función para dejar de escuchar. */
export function escucharChat(f: (n: number) => void): () => void {
    oyentesChat.add(f);
    f(chatSinLeer);
    return () => {
        oyentesChat.delete(f);
    };
}

export function publicarNotificaciones(n: number): void {
    sinLeer = n;
    publicaciones++;
    oyentesNotificaciones.forEach((f) => f(n));
}
