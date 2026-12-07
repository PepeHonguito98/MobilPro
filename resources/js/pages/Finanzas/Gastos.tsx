/**
 * Gastos (/panel/finanzas/gastos) — etapa 19B.
 *
 * Alta de gastos (categoría, proveedor opcional, medio de pago, comprobante opcional), total
 * por categoría del período, anulación con motivo (el dinero vuelve a la caja con una
 * reversión) y administración de categorías (cada una tiene su cuenta contable).
 */
import { router, useForm } from '@inertiajs/react';
import { Paperclip, Plus, Settings2 } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { AvisoExito, botonPrimario, botonSecundario, Campo, inputClase, Modal } from '@/components/clientes/ui';
import { AvisoDemo, ModalMotivo, Opciones, Paginacion, PestanasFinanzas, SelectorPeriodo } from '@/components/finanzas/Comun';
import { BarrasHorizontales, Panel } from '@/components/graficos/Graficos';
import AdminLayout from '@/layouts/AdminLayout';
import { usePuede } from '@/lib/permisos';
import { moneda } from '@/types/clientes';
import type { CategoriaGasto, GastoFila, Opcion } from '@/types/finanzas';
import type { Paginado } from '@/types/inventario';
import { soloImporte } from '@/lib/importe';

type Filtro = { desde: string; hasta: string; categoria: string };
type Props = {
    filtros: Filtro;
    gastos: Paginado<GastoFila>;
    total: string;
    por_categoria: { clave: string; texto: string; valor: number }[];
    categorias: CategoriaGasto[];
    proveedores: Opcion[];
    medios: Opcion[];
    ahora: string;
    demo: boolean;
};

