/**
 * Ficha de consulta rápida de un artículo (se abre al tocar el nombre en el listado).
 *
 * - Solo muestra, salvo el proveedor elegido (de él sale el costo), que se cambia acá mismo con «inventario.editar».
 * - Muestra únicamente los datos que existen (sin inventar valores).
 * - "Imprimir etiqueta" (módulos con código de caja) abre las etiquetas de cajas con ese artículo en la lista.
 * - "Editar" lleva al formulario de edición existente, con "volver" para regresar
 *   al listado con los mismos filtros.
 * - En celulares ocupa casi todo el ancho y se desplaza por dentro.
 */
import { Dialog, DialogBackdrop, DialogPanel, DialogTitle } from '@headlessui/react';
import { Link, router } from '@inertiajs/react';
import { Printer } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { route } from 'ziggy-js';
import { Dato } from '@/components/clientes/ui';
import { usePuede } from '@/lib/permisos';
import type { ArticuloListado } from '@/types/inventario';
import BotonEliminarArticulo from '@/components/inventario/EliminarArticulo';
import { GaleriaArticulo } from '@/components/inventario/FotosArticulo';
import ProveedoresArticulo from '@/components/inventario/ProveedoresArticulo';
import { FotoFicha } from '@/components/inventario/Unificado';
import { marcaEnModelo } from '@/lib/nombreEquipo';

type Props = {
    articulo: ArticuloListado | null;
    volver: string;
    onClose: () => void;
    precio: (valor: number) => string;
    estados: Record<ArticuloListado['estado'], { texto: string; clase: string }>;
};

function Seccion({ titulo, children }: { titulo: string; children: ReactNode }) {
    return (
        <section className="border-t border-gray-100 pt-4">
            <h3 className="mb-2 text-xs font-semibold tracking-wide text-gray-500 uppercase">{titulo}</h3>
            {children}
        </section>
    );
}

