/**
 * Clini (/panel/clini): se pega un texto o se sube un PDF con la mercadería recibida y Clini arma el borrador de la carga.
 * Acá no se mueve nada: se revisa y se confirma en la página de cada carga.
 */
import { Link, router, useForm, usePage } from '@inertiajs/react';
import { FileText, MessageCircle, Sparkles } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { AvisoExito, botonPrimario, botonSecundario, Campo } from '@/components/clientes/ui';
import { Paginacion } from '@/components/finanzas/Comun';
import AdminLayout from '@/layouts/AdminLayout';
import type { Paginado } from '@/types/inventario';

export type EstadoCarga = 'borrador' | 'confirmada' | 'descartada' | 'revertida';
export type ResumenCarga = {
    id: number;
    estado: EstadoCarga;
    estado_texto: string;
    fecha: string | null;
    usuario: string | null;
    /** Nombre del PDF, si se conserva. */
    archivo: string | null;
    destino: string | null;
    proveedor: string | null;
    confirmada: string | null;
    revertida: string | null;
};

const COLOR: Record<EstadoCarga, string> = {
    borrador: 'bg-amber-100 text-amber-900',
    confirmada: 'bg-green-100 text-green-800',
    descartada: 'bg-gray-100 text-gray-600',
    revertida: 'bg-red-100 text-red-800',
};

export function EtiquetaEstado({ carga }: { carga: ResumenCarga }) {
    return <span className={`rounded-full px-2 py-0.5 text-xs font-medium whitespace-nowrap ${COLOR[carga.estado]}`}>{carga.estado_texto}</span>;
}

type Props = {
    disponible: boolean;
    demo: boolean;
    cupo: { hoy: number; limite: number } | null;
    limites: { texto: number; pdf_mb: number };
    cargas: Paginado<ResumenCarga & { renglones: number; unidades: number }> | null;
    /** Programador: servicios de IA del chat, en el orden en que se prueban (null para los demás). */
    servicios?: ServicioIa[] | null;
};

type ServicioIa = { clave: string; nombre: string; modelo: string | null; entrena: boolean; imagenes: boolean; pdf: boolean; con_clave: boolean; pausa_hasta: string | null; motivo: string | null };

/** Estado de los servicios de IA del chat: cuál responde, cuál está en pausa y hasta cuándo. */
function ServiciosIa({ servicios }: { servicios: ServicioIa[] }) {
    const hora = (iso: string) => new Date(iso).toLocaleString('es-AR', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });
    return (
        <section className="mb-4 rounded-2xl border border-gray-200 bg-white">
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-gray-100 px-4 py-3">
                <h2 className="text-sm font-semibold text-gray-800">Servicios de IA del chat</h2>
                <button type="button" className={botonSecundario} onClick={() => router.post(route('panel.clini.chat.reanudar'), {}, { preserveScroll: true })}>
                    Volver a probar todos
                </button>
            </div>
            <p className="px-4 pt-3 text-xs text-gray-500">
                Se prueban en este orden. El que se agota, se queda sin saldo o no responde queda en pausa y Clini sigue con el siguiente. Con datos de clientes solo se usan los que no entrenan.
            </p>
            <ul className="divide-y divide-gray-100 text-sm">
                {servicios.map((s) => (
                    <li key={s.clave} className="flex flex-wrap items-center justify-between gap-2 px-4 py-2">
                        <span className="min-w-0">
                            <span className="font-medium text-gray-800">{s.nombre}</span>
                            <span className="block text-xs text-gray-500">
                                {[s.modelo ?? 'modelo por defecto', s.entrena ? 'puede entrenar con lo enviado' : 'no entrena (datos de clientes)', s.imagenes && 'lee fotos', s.pdf && 'lee PDF']
                                    .filter(Boolean)
                                    .join(' · ')}
                            </span>
                        </span>
                        <span
                            className={`rounded-full px-2 py-0.5 text-xs font-medium ${!s.con_clave ? 'bg-gray-100 text-gray-600' : s.pausa_hasta ? 'bg-amber-100 text-amber-800' : 'bg-emerald-100 text-emerald-800'}`}
                        >
                            {!s.con_clave ? 'Sin clave' : s.pausa_hasta ? `En pausa hasta ${hora(s.pausa_hasta)} (${s.motivo})` : 'Disponible'}
                        </span>
                    </li>
                ))}
            </ul>
        </section>
    );
}

