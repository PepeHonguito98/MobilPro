/**
 * Ventas (/panel/ventas): indicadores del día, más vendidos (30 días) y listado con
 * búsqueda (número, cliente o producto) y filtros. Laravel calcula y pagina.
 */
import { Link, router } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { AvisoExito, botonPrimario, inputClase } from '@/components/clientes/ui';
import Filtros, { contarFiltros } from '@/components/ui/Filtros';
import PestanasVentas from '@/components/ventas/PestanasVentas';
import AdminLayout from '@/layouts/AdminLayout';
import { useAlEscribir } from '@/lib/busqueda';
import { usePuede } from '@/lib/permisos';
import { moneda } from '@/types/clientes';
import type { Paginado } from '@/types/inventario';
import { CLASE_VENTA, centavos } from '@/types/operaciones';
import type { VentaFila } from '@/types/operaciones';

type Filtros = { buscar: string; estado: string; desde: string; hasta: string; vendedor: string | number };

type Props = {
    ventas: Paginado<VentaFila>;
    filtros: Filtros;
    estados: Record<string, string>;
    vendedores: { id: number; name: string }[];
    indicadores: { total_hoy: string; devuelto_hoy: string; operaciones_hoy: number; pendientes: number; anuladas_30: number | null };
    mas_vendidos: { descripcion: string; tipo: string; unidades: number }[];
    /** Caja, etapa D: false = solo las ventas de hoy y las de pago pendiente. */
    historial_completo?: boolean;
    /** Pedidos abiertos (null = base sin pedidos: no se muestran las pestañas). */
    pedidos_abiertos?: number | null;
};

