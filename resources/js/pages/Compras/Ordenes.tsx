/**
 * Historial de órdenes de compra (/panel/compras/ordenes): las listas de compras que se tomaron, con su estado, quién
 * salió a comprar, cómo se pagó y cuánto se compró. Filtros por estado, fechas y número.
 */
import { Link, router } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { botonSecundario, inputClase } from '@/components/clientes/ui';
import { Paginacion } from '@/components/finanzas/Comun';
import AdminLayout from '@/layouts/AdminLayout';
import { useAlEscribir } from '@/lib/busqueda';
import { moneda } from '@/types/clientes';
import type { Paginado } from '@/types/inventario';

type Fila = {
    id: number;
    numero: string;
    estado: 'en_curso' | 'cerrada' | 'anulada';
    estado_texto: string;
    tomada: string;
    tiene: string | null;
    medio: 'efectivo' | 'transferencia' | null;
    cerrada: string | null;
    renglones: number;
    comprados: number;
    /** Total comprado (null si no ve precios o no está cerrada). */
    total: string | null;
};

type Filtros = { estado: string; desde: string; hasta: string; buscar: string };

type Props = { ordenes: Paginado<Fila>; filtros: Filtros; estados: Record<string, string> };

const ESTADO: Record<string, string> = {
    en_curso: 'bg-amber-100 text-amber-800',
    cerrada: 'bg-green-100 text-green-800',
    anulada: 'bg-gray-100 text-gray-600',
};

const MEDIO: Record<string, string> = { efectivo: 'Efectivo', transferencia: 'Transferencia' };

export default function Ordenes({ ordenes, filtros, estados }: Props) {
    const [buscar, setBuscar] = useState(filtros.buscar);
    const aplicar = (cambios: Partial<Filtros> & { page?: number }) => {
        const limpios = Object.fromEntries(Object.entries({ ...filtros, page: 1, ...cambios }).filter(([, v]) => v !== '' && v !== null));
        router.get(route('panel.compras.ordenes.index'), limpios, { preserveState: true, preserveScroll: true, replace: true });
    };
    useAlEscribir(buscar, () => aplicar({ buscar }));

    return (
        <AdminLayout title="Historial de compras">
            <div className="mx-auto max-w-5xl space-y-4">
                <section className="space-y-3 rounded-2xl border border-gray-200 bg-white p-5">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <h1 className="text-lg font-semibold text-gray-800">Historial de órdenes de compra</h1>
                        <Link href={route('panel.compras.create')} className={botonSecundario}>
                            <ArrowLeft className="size-4" aria-hidden="true" />
                            Lista de compras
                        </Link>
                    </div>
                    <p className="text-sm text-gray-600">
                        Cada vez que se toma la lista nace una orden de compra (OC). Tocá una para ver qué se compró.
                    </p>
                    <div className="grid gap-2 sm:grid-cols-[1fr_11rem_10rem_10rem]">
                        <input
                            value={buscar}
                            onChange={(e) => setBuscar(e.target.value)}
                            placeholder="Buscar por número (OC-…)"
                            aria-label="Buscar por número"
                            className={inputClase}
                        />
                        <select
                            value={filtros.estado}
                            onChange={(e) => aplicar({ estado: e.target.value })}
                            aria-label="Estado"
                            className={inputClase}
                        >
                            <option value="">Todos los estados</option>
                            {Object.entries(estados).map(([v, t]) => (
                                <option key={v} value={v}>
                                    {t}
                                </option>
                            ))}
                        </select>
                        <input
                            type="date"
                            value={filtros.desde}
                            onChange={(e) => aplicar({ desde: e.target.value })}
                            aria-label="Desde"
                            className={inputClase}
                        />
                        <input
                            type="date"
                            value={filtros.hasta}
                            onChange={(e) => aplicar({ hasta: e.target.value })}
                            aria-label="Hasta"
                            className={inputClase}
                        />
                    </div>
                </section>

                <section className="overflow-hidden rounded-2xl border border-gray-200 bg-white">
                    {ordenes.data.length === 0 ? (
                        <p className="p-5 text-sm text-gray-500">No hay órdenes de compra con estos filtros.</p>
                    ) : (
                        <ul className="divide-y divide-gray-100">
                            {ordenes.data.map((o) => (
                                <li key={o.id}>
                                    <Link
                                        href={route('panel.compras.ordenes.show', o.id)}
                                        className="grid gap-1 px-5 py-3 text-sm hover:bg-gray-50 sm:grid-cols-[8rem_1fr_9rem_9rem] sm:items-center"
                                    >
                                        <span className="font-mono font-semibold text-gray-800">{o.numero}</span>
                                        <span className="min-w-0">
                                            <span className="font-medium text-gray-800">{o.tiene ?? '—'}</span>
                                            <span className="block text-xs text-gray-500">
                                                Tomada el {o.tomada}
                                                {o.medio ? ` · ${MEDIO[o.medio] ?? o.medio}` : ''}
                                                {o.cerrada ? ` · cerrada el ${o.cerrada}` : ''}
                                            </span>
                                        </span>
                                        <span className="text-xs text-gray-600 tabular-nums sm:text-right">
                                            {o.estado === 'cerrada'
                                                ? `${o.comprados} de ${o.renglones} comprados`
                                                : `${o.renglones} ${o.renglones === 1 ? 'renglón' : 'renglones'}`}
                                            {o.total !== null && <span className="block font-medium text-gray-800">{moneda(o.total)}</span>}
                                        </span>
                                        <span className="sm:text-right">
                                            <span
                                                className={`rounded-full px-2.5 py-0.5 text-xs font-semibold ${ESTADO[o.estado] ?? 'bg-gray-100 text-gray-700'}`}
                                            >
                                                {o.estado_texto}
                                            </span>
                                        </span>
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
                <Paginacion datos={ordenes} onPagina={(page) => aplicar({ page })} />
            </div>
        </AdminLayout>
    );
}
