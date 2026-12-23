/**
 * Un pedido a un importador. Mientras falta algo: se marca cuántas unidades llegaron de cada renglón (los que se pidieron
 * como texto eligen o crean el artículo) y «Cargar lo que llegó» las suma al stock. Lo que no va a llegar se cancela.
 */
import { Link, useForm, usePage } from '@inertiajs/react';
import { ArrowLeft, PackageCheck } from 'lucide-react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import { route } from 'ziggy-js';
import { botonPeligro, botonPrimario, botonSecundario, Campo, inputClase, Modal } from '@/components/clientes/ui';
import { ModalMotivo } from '@/components/finanzas/Comun';
import { AltaRapida } from '@/components/finanzas/CompraRetiro';
import BuscadorProducto from '@/components/operaciones/BuscadorProducto';
import AdminLayout from '@/layouts/AdminLayout';
import type { MarcaOpcion } from '@/types/inventario';
import { ESTADO_PEDIDO } from './Importadores';

type Item = {
    id: number;
    descripcion: string;
    cantidad: number;
    recibida: number;
    cancelada: number;
    pendiente: number;
    costo: string | null;
    articulo: { id: number; nombre: string; stock: number } | null;
};

type Props = {
    pedido: {
        id: number;
        proveedor: string | null;
        moneda: string;
        fecha: string;
        nota: string | null;
        motivo_cancelacion: string | null;
        estado: string;
        estado_texto: string;
        abierto: boolean;
        cargado_por: string | null;
    };
    items: Item[];
    marcas: MarcaOpcion[];
    categorias: Record<string, string> | null;
};

type Llegada = { cantidad: string; articulo: { id: number; nombre: string } | null };

function ElegirArticulo({ item, valor, onChange, marcas, categorias }: { item: Item; valor: Llegada['articulo']; onChange: (a: Llegada['articulo']) => void; marcas: MarcaOpcion[]; categorias: Record<string, string> | null }) {
    const [alta, setAlta] = useState(false);
    if (valor) {
        return (
            <p className="mt-1 flex items-center gap-2 text-xs text-gray-600">
                Va a: <span className="font-medium text-gray-800">{valor.nombre}</span>
                <button type="button" onClick={() => onChange(null)} className="text-brand-600 hover:underline">
                    Cambiar
                </button>
            </p>
        );
    }
    if (alta) {
        return (
            <AltaRapida
                url={route('panel.compras.articulo_nuevo')}
                marcas={marcas}
                categorias={categorias}
                inicial={{ nombre: item.descripcion }}
                onCancelar={() => setAlta(false)}
                onCreado={(a) => {
                    setAlta(false);
                    onChange(a);
                }}
            />
        );
    }
    return (
        <div className="mt-1">
            <BuscadorProducto tipo="articulo" permitirSinStock placeholder="Elegí el artículo del inventario…" onElegir={(p) => onChange({ id: p.id, nombre: p.nombre })} />
            <button type="button" onClick={() => setAlta(true)} className="mt-1 text-xs text-brand-600 hover:underline">
                + No está en el inventario: crear el artículo
            </button>
        </div>
    );
}

