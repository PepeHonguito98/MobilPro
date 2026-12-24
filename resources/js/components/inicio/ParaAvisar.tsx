/**
 * «Para avisar al cliente» (Panel de inicio): órdenes listas para retirar o devolver y presupuestos que esperan la
 * respuesta del cliente, sin la marca «Cliente informado». Cada una con su WhatsApp (con el mensaje de retiro, si
 * corresponde) y el botón para marcarla. Lo arma ClienteInformado::pendientesDeAviso.
 */
import { Link } from '@inertiajs/react';
import { BellRing, MessageCircle } from 'lucide-react';
import { route } from 'ziggy-js';
import { enlaceChat } from '@/components/ordenes/recepcion/ImagenWhatsApp';
import { ClienteInformadoControl } from '@/components/ordenes/Seguimiento';
import type { ClienteInformado } from '@/types/operaciones';

export type OrdenParaAvisar = {
    id: number;
    numero: string;
    cliente: { id: number; nombre: string } | null;
    equipo: string;
    estado_texto: string;
    esperando: string | null;
    whatsapp: string | null;
    mensaje: string | null;
    cliente_informado: ClienteInformado | null;
};

export type BloqueParaAvisar = { retiro: OrdenParaAvisar[]; presupuesto: OrdenParaAvisar[]; cantidad: number };

function Grupo({ titulo, filas, vacio }: { titulo: string; filas: OrdenParaAvisar[]; vacio: string }) {
    return (
        <div className="min-w-0">
            <h4 className="mb-2 text-xs font-semibold tracking-wide text-gray-500 uppercase">
                {titulo} <span className="font-normal">({filas.length})</span>
            </h4>
            {filas.length === 0 ? (
                <p className="text-sm text-gray-500">{vacio}</p>
            ) : (
                <ul className="divide-y divide-gray-100 rounded-xl border border-gray-200">
                    {filas.map((o) => (
                        <li key={o.id} className="space-y-1.5 px-3 py-2.5 text-sm">
                            <div className="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
                                <span className="min-w-0">
                                    <Link href={route('panel.ordenes.show', o.id)} className="font-mono font-semibold text-brand-700 hover:underline">
                                        {o.numero}
                                    </Link>
                                    {o.cliente && (
                                        <Link href={route('panel.clientes.show', o.cliente.id)} className="ml-2 font-medium text-gray-800 hover:underline">
                                            {o.cliente.nombre}
                                        </Link>
                                    )}
                                    <span className="block truncate text-xs text-gray-600">
                                        {o.equipo} · {o.estado_texto}
                                        {o.esperando && ` · ${o.esperando}`}
                                    </span>
                                </span>
                                {o.whatsapp ? (
                                    <a
                                        href={enlaceChat(o.whatsapp, o.mensaje ?? '')}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="inline-flex items-center gap-1 rounded-lg border border-emerald-300 px-2.5 py-1 text-xs font-medium text-emerald-800 hover:bg-emerald-50"
                                    >
                                        <MessageCircle className="size-3.5" aria-hidden /> WhatsApp
                                    </a>
                                ) : (
                                    <span className="text-xs text-gray-500">Sin celular cargado</span>
                                )}
                            </div>
                            <ClienteInformadoControl orden={o} dato={o.cliente_informado} compacto />
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}

export default function ParaAvisar({ bloque }: { bloque: BloqueParaAvisar }) {
    return (
        <section className="mb-4 rounded-2xl border border-amber-200 bg-amber-50/40 p-4 md:p-5" aria-labelledby="para-avisar-titulo">
            <h3 id="para-avisar-titulo" className="mb-3 flex items-center gap-2 text-sm font-semibold text-gray-800">
                <BellRing className="size-4 text-amber-600" aria-hidden /> Para avisar al cliente{' '}
                <span className="font-normal text-gray-500">({bloque.cantidad})</span>
            </h3>
            <div className="grid gap-4 lg:grid-cols-2">
                <Grupo titulo="Listas para retirar" filas={bloque.retiro} vacio="Nada listo sin avisar." />
                <Grupo titulo="Esperan tu respuesta (presupuesto)" filas={bloque.presupuesto} vacio="Ningún presupuesto sin avisar." />
            </div>
            {bloque.cantidad > bloque.retiro.length + bloque.presupuesto.length && (
                <p className="mt-2 text-xs text-gray-500">Se muestran las que esperan hace más tiempo.</p>
            )}
        </section>
    );
}
