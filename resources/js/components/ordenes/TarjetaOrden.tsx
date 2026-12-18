/**
 * Nota adhesiva de una orden (etapa 17B): número, equipo, falla, tipo de trabajo, ingreso y
 * antigüedad, técnico, estado y prioridad. Nunca muestra importes. El color del borde
 * izquierdo indica la prioridad (rojo urgente, naranja alta); la etiqueta lo repite en texto.
 * Tomar y liberar los controla el servidor (Tecnicos::tomar/liberar).
 */
import { Link, router } from '@inertiajs/react';
import { AlertTriangle, Clock, Hand, PackageCheck, User } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { botonPrimario } from '@/components/clientes/ui';
import RelojOrden from '@/components/ordenes/RelojOrden';
import { BotonEstrella, ListaEstrellas } from '@/components/ordenes/Estrellas';
import { AvisoPausa, BotonLiberar, ClienteInformadoControl } from '@/components/ordenes/Seguimiento';
import { usePuede } from '@/lib/permisos';
import type { TarjetaOrden as Tarjeta } from '@/types/tablero';

const PRIORIDAD: Record<Tarjeta['prioridad'], { texto: string; borde: string; etiqueta: string }> = {
    urgente: { texto: 'Urgente', borde: 'border-l-red-500', etiqueta: 'bg-red-100 text-red-800' },
    alta: { texto: 'Alta', borde: 'border-l-orange-400', etiqueta: 'bg-orange-100 text-orange-800' },
    normal: { texto: 'Normal', borde: 'border-l-gray-200', etiqueta: 'bg-gray-100 text-gray-700' },
    baja: { texto: 'Baja', borde: 'border-l-gray-200', etiqueta: 'bg-gray-50 text-gray-500' },
};

/** Fondo tipo nota adhesiva según la columna (suave, con contraste suficiente para el texto). */
export const FONDO_COLUMNA: Record<Tarjeta['columna'], string> = {
    pendientes: 'bg-amber-50',
    cotizadas: 'bg-sky-50',
    espera: 'bg-violet-50',
    reparacion: 'bg-emerald-50',
    listas: 'bg-lime-50',
};

/** P01 v3: situación de pago de una entregada (texto, sin importes). */
const PAGO: Record<NonNullable<Tarjeta['pago']>, { texto: string; clase: string }> = {
    pagada: { texto: 'Pagada', clase: 'bg-emerald-600 text-white' },
    parcial: { texto: 'Pago parcial', clase: 'bg-amber-400 text-amber-950' },
    deuda: { texto: 'Con deuda', clase: 'bg-red-600 text-white' },
};

/** P01: urgencia según la fecha prometida al cliente (texto, no solo color). */
const URGENCIA: Record<NonNullable<Tarjeta['urgencia']>, { texto: string; clase: string } | null> = {
    vencida: { texto: 'Vencida', clase: 'bg-red-600 text-white' },
    proxima: { texto: 'Vence pronto', clase: 'bg-amber-200 text-amber-950' },
    sin_fecha: { texto: 'Sin fecha prometida', clase: 'bg-gray-200 text-gray-700' },
    en_termino: null,
};

export function Urgencia({ urgencia }: { urgencia: NonNullable<Tarjeta['urgencia']> }) {
    const u = URGENCIA[urgencia];
    if (!u) return null;
    return (
        <span className={`inline-flex items-center gap-0.5 rounded px-1.5 py-0.5 text-[11px] font-semibold ${u.clase}`}>
            {urgencia === 'vencida' && <AlertTriangle className="size-3" aria-hidden />}
            {u.texto}
        </span>
    );
}

export function textoDias(dias: number): string {
    return dias <= 0 ? 'Hoy' : dias === 1 ? 'Hace 1 día' : `Hace ${dias} días`;
}