export default function Index({ ventas, filtros, estados, vendedores, indicadores, mas_vendidos, historial_completo = true, pedidos_abiertos = null }: Props) {
    const puede = usePuede();
    const [buscar, setBuscar] = useState(filtros.buscar);

    const aplicar = (cambios: Partial<Filtros> & { page?: number }) => {
        const params = { ...filtros, page: 1, ...cambios };
        const limpios = Object.fromEntries(Object.entries(params).filter(([, v]) => v !== '' && v !== null));
        router.get(route('panel.ventas.index'), limpios, { preserveState: true, preserveScroll: true, replace: true });
    };

    useAlEscribir(buscar, () => aplicar({ buscar }));

    return (
        <AdminLayout title="Ventas">
            <AvisoExito />
            {pedidos_abiertos !== null && <PestanasVentas activa="ventas" pedidosAbiertos={pedidos_abiertos} />}

            <div className="mb-6 grid grid-cols-2 gap-3 lg:grid-cols-4">
                <Indicador
                    label="Vendido hoy"
                    valor={moneda(indicadores.total_hoy)}
                    detalle={centavos(indicadores.devuelto_hoy) > 0 ? `Devoluciones hoy: ${moneda(indicadores.devuelto_hoy)}` : undefined}
                />
                <Indicador label="Operaciones hoy" valor={String(indicadores.operaciones_hoy)} />
                <button type="button" onClick={() => aplicar({ estado: 'pendiente' })} className="text-left">
                    <Indicador label="Con pago pendiente" valor={String(indicadores.pendientes)} />
                </button>
                {indicadores.anuladas_30 !== null && (
                    <button type="button" onClick={() => aplicar({ estado: 'anulada' })} className="text-left">
                        <Indicador label="Anuladas (30 días)" valor={String(indicadores.anuladas_30)} />
                    </button>
                )}
            </div>

            {!historial_completo && (
                <p className="mb-4 rounded-xl border border-sky-200 bg-sky-50 px-4 py-2.5 text-sm text-sky-900">
                    Ves las ventas de hoy y las que tienen pago pendiente. El historial completo es de los socios.
                </p>
            )}

            {mas_vendidos.length > 0 && (
                <section className="mb-6 rounded-2xl border border-gray-200 bg-white p-5">
                    <h3 className="mb-2 text-sm font-semibold text-gray-800">Más vendidos (últimos 30 días)</h3>
                    <ol className="space-y-1 text-sm">
                        {mas_vendidos.map((m, i) => (
                            <li key={i} className="flex justify-between gap-2">
                                <span>
                                    {i + 1}. {m.descripcion}{' '}
                                    <span className="text-xs text-gray-500">({m.tipo === 'equipo' ? 'equipo' : 'inventario'})</span>
                                </span>
                                <span className="font-medium">{m.unidades} u.</span>
                            </li>
                        ))}
                    </ol>
                </section>
            )}

            <div className="rounded-2xl border border-gray-200 bg-white">
                <div className="flex flex-col gap-4 border-b border-gray-200 p-5 md:p-6">
                    <div className="flex items-start justify-between gap-3">
                        <div>
                            <h2 className="text-lg font-semibold text-gray-800">Ventas</h2>
                            <p className="text-sm text-gray-500">
                                {ventas.total} {ventas.total === 1 ? 'venta' : 'ventas'}
                            </p>
                        </div>
                        {puede('ventas.crear') && (
                            <Link href={route('panel.ventas.create')} className={`${botonPrimario} shrink-0`}>
                                <Plus className="size-4" aria-hidden="true" />
                                Nueva venta
                            </Link>
                        )}
                    </div>
                    <Filtros
                        activos={contarFiltros(filtros, ['buscar'])}
                        onLimpiar={() => aplicar({ estado: '', vendedor: '', desde: '', hasta: '' })}
                        buscador={
                            <input
                                type="search"
                                value={buscar}
                                onChange={(e) => setBuscar(e.target.value)}
                                placeholder="Buscar por número, cliente o producto…"
                                aria-label="Buscar venta"
                                className={inputClase}
                            />
                        }
                    >
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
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
                            <select
                                value={String(filtros.vendedor)}
                                onChange={(e) => aplicar({ vendedor: e.target.value })}
                                aria-label="Vendedor"
                                className={inputClase}
                            >
                                <option value="">Todos los vendedores</option>
                                {vendedores.map((v) => (
                                    <option key={v.id} value={String(v.id)}>
                                        {v.name}
                                    </option>
                                ))}
                            </select>
                            {historial_completo && (
                            <>
                            <label className="flex items-center gap-2 text-xs text-gray-500">
                                Desde
                                <input
                                    type="date"
                                    value={filtros.desde}
                                    onChange={(e) => aplicar({ desde: e.target.value })}
                                    className={inputClase}
                                />
                            </label>
                            <label className="flex items-center gap-2 text-xs text-gray-500">
                                Hasta
                                <input
                                    type="date"
                                    value={filtros.hasta}
                                    onChange={(e) => aplicar({ hasta: e.target.value })}
                                    className={inputClase}
                                />
                            </label>
                            </>
                            )}
                        </div>
                    </Filtros>
                </div>

                {ventas.data.length === 0 ? (
                    <p className="p-6 text-center text-sm text-gray-500">No hay ventas con estos filtros.</p>
                ) : (
                    <ul className="divide-y divide-gray-100">
                        {ventas.data.map((v) => (
                            <li key={v.id}>
                                <Link
                                    href={route('panel.ventas.show', v.id)}
                                    className="grid grid-cols-2 gap-2 px-5 py-3 hover:bg-gray-50 md:grid-cols-[10rem_1fr_10rem_9rem] md:items-center md:px-6"
                                >
                                    <div>
                                        <p className="font-mono text-sm font-semibold text-gray-800">{v.numero}</p>
                                        <p className="text-xs text-gray-500">{v.fecha}</p>
                                    </div>
                                    <div className="min-w-0 text-sm">
                                        <p className="truncate text-gray-800">{v.cliente?.nombre ?? 'Sin cliente'}</p>
                                        <p className="truncate text-xs text-gray-600" title={v.resumen}>
                                            {v.resumen}
                                        </p>
                                        <p className="text-xs text-gray-500">
                                            {v.medios.length > 0 ? v.medios.join(' + ') : 'Sin pagos'}
                                            {v.vendedor && ` · ${v.vendedor}`}
                                        </p>
                                    </div>
                                    <span className={`w-fit rounded-full px-2.5 py-0.5 text-xs font-medium ${CLASE_VENTA[v.estado]}`}>
                                        {v.estado_texto}
                                    </span>
                                    <span
                                        className={`text-sm font-semibold md:text-right ${v.estado === 'anulada' ? 'text-gray-400 line-through' : 'text-gray-800'}`}
                                    >
                                        {moneda(v.total)}
                                    </span>
                                </Link>
                            </li>
                        ))}
                    </ul>
                )}

                {ventas.last_page > 1 && (
                    <div className="flex items-center justify-between border-t border-gray-200 px-5 py-3 text-sm">
                        <button
                            type="button"
                            disabled={ventas.current_page <= 1}
                            onClick={() => aplicar({ page: ventas.current_page - 1 })}
                            className="rounded-lg border border-gray-300 px-3 py-1.5 disabled:opacity-40"
                        >
                            Anterior
                        </button>
                        <span className="text-gray-600">
                            Página {ventas.current_page} de {ventas.last_page}
                        </span>
                        <button
                            type="button"
                            disabled={ventas.current_page >= ventas.last_page}
                            onClick={() => aplicar({ page: ventas.current_page + 1 })}
                            className="rounded-lg border border-gray-300 px-3 py-1.5 disabled:opacity-40"
                        >
                            Siguiente
                        </button>
                    </div>
                )}
            </div>
        </AdminLayout>
    );
}

function Indicador({ label, valor, detalle }: { label: string; valor: string; detalle?: string }) {
    return (
        <div className="h-full rounded-2xl border border-gray-200 bg-white p-4">
            <p className="text-xs font-medium text-gray-600">{label}</p>
            <p className="mt-1 text-2xl font-semibold text-gray-800">{valor}</p>
            {detalle && <p className="text-xs text-gray-500">{detalle}</p>}
        </div>
    );
}
