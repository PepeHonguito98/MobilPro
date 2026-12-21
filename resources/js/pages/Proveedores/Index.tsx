/**
 * Proveedores (/panel/proveedores): lista, alta y edición en la misma página.
 * Los costes por artículo se cargan desde el formulario de cada artículo.
 * Búsqueda por nombre, paginación y modos de vista comunes; la edición en la fila
 * está en el modo «Detalles».
 */
import { Link, router, useForm, usePage } from '@inertiajs/react';
import { Truck } from 'lucide-react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import { route } from 'ziggy-js';
import { botonPrimario, botonSecundario, Campo, inputClase, inputFiltro, Modal } from '@/components/clientes/ui';
import Paginacion from '@/components/ui/Paginacion';
import VistaRegistros, { SelectorVista, useModoVista } from '@/components/ui/VistaRegistros';
import type { Registro } from '@/components/ui/VistaRegistros';
import AdminLayout from '@/layouts/AdminLayout';
import { useAlEscribir } from '@/lib/busqueda';
import { usePuede } from '@/lib/permisos';
import type { Paginado } from '@/types/inventario';

/** Un proveedor tal como lo manda ProveedorController::index(). */
type Proveedor = {
    id: number;
    nombre: string;
    activo: boolean;
    articulos: number;
    /** null = peso argentino (la moneda principal). */
    moneda?: string | null;
    gastos?: Gasto[];
    /** Total de los gastos encadenados, en % («18.11»). */
    recargo?: string;
    /** Local (se le compra con la lista de compras) o importador; null sin la migración. */
    categoria?: 'local' | 'importador' | null;
    /** Primer WhatsApp o teléfono, con su enlace (wa.me o tel:). */
    contacto?: { tipo: string; valor: string; url: string | null } | null;
    /** Dirección · localidad. */
    ubicacion?: string | null;
};

const CATEGORIA: Record<string, { texto: string; clase: string }> = {
    local: { texto: 'Local', clase: 'bg-sky-50 text-sky-700' },
    importador: { texto: 'Importador', clase: 'bg-violet-50 text-violet-700' },
};

/** Número del proveedor: se toca para escribirle o llamarlo. */
function Numero({ contacto }: { contacto: Proveedor['contacto'] }) {
    if (!contacto) return <span className="text-gray-400">—</span>;
    const texto = `${contacto.tipo === 'whatsapp' ? 'WhatsApp' : 'Tel.'} ${contacto.valor}`;
    return contacto.url ? (
        <a href={contacto.url} target="_blank" rel="noopener noreferrer" className="whitespace-nowrap text-brand-700 hover:underline">
            {texto}
        </a>
    ) : (
        <span className="whitespace-nowrap">{texto}</span>
    );
}
type Gasto = { nombre: string; porcentaje: string };

/**
 * Una fila de la tabla. Al tocar "Editar" el nombre se convierte en un mini
 * formulario en la misma fila; "Cancelar" vuelve al nombre original.
 */