/** Interruptor del chat flotante: apagado de entrada; cada persona lo enciende para sí. */
function ChatEncendido() {
    const encendido = usePage().props.clini_chat;
    const [enviando, setEnviando] = useState(false);
    const cambiar = () =>
        router.put(route('panel.clini.chat.mostrar'), { activo: !encendido }, { preserveScroll: true, onStart: () => setEnviando(true), onFinish: () => setEnviando(false) });
    return (
        <section className="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-gray-200 bg-white px-4 py-3">
            <div className="flex min-w-0 items-start gap-3">
                <MessageCircle className="mt-0.5 size-5 shrink-0 text-brand-500" aria-hidden="true" />
                <div className="min-w-0">
                    <h2 className="text-sm font-semibold text-gray-800">Chat flotante</h2>
                    <p className="text-sm text-gray-600">Un botón abajo a la derecha, en todas las páginas, para hablar con Clini. Solo cambia para vos.</p>
                </div>
            </div>
            <button
                type="button"
                role="switch"
                aria-checked={encendido}
                aria-label="Chat flotante"
                onClick={cambiar}
                disabled={enviando}
                className="flex items-center gap-2 text-sm font-medium text-gray-700 disabled:opacity-60"
            >
                <span className={`relative inline-flex h-6 w-11 rounded-full transition-colors ${encendido ? 'bg-brand-500' : 'bg-gray-300'}`}>
                    <span className={`absolute top-0.5 size-5 rounded-full bg-white shadow transition-transform ${encendido ? 'translate-x-5' : 'translate-x-0.5'}`} />
                </span>
                {encendido ? 'Encendido' : 'Apagado'}
            </button>
        </section>
    );
}

export default function Clini({ disponible, demo, cupo, limites, cargas, servicios = null }: Props) {
    if (!disponible || cupo === null || cargas === null) {
        return (
            <AdminLayout title="Clini">
                <p className="rounded-2xl border border-gray-200 bg-white p-6 text-sm text-gray-600">Esta base todavía no tiene a Clini: falta aplicar una actualización.</p>
            </AdminLayout>
        );
    }
    return (
        <AdminLayout title="Clini">
            <AvisoExito />
            <ChatEncendido />
            <Formulario demo={demo} cupo={cupo} limites={limites} />
            {servicios && <ServiciosIa servicios={servicios} />}
            <section className="mb-4 rounded-2xl border border-gray-200 bg-white">
                <h2 className="border-b border-gray-100 px-4 py-3 text-sm font-semibold text-gray-800">Cargas</h2>
                {cargas.data.length === 0 ? (
                    <p className="p-4 text-sm text-gray-500">Todavía no hay cargas.</p>
                ) : (
                    <ul className="divide-y divide-gray-100">
                        {cargas.data.map((c) => (
                            <li key={c.id} className="relative flex flex-wrap items-center justify-between gap-2 px-4 py-3 text-sm hover:bg-gray-50">
                                <span className="min-w-0">
                                    <Link href={route('panel.clini.show', c.id)} className="font-medium text-gray-800 after:absolute after:inset-0">
                                        Carga n.º {c.id}
                                    </Link>
                                    <span className="text-gray-600">
                                        {' '}
                                        · {c.renglones} {c.renglones === 1 ? 'renglón' : 'renglones'} · {c.unidades} unidades
                                    </span>
                                    <span className="block text-xs text-gray-500">
                                        {[c.fecha, c.usuario, c.destino, c.proveedor].filter(Boolean).join(' · ')}
                                    </span>
                                </span>
                                <span className="flex items-center gap-3">
                                    {c.archivo && (
                                        <a
                                            href={route('panel.clini.archivo', c.id)}
                                            target="_blank"
                                            rel="noreferrer"
                                            className="relative z-10 inline-flex items-center gap-1 text-xs font-medium text-brand-600 hover:underline"
                                        >
                                            <FileText className="size-3.5" aria-hidden /> PDF
                                        </a>
                                    )}
                                    <EtiquetaEstado carga={c} />
                                </span>
                            </li>
                        ))}
                    </ul>
                )}
            </section>
            <Paginacion datos={cargas} onPagina={(page) => router.get(route('panel.clini.index'), { page }, { preserveScroll: true })} />
        </AdminLayout>
    );
}