export default function DetalleArticulo({ articulo, volver, onClose, precio, estados }: Props) {
    const puedeEditar = usePuede()('inventario.editar'); // etapa 16A
    const a = articulo;
    const [guardando, setGuardando] = useState(false);
    const [error, setError] = useState<{ articulo: number; texto: string } | null>(null);
    const elegir = (proveedorId: number) => {
        if (!a || guardando) {
            return;
        }
        router.put(
            route('panel.inventario.proveedor', a.id),
            { proveedor_id: proveedorId },
            {
                preserveState: true,
                preserveScroll: true,
                onStart: () => {
                    setGuardando(true);
                    setError(null);
                },
                onError: (e) => setError({ articulo: a.id, texto: e.proveedor_id ?? 'No se pudo cambiar el proveedor.' }),
                onFinish: () => setGuardando(false),
            },
        );
    };
    const principal = a?.detalle.compatibles.find((c) => c.principal) ?? null;

    return (
        <Dialog open={a !== null} onClose={onClose} className="relative z-[60]">
            <DialogBackdrop className="fixed inset-0 bg-gray-900/50" />
            <div className="fixed inset-0 w-screen overflow-y-auto">
                <div className="flex min-h-full items-start justify-center p-2 sm:items-center sm:p-6">
                    {a && (
                        <DialogPanel className="flex max-h-[calc(100dvh-1rem)] w-full max-w-2xl flex-col overflow-hidden rounded-2xl bg-white shadow-theme-lg sm:max-h-[calc(100dvh-3rem)]">
                            {/* Encabezado: nombre completo y cierre */}
                            <div className="flex items-start justify-between gap-3 border-b border-gray-200 px-4 py-4 sm:px-6">
                                <div className="min-w-0">
                                    <DialogTitle className="text-base font-semibold break-words text-gray-800 sm:text-lg">
                                        {a.nombre.texto}
                                    </DialogTitle>
                                    <span className={`mt-1 inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium ${estados[a.estado].clase}`}>
                                        {estados[a.estado].texto}
                                    </span>
                                </div>
                                <button
                                    type="button"
                                    onClick={onClose}
                                    aria-label="Cerrar"
                                    className="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-gray-100 text-gray-500 hover:bg-gray-200 hover:text-gray-700"
                                >
                                    ✕
                                </button>
                            </div>

                            {/* Contenido desplazable */}
                            <div className="space-y-4 overflow-y-auto px-4 py-4 sm:px-6">
                                {a.fotos.length > 0 ? (
                                    <GaleriaArticulo key={a.id} fotos={a.fotos} alt={a.nombre.texto} />
                                ) : (
                                    <FotoFicha foto={a.foto} alt={a.nombre.texto} />
                                )}
                                <dl className="grid grid-cols-2 gap-3 sm:grid-cols-3">
                                    <Dato etiqueta="Marca">{a.marca || '—'}</Dato>
                                    <Dato etiqueta="Modelo principal">
                                        {principal ? principal.modelo : <span className="font-normal text-gray-500">Sin asignar</span>}
                                    </Dato>
                                    {a.detalle.codigo && <Dato etiqueta="Código interno">{a.detalle.codigo}</Dato>}
                                </dl>

                                <Seccion titulo={a.precio !== null ? 'Precio y stock' : 'Stock'}>
                                    <dl className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                                        {/* Etapa 16B: sin "inventario.precios" el precio no llega del servidor. */}
                                        {a.precio !== null && <Dato etiqueta="Precio de venta">{precio(a.precio)}</Dato>}
                                        <Dato etiqueta="Stock actual">{a.stock}</Dato>
                                        <Dato etiqueta="Stock mínimo">{a.stock_minimo}</Dato>
                                        <Dato etiqueta="En camino">{a.en_camino}</Dato>
                                    </dl>
                                </Seccion>

                                {/* Marco siempre está definido; calidad y color solo si hay dato. */}
                                <Seccion titulo="Características">
                                    <dl className="grid grid-cols-2 gap-3 sm:grid-cols-3">
                                        {a.calidad && <Dato etiqueta="Calidad">{a.calidad}</Dato>}
                                        <Dato etiqueta="Marco">{a.con_marco ? 'Con marco' : 'Sin marco'}</Dato>
                                        {a.color && <Dato etiqueta="Color">{a.color}</Dato>}
                                    </dl>
                                </Seccion>

                                <Seccion titulo={`Dispositivos compatibles (${a.detalle.compatibles.length})`}>
                                    {a.detalle.compatibles.length === 0 ? (
                                        <p className="text-sm text-gray-500">Todavía no tiene compatibilidades cargadas.</p>
                                    ) : (
                                        <ul className="divide-y divide-gray-100 rounded-lg border border-gray-200">
                                            {a.detalle.compatibles.map((c) => (
                                                <li key={c.id} className="px-3 py-2">
                                                    <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                                                        {!marcaEnModelo(c.marca, c.modelo) && <span className="text-xs text-gray-500">{c.marca}</span>}
                                                        <span className="text-sm font-medium text-gray-800">{c.modelo}</span>
                                                        {c.principal && (
                                                            <span className="rounded-full bg-brand-50 px-2 py-0.5 text-[11px] font-medium text-brand-600">
                                                                Principal
                                                            </span>
                                                        )}
                                                    </div>
                                                    {c.codigos.length > 0 && (
                                                        <p className="mt-1 text-xs break-words text-gray-500">
                                                            <span className="text-gray-400">Códigos: </span>
                                                            {c.codigos.join(' / ')}
                                                        </p>
                                                    )}
                                                </li>
                                            ))}
                                        </ul>
                                    )}
                                </Seccion>

                                {/* Con stock por proveedor: stock, precio y costo de cada uno, y el traspaso entre proveedores. */}
                                {(a.por_proveedor.length > 0 || (puedeEditar && a.detalle.proveedores.length === 0)) && (
                                    <Seccion titulo={a.por_proveedor.length > 1 ? `Proveedores (${a.por_proveedor.length})` : 'Proveedor'}>
                                        <ProveedoresArticulo articulo={a} precio={precio} />
                                    </Seccion>
                                )}
                                {a.por_proveedor.length === 0 && a.detalle.proveedores.length > 0 && (
                                    <Seccion titulo={a.detalle.proveedores.length > 1 ? `Proveedores (${a.detalle.proveedores.length})` : 'Proveedor'}>
                                        <ul className="divide-y divide-gray-100 rounded-lg border border-gray-200">
                                            {a.detalle.proveedores.map((p) => (
                                                <li key={p.id} className="px-3 py-2 text-sm text-gray-800">
                                                    <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                                                        <span className="font-medium">{p.nombre}</span>
                                                        {p.preferido && (
                                                            <span className="rounded-full bg-brand-50 px-2 py-0.5 text-[11px] font-medium text-brand-600">
                                                                Elegido
                                                            </span>
                                                        )}
                                                        {p.costo !== undefined && (
                                                            <span className="ml-auto text-right">
                                                                {p.costo === null ? (
                                                                    <span className="text-xs text-gray-500">Sin costo cargado</span>
                                                                ) : (
                                                                    <>
                                                                        <span className="font-medium">
                                                                            {p.costo.pesos === null ? 'Falta el valor de la divisa' : precio(Number(p.costo.pesos))}
                                                                        </span>
                                                                        {p.costo.moneda !== 'ARS' && (
                                                                            <span className="ml-1 text-xs text-gray-500">
                                                                                ({p.costo.moneda} {p.costo.precio.replace('.', ',')})
                                                                            </span>
                                                                        )}
                                                                    </>
                                                                )}
                                                            </span>
                                                        )}
                                                        {puedeEditar && !p.preferido && (
                                                            <button
                                                                type="button"
                                                                disabled={guardando}
                                                                onClick={() => elegir(p.id)}
                                                                className={`rounded-lg border border-gray-300 px-2.5 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50 ${p.costo === undefined ? 'ml-auto' : ''}`}
                                                            >
                                                                Elegir
                                                            </button>
                                                        )}
                                                    </div>
                                                    {p.referencia && <span className="block text-xs text-gray-500">Referencia: {p.referencia}</span>}
                                                    {p.observaciones && (
                                                        <span className="block text-xs break-words whitespace-pre-line text-gray-500">
                                                            {p.observaciones}
                                                        </span>
                                                    )}
                                                </li>
                                            ))}
                                        </ul>
                                        {error?.articulo === a.id && <p className="mt-2 text-sm text-error-600">{error.texto}</p>}
                                    </Seccion>
                                )}

                                {a.detalle.descripcion && (
                                    <Seccion titulo="Descripción y observaciones">
                                        <p className="text-sm break-words whitespace-pre-line text-gray-700">{a.detalle.descripcion}</p>
                                    </Seccion>
                                )}
                            </div>

                            {/* Pie: acciones */}
                            <div className="flex flex-col-reverse gap-2 border-t border-gray-200 px-4 py-3 sm:flex-row sm:justify-end sm:px-6">
                                <button
                                    type="button"
                                    onClick={onClose}
                                    className="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50"
                                >
                                    Cerrar
                                </button>
                                <BotonEliminarArticulo
                                    id={a.id}
                                    nombre={a.nombre.texto}
                                    volver={volver}
                                    className="inline-flex items-center justify-center gap-1.5 rounded-lg border border-red-200 px-4 py-2 text-sm font-medium text-red-700 hover:bg-red-50 sm:mr-auto"
                                />
                                {puedeEditar && a.codigo_caja && route().has('panel.inventario.etiquetas') && (
                                    <Link
                                        href={route('panel.inventario.etiquetas', { articulo: a.id })}
                                        onClick={onClose}
                                        className="inline-flex items-center justify-center gap-1.5 rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50"
                                    >
                                        <Printer className="size-4" aria-hidden="true" /> Imprimir etiqueta
                                    </Link>
                                )}
                                {puedeEditar && (
                                    <Link
                                        href={route('panel.inventario.edit', {
                                            articulo: a.id,
                                            volver,
                                        })}
                                        onClick={onClose}
                                        className="rounded-lg bg-brand-500 px-4 py-2 text-center text-sm font-medium text-white shadow-theme-xs hover:bg-brand-600"
                                    >
                                        Editar
                                    </Link>
                                )}
                            </div>
                        </DialogPanel>
                    )}
                </div>
            </div>
        </Dialog>
    );
}
