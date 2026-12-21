/**
 * Pedidos (/panel/pedidos): encargos de clientes con seña. Primero los abiertos. Pestaña de Historial de ventas.
 */
import { Link, router } from '@inertiajs/react';
import { History, Plus } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import {
    AvisoExito,
    botonPrimario,
    botonSecundario,
    inputClase,
} from '@/components/clientes/ui';
import { Paginacion } from '@/components/finanzas/Comun';
import PestanasVentas from '@/components/ventas/PestanasVentas';
import AdminLayout from '@/layouts/AdminLayout';
import { useAlEscribir } from '@/lib/busqueda';
import { usePuede } from '@/lib/permisos';
import { moneda } from '@/types/clientes';
import type { Paginado } from '@/types/inventario';

type Fila = {
    id: number;
    numero: string;
    fecha: string;
    cliente: string | null;
    items: string;
    total: string | null;
    senia: string;
    estado: string;
    situacion: string;
    venta: string | null;
    usuario: string | null;
    /** Días que lleva abierto (o que llevó hasta cancelarse). */
    dias?: number;
    /** Cancelado: fecha y motivo. */
    cerrado?: string | null;
    motivo?: string | null;
};

/** Filtro «Sin venta»: los pedidos abiertos y los cancelados (los que no se transformaron en venta). */
const SIN_VENTA = 'sin_venta';

type Filtros = { buscar: string; estado: string };

type Props = {
    pedidos: Paginado<Fila>;
    filtros: Filtros;
    estados: Record<string, string>;
    abiertos: number;
};

const SITUACION: Record<string, string> = {
    'Esperando mercadería': 'bg-amber-100 text-amber-800',
    'Listo para retirar': 'bg-green-100 text-green-800',
    Entregado: 'bg-gray-100 text-gray-700',
    Cancelado: 'bg-red-100 text-red-700',
};

export default function Pedidos({
    pedidos,
    filtros,
    estados,
    abiertos,
}: Props) {
    const puede = usePuede();
    const [buscar, setBuscar] = useState(filtros.buscar);
    const aplicar = (cambios: Partial<Filtros> & { page?: number }) => {
        const limpios = Object.fromEntries(
            Object.entries({ ...filtros, page: 1, ...cambios }).filter(
                ([, v]) => v !== '' && v !== null,
            ),
        );
        router.get(route('panel.pedidos.index'), limpios, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };
    useAlEscribir(buscar, () => aplicar({ buscar }));
    const sinVenta = filtros.estado === SIN_VENTA;

    return (
        <AdminLayout title="Pedidos">
            <AvisoExito />
            <PestanasVentas activa="pedidos" pedidosAbiertos={abiertos} />
            <div className="mb-4 flex flex-wrap items-end justify-between gap-3">
                <div className="flex flex-wrap gap-2">
                    <input
                        value={buscar}
                        onChange={(e) => setBuscar(e.target.value)}
                        placeholder="Buscar por número, cliente o artículo"
                        aria-label="Buscar pedidos"
                        className={`${inputClase} w-72`}
                    />
                    <select
                        value={filtros.estado}
                        onChange={(e) => aplicar({ estado: e.target.value })}
                        aria-label="Estado"
                        className={`${inputClase} w-40`}
                    >
                        <option value="">Todos</option>
                        {Object.entries(estados).map(([v, t]) => (
                            <option key={v} value={v}>
                                {t}
                            </option>
                        ))}
                        <option value={SIN_VENTA}>
                            Sin venta (abiertos y cancelados)
                        </option>
                    </select>
                </div>
                <div className="flex flex-wrap gap-2">
                    <button
                        type="button"
                        onClick={() =>
                            aplicar({ estado: sinVenta ? '' : SIN_VENTA })
                        }
                        aria-pressed={sinVenta}
                        className={
                            sinVenta
                                ? `${botonSecundario} border-brand-300 bg-brand-50 text-brand-700`
                                : botonSecundario
                        }
                    >
                        <History className="size-4" aria-hidden /> Sin venta
                    </button>
                    {puede('ventas.crear') && (
                        <Link
                            href={route('panel.ventas.create', {
                                modo: 'pedido',
                            })}
                            className={botonPrimario}
                        >
                            <Plus className="size-4" aria-hidden /> Nuevo pedido
                        </Link>
                    )}
                </div>
            </div>
            {sinVenta && (
                <p className="mb-3 text-sm text-gray-600">
                    Pedidos que no se transformaron en venta: los que siguen
                    abiertos y los cancelados, con los días que llevan (o que
                    llevaron hasta cancelarse).
                </p>
            )}
            <p className="mb-3 text-xs text-gray-500">
                Para crear un pedido: Nueva venta → elegí «Pedido» arriba.
            </p>

            <section className="overflow-hidden rounded-2xl border border-gray-200 bg-white">
                {pedidos.data.length === 0 ? (
                    <p className="p-5 text-sm text-gray-500">No hay pedidos.</p>
                ) : (
                    <ul className="divide-y divide-gray-100">
                        {pedidos.data.map((p) => (
                            <li key={p.id}>
                                <Link
                                    href={route('panel.pedidos.show', p.id)}
                                    className="grid gap-1 px-5 py-3 text-sm hover:bg-gray-50 sm:grid-cols-[8rem_1fr_9rem_9rem] sm:items-center"
                                >
                                    <span className="font-mono font-semibold text-gray-800">
                                        {p.numero}
                                    </span>
                                    <span className="min-w-0">
                                        <span className="font-medium text-gray-800">
                                            {p.cliente}
                                        </span>
                                        <span className="block truncate text-xs text-gray-500">
                                            {p.items} · {p.fecha}
                                        </span>
                                    </span>
                                    <span className="text-xs text-gray-600 tabular-nums sm:text-right">
                                        {p.total === null
                                            ? 'A definir'
                                            : moneda(p.total)}
                                        <span className="block">
                                            Seña {moneda(p.senia)}
                                        </span>
                                    </span>
                                    <span className="sm:text-right">
                                        <span
                                            className={`rounded-full px-2.5 py-0.5 text-xs font-semibold ${SITUACION[p.situacion] ?? 'bg-gray-100 text-gray-700'}`}
                                        >
                                            {p.situacion}
                                        </span>
                                        {p.venta && (
                                            <span className="block text-xs text-gray-500">
                                                {p.venta}
                                            </span>
                                        )}
                                        {sinVenta && p.dias !== undefined && (
                                            <span className="block text-xs text-gray-500">
                                                {p.estado === 'cancelado'
                                                    ? `Duró ${p.dias === 1 ? '1 día' : `${p.dias} días`}`
                                                    : `Hace ${p.dias === 1 ? '1 día' : `${p.dias} días`}`}
                                            </span>
                                        )}
                                        {sinVenta && p.cerrado && (
                                            <span className="block text-xs text-gray-500">
                                                Cancelado el {p.cerrado}
                                                {p.motivo
                                                    ? `: ${p.motivo}`
                                                    : ''}
                                            </span>
                                        )}
                                    </span>
                                </Link>
                            </li>
                        ))}
                    </ul>
                )}
            </section>
            <div className="mt-4">
                <Paginacion
                    datos={pedidos}
                    onPagina={(page) => aplicar({ page })}
                />
            </div>
        </AdminLayout>
    );
}
