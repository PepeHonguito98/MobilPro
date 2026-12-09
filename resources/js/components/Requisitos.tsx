/**
 * P01c — Regla global: una acción bloqueada lleva a su solución.
 *
 * El servidor (App\Support\Ordenes\Requisitos) devuelve TODOS los faltantes juntos en el error
 * «requisitos». Acá se listan, cada uno con su botón:
 * - ancla de la misma página: cambia el «#» (la ficha abre la pestaña que corresponde), lleva
 *   la pantalla hasta ahí y pone el foco en el primer campo. Nada se recarga: lo cargado queda.
 * - otro módulo (inventario): se abre en otra pestaña, para volver y seguir con la acción.
 *
 * Va montado una sola vez en AdminLayout: sirve para cualquier formulario de Inertia.
 */
import { usePage } from '@inertiajs/react';
import { ArrowRight, ExternalLink } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Modal, botonPrimario, botonSecundario } from '@/components/clientes/ui';

export type Requisito = { texto: string; ancla: string | null; url: string | null; boton: string };
export type ListaRequisitos = { accion: string; faltan: Requisito[] };

/** Lee la lista del error «requisitos» (texto JSON), o null. */
export function leerRequisitos(valor: unknown): ListaRequisitos | null {
    if (typeof valor !== 'string' || !valor.startsWith('{')) return null;
    try {
        const r = JSON.parse(valor) as ListaRequisitos;
        return Array.isArray(r.faltan) ? r : null;
    } catch {
        return null;
    }
}

/** Errores sin la lista de requisitos (para los avisos de cada formulario). */
export function sinRequisitos<T extends Record<string, string | undefined>>(errores: T): T {
    if (!('requisitos' in errores)) return errores;
    const copia = { ...errores };
    delete (copia as Record<string, unknown>).requisitos;
    return copia;
}

/** Lleva a un lugar de la página: abre su pestaña (por el «#»), lo muestra y enfoca el primer campo. */
export function irAAncla(ancla: string) {
    if (window.location.hash.slice(1) !== ancla) {
        window.history.replaceState(window.history.state, '', `#${ancla}`);
    }
    window.dispatchEvent(new HashChangeEvent('hashchange'));
    window.setTimeout(() => {
        const el = document.getElementById(ancla) ?? document.querySelector<HTMLElement>(`[data-campo="${ancla}"]`);
        if (!el) return;
        const suave = !window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        el.scrollIntoView({ behavior: suave ? 'smooth' : 'auto', block: 'start' });
        el.querySelector<HTMLElement>('input:not([type=hidden]):not([disabled]), textarea, select, button:not([disabled])')?.focus({
            preventScroll: true,
        });
    }, 80);
}

export default function Requisitos() {
    const errores = (usePage().props.errors ?? {}) as Record<string, string | undefined>;
    const lista = leerRequisitos(errores.requisitos);
    const [cerrada, setCerrada] = useState<string | null>(null);
    const clave = errores.requisitos ?? null;
    useEffect(() => {
        // Un error nuevo (aunque sea igual) vuelve a mostrarse.
        setCerrada(null);
    }, [clave]);

    if (!lista || cerrada === clave) return null;
    const cerrar = () => setCerrada(clave);

    return (
        <Modal abierto titulo={`Para ${lista.accion} falta:`} onClose={cerrar}>
            <ol className="space-y-2">
                {lista.faltan.map((r, i) => (
                    <li key={i} className="rounded-xl border border-amber-200 bg-amber-50 p-3">
                        <p className="text-sm font-medium text-gray-900">{r.texto}</p>
                        {(r.ancla || r.url) && (
                            <button
                                type="button"
                                className={`${botonPrimario} mt-2 w-full justify-center sm:w-auto`}
                                onClick={() => {
                                    if (r.url) {
                                        window.open(r.url, '_blank', 'noopener');
                                        return;
                                    }
                                    cerrar();
                                    if (r.ancla) irAAncla(r.ancla);
                                }}
                            >
                                {r.boton}
                                {r.url ? <ExternalLink className="size-4" aria-hidden /> : <ArrowRight className="size-4" aria-hidden />}
                            </button>
                        )}
                    </li>
                ))}
            </ol>
            <p className="mt-3 text-xs text-gray-600">Lo que ya cargaste queda como estaba. Al resolverlo, volvé a tocar el mismo botón.</p>
            <div className="mt-4 flex justify-end">
                <button type="button" onClick={cerrar} className={botonSecundario}>
                    Entendido
                </button>
            </div>
        </Modal>
    );
}