export default function Importador({ pedido, items, marcas, categorias }: Props) {
    const [llegadas, setLlegadas] = useState<Record<number, Llegada>>(() => Object.fromEntries(items.map((i) => [i.id, { cantidad: '', articulo: null }])));
    const [cancelar, setCancelar] = useState(false);
    // Modo avatar (solo el Programador): corregir (vuelve a «Enviado») o eliminar, con motivo.
    const avatar = Boolean(usePage().props.avatar?.activo);
    const [modalAvatar, setModalAvatar] = useState<'reabrir' | 'eliminar' | null>(null);
    const form = useForm({ llegadas: {} as Record<number, { cantidad: number; articulo_id: number | null }> });
    const formCancelar = useForm({ motivo: '' });
    const errores = form.errors as Record<string, string>;
    const cambiar = (id: number, cambios: Partial<Llegada>) => setLlegadas((ls) => ({ ...ls, [id]: { ...ls[id], ...cambios } }));
    const marcarTodo = () => setLlegadas((ls) => Object.fromEntries(items.map((i) => [i.id, { ...ls[i.id], cantidad: i.pendiente > 0 ? String(i.pendiente) : '' }])));

    const recibir = (e: FormEvent) => {
        e.preventDefault();
        form.transform(() => ({
            llegadas: Object.fromEntries(
                Object.entries(llegadas)
                    .filter(([, l]) => Number(l.cantidad) > 0)
                    .map(([id, l]) => [id, { cantidad: Number(l.cantidad), articulo_id: l.articulo?.id ?? null }]),
            ),
        }));
        form.post(route('panel.compras.importadores.recibir', pedido.id), { preserveScroll: true, onSuccess: () => setLlegadas(Object.fromEntries(items.map((i) => [i.id, { cantidad: '', articulo: null }]))) });
    };

    return (
        <AdminLayout title={`Pedido a importador n.º ${pedido.id}`}>
            <div className="mx-auto max-w-5xl space-y-4">
                <section className="space-y-2 rounded-2xl border border-gray-200 bg-white p-5">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <h1 className="text-lg font-semibold text-gray-800">
                            Pedido n.º {pedido.id} · {pedido.proveedor}
                        </h1>
                        <div className="flex flex-wrap gap-2">
                            {avatar && pedido.estado !== 'enviado' && (
                                <button type="button" className={botonSecundario} onClick={() => setModalAvatar('reabrir')}>
                                    Corregir
                                </button>
                            )}
                            {avatar && (
                                <button type="button" className={botonSecundario} onClick={() => setModalAvatar('eliminar')}>
                                    Eliminar
                                </button>
                            )}
                            <Link href={route('panel.compras.importadores.index')} className={botonSecundario}>
                                <ArrowLeft className="size-4" aria-hidden="true" />
                                Pedidos
                            </Link>
                        </div>
                    </div>
                    <p className="text-sm text-gray-600">
                        <span className={`mr-2 rounded-full px-2.5 py-0.5 text-xs font-semibold ${ESTADO_PEDIDO[pedido.estado] ?? ''}`}>{pedido.estado_texto}</span>
                        Pedido el {pedido.fecha}
                        {pedido.cargado_por ? ` por ${pedido.cargado_por}` : ''}.
                    </p>
                    {pedido.nota && <p className="text-sm whitespace-pre-wrap text-gray-700">{pedido.nota}</p>}
                    {pedido.motivo_cancelacion && <p className="text-sm text-gray-600">Lo que no llegó se canceló: {pedido.motivo_cancelacion}</p>}
                </section>

                <form onSubmit={recibir} className="overflow-hidden rounded-2xl border border-gray-200 bg-white">
                    {errores.llegadas && <p className="px-5 pt-4 text-sm text-red-600">{errores.llegadas}</p>}
                    {errores.pedido && <p className="px-5 pt-4 text-sm text-red-600">{errores.pedido}</p>}
                    <ul className="divide-y divide-gray-100">
                        {items.map((i) => (
                            <li key={i.id} className="grid gap-2 px-5 py-3 text-sm sm:grid-cols-[1fr_12rem_8rem] sm:items-start">
                                <div className="min-w-0">
                                    <p className="font-medium text-gray-800">{i.articulo?.nombre ?? i.descripcion}</p>
                                    <p className="text-xs text-gray-500">
                                        {i.articulo ? `Stock actual ${i.articulo.stock}` : 'Pedido como texto: al llegar, elegí o creá el artículo.'}
                                        {i.costo ? ` · costo ${pedido.moneda} ${i.costo} c/u` : ''}
                                    </p>
                                    {pedido.abierto && !i.articulo && Number(llegadas[i.id]?.cantidad) > 0 && (
                                        <ElegirArticulo item={i} valor={llegadas[i.id].articulo} onChange={(a) => cambiar(i.id, { articulo: a })} marcas={marcas} categorias={categorias} />
                                    )}
                                    {(errores[`llegadas.${i.id}.cantidad`] || errores[`llegadas.${i.id}.articulo_id`]) && (
                                        <p className="mt-1 text-xs text-red-500">{errores[`llegadas.${i.id}.cantidad`] ?? errores[`llegadas.${i.id}.articulo_id`]}</p>
                                    )}
                                </div>
                                <p className="text-xs text-gray-600 tabular-nums sm:text-right">
                                    Pedidas {i.cantidad} · llegaron {i.recibida}
                                    {i.cancelada > 0 ? ` · canceladas ${i.cancelada}` : ''}
                                    {i.pendiente > 0 && <span className="block font-medium text-gray-800">Faltan {i.pendiente}</span>}
                                </p>
                                {pedido.abierto && i.pendiente > 0 ? (
                                    <Campo label="Llegaron">
                                        <input
                                            type="number"
                                            min={0}
                                            max={i.pendiente}
                                            value={llegadas[i.id]?.cantidad ?? ''}
                                            onChange={(e) => cambiar(i.id, { cantidad: e.target.value })}
                                            aria-label={`Unidades que llegaron de ${i.articulo?.nombre ?? i.descripcion}`}
                                            className={inputClase}
                                        />
                                    </Campo>
                                ) : (
                                    <span />
                                )}
                            </li>
                        ))}
                    </ul>
                    {pedido.abierto && (
                        <div className="flex flex-wrap justify-between gap-2 border-t border-gray-100 px-5 py-3">
                            <div className="flex gap-2">
                                <button type="button" onClick={marcarTodo} className={botonSecundario}>
                                    Llegó todo lo que falta
                                </button>
                                <button type="button" onClick={() => setCancelar(true)} className={botonPeligro}>
                                    Cancelar lo que no llegó
                                </button>
                            </div>
                            <button type="submit" disabled={form.processing} className={botonPrimario}>
                                <PackageCheck className="size-4" aria-hidden="true" />
                                Cargar lo que llegó
                            </button>
                        </div>
                    )}
                </form>
            </div>
            {modalAvatar !== null && (
                <ModalMotivo
                    abierto
                    titulo={modalAvatar === 'reabrir' ? 'Corregir el pedido' : 'Eliminar el pedido'}
                    url={route(modalAvatar === 'reabrir' ? 'panel.avatar.importadores.reabrir' : 'panel.avatar.importadores.eliminar', pedido.id)}
                    boton={modalAvatar === 'reabrir' ? 'Corregir' : 'Eliminar'}
                    onClose={() => setModalAvatar(null)}
                    texto={
                        <p>
                            Lo que llegó sale del stock (con un movimiento que lo revierte).{' '}
                            {modalAvatar === 'reabrir'
                                ? 'El pedido vuelve a «Enviado», con todo pendiente, para cargarlo de nuevo.'
                                : 'El pedido se borra y lo que sumó a «En camino» se resta. Queda registrado en las intervenciones.'}
                        </p>
                    }
                />
            )}
            <Modal abierto={cancelar} titulo="Cancelar lo que no llegó" onClose={() => setCancelar(false)}>
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        formCancelar.post(route('panel.compras.importadores.cancelar', pedido.id), { preserveScroll: true, onSuccess: () => setCancelar(false) });
                    }}
                    className="space-y-3"
                >
                    <p className="text-sm text-gray-600">Lo que falta de este pedido queda cancelado y se resta de «En camino». Lo que ya llegó no cambia.</p>
                    <Campo label="Motivo" error={formCancelar.errors.motivo}>
                        <textarea value={formCancelar.data.motivo} onChange={(e) => formCancelar.setData('motivo', e.target.value)} rows={2} className={inputClase} />
                    </Campo>
                    <div className="flex justify-end gap-2">
                        <button type="button" onClick={() => setCancelar(false)} className={botonSecundario}>
                            Volver
                        </button>
                        <button type="submit" disabled={formCancelar.processing} className={botonPeligro}>
                            Cancelar lo pendiente
                        </button>
                    </div>
                </form>
            </Modal>
        </AdminLayout>
    );
}
