/**
 * Órdenes pactadas (/panel/pactadas) — etapa 18.
 *
 * Lo acordado con cada cliente (fecha pactada, prioridad, posición, responsable) con un
 * semáforo (en término, vence pronto, vencida, cumplida) y las solicitudes de cambio:
 * quien pacta las resuelve; técnico y asistente ven las suyas. Sin importes.
 */
import { Link, router } from '@inertiajs/react';
import { FlaskConical } from 'lucide-react';
import { route } from 'ziggy-js';
import { AvisoExito } from '@/components/clientes/ui';
import { BotonEstrella, ListaEstrellas } from '@/components/ordenes/Estrellas';
import { ListaSolicitudes } from '@/components/ordenes/PactoOrden';
import AdminLayout from '@/layouts/AdminLayout';
import type { EstadoPacto, OpcionesPacto, Solicitud } from '@/types/pactos';
import { ESTADO_PACTO } from '@/types/pactos';
import type { TarjetaOrden } from '@/types/tablero';

type Fila = TarjetaOrden & { responsable: string | null; observaciones: string | null };
type Props = { vista: string; vistas: Record<string, string>; ordenes: Fila[]; solicitudes: Solicitud[]; opciones: OpcionesPacto; demo: boolean };

export default function Index({ vista, vistas, ordenes, solicitudes, opciones, demo }: Props) {
    const pendientes = solicitudes.filter((s) => s.estado === 'pendiente' || s.estado === 'aclaracion');
    return (
        <AdminLayout title="Órdenes pactadas">
            <AvisoExito />
            {demo && (
                <p className="mb-3 flex items-center gap-2 rounded-xl border border-amber-200 bg-amber-50 px-4 py-2 text-sm text-amber-900" role="note">
                    <FlaskConical className="size-4" aria-hidden /> Estás viendo la base de demostración.
                </p>
            )}
            <nav className="mb-4 flex gap-1 overflow-x-auto rounded-xl bg-gray-100 p-1" aria-label="Vistas">
                {Object.entries(vistas).map(([v, t]) => (
                    <button
                        key={v}
                        type="button"
                        onClick={() => router.get(route('panel.pactadas'), { vista: v }, { preserveScroll: true, replace: true })}
                        aria-current={vista === v ? 'page' : undefined}
                        className={`rounded-lg px-3 py-1.5 text-sm font-medium whitespace-nowrap ${vista === v ? 'bg-white text-gray-800 shadow-theme-xs' : 'text-gray-600 hover:text-gray-800'}`}
                    >
                        {t}
                    </button>
                ))}
            </nav>

            <div className="grid gap-4 xl:grid-cols-[1fr_24rem]">
                <section className="rounded-2xl border border-gray-200 bg-white">
                    {ordenes.length === 0 ? (
                        <p className="px-4 py-8 text-center text-sm text-gray-500">No hay órdenes en esta vista.</p>
                    ) : (
                        <ul className="divide-y divide-gray-100">
                            {ordenes.map((o) => {
                                const e = ESTADO_PACTO[(o.estado_pacto ?? 'sin_pactar') as EstadoPacto];
                                return (
                                    <li key={o.id} className="group relative grid gap-1 px-4 py-3 hover:bg-gray-50 sm:grid-cols-[6rem_1fr_auto] sm:items-center sm:gap-4">
                                        <div className="flex items-center gap-2 sm:block">
                                            <Link href={route('panel.ordenes.show', o.id) + '#pacto'} className="font-mono text-sm font-semibold text-gray-800 group-hover:text-brand-600 group-hover:underline after:absolute after:inset-0">
                                                {o.numero}
                                            </Link>
                                            {o.posicion !== null && <span className="block text-xs text-gray-500">Posición {o.posicion}</span>}
                                        </div>
                                        <div className="min-w-0">
                                            <p className="truncate text-sm font-medium text-gray-800">{o.equipo}</p>
                                            <p className="truncate text-xs text-gray-600">
                                                {o.estado_texto} · {o.tecnico?.nombre ?? 'Sin técnico'}
                                                {o.responsable && ` · Responsable: ${o.responsable}`}
                                            </p>
                                            {o.observaciones && <p className="truncate text-xs text-gray-500">{o.observaciones}</p>}
                                            {o.estrellas && o.estrellas.length > 0 && <ListaEstrellas estrellas={o.estrellas} />}
                                        </div>
                                        <div className="relative z-10 flex flex-wrap items-center gap-2 sm:justify-end">
                                            {o.estrellas && <BotonEstrella ordenId={o.id} numero={o.numero} estrellas={o.estrellas} compacto />}
                                            {o.prioridad !== 'normal' && (
                                                <span className="rounded-full bg-gray-100 px-2 py-0.5 text-[11px] font-medium text-gray-700">{opciones.prioridades[o.prioridad]}</span>
                                            )}
                                            <span className="text-sm text-gray-700 tabular-nums" title={o.fecha_compromiso_origen === 'estimada' ? 'Entrega estimada acordada al recibir' : 'Fecha pactada'}>
                                                {o.fecha_compromiso ?? o.fecha_pactada ?? '—'}
                                                {o.fecha_compromiso_origen === 'estimada' && <span className="ml-1 text-xs text-gray-500">(entrega estimada)</span>}
                                            </span>
                                            <span className={`rounded-full px-2 py-0.5 text-[11px] font-medium ${e.clase}`}>{e.texto}</span>
                                        </div>
                                    </li>
                                );
                            })}
                        </ul>
                    )}
                </section>
                <aside className="rounded-2xl border border-gray-200 bg-white p-4">
                    <h2 className="mb-2 text-sm font-semibold text-gray-800">
                        Solicitudes de cambio {pendientes.length > 0 && <span className="text-amber-700">({pendientes.length} sin resolver)</span>}
                    </h2>
                    {solicitudes.length === 0 ? <p className="text-sm text-gray-500">No hay solicitudes.</p> : <ListaSolicitudes solicitudes={solicitudes} conOrden />}
                </aside>
            </div>
        </AdminLayout>
    );
}
