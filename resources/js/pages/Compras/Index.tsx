/**
 * Compras (/panel/compras): todas las compras de mercadería de todos los proveedores, con lo pagado y lo pendiente.
 * Revertir una compra se hace desde la cuenta del proveedor.
 */
import { Link, router } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { route } from 'ziggy-js';
import {
    AvisoExito,
    botonPrimario,
    inputClase,
} from '@/components/clientes/ui';
import { Paginacion } from '@/components/finanzas/Comun';
import AdminLayout from '@/layouts/AdminLayout';
import { moneda } from '@/types/clientes';
import type { Paginado } from '@/types/inventario';

type Fila = {
    id: number;
    fecha: string;
    proveedor: string | null;
    proveedor_id: number;
    descripcion: string | null;
    comprobante: string | null;
    importe: string;
    pagado: string;
    estado: 'pendiente' | 'pagada' | 'revertida';
    items: number;
    stock: boolean;
    usuario: string | null;
    pedido: { id: number; numero: string } | null;
};

type Filtros = {
    proveedor: number | '';
    estado: string;
    desde: string;
    hasta: string;
};

type Props = {
    compras: Paginado<Fila>;
    filtros: Filtros;
    proveedores: { id: number; nombre: string }[];
    totales: { importe: string; pendiente: string };
};

const ESTADO: Record<Fila['estado'], [string, string]> = {
    pendiente: ['A pagar', 'bg-amber-100 text-amber-800'],
    pagada: ['Pagada', 'bg-green-100 text-green-800'],
    revertida: ['Revertida', 'bg-gray-100 text-gray-500 line-through'],
};

export default function Index({
    compras,
    filtros,
    proveedores,
    totales,
}: Props) {
    const aplicar = (cambios: Partial<Filtros> & { page?: number }) => {
        const limpios = Object.fromEntries(
            Object.entries({ ...filtros, page: 1, ...cambios }).filter(
                ([, v]) => v !== '' && v !== null,
            ),
        );
        router.get(route('panel.compras.index'), limpios, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    return (
        <AdminLayout title="Compras">
            <AvisoExito />
            <div className="mb-4 flex flex-wrap items-end justify-between gap-3">
                <div className="flex flex-wrap gap-2">
                    <select
                        value={filtros.proveedor}
                        onChange={(e) =>
                            aplicar({
                                proveedor:
                                    e.target.value === ''
                                        ? ''
                                        : Number(e.target.value),
                            })
                        }
                        aria-label="Proveedor"
                        className={`${inputClase} w-56`}
                    >
                        <option value="">Todos los proveedores</option>
                        {proveedores.map((p) => (
                            <option key={p.id} value={p.id}>
                                {p.nombre}
                            </option>
                        ))}
                    </select>
                    <select
                        value={filtros.estado}
                        onChange={(e) => aplicar({ estado: e.target.value })}
                        aria-label="Estado del pago"
                        className={`${inputClase} w-40`}
                    >
                        <option value="">Pagadas y a pagar</option>
                        <option value="pendiente">A pagar</option>
                        <option value="pagada">Pagadas</option>
                    </select>
                    <input
                        type="date"
                        value={filtros.desde}
                        onChange={(e) => aplicar({ desde: e.target.value })}
                        aria-label="Desde"
                        className={`${inputClase} w-40`}
                    />
                    <input
                        type="date"
                        value={filtros.hasta}
                        onChange={(e) => aplicar({ hasta: e.target.value })}
                        aria-label="Hasta"
                        className={`${inputClase} w-40`}
                    />
                </div>
                <Link
                    href={route('panel.compras.anotar')}
                    className={botonPrimario}
                >
                    <Plus className="size-4" aria-hidden /> Anotar una compra
                </Link>
            </div>
            <p className="mb-3 text-sm text-gray-600">
                Comprado en el período:{' '}
                <strong className="tabular-nums">
                    {moneda(totales.importe)}
                </strong>{' '}
                · A pagar:{' '}
                <strong className="tabular-nums">
                    {moneda(totales.pendiente)}
                </strong>
            </p>

            <section className="overflow-x-auto rounded-2xl border border-gray-200 bg-white">
                {compras.data.length === 0 ? (
                    <p className="p-5 text-sm text-gray-500">
                        No hay compras con estos filtros.
                    </p>
                ) : (
                    <table className="w-full text-sm">
                        <thead className="bg-gray-50 text-left text-xs text-gray-500">
                            <tr>
                                <th className="px-4 py-2 font-medium">Fecha</th>
                                <th className="px-4 py-2 font-medium">
                                    Proveedor
                                </th>
                                <th className="px-4 py-2 font-medium">
                                    Detalle
                                </th>
                                <th className="px-4 py-2 text-right font-medium">
                                    Importe
                                </th>
                                <th className="px-4 py-2 font-medium">Pago</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-gray-100">
                            {compras.data.map((c) => (
                                <tr key={c.id}>
                                    <td className="px-4 py-2 whitespace-nowrap text-gray-600">
                                        {c.fecha}
                                    </td>
                                    <td className="px-4 py-2">
                                        <Link
                                            href={route(
                                                'panel.finanzas.proveedores.show',
                                                c.proveedor_id,
                                            )}
                                            className="font-medium text-brand-700 hover:underline"
                                        >
                                            {c.proveedor}
                                        </Link>
                                    </td>
                                    <td className="px-4 py-2 text-gray-700">
                                        {c.descripcion}
                                        {c.comprobante && (
                                            <span className="text-gray-500">
                                                {' '}
                                                · N.º {c.comprobante}
                                            </span>
                                        )}
                                        <span className="block text-xs text-gray-500">
                                            {c.items > 0
                                                ? `${c.items} ${c.items === 1 ? 'ítem' : 'ítems'}`
                                                : 'Sin ítems'}
                                            {c.stock && ' · entró al stock'}
                                            {c.usuario && ` · ${c.usuario}`}
                                            {c.pedido && (
                                                <>
                                                    {' · para '}
                                                    <Link
                                                        href={route(
                                                            'panel.pedidos.show',
                                                            c.pedido.id,
                                                        )}
                                                        className="text-brand-700 hover:underline"
                                                    >
                                                        {c.pedido.numero}
                                                    </Link>
                                                </>
                                            )}
                                        </span>
                                    </td>
                                    <td className="px-4 py-2 text-right tabular-nums">
                                        {moneda(c.importe)}
                                    </td>
                                    <td className="px-4 py-2">
                                        <span
                                            className={`rounded-full px-2 py-0.5 text-xs font-semibold ${ESTADO[c.estado][1]}`}
                                        >
                                            {ESTADO[c.estado][0]}
                                        </span>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                )}
            </section>
            <div className="mt-4">
                <Paginacion
                    datos={compras}
                    onPagina={(page) => aplicar({ page })}
                />
            </div>
        </AdminLayout>
    );
}
