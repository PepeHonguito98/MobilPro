/**
 * Chat flotante de Clini: un botón chico abajo a la derecha, en todas las páginas, para quien tiene «clini.usar».
 * La ventana se puede agrandar y minimizar, y queda abierta al cambiar de página (se recuerda en el navegador).
 * Las conversaciones viven en el servidor: al abrir se trae la última.
 */
import { Maximize2, Minimize2, Paperclip, Plus, Send, Sparkles, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import type { FormEvent, KeyboardEvent } from 'react';
import { route } from 'ziggy-js';
import { tokenCsrf } from '@/lib/http';

type Propuesta = { id: number; tipo: string; resumen: string; estado: 'pendiente' | 'confirmada' | 'descartada' | 'fallida'; estado_texto: string; resultado: string | null };
type Mensaje = { id: number; rol: 'usuario' | 'clini' | 'aviso'; texto: string; adjuntos: string[]; propuestas?: Propuesta[]; servicio: string | null; hora: string | null };
type Conversacion = { id: number; titulo: string | null; datos_personales: boolean };
type Estado = {
    disponible: boolean;
    conversacion?: Conversacion | null;
    mensajes?: Mensaje[];
    cupo?: { hoy: number; limite: number };
    limites?: { texto: number; archivos: number; archivo_mb: number };
};

const CLAVE_ABIERTO = 'mobilpro.clini.abierto';
const CLAVE_GRANDE = 'mobilpro.clini.grande';

async function pedir<T>(url: string, metodo: 'GET' | 'POST', cuerpo?: FormData): Promise<{ ok: boolean; datos: T & { message?: string; errors?: Record<string, string[]> } }> {
    const r = await fetch(url, {
        method: metodo,
        credentials: 'same-origin',
        cache: 'no-store',
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...tokenCsrf() },
        body: cuerpo,
    });
    let datos = {} as T & { message?: string; errors?: Record<string, string[]> };
    try {
        datos = await r.json();
    } catch {
        // respuesta sin JSON
    }
    return { ok: r.ok, datos };
}

/** Texto con los enlaces del sistema clicables (por ejemplo, el borrador de una carga). */
function ConEnlaces({ texto }: { texto: string }) {
    const partes = texto.split(/(https?:\/\/[^\s)]+)/g);
    return (
        <>
            {partes.map((p, i) =>
                /^https?:\/\//.test(p) && p.startsWith(window.location.origin) ? (
                    <a key={i} href={p} className="font-medium underline">
                        {p.replace(window.location.origin, '')}
                    </a>
                ) : (
                    p
                ),
            )}
        </>
    );
}

/** Lo que Clini propone cambiar: nada cambia hasta tocar «Confirmar». */
function TarjetaPropuesta({ propuesta, alCambiar }: { propuesta: Propuesta; alCambiar: (p: Propuesta) => void }) {
    const [ocupado, setOcupado] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const resolver = async (accion: 'confirmar' | 'descartar') => {
        setOcupado(true);
        setError(null);
        const r = await pedir<{ propuesta: Propuesta }>(route(`panel.clini.chat.propuestas.${accion}`, propuesta.id), 'POST', new FormData());
        setOcupado(false);
        if (!r.ok) {
            setError(Object.values(r.datos.errors ?? {})[0]?.[0] ?? r.datos.message ?? 'No se pudo.');
            return;
        }
        alCambiar(r.datos.propuesta);
    };
    const color = { pendiente: 'border-brand-200 bg-brand-50', confirmada: 'border-green-200 bg-green-50', descartada: 'border-gray-200 bg-gray-50', fallida: 'border-red-200 bg-red-50' }[propuesta.estado];
    return (
        <div className={`mt-2 rounded-xl border p-2 text-sm text-gray-800 ${color}`} aria-label="Propuesta de Clini">
            <p className="text-[11px] font-semibold tracking-wide text-gray-500 uppercase">Propuesta · {propuesta.estado_texto}</p>
            <p className="mt-1 whitespace-pre-wrap">{propuesta.resumen}</p>
            {propuesta.resultado && propuesta.estado !== 'pendiente' && <p className={`mt-1 text-xs ${propuesta.estado === 'fallida' ? 'text-red-700' : 'text-gray-600'}`}><ConEnlaces texto={propuesta.resultado} /></p>}
            {error && <p className="mt-1 text-xs text-red-600">{error}</p>}
            {propuesta.estado === 'pendiente' && (
                <div className="mt-2 flex gap-2">
                    <button type="button" disabled={ocupado} onClick={() => void resolver('confirmar')} className="rounded-lg bg-brand-500 px-3 py-1 text-xs font-medium text-white hover:bg-brand-600 disabled:opacity-50">
                        Confirmar
                    </button>
                    <button type="button" disabled={ocupado} onClick={() => void resolver('descartar')} className="rounded-lg border border-gray-300 bg-white px-3 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50">
                        Descartar
                    </button>
                </div>
            )}
        </div>
    );
}

