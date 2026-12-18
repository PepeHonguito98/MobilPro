/**
 * P01 v2 — chat interno del taller, con forma de mensajería (burbujas, autor, fecha y hora).
 *
 * Se usa en dos lugares:
 * - Chat de una orden (pestaña «Notas e historial»): sus observaciones internas.
 * - Chat global (/panel/chat): mensajes, avisos y las notas de todas las órdenes.
 *
 * Todo se guarda en la base (Laravel, App\Support\Chat\ChatInterno). La lista se vuelve a
 * pedir cada pocos segundos mientras la pantalla está visible: así llegan los mensajes de los
 * demás sin recargar. Nada se guarda solo en el navegador.
 */
import { Link } from '@inertiajs/react';
import { Megaphone, Send } from 'lucide-react';
import type { FormEvent } from 'react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { route } from 'ziggy-js';
import { enviarJson } from '@/lib/http';

export type MensajeChat = {
    clave: string;
    tipo: 'mensaje' | 'aviso' | 'orden';
    texto: string;
    usuario: string;
    propio: boolean;
    fecha: string | null;
    ts: number;
    orden: { id: number; numero: string } | null;
};

const CADA_MS = 5000;

export default function Chat({
    urlListar,
    urlEnviar,
    inicial = [],
    puedeEscribir = true,
    puedeAvisar = false,
    vacio = 'Todavía no hay mensajes.',
    placeholder = 'Escribí un mensaje',
    alto = 'max-h-[28rem]',
}: {
    urlListar: string;
    urlEnviar: string;
    inicial?: MensajeChat[];
    puedeEscribir?: boolean;
    puedeAvisar?: boolean;
    vacio?: string;
    placeholder?: string;
    alto?: string;
}) {
    const [mensajes, setMensajes] = useState<MensajeChat[]>(inicial);
    const [cargado, setCargado] = useState(inicial.length > 0);
    const [texto, setTexto] = useState('');
    const [aviso, setAviso] = useState(false);
    const [enviando, setEnviando] = useState(false);
    const [error, setError] = useState('');
    const lista = useRef<HTMLDivElement>(null);
    const ultimo = useRef<string | null>(null);

    const actualizar = useCallback(async () => {
        try {
            const r = await fetch(urlListar, {
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (!r.ok) return;
            const datos = (await r.json()) as { mensajes: MensajeChat[] };
            setMensajes(datos.mensajes);
            setCargado(true);
        } catch {
            // sin conexión: se reintenta en la próxima vuelta
        }
    }, [urlListar]);

    useEffect(() => {
        void actualizar();
        const id = window.setInterval(() => {
            if (document.visibilityState === 'visible') void actualizar();
        }, CADA_MS);
        return () => window.clearInterval(id);
    }, [actualizar]);

    // Baja al último mensaje cuando llega uno nuevo.
    useEffect(() => {
        const clave = mensajes[mensajes.length - 1]?.clave ?? null;
        if (clave !== ultimo.current && lista.current) {
            lista.current.scrollTop = lista.current.scrollHeight;
        }
        ultimo.current = clave;
    }, [mensajes]);

    const enviar = async (e: FormEvent) => {
        e.preventDefault();
        if (texto.trim() === '' || enviando) return;
        setEnviando(true);
        setError('');
        const r = await enviarJson<{ mensajes: MensajeChat[]; errors?: Record<string, string[]> }>(urlEnviar, 'POST', {
            texto,
            tipo: aviso ? 'aviso' : 'mensaje',
        });
        setEnviando(false);
        if (r.ok) {
            setMensajes(r.datos.mensajes);
            setTexto('');
            setAviso(false);
        } else {
            setError(Object.values(r.datos.errors ?? {})[0]?.[0] ?? (r.datos as { message?: string }).message ?? 'No se pudo enviar el mensaje.');
        }
    };

    return (
        <div className="flex flex-col chat-fondo rounded-xl border border-gray-200">
            <div ref={lista} className={`${alto} min-h-40 space-y-2 overflow-y-auto p-3`} aria-live="polite">
                {!cargado && <p className="text-center text-sm text-gray-500">Cargando…</p>}
                {cargado && mensajes.length === 0 && <p className="py-6 text-center text-sm text-gray-600">{vacio}</p>}
                {mensajes.map((m) => (m.tipo === 'aviso' ? <Aviso key={m.clave} m={m} /> : <Burbuja key={m.clave} m={m} />))}
            </div>
            {puedeEscribir && (
                <form onSubmit={enviar} className="chat-barra border-t border-gray-200 p-2">
                    {puedeAvisar && (
                        <label className="mb-1.5 flex items-center gap-2 px-1 text-xs font-medium text-gray-700">
                            <input type="checkbox" checked={aviso} onChange={(e) => setAviso(e.target.checked)} className="size-4" />
                            Enviar como aviso (se destaca para todos)
                        </label>
                    )}
                    <div className="flex items-end gap-2">
                        <label className="sr-only" htmlFor={`chat-${urlEnviar}`}>
                            Mensaje
                        </label>
                        <textarea
                            id={`chat-${urlEnviar}`}
                            rows={1}
                            value={texto}
                            maxLength={2000}
                            onChange={(e) => setTexto(e.target.value)}
                            onKeyDown={(e) => {
                                if (e.key === 'Enter' && !e.shiftKey) {
                                    e.preventDefault();
                                    e.currentTarget.form?.requestSubmit();
                                }
                            }}
                            placeholder={placeholder}
                            className="max-h-32 min-h-11 flex-1 resize-y rounded-2xl border border-gray-300 bg-white px-4 py-2.5 text-sm text-gray-800 focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 focus:outline-none"
                        />
                        <button
                            type="submit"
                            disabled={enviando || texto.trim() === ''}
                            aria-label="Enviar mensaje"
                            className="inline-flex size-11 shrink-0 items-center justify-center rounded-full bg-emerald-600 text-white hover:bg-emerald-700 disabled:opacity-40"
                        >
                            <Send className="size-5" aria-hidden />
                        </button>
                    </div>
                    {error && (
                        <p role="alert" className="mt-1 px-1 text-xs text-red-600">
                            {error}
                        </p>
                    )}
                </form>
            )}
        </div>
    );
}

function Burbuja({ m }: { m: MensajeChat }) {
    return (
        <div className={`flex ${m.propio ? 'justify-end' : 'justify-start'}`}>
            <div
                className={`max-w-[85%] rounded-2xl px-3 py-2 text-sm shadow-sm ${m.propio ? 'chat-propio rounded-br-sm text-gray-900' : 'rounded-bl-sm bg-white text-gray-900'}`}
            >
                {!m.propio && <p className="text-xs font-semibold text-emerald-700">{m.usuario}</p>}
                {m.orden && (
                    <Link
                        href={route('panel.ordenes.show', m.orden.id)}
                        className="mb-0.5 inline-block rounded bg-brand-50 px-1.5 py-0.5 font-mono text-[11px] font-semibold text-brand-700 hover:underline"
                    >
                        {m.orden.numero}
                    </Link>
                )}
                <p className="break-words whitespace-pre-line">{m.texto}</p>
                <p className="mt-0.5 text-right text-[11px] text-gray-500">{m.fecha}</p>
            </div>
        </div>
    );
}

function Aviso({ m }: { m: MensajeChat }) {
    return (
        <div className="mx-auto max-w-[92%] rounded-xl border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-950 shadow-sm">
            <p className="flex items-center gap-1.5 text-xs font-bold tracking-wide text-amber-800">
                <Megaphone className="size-4" aria-hidden /> AVISO · {m.usuario}
            </p>
            {m.orden && (
                <Link
                    href={route('panel.ordenes.show', m.orden.id)}
                    className="mt-1 inline-block rounded bg-amber-100 px-1.5 py-0.5 font-mono text-[11px] font-semibold text-amber-900 hover:underline"
                >
                    Ver {m.orden.numero}
                </Link>
            )}
            <p className="mt-0.5 font-medium break-words whitespace-pre-line">{m.texto}</p>
            <p className="mt-0.5 text-right text-[11px] text-amber-700">{m.fecha}</p>
        </div>
    );
}