export default function TarjetaOrden({ t, puedeTomar = false }: { t: Tarjeta; puedeTomar?: boolean }) {
    const p = PRIORIDAD[t.prioridad] ?? PRIORIDAD.normal;
    const [tomando, setTomando] = useState(false);
    const puede = usePuede();
    // P01d: lista para retirar → «Registrar entrega» directo desde la tarjeta (abre el formulario en la ficha).
    const entregable = puede('ordenes.entregar') && ['listo_para_retirar', 'sin_reparacion'].includes(t.estado);
    // P01 v3: lista para retirar → verde claro; entregada → gris (con «Sin reparación» y pago en color).
    const lista = t.estado === 'listo_para_retirar';
    const entregada = t.estado === 'entregado';
    const fondo = lista
        ? 'border-emerald-400 bg-emerald-100'
        : entregada
          ? 'border-gray-400 bg-gray-200'
          : `border-gray-200 ${FONDO_COLUMNA[t.columna] ?? 'bg-white'}`;
    const pago = t.pago ? PAGO[t.pago] : null;

    return (
        <article
            className={`group relative isolate rounded-lg border border-l-4 hover:shadow-theme-sm [&_button]:relative [&_button]:z-10 ${fondo} ${p.borde} p-3 shadow-theme-xs ${t.urgencia === 'vencida' && t.sector !== 'entregados' ? 'ring-2 ring-red-300' : ''}`}
        >
            <header className="flex items-start justify-between gap-2">
                {/* El enlace cubre todo el recuadro; los botones de adentro quedan por encima. */}
                <Link
                    href={route('panel.ordenes.show', t.id)}
                    className="font-mono text-sm font-semibold text-gray-800 group-hover:text-brand-600 group-hover:underline after:absolute after:inset-0 after:rounded-lg"
                >
                    {t.numero}
                </Link>
                <span className="flex items-center gap-1">
                    {t.prioridad !== 'normal' && <span className={`rounded-full px-2 py-0.5 text-[11px] font-medium ${p.etiqueta}`}>{p.texto}</span>}
                    {t.estrellas && t.sector !== 'entregados' && <BotonEstrella ordenId={t.id} numero={t.numero} estrellas={t.estrellas} compacto />}
                </span>
            </header>
            {t.estrellas && t.estrellas.length > 0 && (
                <div className="mt-1">
                    <ListaEstrellas estrellas={t.estrellas} />
                </div>
            )}
            {/* P01: qué es la orden para el taller (autorizada o no, espera, lista…) y su urgencia. */}
            {(t.etiqueta || lista || entregada) && (
                <p className="mt-1 flex flex-wrap items-center gap-1.5 text-xs">
                    <span
                        className={`rounded px-1.5 py-0.5 font-semibold ${entregada ? 'bg-gray-700 font-extrabold tracking-wide text-white' : lista ? 'bg-emerald-600 font-extrabold tracking-wide text-white' : t.autorizada ? 'bg-emerald-100 text-emerald-900' : 'bg-white/80 text-gray-800 ring-1 ring-gray-200'}`}
                    >
                        {/* P01 v2: una entregada no se confunde con «Lista para retirar». */}
                        {entregada ? 'ENTREGADA' : lista ? 'LISTA PARA RETIRAR' : t.etiqueta}
                    </span>
                    {entregada && t.sin_reparacion && (
                        <span className="rounded bg-violet-600 px-1.5 py-0.5 font-bold text-white">Sin reparación</span>
                    )}
                    {entregada && pago && <span className={`rounded px-1.5 py-0.5 font-bold ${pago.clase}`}>{pago.texto}</span>}
                    {t.urgencia && t.sector !== 'entregados' && <Urgencia urgencia={t.urgencia} />}
                </p>
            )}
            <p className="mt-1 text-sm font-medium text-gray-800">{t.equipo}</p>
            <p className="mt-0.5 line-clamp-2 text-xs text-gray-600">{t.falla}</p>
            {t.pausa && (
                <div className="mt-1.5">
                    <AvisoPausa pausa={t.pausa} />
                </div>
            )}
            {t.material && (
                <p className="mt-1 rounded bg-white/80 px-1.5 py-0.5 text-xs text-gray-800 ring-1 ring-amber-200">
                    <span className="font-semibold">Falta:</span> {t.material}
                </p>
            )}
            {t.entregada_a_las && (
                <p className="mt-1 text-xs text-gray-700">
                    Entregada a las <strong>{t.entregada_a_las}</strong>
                    {t.entregada_por && ` por ${t.entregada_por}`}
                </p>
            )}
            {t.tipos_trabajo.length > 0 && (
                <ul className="mt-1.5 flex flex-wrap gap-1">
                    {t.tipos_trabajo.map((tipo) => (
                        <li key={tipo} className="rounded bg-white/70 px-1.5 py-0.5 text-[11px] text-gray-700 ring-1 ring-gray-200">
                            {tipo}
                        </li>
                    ))}
                </ul>
            )}
            <dl className="mt-2 space-y-0.5 text-[11px] text-gray-600">
                <div className="flex items-center gap-1">
                    <Clock className="size-3" aria-hidden />
                    <dt className="sr-only">Ingreso</dt>
                    <dd>
                        {t.fecha_ingreso} · <strong className={t.dias >= 7 ? 'text-orange-700' : 'text-gray-700'}>{textoDias(t.dias)}</strong>
                    </dd>
                </div>
                <div className="flex items-center gap-1">
                    <User className="size-3" aria-hidden />
                    <dt className="sr-only">Técnico</dt>
                    <dd>
                        {t.tecnico ? (
                            <span>
                                Técnico: <strong className="text-gray-800">{t.tecnico.nombre}</strong>
                            </span>
                        ) : (
                            <span className="text-gray-500 italic">Sin técnico</span>
                        )}
                    </dd>
                </div>
                {/* Etapa 22: responsable o supervisor, cuando es otra persona que el técnico. */}
                {t.responsable && t.responsable.id !== t.tecnico?.id && (
                    <div className="flex items-center gap-1">
                        <dt className="text-gray-500">Supervisa:</dt>
                        <dd className="font-medium text-gray-800">{t.responsable.nombre}</dd>
                    </div>
                )}
                {t.reloj?.automatico && t.reloj.toma && (
                    <div>
                        <dt className="sr-only">Tiempo</dt>
                        <dd>
                            <RelojOrden reloj={t.reloj} compacto />
                        </dd>
                    </div>
                )}
                <div className="flex items-center gap-1">
                    <dt className="sr-only">Estado</dt>
                    {/* P01d: sin repetir el estado si la etiqueta de arriba ya lo dice. */}
                    {t.etiqueta?.toLowerCase() !== t.estado_texto.toLowerCase() && <dd className="font-medium text-gray-700">{t.estado_texto}</dd>}
                    {(t.fecha_compromiso ?? t.fecha_pactada) && (
                        <dd
                            className={`ml-1 rounded px-1 ${t.estado_pacto === 'vencida' ? 'bg-red-100 text-red-800' : t.estado_pacto === 'proxima' ? 'bg-amber-100 text-amber-900' : 'text-gray-600'}`}
                        >
                            {t.fecha_compromiso_origen === 'estimada' ? 'Entrega' : 'Pactada'} {t.fecha_compromiso ?? t.fecha_pactada}
                            {t.estado_pacto === 'vencida' ? ' (vencida)' : ''}
                        </dd>
                    )}
                    {t.atrasada && (
                        <dd className="ml-1 inline-flex items-center gap-0.5 text-red-700">
                            <AlertTriangle className="size-3" aria-hidden /> Atrasada
                        </dd>
                    )}
                </div>
            </dl>
            {t.motivos && t.motivos.length > 0 && (
                <ul className="mt-2 space-y-0.5 rounded bg-amber-50 px-2 py-1 text-xs text-amber-900">
                    {t.motivos.map((m) => (
                        <li key={m}>{m}</li>
                    ))}
                </ul>
            )}
            {((puedeTomar && t.disponible) || t.puede_liberar) && (
                <div className="mt-2 flex gap-2">
                    {puedeTomar && t.disponible && (
                        <button
                            type="button"
                            disabled={tomando}
                            onClick={() =>
                                router.post(
                                    route('panel.ordenes.tomar', t.id),
                                    {},
                                    { preserveScroll: true, onStart: () => setTomando(true), onFinish: () => setTomando(false) },
                                )
                            }
                            className={`${botonPrimario} px-3 py-1 text-xs`}
                        >
                            <Hand className="size-3.5" aria-hidden /> {tomando ? 'Tomando…' : 'Tomar orden'}
                        </button>
                    )}
                    {t.puede_liberar && <BotonLiberar orden={t} compacto />}
                </div>
            )}
            {t.cliente_informado && (
                <div className="mt-2">
                    <ClienteInformadoControl orden={t} dato={t.cliente_informado} compacto />
                </div>
            )}
            {entregable && (
                <Link
                    href={`${route('panel.ordenes.show', t.id)}#entregar`}
                    className="relative z-10 mt-2 inline-flex h-10 w-full items-center justify-center gap-1.5 rounded-lg bg-emerald-600 px-3 text-sm font-bold text-white hover:bg-emerald-700"
                >
                    <PackageCheck className="size-4" aria-hidden /> REGISTRAR ENTREGA
                </Link>
            )}
        </article>
    );
}