/** Evento para abrir el chat con un pedido ya escrito (lo manda la persona, después de revisarlo). */
const EVENTO_PEDIR = 'mobilpro:clini-pedir';

/** Abre el chat de Clini con el texto escrito en el campo, sin mandarlo. */
export function pedirleAClini(texto: string): void {
    window.dispatchEvent(new CustomEvent<string>(EVENTO_PEDIR, { detail: texto }));
}

export default function ChatFlotante() {
    const [abierto, setAbierto] = useState(() => typeof window !== 'undefined' && window.localStorage.getItem(CLAVE_ABIERTO) === '1');
    const [grande, setGrande] = useState(() => typeof window !== 'undefined' && window.localStorage.getItem(CLAVE_GRANDE) === '1');
    const [estado, setEstado] = useState<Estado | null>(null);
    const [mensajes, setMensajes] = useState<Mensaje[]>([]);
    const [conversacion, setConversacion] = useState<Conversacion | null>(null);
    const [texto, setTexto] = useState('');
    const [archivos, setArchivos] = useState<File[]>([]);
    const [datosClientes, setDatosClientes] = useState(false);
    const [enviando, setEnviando] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const lista = useRef<HTMLDivElement>(null);
    const selector = useRef<HTMLInputElement>(null);

    useEffect(() => {
        window.localStorage.setItem(CLAVE_ABIERTO, abierto ? '1' : '0');
        if (abierto && estado === null) {
            void pedir<Estado>(route('panel.clini.chat.estado'), 'GET').then((r) => {
                if (!r.ok) {
                    setEstado({ disponible: false });
                    return;
                }
                setEstado(r.datos);
                setMensajes(r.datos.mensajes ?? []);
                setConversacion(r.datos.conversacion ?? null);
            });
        }
    }, [abierto, estado]);

    useEffect(() => {
        window.localStorage.setItem(CLAVE_GRANDE, grande ? '1' : '0');
    }, [grande]);

    useEffect(() => {
        const alPedir = (e: Event) => {
            setAbierto(true);
            setTexto((e as CustomEvent<string>).detail);
        };
        window.addEventListener(EVENTO_PEDIR, alPedir);
        return () => window.removeEventListener(EVENTO_PEDIR, alPedir);
    }, []);

    useEffect(() => {
        lista.current?.scrollTo({ top: lista.current.scrollHeight });
    }, [mensajes, enviando, abierto]);

    const enviar = async (e?: FormEvent) => {
        e?.preventDefault();
        if (enviando || (texto.trim() === '' && archivos.length === 0)) {
            return;
        }
        setEnviando(true);
        setError(null);
        const datos = new FormData();
        if (conversacion) {
            datos.append('conversacion_id', String(conversacion.id));
        }
        datos.append('texto', texto);
        datos.append('datos_personales', datosClientes ? '1' : '0');
        archivos.forEach((a) => datos.append('archivos[]', a));
        // El mensaje se ve al instante; la respuesta lo reemplaza por el guardado.
        const provisorio: Mensaje = { id: -Date.now(), rol: 'usuario', texto: texto.trim() || '(adjuntos)', adjuntos: archivos.map((a) => a.name), servicio: null, hora: null };
        setMensajes((m) => [...m, provisorio]);
        // El campo se vacía al mandar; si el envío falla, lo escrito y los adjuntos vuelven para no perderlos.
        const escrito = texto;
        const adjuntos = archivos;
        setTexto('');
        setArchivos([]);
        const r = await pedir<{ conversacion: Conversacion; mensajes: Mensaje[]; cupo: { hoy: number; limite: number } }>(route('panel.clini.chat.enviar'), 'POST', datos);
        setEnviando(false);
        if (!r.ok) {
            setMensajes((m) => m.filter((x) => x.id !== provisorio.id));
            setTexto((actual) => (actual === '' ? escrito : actual));
            setArchivos((actuales) => (actuales.length === 0 ? adjuntos : actuales));
            setError(Object.values(r.datos.errors ?? {})[0]?.[0] ?? r.datos.message ?? 'No se pudo mandar el mensaje.');
            return;
        }
        setMensajes((m) => [...m.filter((x) => x.id !== provisorio.id), ...r.datos.mensajes]);
        setConversacion(r.datos.conversacion);
        setEstado((s) => (s ? { ...s, cupo: r.datos.cupo } : s));
        setDatosClientes(false);
    };

    const nueva = async () => {
        setError(null);
        const r = await pedir<{ conversacion: Conversacion }>(route('panel.clini.chat.nueva'), 'POST', new FormData());
        if (r.ok) {
            setConversacion(r.datos.conversacion);
            setMensajes([]);
        }
    };

    const alTeclear = (e: KeyboardEvent<HTMLTextAreaElement>) => {
        // Enter manda; Shift+Enter hace un renglón nuevo.
        if (e.key === 'Enter' && !e.shiftKey) {
            e.preventDefault();
            void enviar();
        }
    };

    if (!abierto) {
        return (
            <button
                type="button"
                onClick={() => setAbierto(true)}
                aria-label="Abrir el chat con Clini"
                title="Clini"
                className="fixed right-4 bottom-40 z-40 inline-flex size-11 items-center justify-center rounded-full bg-brand-500 text-white shadow-theme-lg hover:bg-brand-600 print:hidden"
            >
                <Sparkles className="size-5" />
            </button>
        );
    }

    const limites = estado?.limites;
    const tamano = grande ? 'h-[min(80vh,46rem)] w-[min(44rem,calc(100vw-2rem))]' : 'h-[min(70vh,34rem)] w-[min(24rem,calc(100vw-2rem))]';

    return (
        <section
            aria-label="Chat con Clini"
            className={`fixed right-4 bottom-4 z-50 flex flex-col overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-theme-lg print:hidden ${tamano}`}
        >
            <header className="flex items-center gap-2 border-b border-gray-100 bg-brand-500 px-3 py-2 text-white">
                <Sparkles className="size-4" />
                <p className="min-w-0 flex-1 truncate text-sm font-semibold">Clini{conversacion?.titulo ? ` · ${conversacion.titulo}` : ''}</p>
                <button type="button" onClick={nueva} title="Conversación nueva" aria-label="Conversación nueva" className="rounded p-1 hover:bg-white/20">
                    <Plus className="size-4" />
                </button>
                <button type="button" onClick={() => setGrande((g) => !g)} title={grande ? 'Achicar' : 'Agrandar'} aria-label={grande ? 'Achicar' : 'Agrandar'} className="rounded p-1 hover:bg-white/20">
                    {grande ? <Minimize2 className="size-4" /> : <Maximize2 className="size-4" />}
                </button>
                <button type="button" onClick={() => setAbierto(false)} title="Cerrar" aria-label="Cerrar el chat" className="rounded p-1 hover:bg-white/20">
                    <X className="size-4" />
                </button>
            </header>

            {estado !== null && !estado.disponible ? (
                <p className="m-4 rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
                    El chat de Clini necesita una actualización de la base de datos que todavía no se aplicó.
                </p>
            ) : (
                <>
                    <div ref={lista} className="flex-1 space-y-2 overflow-y-auto bg-gray-50 p-3">
                        {estado === null && <div className="h-16 animate-pulse rounded-xl bg-gray-200" aria-label="Cargando el chat" />}
                        {estado !== null && mensajes.length === 0 && (
                            <p className="rounded-xl bg-white p-3 text-sm text-gray-600">
                                Hola, soy Clini. Preguntame por stock, órdenes, ventas, faltantes o proveedores, o mandame una foto, un PDF o una planilla (CSV). Si hay que cambiar algo, te lo propongo y vos confirmás.
                            </p>
                        )}
                        {mensajes.map((m) => (
                            <div key={m.id} className={m.rol === 'usuario' ? 'flex justify-end' : 'flex justify-start'}>
                                <div
                                    className={`max-w-[85%] rounded-2xl px-3 py-2 text-sm whitespace-pre-wrap ${
                                        m.rol === 'usuario' ? 'bg-brand-500 text-white' : m.rol === 'aviso' ? 'border border-amber-200 bg-amber-50 text-amber-900' : 'bg-white text-gray-800 shadow-theme-xs'
                                    }`}
                                >
                                    <ConEnlaces texto={m.texto} />
                                    {(m.propuestas ?? []).map((p) => (
                                        <TarjetaPropuesta
                                            key={p.id}
                                            propuesta={p}
                                            alCambiar={(nueva) => setMensajes((ms) => ms.map((x) => (x.id === m.id ? { ...x, propuestas: (x.propuestas ?? []).map((y) => (y.id === nueva.id ? nueva : y)) } : x)))}
                                        />
                                    ))}
                                    {m.adjuntos.length > 0 && <p className={`mt-1 text-xs ${m.rol === 'usuario' ? 'text-white/80' : 'text-gray-500'}`}>📎 {m.adjuntos.join(', ')}</p>}
                                    {m.hora && <p className={`mt-0.5 text-[10px] ${m.rol === 'usuario' ? 'text-white/70' : 'text-gray-400'}`}>{m.hora}</p>}
                                </div>
                            </div>
                        ))}
                        {enviando && <p className="text-xs text-gray-500">Clini está pensando…</p>}
                    </div>

                    <form onSubmit={enviar} className="space-y-2 border-t border-gray-100 p-2">
                        {error && <p className="text-xs text-red-600">{error}</p>}
                        {archivos.length > 0 && (
                            <ul className="flex flex-wrap gap-1">
                                {archivos.map((a, i) => (
                                    <li key={`${a.name}-${i}`} className="inline-flex items-center gap-1 rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-700">
                                        {a.name}
                                        <button type="button" aria-label={`Quitar ${a.name}`} onClick={() => setArchivos((as) => as.filter((_, j) => j !== i))}>
                                            <X className="size-3" />
                                        </button>
                                    </li>
                                ))}
                            </ul>
                        )}
                        <div className="flex items-end gap-1">
                            <button type="button" onClick={() => selector.current?.click()} title="Adjuntar" aria-label="Adjuntar archivos" className="rounded-lg p-2 text-gray-500 hover:bg-gray-100">
                                <Paperclip className="size-4" />
                            </button>
                            <input
                                ref={selector}
                                type="file"
                                multiple
                                hidden
                                accept=".jpg,.jpeg,.png,.webp,.pdf,.csv,.txt"
                                onChange={(e) => {
                                    const nuevos = Array.from(e.target.files ?? []);
                                    setArchivos((as) => [...as, ...nuevos].slice(0, limites?.archivos ?? 4));
                                    e.target.value = '';
                                }}
                            />
                            <textarea
                                value={texto}
                                onChange={(e) => setTexto(e.target.value)}
                                onKeyDown={alTeclear}
                                rows={grande ? 3 : 2}
                                maxLength={limites?.texto}
                                placeholder="Escribile a Clini…"
                                aria-label="Mensaje para Clini"
                                className="min-w-0 flex-1 resize-none rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-brand-300 focus:outline-none"
                            />
                            <button type="submit" disabled={enviando} title="Mandar" aria-label="Mandar el mensaje" className="rounded-lg bg-brand-500 p-2 text-white hover:bg-brand-600 disabled:opacity-50">
                                <Send className="size-4" />
                            </button>
                        </div>
                        <div className="flex flex-wrap items-center justify-between gap-2 text-[11px] text-gray-500">
                            {conversacion?.datos_personales ? (
                                <span className="text-amber-700">Con datos de clientes: responden solo servicios que no guardan lo enviado.</span>
                            ) : (
                                <label className="inline-flex items-center gap-1">
                                    <input type="checkbox" checked={datosClientes} onChange={(e) => setDatosClientes(e.target.checked)} />
                                    Tiene datos de clientes
                                </label>
                            )}
                            {estado?.cupo && (
                                <span>
                                    {estado.cupo.hoy}/{estado.cupo.limite} hoy
                                </span>
                            )}
                        </div>
                    </form>
                </>
            )}
        </section>
    );
}