export default function Gastos({ filtros, gastos, total, por_categoria, categorias, proveedores, medios, ahora, demo }: Props) {
    const puede = usePuede();
    const [alta, setAlta] = useState(false);
    const [verCategorias, setVerCategorias] = useState(false);
    const [anular, setAnular] = useState<GastoFila | null>(null);
    const aplicar = (c: Partial<Filtro> & { page?: number }) =>
        router.get(route('panel.finanzas.gastos'), { ...filtros, ...c }, { preserveScroll: true, replace: true });
    const activas = categorias.filter((c) => c.activo).map((c) => ({ valor: String(c.id), texto: c.nombre }));

    return (
        <AdminLayout title="Gastos">
            <PestanasFinanzas actual="panel.finanzas.gastos" />
            <AvisoDemo demo={demo} />
            <AvisoExito />
            <SelectorPeriodo ruta="panel.finanzas.gastos" filtros={filtros}>
                <label className="col-span-2 text-xs text-gray-600 sm:col-span-1">
                    Categoría
                    <select value={filtros.categoria} onChange={(e) => aplicar({ categoria: e.target.value })} className={inputClase}>
                        <Opciones opciones={categorias.map((c) => ({ valor: String(c.id), texto: c.nombre }))} vacia="Todas" />
                    </select>
                </label>
            </SelectorPeriodo>

            <div className="mb-4 grid gap-4 lg:grid-cols-3">
                <Panel
                    titulo={`Gastos del período: ${moneda(total)}`}
                    ayuda="Sin los gastos anulados."
                    acciones={
                        <div className="flex flex-wrap gap-2">
                            {puede('finanzas.registrar') && (
                                <button type="button" className={botonPrimario} onClick={() => setAlta(true)}>
                                    <Plus className="size-4" aria-hidden /> Registrar gasto
                                </button>
                            )}
                            {puede('contabilidad.administrar') && (
                                <button type="button" className={botonSecundario} onClick={() => setVerCategorias(true)}>
                                    <Settings2 className="size-4" aria-hidden /> Categorías
                                </button>
                            )}
                        </div>
                    }
                >
                    {por_categoria.length === 0 ? (
                        <p className="text-sm text-gray-500">No hay gastos en el período.</p>
                    ) : (
                        <BarrasHorizontales filas={por_categoria} formato={(n) => moneda(n.toFixed(2))} />
                    )}
                </Panel>

                <div className="rounded-2xl border border-gray-200 bg-white lg:col-span-2">
                    {gastos.data.length === 0 ? (
                        <p className="p-6 text-center text-sm text-gray-500">No hay gastos con estos filtros.</p>
                    ) : (
                        <ul className="divide-y divide-gray-100">
                            {gastos.data.map((g) => (
                                <li
                                    key={g.id}
                                    className={`flex flex-col gap-1 px-4 py-3 sm:flex-row sm:items-center sm:justify-between ${g.anulado ? 'opacity-70' : ''}`}
                                >
                                    <div className="min-w-0">
                                        <p className={`text-sm font-medium text-gray-800 ${g.anulado ? 'line-through' : ''}`}>{g.descripcion}</p>
                                        <p className="text-xs text-gray-500">
                                            {g.fecha} · {g.categoria} · {g.medio}
                                            {g.proveedor && ` · ${g.proveedor}`}
                                            {g.comprobante_numero && ` · Comp. ${g.comprobante_numero}`}
                                            {g.usuario && ` · ${g.usuario}`}
                                        </p>
                                        {g.anulado && <p className="text-xs text-red-700">Anulado — {g.anulacion}</p>}
                                    </div>
                                    <div className="flex shrink-0 items-center gap-3">
                                        {g.comprobante && (
                                            <a
                                                href={route('panel.finanzas.gastos.comprobante', g.id)}
                                                target="_blank"
                                                rel="noreferrer"
                                                className="inline-flex items-center gap-1 text-xs font-medium text-brand-600 hover:underline"
                                            >
                                                <Paperclip className="size-3.5" aria-hidden /> Comprobante
                                            </a>
                                        )}
                                        <span className="text-sm font-semibold text-red-700 tabular-nums">−{moneda(g.importe)}</span>
                                        {!g.anulado && puede('finanzas.anular') && (
                                            <button
                                                type="button"
                                                onClick={() => setAnular(g)}
                                                className="text-xs font-medium text-red-700 hover:underline"
                                            >
                                                Anular
                                            </button>
                                        )}
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                    <Paginacion datos={gastos} onPagina={(page) => aplicar({ page })} />
                </div>
            </div>

            {alta && <ModalGasto categorias={activas} proveedores={proveedores} medios={medios} ahora={ahora} onClose={() => setAlta(false)} />}
            {verCategorias && <ModalCategorias categorias={categorias} onClose={() => setVerCategorias(false)} />}
            {anular && (
                <ModalMotivo
                    abierto
                    titulo="Anular gasto"
                    url={route('panel.finanzas.gastos.anular', anular.id)}
                    boton="Anular gasto"
                    onClose={() => setAnular(null)}
                    texto={
                        <p>
                            «{anular.descripcion}» por {moneda(anular.importe)}. El gasto queda registrado como anulado y el dinero vuelve a la caja
                            con una reversión.
                        </p>
                    }
                />
            )}
        </AdminLayout>
    );
}

function ModalGasto({
    categorias,
    proveedores,
    medios,
    ahora,
    onClose,
}: {
    categorias: Opcion[];
    proveedores: Opcion[];
    medios: Opcion[];
    ahora: string;
    onClose: () => void;
}) {
    const form = useForm<{
        fecha: string;
        categoria_id: string;
        proveedor_id: string;
        descripcion: string;
        importe: string;
        medio: string;
        comprobante_numero: string;
        comprobante: File | null;
    }>({
        fecha: ahora,
        categoria_id: categorias[0]?.valor ?? '',
        proveedor_id: '',
        descripcion: '',
        importe: '',
        medio: medios[0]?.valor ?? '',
        comprobante_numero: '',
        comprobante: null,
    });
    const enviar = () => form.post(route('panel.finanzas.gastos.store'), { preserveScroll: true, forceFormData: true, onSuccess: onClose });
    return (
        <Modal abierto titulo="Registrar gasto" onClose={onClose}>
            <div className="space-y-3">
                <div className="grid gap-3 sm:grid-cols-2">
                    <Campo label="Categoría" error={form.errors.categoria_id}>
                        <select value={form.data.categoria_id} onChange={(e) => form.setData('categoria_id', e.target.value)} className={inputClase}>
                            <Opciones opciones={categorias} />
                        </select>
                    </Campo>
                    <Campo label="Importe" error={form.errors.importe}>
                        <input
                            inputMode="decimal"
                            value={form.data.importe}
                            onChange={(e) => form.setData('importe', soloImporte(e.target.value))}
                            className={inputClase}
                            placeholder="0,00"
                        />
                    </Campo>
                </div>
                <Campo label="Descripción" error={form.errors.descripcion}>
                    <input
                        value={form.data.descripcion}
                        onChange={(e) => form.setData('descripcion', e.target.value)}
                        className={inputClase}
                        maxLength={255}
                    />
                </Campo>
                <div className="grid gap-3 sm:grid-cols-2">
                    <Campo label="Pagado con" error={form.errors.medio}>
                        <select value={form.data.medio} onChange={(e) => form.setData('medio', e.target.value)} className={inputClase}>
                            <Opciones opciones={medios} />
                        </select>
                    </Campo>
                    <Campo label="Fecha y hora" error={form.errors.fecha}>
                        <input
                            type="datetime-local"
                            value={form.data.fecha}
                            max={ahora}
                            onChange={(e) => form.setData('fecha', e.target.value)}
                            className={inputClase}
                        />
                    </Campo>
                    <Campo label="Proveedor (opcional)" error={form.errors.proveedor_id}>
                        <select value={form.data.proveedor_id} onChange={(e) => form.setData('proveedor_id', e.target.value)} className={inputClase}>
                            <Opciones opciones={proveedores} vacia="Ninguno" />
                        </select>
                    </Campo>
                    <Campo label="N.º de comprobante (opcional)" error={form.errors.comprobante_numero}>
                        <input
                            value={form.data.comprobante_numero}
                            onChange={(e) => form.setData('comprobante_numero', e.target.value)}
                            className={inputClase}
                            maxLength={60}
                        />
                    </Campo>
                </div>
                <Campo label="Comprobante (opcional)" ayuda="PDF o foto, hasta 5 MB." error={form.errors.comprobante}>
                    <input
                        type="file"
                        accept=".pdf,image/jpeg,image/png,image/webp"
                        onChange={(e) => form.setData('comprobante', e.target.files?.[0] ?? null)}
                        className="block w-full text-sm text-gray-700 file:mr-3 file:rounded-lg file:border-0 file:bg-gray-100 file:px-3 file:py-2 file:text-sm file:font-medium"
                    />
                </Campo>
                <div className="flex flex-col-reverse gap-2 pt-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="button" onClick={enviar} disabled={form.processing} className={botonPrimario}>
                        {form.processing ? 'Guardando…' : 'Registrar gasto'}
                    </button>
                </div>
            </div>
        </Modal>
    );
}

function ModalCategorias({ categorias, onClose }: { categorias: CategoriaGasto[]; onClose: () => void }) {
    const nueva = useForm({ nombre: '' });
    return (
        <Modal abierto titulo="Categorías de gasto" onClose={onClose}>
            <div className="space-y-4">
                <p className="text-xs text-gray-600">
                    Cada categoría tiene su cuenta de gastos en la contabilidad. Las desactivadas no se ofrecen al cargar un gasto.
                </p>
                <ul className="divide-y divide-gray-100 rounded-lg border border-gray-200">
                    {categorias.map((c) => (
                        <FilaCategoria key={c.id} categoria={c} />
                    ))}
                </ul>
                <div className="flex items-end gap-2">
                    <Campo label="Nueva categoría" error={nueva.errors.nombre} className="flex-1">
                        <input
                            value={nueva.data.nombre}
                            onChange={(e) => nueva.setData('nombre', e.target.value)}
                            className={inputClase}
                            maxLength={60}
                        />
                    </Campo>
                    <button
                        type="button"
                        className={botonPrimario}
                        disabled={nueva.processing || nueva.data.nombre.trim().length < 3}
                        onClick={() => nueva.post(route('panel.finanzas.categorias.store'), { preserveScroll: true, onSuccess: () => nueva.reset() })}
                    >
                        Agregar
                    </button>
                </div>
            </div>
        </Modal>
    );
}

function FilaCategoria({ categoria }: { categoria: CategoriaGasto }) {
    const form = useForm({ nombre: categoria.nombre, activo: categoria.activo });
    const guardar = (activo: boolean) => {
        form.transform((d) => ({ ...d, activo }));
        form.put(route('panel.finanzas.categorias.update', categoria.id), { preserveScroll: true });
    };
    return (
        <li className="flex flex-wrap items-center gap-2 px-3 py-2">
            <input
                value={form.data.nombre}
                onChange={(e) => form.setData('nombre', e.target.value)}
                className={`${inputClase} h-9 flex-1`}
                aria-label="Nombre"
            />
            {form.data.nombre !== categoria.nombre && (
                <button type="button" className={botonSecundario} onClick={() => guardar(form.data.activo)} disabled={form.processing}>
                    Guardar
                </button>
            )}
            <button
                type="button"
                onClick={() => guardar(!categoria.activo)}
                disabled={form.processing}
                className={`rounded-full px-2.5 py-1 text-xs font-medium ${categoria.activo ? 'bg-emerald-50 text-emerald-700' : 'bg-gray-100 text-gray-600'}`}
                aria-pressed={categoria.activo}
            >
                {categoria.activo ? 'Activa' : 'Inactiva'}
            </button>
            {form.errors.nombre && <span className="w-full text-xs text-red-600">{form.errors.nombre}</span>}
        </li>
    );
}
