/**
 * Notificaciones (/panel/notificaciones, tarea 23): historial paginado.
 * Lo renderiza NotificacionController::index(). El programador puede ver también las de todos.
 */
import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { botonSecundario } from '@/components/clientes/ui';
import Paginacion from '@/components/ui/Paginacion';
import AdminLayout from '@/layouts/AdminLayout';
import { marcarLeida, marcarTodasLeidas } from '@/lib/notificaciones';
import { usePuede } from '@/lib/permisos';
import type { Paginado } from '@/types/inventario';
import { destinoNotificacion } from '@/types/notificaciones';
import type { Notificacion } from '@/types/notificaciones';

type Alcance = 'mias' | 'todas';

type Props = {
    notificaciones: Paginado<Notificacion>;
    sin_leer: number;
    alcance: Alcance;
    ve_todas: boolean;
};

export default function Index({ notificaciones, sin_leer, alcance, ve_todas }: Props) {
    const puedeCompras = usePuede()('compras.registrar');
    const [ocupado, setOcupado] = useState(false);
    const [error, setError] = useState(false);

    const ir = (params: { alcance: Alcance; page?: number }) =>
        router.get(route('panel.notificaciones.index'), params, { preserveState: true, preserveScroll: true, replace: true });

    const marcar = async (accion: Promise<boolean>) => {
        setOcupado(true);
        const ok = await accion;
        setError(!ok);
        setOcupado(false);
        router.reload();
    };

    return (
        <AdminLayout title="Notificaciones">
            <div id="listado-notificaciones" className="scroll-mt-20 rounded-2xl border border-gray-200 bg-white">
                <div className="flex flex-wrap items-center justify-between gap-3 border-b border-gray-200 px-4 py-4 sm:px-6">
                    <div className="flex items-center gap-2">
                        {ve_todas &&
                            (['mias', 'todas'] as const).map((a) => (
                                <button
                                    key={a}
                                    type="button"
                                    aria-pressed={alcance === a}
                                    onClick={() => ir({ alcance: a })}
                                    className={`h-9 rounded-lg px-3 text-sm font-medium ${alcance === a ? 'bg-brand-500 text-white' : 'border border-gray-300 text-gray-700 hover:bg-gray-50'}`}
                                >
                                    {a === 'mias' ? 'Mías' : 'De todos'}
                                </button>
                            ))}
                        <span className="text-sm text-gray-500">{sin_leer === 0 ? 'Sin pendientes' : `${sin_leer} sin leer`}</span>
                    </div>
                    <button
                        type="button"
                        className={botonSecundario}
                        disabled={ocupado || sin_leer === 0}
                        onClick={() => void marcar(marcarTodasLeidas())}
                    >
                        Marcar todas como leídas
                    </button>
                </div>

                {error && (
                    <p role="alert" className="border-b border-gray-100 px-4 py-3 text-sm text-red-600 sm:px-6">
                        No se pudo marcar como leída. Probá de nuevo.
                    </p>
                )}

                <ul className="divide-y divide-gray-100">
                    {notificaciones.data.map((n) => (
                        <li key={n.id} className={`flex items-center gap-3 px-4 py-3 sm:px-6 ${n.leida ? '' : 'bg-brand-50'}`}>
                            <Link
                                href={destinoNotificacion(n, puedeCompras)}
                                onClick={() => {
                                    // Abrir la de otra persona no se la da por leída.
                                    if (n.propia && !n.leida) void marcarLeida(n.id);
                                }}
                                className="group min-w-0 flex-1 text-sm"
                            >
                                <span className={`group-hover:text-brand-600 block text-gray-800 ${n.leida ? '' : 'font-semibold'}`}>
                                    {n.numero} {n.texto}
                                </span>
                                <span className="block truncate text-gray-600">{[n.cliente, n.equipo].filter(Boolean).join(' · ')}</span>
                                <span className="block text-xs text-gray-500">
                                    {n.fecha}
                                    {n.destinatario && ` · Para ${n.destinatario}`}
                                </span>
                            </Link>
                            {n.leida ? (
                                <span className="shrink-0 text-xs text-gray-500">Leída</span>
                            ) : (
                                <button
                                    type="button"
                                    disabled={ocupado}
                                    onClick={() => void marcar(marcarLeida(n.id))}
                                    className="text-brand-600 shrink-0 text-xs font-medium hover:underline disabled:opacity-50"
                                >
                                    Marcar como leída
                                </button>
                            )}
                        </li>
                    ))}
                    {notificaciones.data.length === 0 && (
                        <li className="px-4 py-10 text-center text-sm text-gray-500">No hay notificaciones.</li>
                    )}
                </ul>

                <Paginacion
                    pagina={notificaciones}
                    onIr={(page) => ir({ alcance, page })}
                    nombre={['notificación', 'notificaciones']}
                    ancla="listado-notificaciones"
                />
            </div>
        </AdminLayout>
    );
}