function FilaProveedor({
    proveedor,
    puedeEditar,
    conMoneda,
    onCostos,
    onEliminar,
}: {
    proveedor: Proveedor;
    puedeEditar: boolean;
    conMoneda: boolean;
    onCostos: () => void;
    /** Solo con el MODO AVATAR encendido. */
    onEliminar: (() => void) | null;
}) {
    const [editando, setEditando] = useState(false);
    // Formulario propio de esta fila (independiente del de "Agregar proveedor").
    const { data, setData, put, processing, errors, reset } = useForm({ nombre: proveedor.nombre });

    const guardar = (e: FormEvent) => {
        e.preventDefault();
        put(route('panel.proveedores.update', proveedor.id), {
            preserveScroll: true,
            onSuccess: () => setEditando(false),
        });
    };

    return (
        <tr className="hover:bg-gray-50">
            <td className="px-4 py-3 text-sm font-medium text-gray-800">
                {editando ? (
                    <form onSubmit={guardar} className="flex items-center gap-2">
                        <input value={data.nombre} onChange={(e) => setData('nombre', e.target.value)} className={inputFiltro} />
                        <button type="submit" disabled={processing} className="text-sm text-brand-500 hover:text-brand-600">
                            Guardar
                        </button>
                        <button
                            type="button"
                            onClick={() => {
                                reset();
                                setEditando(false);
                            }}
                            className="text-sm text-gray-500"
                        >
                            Cancelar
                        </button>
                        {errors.nombre && <span className="text-xs text-red-500">{errors.nombre}</span>}
                    </form>
                ) : (
                    <Link href={route('panel.proveedores.show', proveedor.id)} className="text-brand-700 hover:underline">
                        {proveedor.nombre}
                    </Link>
                )}
            </td>
            <td className="px-4 py-3 text-sm text-gray-600">
                <Numero contacto={proveedor.contacto} />
            </td>
            <td className="px-4 py-3 text-sm text-gray-600">{proveedor.ubicacion ?? <span className="text-gray-400">—</span>}</td>
            <td className="px-4 py-3 text-sm">
                {proveedor.categoria ? (
                    <span className={`inline-flex rounded-full px-2 py-0.5 text-xs font-medium ${CATEGORIA[proveedor.categoria]?.clase ?? ''}`}>
                        {CATEGORIA[proveedor.categoria]?.texto ?? proveedor.categoria}
                    </span>
                ) : (
                    <span className="text-gray-400">—</span>
                )}
            </td>
            <td className="px-4 py-3 text-right text-sm text-gray-600 tabular-nums">{proveedor.articulos}</td>
            {conMoneda && (
                <td className="px-4 py-3 text-sm text-gray-600">
                    {proveedor.moneda ?? 'ARS'}
                    {proveedor.gastos && proveedor.gastos.length > 0 && (
                        <span className="block text-xs text-gray-500" title={proveedor.gastos.map((g) => `${g.nombre} ${g.porcentaje.replace('.', ',')} %`).join(' → ')}>
                            +{(proveedor.recargo ?? '0').replace('.', ',')} % de gastos ({proveedor.gastos.length})
                        </span>
                    )}
                </td>
            )}
            <td className="px-4 py-3">
                <span
                    className={`inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium ${proveedor.activo ? 'bg-green-50 text-green-700' : 'bg-gray-100 text-gray-500'}`}
                >
                    {proveedor.activo ? 'Activo' : 'Inactivo'}
                </span>
            </td>
            <td className="px-4 py-3 text-right whitespace-nowrap">
                {onEliminar && !editando && (
                    <button
                        type="button"
                        onClick={onEliminar}
                        className="mr-2 rounded-lg border border-fuchsia-300 px-3 py-1 text-xs font-medium text-fuchsia-700 hover:bg-fuchsia-50"
                    >
                        Eliminar
                    </button>
                )}
                {puedeEditar && conMoneda && !editando && (
                    <button
                        type="button"
                        onClick={onCostos}
                        className="mr-2 rounded-lg border border-gray-300 px-3 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50"
                    >
                        Moneda y gastos
                    </button>
                )}
                {puedeEditar && !editando && (
                    <button
                        type="button"
                        onClick={() => setEditando(true)}
                        className="mr-2 rounded-lg border border-gray-300 px-3 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50"
                    >
                        Editar
                    </button>
                )}
                {puedeEditar && (
                    <button
                        type="button"
                        onClick={() => router.patch(route('panel.proveedores.toggle', proveedor.id), {}, { preserveScroll: true })}
                        className="rounded-lg border border-gray-200 px-3 py-1 text-xs font-medium text-gray-500 hover:bg-gray-50"
                    >
                        {proveedor.activo ? 'Desactivar' : 'Activar'}
                    </button>
                )}
            </td>
        </tr>
    );
}

type Filtros = { buscar: string; por_pagina: number };