function Formulario({ demo, cupo, limites }: { demo: boolean; cupo: { hoy: number; limite: number }; limites: Props['limites'] }) {
    const [fuente, setFuente] = useState<'texto' | 'archivo'>('texto');
    const f = useForm<{ texto: string; archivo: File | null }>({ texto: '', archivo: null });
    const quedan = Math.max(0, cupo.limite - cupo.hoy);
    const pesado = f.data.archivo !== null && f.data.archivo.size > limites.pdf_mb * 1024 * 1024;
    const listo = fuente === 'texto' ? f.data.texto.trim().length > 2 : f.data.archivo !== null && !pesado;

    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                f.transform((d) => (fuente === 'texto' ? { texto: d.texto, archivo: null } : { texto: '', archivo: d.archivo }));
                f.post(route('panel.clini.store'), { forceFormData: true, preserveScroll: true });
            }}
            className="mb-4 space-y-4 rounded-2xl border border-gray-200 bg-white p-4 md:p-5"
        >
            <div>
                <h2 className="flex items-center gap-2 text-base font-semibold text-gray-800">
                    <Sparkles className="size-5 text-brand-500" aria-hidden /> ¿Qué mercadería llegó?
                </h2>
                <p className="mt-1 text-sm text-gray-600">Clini arma un borrador. Al stock entra recién cuando lo revisás y lo confirmás.</p>
            </div>
            <div role="radiogroup" aria-label="De dónde se lee" className="flex gap-2">
                {(
                    [
                        ['texto', 'Pegar un texto'],
                        ['archivo', 'Subir un PDF'],
                    ] as const
                ).map(([v, t]) => (
                    <label
                        key={v}
                        className={`flex cursor-pointer items-center gap-2 rounded-lg border px-3 py-2 text-sm font-medium ${fuente === v ? 'border-brand-500 text-gray-800 ring-1 ring-brand-500' : 'border-gray-200 text-gray-600'}`}
                    >
                        <input type="radio" name="fuente" checked={fuente === v} onChange={() => setFuente(v)} className="accent-brand-500" />
                        {t}
                    </label>
                ))}
            </div>
            {fuente === 'texto' ? (
                <Campo label="Texto" error={f.errors.texto}>
                    <textarea
                        value={f.data.texto}
                        onChange={(e) => f.setData('texto', e.target.value)}
                        rows={6}
                        maxLength={limites.texto}
                        placeholder="Ej.: 10 módulos Samsung A15 OLED con marco a 12000"
                        className="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-700 shadow-theme-xs focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 focus:outline-none"
                    />
                </Campo>
            ) : (
                <Campo
                    label="PDF"
                    ayuda={`Hasta ${limites.pdf_mb} MB.`}
                    error={pesado ? `El PDF no puede pesar más de ${limites.pdf_mb} MB.` : (f.errors.archivo ?? f.errors.texto)}
                >
                    <input
                        type="file"
                        accept="application/pdf,.pdf"
                        onChange={(e) => f.setData('archivo', e.target.files?.[0] ?? null)}
                        className="block w-full text-sm text-gray-700 file:mr-3 file:rounded-lg file:border file:border-gray-300 file:bg-white file:px-3 file:py-2 file:text-sm file:font-medium"
                    />
                </Campo>
            )}
            <p className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900">
                Lo que pegues o subas sale completo hacia un servicio de IA externo, con todo lo que tenga adentro. No incluyas datos de clientes.
                {demo && ' Estás en una base de prueba, pero leer consume crédito real.'}
            </p>
            <div className="flex flex-wrap items-center justify-between gap-3">
                <p className="text-xs text-gray-500">{quedan === 0 ? 'Ya usaste todas las lecturas de hoy.' : `Te quedan ${quedan} de ${cupo.limite} lecturas hoy.`}</p>
                <button type="submit" disabled={!listo || quedan === 0 || f.processing} className={botonPrimario}>
                    {f.processing ? 'Clini está leyendo…' : 'Leer con Clini'}
                </button>
            </div>
            {f.processing && (
                <p role="status" className={`${botonSecundario} w-full animate-pulse cursor-default`}>
                    Puede tardar hasta un minuto y medio. No cierres esta página.
                </p>
            )}
        </form>
    );
}
