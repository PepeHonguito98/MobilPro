/**
 * Pedidos a importadores (/panel/compras/importadores): lo que se le pidió a un proveedor que manda la mercadería días
 * después. Al cargar un pedido, lo pedido se suma a «En camino» del inventario. No registra deuda: la compra y los pagos
 * se cargan en Proveedores.
 */
import { Link, router, useForm } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import { route } from 'ziggy-js';
import { botonPrimario, botonSecundario, Campo, inputClase, Modal } from '@/components/clientes/ui';
import BuscadorProducto from '@/components/operaciones/BuscadorProducto';
import SelectorProveedor from '@/components/ordenes/SelectorProveedor';
import type { ProveedorElegido } from '@/components/ordenes/SelectorProveedor';
import AdminLayout from '@/layouts/AdminLayout';

type Fila = {
    id: number;
    proveedor: string | null;
    fecha: string;
    estado: 'enviado' | 'parcial' | 'recibido' | 'cancelado';
    estado_texto: string;
    renglones: number;
    pedidas: number;
    recibidas: number;
    pendientes: number;
    cargado_por: string | null;
};

type Props = { migrada: boolean; estado: 'abiertos' | 'todos'; pedidos: Fila[] };

type Renglon = { articulo: { id: number; nombre: string } | null; descripcion: string; cantidad: string; costo: string };

export const ESTADO_PEDIDO: Record<string, string> = {
    enviado: 'bg-amber-100 text-amber-800',
    parcial: 'bg-blue-100 text-blue-800',
    recibido: 'bg-green-100 text-green-800',
    cancelado: 'bg-gray-100 text-gray-600',
};

const vacio = (): Renglon => ({ articulo: null, descripcion: '', cantidad: '1', costo: '' });

function NuevoPedido({ onClose }: { onClose: () => void }) {
    const [proveedor, setProveedor] = useState<ProveedorElegido | null>(null);
    const [renglones, setRenglones] = useState<Renglon[]>([vacio()]);
    const form = useForm({ proveedor_id: '', fecha: '', nota: '', items: [] as { articulo_id: number | null; descripcion: string; cantidad: string; costo: string }[] });
    const cambiar = (i: number, cambios: Partial<Renglon>) => setRenglones((rs) => rs.map((r, j) => (j === i ? { ...r, ...cambios } : r)));
    const errores = form.errors as Record<string, string>;

    const guardar = (e: FormEvent) => {
        e.preventDefault();
        form.transform(() => ({
            proveedor_id: proveedor?.id ?? '',
            fecha: form.data.fecha,
            nota: form.data.nota,
            items: renglones.map((r) => ({ articulo_id: r.articulo?.id ?? null, descripcion: r.articulo ? '' : r.descripcion, cantidad: r.cantidad, costo: r.costo })),
        }));
        form.post(route('panel.compras.importadores.store'));
    };

    return (
        <form onSubmit={guardar} className="space-y-4">
            <div className="grid gap-3 sm:grid-cols-2">
                <Campo label="Importador" error={errores.proveedor_id}>
                    <SelectorProveedor valor={proveedor} onChange={setProveedor} urlBuscar="panel.compras.proveedores" urlCrear="panel.compras.proveedor_nuevo" />
                </Campo>
                <Campo label="Fecha del pedido" ayuda="Vacía: hoy." error={errores.fecha}>
                    <input type="date" value={form.data.fecha} onChange={(e) => form.setData('fecha', e.target.value)} className={inputClase} />
                </Campo>
            </div>
            <div className="space-y-2">
                <p className="text-sm font-medium text-gray-700">Qué se pidió</p>
                {errores.items && <p className="text-xs text-red-500">{errores.items}</p>}
                {renglones.map((r, i) => (
                    <div key={i} className="grid gap-2 rounded-xl border border-gray-200 p-2 sm:grid-cols-[1fr_6rem_7rem_2rem] sm:items-start">
                        <div>
                            {r.articulo ? (
                                <p className="flex items-center justify-between gap-2 rounded-lg bg-gray-50 px-3 py-2 text-sm">
                                    {r.articulo.nombre}
                                    <button type="button" onClick={() => cambiar(i, { articulo: null })} className="text-xs text-brand-600 hover:underline">
                                        Cambiar
                                    </button>
                                </p>
                            ) : (
                                <>
                                    <BuscadorProducto
                                        tipo="articulo"
                                        permitirSinStock
                                        placeholder="Buscar el artículo del inventario…"
                                        onElegir={(p) => cambiar(i, { articulo: { id: p.id, nombre: p.nombre } })}
                                    />
                                    <input
                                        value={r.descripcion}
                                        onChange={(e) => cambiar(i, { descripcion: e.target.value })}
                                        placeholder="…o escribilo si no está (se elige o crea al llegar)"
                                        aria-label={`Descripción del renglón ${i + 1}`}
                                        className={`${inputClase} mt-1`}
                                    />
                                </>
                            )}
                            {errores[`items.${i}.descripcion`] && <p className="mt-1 text-xs text-red-500">{errores[`items.${i}.descripcion`]}</p>}
                        </div>
                        <input
                            type="number"
                            min={1}
                            value={r.cantidad}
                            onChange={(e) => cambiar(i, { cantidad: e.target.value })}
                            aria-label={`Cantidad del renglón ${i + 1}`}
                            className={inputClase}
                        />
                        <input
                            value={r.costo}
                            onChange={(e) => cambiar(i, { costo: e.target.value })}
                            placeholder="Costo c/u"
                            aria-label={`Costo del renglón ${i + 1}`}
                            className={inputClase}
                        />
                        <button
                            type="button"
                            aria-label={`Quitar el renglón ${i + 1}`}
                            onClick={() => setRenglones((rs) => (rs.length === 1 ? [vacio()] : rs.filter((_, j) => j !== i)))}
                            className="p-2 text-gray-400 hover:text-red-600"
                        >
                            <Trash2 className="size-4" />
                        </button>
                    </div>
                ))}
                <button type="button" onClick={() => setRenglones((rs) => [...rs, vacio()])} className="text-sm text-brand-600 hover:underline">
                    + Agregar renglón
                </button>
                <p className="text-xs text-gray-500">El costo es solo de referencia, en la moneda del importador: no registra deuda.</p>
            </div>
            <Campo label="Nota" error={errores.nota}>
                <textarea value={form.data.nota} onChange={(e) => form.setData('nota', e.target.value)} rows={2} className={inputClase} />
            </Campo>
            <div className="flex justify-end gap-2">
                <button type="button" onClick={onClose} className={botonSecundario}>
                    Cancelar
                </button>
                <button type="submit" disabled={form.processing} className={botonPrimario}>
                    Cargar el pedido
                </button>
            </div>
        </form>
    );
}

