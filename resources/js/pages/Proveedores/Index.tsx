/**
 * Proveedores (/panel/proveedores): lista, alta y edición en la misma página.
 * Los costes por artículo se cargan desde el formulario de cada artículo.
 * Búsqueda por nombre, paginación y modos de vista comunes; la edición en la fila
 * está en el modo «Detalles».
 */
import { router, useForm, usePage } from '@inertiajs/react';
import { Truck } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import type { FormEvent } from 'react';
import { route } from 'ziggy-js';
import Paginacion from '@/components/ui/Paginacion';
import VistaRegistros, { SelectorVista, useModoVista } from '@/components/ui/VistaRegistros';
import type { Registro } from '@/components/ui/VistaRegistros';
import AdminLayout from '@/layouts/AdminLayout';
import { usePuede } from '@/lib/permisos';
import type { Paginado } from '@/types/inventario';

/** Un proveedor tal como lo manda ProveedorController::index(). */
type Proveedor = {
    id: number;
    nombre: string;
    activo: boolean;
    articulos: number;
};

const inputClase =
    'h-10 rounded-lg border border-gray-300 bg-white px-3 text-sm text-gray-700 shadow-theme-xs focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 focus:outline-none';

/**
 * Una fila de la tabla. Al tocar "Editar" el nombre se convierte en un mini
 * formulario en la misma fila; "Cancelar" vuelve al nombre original.
 */
function FilaProveedor({ proveedor, puedeEditar }: { proveedor: Proveedor; puedeEditar: boolean }) {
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
                        <input value={data.nombre} onChange={(e) => setData('nombre', e.target.value)} className={inputClase} />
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
                    proveedor.nombre
                )}
            </td>
            <td className="px-4 py-3 text-right text-sm text-gray-600 tabular-nums">{proveedor.articulos}</td>
            <td className="px-4 py-3">
                <span
                    className={`inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium ${proveedor.activo ? 'bg-green-50 text-green-700' : 'bg-gray-100 text-gray-500'}`}
                >
                    {proveedor.activo ? 'Activo' : 'Inactivo'}
                </span>
            </td>
            <td className="px-4 py-3 text-right whitespace-nowrap">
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

export default function Index({ proveedores, filtros }: { proveedores: Paginado<Proveedor>; filtros: Filtros }) {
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
    const primeraVez = useRef(true);
    useEffect(() => {
        if (primeraVez.current) {
            primeraVez.current = false;
            return;
        }
        const t = setTimeout(() => aplicar({ buscar }), 400);
        return () => clearTimeout(t);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [buscar]);

    const vacio = filtros.buscar === '' && proveedores.total === 0 ? 'Todavía no hay proveedores.' : 'No hay proveedores con ese nombre.';
    const registros: Registro[] = proveedores.data.map((p) => ({
        id: p.id,
        titulo: p.nombre,
        subtitulo: p.articulos === 1 ? '1 artículo' : `${p.articulos} artículos`,
        icono: <Truck />,
        etiquetas: [{ texto: p.activo ? 'Activo' : 'Inactivo', clase: p.activo ? 'bg-green-50 text-green-700' : 'bg-gray-100 text-gray-500' }],
        datos: [{ etiqueta: 'Artículos', valor: p.articulos }],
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
                            <p className="text-sm text-gray-500">El coste en USDT de cada proveedor se carga en el formulario de cada artículo.</p>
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
                        className={`${inputClase} w-full`}
                    />
                    {puedeEditar && (
                        <form onSubmit={crear} className="flex flex-wrap items-start gap-2">
                            <div>
                                <input
                                    value={data.nombre}
                                    onChange={(e) => setData('nombre', e.target.value)}
                                    placeholder="Nombre del proveedor"
                                    className={inputClase}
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
                            <table className="w-full min-w-[500px]">
                                <thead className="border-b border-gray-200 bg-gray-50">
                                    <tr>
                                        <th className="px-4 py-3 text-left text-xs font-medium text-gray-500">Nombre</th>
                                        <th className="px-4 py-3 text-right text-xs font-medium text-gray-500">Artículos</th>
                                        <th className="px-4 py-3 text-left text-xs font-medium text-gray-500">Estado</th>
                                        <th className="px-4 py-3 text-right text-xs font-medium text-gray-500">Acciones</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-gray-100">
                                    {proveedores.data.map((p) => (
                                        <FilaProveedor key={p.id} proveedor={p} puedeEditar={puedeEditar} />
                                    ))}
                                    {proveedores.data.length === 0 && (
                                        <tr>
                                            <td colSpan={4} className="px-4 py-10 text-center text-sm text-gray-500">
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
        </AdminLayout>
    );
}