/** MODO AVATAR: elimina el proveedor y sus vínculos con artículos (el servidor no lo permite si tiene dinero registrado). */
export function ModalEliminarProveedor({
    proveedor,
    onClose,
    volverALista = false,
}: {
    proveedor: Pick<Proveedor, 'id' | 'nombre' | 'articulos'>;
    onClose: () => void;
    /** Desde la ficha: al eliminarlo, vuelve a la lista (la ficha ya no existe). */
    volverALista?: boolean;
}) {
    const form = useForm({ motivo: '', confirmacion: '' });
    const listo = form.data.motivo.trim().length >= 5 && form.data.confirmacion.trim().toUpperCase() === proveedor.nombre.toUpperCase();
    const errores = form.errors as Record<string, string | undefined>;
    return (
        <Modal abierto titulo="Eliminar proveedor (MODO AVATAR)" onClose={onClose}>
            <div className="space-y-3 text-sm text-gray-700">
                <p className="text-xs text-gray-600">
                    Se borra {proveedor.nombre}
                    {proveedor.articulos > 0 ? ` y su vínculo con ${proveedor.articulos} artículos (los artículos no se tocan)` : ''}. Los repuestos y
                    gastos recurrentes que lo nombran quedan sin proveedor. Con cuenta corriente o gastos registrados no se puede: desactivalo. No se
                    puede deshacer.
                </p>
                <Campo label="Motivo" error={errores.motivo}>
                    <input value={form.data.motivo} onChange={(e) => form.setData('motivo', e.target.value)} className={inputClase} maxLength={450} />
                </Campo>
                <Campo label={`Escribí ${proveedor.nombre} para confirmar`} error={errores.confirmacion}>
                    <input value={form.data.confirmacion} onChange={(e) => form.setData('confirmacion', e.target.value)} className={inputClase} />
                </Campo>
                <div className="flex flex-col-reverse gap-2 pt-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button
                        type="button"
                        onClick={() =>
                            form.delete(route('panel.avatar.proveedores.eliminar', { proveedor: proveedor.id, ...(volverALista ? { volver: 'lista' } : {}) }), {
                                preserveScroll: true,
                                onSuccess: onClose,
                            })
                        }
                        disabled={form.processing || !listo}
                        className={botonPrimario}
                    >
                        {form.processing ? 'Procesando…' : 'Eliminar proveedor'}
                    </button>
                </div>
            </div>
        </Modal>
    );
}

/** Moneda del proveedor y gastos en % que se encadenan en orden (ej. envío y después la comisión sobre producto + envío). */
function ModalCostos({ proveedor, monedas, onClose }: { proveedor: Proveedor; monedas: Record<string, string>; onClose: () => void }) {
    const form = useForm<{ moneda: string; gastos: Gasto[] }>({ moneda: proveedor.moneda ?? 'ARS', gastos: proveedor.gastos ?? [] });
    const errores = form.errors as Record<string, string | undefined>;
    const factor = form.data.gastos.reduce((f, g) => f * (1 + (Number(g.porcentaje.replace(',', '.')) || 0) / 100), 1);
    const cambiar = (i: number, cambio: Partial<Gasto>) => form.setData('gastos', form.data.gastos.map((g, j) => (j === i ? { ...g, ...cambio } : g)));
    return (
        <Modal abierto titulo={`Moneda y gastos de ${proveedor.nombre}`} onClose={onClose}>
            <div className="space-y-3">
                <Campo label="Moneda de sus precios" error={errores.moneda}>
                    <select value={form.data.moneda} onChange={(e) => form.setData('moneda', e.target.value)} className={inputClase}>
                        {Object.entries(monedas).map(([c, n]) => (
                            <option key={c} value={c}>
                                {n}
                            </option>
                        ))}
                    </select>
                </Campo>
                <div>
                    <p className="text-sm font-medium text-gray-700">Gastos (se suman en orden, cada uno sobre el anterior)</p>
                    {form.data.gastos.map((g, i) => (
                        <div key={i} className="mt-2 flex items-start gap-2">
                            <div className="flex-1">
                                <input value={g.nombre} onChange={(e) => cambiar(i, { nombre: e.target.value })} placeholder="Ej. Envío DHL" className={inputClase} maxLength={100} />
                                {errores[`gastos.${i}.nombre`] && <span className="text-xs text-red-500">{errores[`gastos.${i}.nombre`]}</span>}
                            </div>
                            <div className="w-28">
                                <input
                                    value={g.porcentaje}
                                    onChange={(e) => cambiar(i, { porcentaje: e.target.value.replace(/[^\d.,]/g, '') })}
                                    placeholder="%"
                                    inputMode="decimal"
                                    className={inputClase}
                                />
                                {errores[`gastos.${i}.porcentaje`] && <span className="text-xs text-red-500">{errores[`gastos.${i}.porcentaje`]}</span>}
                            </div>
                            <button
                                type="button"
                                onClick={() => form.setData('gastos', form.data.gastos.filter((_, j) => j !== i))}
                                className={botonSecundario}
                                aria-label={`Quitar ${g.nombre || 'gasto'}`}
                            >
                                ✕
                            </button>
                        </div>
                    ))}
                    <button
                        type="button"
                        onClick={() => form.setData('gastos', [...form.data.gastos, { nombre: '', porcentaje: '' }])}
                        className="mt-2 text-sm font-medium text-brand-600 hover:underline"
                    >
                        + Agregar gasto
                    </button>
                    <p className="mt-2 text-xs text-gray-500">
                        Total de gastos: +{((factor - 1) * 100).toFixed(2).replace('.', ',')} % sobre el precio del proveedor. El costo en pesos usa el
                        valor actual de la divisa.
                    </p>
                </div>
                <div className="flex flex-col-reverse gap-2 pt-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button
                        type="button"
                        onClick={() => form.put(route('panel.proveedores.costos', proveedor.id), { preserveScroll: true, onSuccess: onClose })}
                        disabled={form.processing}
                        className={botonPrimario}
                    >
                        {form.processing ? 'Guardando…' : 'Guardar'}
                    </button>
                </div>
            </div>
        </Modal>
    );
}