export default function Importadores({ migrada, estado, pedidos }: Props) {
    const [nuevo, setNuevo] = useState(false);

    return (
        <AdminLayout title="Pedidos a importadores">
            <div className="mx-auto max-w-5xl space-y-4">
                <section className="space-y-3 rounded-2xl border border-gray-200 bg-white p-5">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <h1 className="text-lg font-semibold text-gray-800">Pedidos a importadores</h1>
                        {migrada && (
                            <button type="button" onClick={() => setNuevo(true)} className={botonPrimario}>
                                <Plus className="size-4" aria-hidden="true" />
                                Nuevo pedido
                            </button>
                        )}
                    </div>
                    <p className="text-sm text-gray-600">
                        Cargá lo que le pediste a un importador. Lo pedido se suma a «En camino» del inventario; cuando llega, marcá qué vino y entra al stock. La
                        deuda y los pagos se cargan en Proveedores.
                    </p>
                    {!migrada && <p className="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">Falta una actualización de la base de datos para usar esta página.</p>}
                    <div className="flex gap-2">
                        {(['abiertos', 'todos'] as const).map((e) => (
                            <button
                                key={e}
                                type="button"
                                onClick={() => router.get(route('panel.compras.importadores.index'), { estado: e }, { preserveState: true, replace: true })}
                                className={`rounded-full px-3 py-1 text-sm ${estado === e ? 'bg-brand-500 text-white' : 'bg-gray-100 text-gray-700'}`}
                            >
                                {e === 'abiertos' ? 'Por llegar' : 'Todos'}
                            </button>
                        ))}
                    </div>
                </section>

                <section className="overflow-hidden rounded-2xl border border-gray-200 bg-white">
                    {pedidos.length === 0 ? (
                        <p className="p-5 text-sm text-gray-500">{estado === 'abiertos' ? 'No hay pedidos por llegar.' : 'Todavía no hay pedidos.'}</p>
                    ) : (
                        <ul className="divide-y divide-gray-100">
                            {pedidos.map((p) => (
                                <li key={p.id}>
                                    <Link
                                        href={route('panel.compras.importadores.show', p.id)}
                                        className="grid gap-1 px-5 py-3 text-sm hover:bg-gray-50 sm:grid-cols-[6rem_1fr_11rem_9rem] sm:items-center"
                                    >
                                        <span className="font-mono font-semibold text-gray-800">N.º {p.id}</span>
                                        <span className="min-w-0">
                                            <span className="font-medium text-gray-800">{p.proveedor ?? '—'}</span>
                                            <span className="block text-xs text-gray-500">
                                                {p.fecha}
                                                {p.cargado_por ? ` · ${p.cargado_por}` : ''}
                                            </span>
                                        </span>
                                        <span className="text-xs text-gray-600 tabular-nums sm:text-right">
                                            Llegaron {p.recibidas} de {p.pedidas}
                                            {p.pendientes > 0 && <span className="block font-medium text-gray-800">Faltan {p.pendientes}</span>}
                                        </span>
                                        <span className="sm:text-right">
                                            <span className={`rounded-full px-2.5 py-0.5 text-xs font-semibold ${ESTADO_PEDIDO[p.estado] ?? ''}`}>{p.estado_texto}</span>
                                        </span>
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            </div>
            <Modal abierto={nuevo} titulo="Nuevo pedido a un importador" onClose={() => setNuevo(false)}>
                <NuevoPedido onClose={() => setNuevo(false)} />
            </Modal>
        </AdminLayout>
    );
}