export default function Index({
    proveedores,
    filtros,
    monedas = null,
}: {
    proveedores: Paginado<Proveedor>;
    filtros: Filtros;
    /** Peso y divisas activas (null sin la migración de moneda y gastos). */
    monedas?: Record<string, string> | null;
}) {
    const [costos, setCostos] = useState<Proveedor | null>(null);
    const [eliminar, setEliminar] = useState<Proveedor | null>(null);
    const avatarActivo = Boolean(usePage().props.avatar?.activo);
    const [modo, setModo] = useModoVista('proveedores', 'detalles');
    const [buscar, setBuscar] = useState(filtros.buscar);

    const aplicar = (cambios: Partial<Filtros> & { page?: number }) => {
        const params = { ...filtros, page: 1, ...cambios };
        const limpios = Object.fromEntries(Object.entries(params).filter(([, v]) => v !== '' && v !== null));
        router.get(route('panel.proveedores.index'), limpios, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            only: ['proveedores', 'filtros'],
        });
    };

    // Buscador: espera 400 ms después de la última tecla.
    useAlEscribir(buscar, () => aplicar({ buscar }));

    const vacio = filtros.buscar === '' && proveedores.total === 0 ? 'Todavía no hay proveedores.' : 'No hay proveedores con ese nombre.';
    const registros: Registro[] = proveedores.data.map((p) => ({
        id: p.id,
        titulo: p.nombre,
        href: route('panel.proveedores.show', p.id),
        subtitulo: p.articulos === 1 ? '1 artículo' : `${p.articulos} artículos`,
        icono: <Truck />,
        etiquetas: [
            { texto: p.activo ? 'Activo' : 'Inactivo', clase: p.activo ? 'bg-green-50 text-green-700' : 'bg-gray-100 text-gray-500' },
            ...(p.categoria && CATEGORIA[p.categoria] ? [CATEGORIA[p.categoria]] : []),
        ],
        datos: [
            { etiqueta: 'Número', valor: <Numero contacto={p.contacto} /> },
            { etiqueta: 'Ubicación', valor: p.ubicacion ?? '—' },
            { etiqueta: 'Artículos', valor: p.articulos },
            ...(monedas ? [{ etiqueta: 'Moneda', valor: `${p.moneda ?? 'ARS'}${p.gastos?.length ? ` +${(p.recargo ?? '0').replace('.', ',')} %` : ''}` }] : []),
        ],
    }));

    // flash.success = mensaje que deja Laravel después de crear/editar/activar.
    const { flash } = usePage().props;
    // Etapa 16A: crear, editar y activar exigen "proveedores.editar".
    const puedeEditar = usePuede()('proveedores.editar');
    // Formulario de alta (arriba de la tabla); se vacía al crear con éxito.
    const { data, setData, post, processing, errors, reset } = useForm({ nombre: '' });

    const crear = (e: FormEvent) => {
        e.preventDefault();
        post(route('panel.proveedores.store'), { preserveScroll: true, onSuccess: () => reset() });
    };

    return (
        <AdminLayout title="Proveedores">
            <div id="listado-proveedores" className="scroll-mt-20 rounded-2xl border border-gray-200 bg-white">
                <div className="flex flex-col gap-4 border-b border-gray-200 p-5 md:p-6">
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <h2 className="text-lg font-semibold text-gray-800">Proveedores</h2>
                            <p className="text-sm text-gray-500">
                                El precio de cada proveedor se carga en el formulario de cada artículo, en la moneda del proveedor; el costo en pesos suma sus
                                gastos.
                            </p>
                        </div>
                        <div className="flex items-center gap-3">
                            {flash.success && <span className="text-sm text-green-700">{flash.success}</span>}
                            <SelectorVista modo={modo} onCambiar={setModo} />
                        </div>
                    </div>
                    <input
                        type="search"
                        value={buscar}
                        onChange={(e) => setBuscar(e.target.value)}
                        placeholder="Buscar proveedor…"
                        aria-label="Buscar proveedor"
                        className={`${inputFiltro} w-full`}
                    />
                    {puedeEditar && (
                        <form onSubmit={crear} className="flex flex-wrap items-start gap-2">
                            <div>
                                <input
                                    value={data.nombre}
                                    onChange={(e) => setData('nombre', e.target.value)}
                                    placeholder="Nombre del proveedor"
                                    className={inputFiltro}
                                />
                                {errors.nombre && <span className="mt-1 block text-xs text-red-500">{errors.nombre}</span>}
                            </div>
                            <button
                                type="submit"
                                disabled={processing}
                                className="rounded-lg bg-brand-500 px-4 py-2 text-sm font-medium text-white shadow-theme-xs hover:bg-brand-600 disabled:opacity-60"
                            >
                                Agregar proveedor
                            </button>
                        </form>
                    )}
                </div>

                <div className="border-b border-gray-100 px-4 py-2.5 sm:px-6">
                    <Paginacion pagina={proveedores} onIr={(page) => aplicar({ page })} nombre={['proveedor', 'proveedores']} ubicacion="arriba" />
                </div>

                <VistaRegistros
                    modo={modo}
                    registros={registros}
                    vacio={vacio}
                    detalles={
                        <div className="custom-scrollbar overflow-x-auto">
                            <table className="w-full min-w-[800px]">
                                <thead className="border-b border-gray-200 bg-gray-50">
                                    <tr>
                                        <th className="px-4 py-3 text-left text-xs font-medium text-gray-500">Nombre</th>
                                        <th className="px-4 py-3 text-left text-xs font-medium text-gray-500">Número</th>
                                        <th className="px-4 py-3 text-left text-xs font-medium text-gray-500">Ubicación</th>
                                        <th className="px-4 py-3 text-left text-xs font-medium text-gray-500">Categoría</th>
                                        <th className="px-4 py-3 text-right text-xs font-medium text-gray-500">Artículos</th>
                                        {monedas && <th className="px-4 py-3 text-left text-xs font-medium text-gray-500">Moneda y gastos</th>}
                                        <th className="px-4 py-3 text-left text-xs font-medium text-gray-500">Estado</th>
                                        <th className="px-4 py-3 text-right text-xs font-medium text-gray-500">Acciones</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-gray-100">
                                    {proveedores.data.map((p) => (
                                        <FilaProveedor key={p.id} proveedor={p} puedeEditar={puedeEditar} conMoneda={monedas !== null} onCostos={() => setCostos(p)} onEliminar={avatarActivo ? () => setEliminar(p) : null} />
                                    ))}
                                    {proveedores.data.length === 0 && (
                                        <tr>
                                            <td colSpan={monedas ? 8 : 7} className="px-4 py-10 text-center text-sm text-gray-500">
                                                {vacio}
                                            </td>
                                        </tr>
                                    )}
                                </tbody>
                            </table>
                        </div>
                    }
                />

                <Paginacion
                    pagina={proveedores}
                    onIr={(page) => aplicar({ page })}
                    nombre={['proveedor', 'proveedores']}
                    porPagina={{ valor: filtros.por_pagina, onCambiar: (n) => aplicar({ por_pagina: n }) }}
                    ancla="listado-proveedores"
                />
            </div>
            {eliminar && <ModalEliminarProveedor proveedor={eliminar} onClose={() => setEliminar(null)} />}
            {costos && monedas && <ModalCostos proveedor={costos} monedas={monedas} onClose={() => setCostos(null)} />}
        </AdminLayout>
    );
}
