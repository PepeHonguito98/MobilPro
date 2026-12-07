/**
 * Ficha de un equipo para la venta (se abre al tocar el modelo en el listado).
 * Solo lectura: muestra únicamente lo informado. "Editar" abre el formulario existente.
 */
import { Dialog, DialogBackdrop, DialogPanel, DialogTitle } from '@headlessui/react';
import { Link } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { route } from 'ziggy-js';
import { usePuede } from '@/lib/permisos';
import { ESTADOS_STOCK_EQUIPO, capacidad, precioEquipo } from '@/types/equipos';
import type { EquipoListado } from '@/types/equipos';
import { FotoFicha } from '@/components/inventario/Unificado';

type Props = {
    equipo: EquipoListado | null;
    volver: string;
    onClose: () => void;
};

function Dato({ etiqueta, children }: { etiqueta: string; children: ReactNode }) {
    return (
        <div className="min-w-0">
            <dt className="text-xs text-gray-500">{etiqueta}</dt>
            <dd className="text-sm font-medium break-words text-gray-800">{children}</dd>
        </div>
    );
}

const sinDato = <span className="font-normal text-gray-400">Sin informar</span>;

export default function DetalleEquipo({ equipo: e, volver, onClose }: Props) {
    const puede = usePuede();
    const puedeEditar = puede('equipos.editar'); // etapa 16A
    const verPrecios = puede('inventario.precios'); // etapa 16B
    return (
        <Dialog open={e !== null} onClose={onClose} className="relative z-[60]">
            <DialogBackdrop className="fixed inset-0 bg-gray-900/50" />
            <div className="fixed inset-0 w-screen overflow-y-auto">
                <div className="flex min-h-full items-start justify-center p-2 sm:items-center sm:p-6">
                    {e && (
                        <DialogPanel className="flex max-h-[calc(100dvh-1rem)] w-full max-w-xl flex-col overflow-hidden rounded-2xl bg-white shadow-theme-lg sm:max-h-[calc(100dvh-3rem)]">
                            <div className="flex items-start justify-between gap-3 border-b border-gray-200 px-4 py-4 sm:px-6">
                                <div className="min-w-0">
                                    <DialogTitle className="text-base font-semibold break-words text-gray-800 sm:text-lg">{e.nombre}</DialogTitle>
                                    {e.variante && <p className="text-sm text-gray-500">{e.variante}</p>}
                                    <p className="mt-1 flex items-center gap-1.5 text-xs text-gray-600">
                                        <span className={`size-2.5 rounded-full ${ESTADOS_STOCK_EQUIPO[e.estado].punto}`} aria-hidden="true" />
                                        {ESTADOS_STOCK_EQUIPO[e.estado].texto}
                                    </p>
                                </div>
                                <button
                                    type="button"
                                    onClick={onClose}
                                    aria-label="Cerrar"
                                    className="flex size-9 shrink-0 items-center justify-center rounded-full bg-gray-100 text-gray-500 hover:bg-gray-200 hover:text-gray-700"
                                >
                                    ✕
                                </button>
                            </div>

                            <div className="space-y-4 overflow-y-auto px-4 py-4 sm:px-6">
                                <FotoFicha foto={e.foto} alt={e.nombre} />
                                {e.requiere_revision && (
                                    <p className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">
                                        <span className="font-semibold">A revisar.</span> {e.motivo_revision ?? ''}
                                    </p>
                                )}
                                <dl className="grid grid-cols-2 gap-3 sm:grid-cols-3">
                                    <Dato etiqueta="Marca">{e.marca}</Dato>
                                    <Dato etiqueta="Modelo">{e.modelo}</Dato>
                                    <Dato etiqueta="Nuevo / usado">{e.condicion ? (e.condicion === 'nuevo' ? 'Nuevo' : 'Usado') : sinDato}</Dato>
                                    <Dato etiqueta="Almacenamiento">{e.almacenamiento_gb ? capacidad(e.almacenamiento_gb) : sinDato}</Dato>
                                    <Dato etiqueta="RAM">{e.ram_gb ? `${e.ram_gb} GB` : sinDato}</Dato>
                                    {verPrecios && <Dato etiqueta="Precio de venta">{precioEquipo(e.precio)}</Dato>}
                                    <Dato etiqueta="Stock">{e.stock ?? sinDato}</Dato>
                                    <Dato etiqueta="Stock mínimo">{e.stock_minimo ?? sinDato}</Dato>
                                    {e.bateria !== null && <Dato etiqueta="Batería">{e.bateria} %</Dato>}
                                    {e.estado_fisico && <Dato etiqueta="Estado físico">{e.estado_fisico}</Dato>}
                                    {e.accesorios && <Dato etiqueta="Accesorios">{e.accesorios}</Dato>}
                                </dl>
                                {e.descripcion && (
                                    <section className="border-t border-gray-100 pt-3">
                                        <h3 className="mb-1 text-xs font-semibold tracking-wide text-gray-500 uppercase">Descripción</h3>
                                        <p className="text-sm break-words whitespace-pre-line text-gray-700">{e.descripcion}</p>
                                    </section>
                                )}
                                {e.observaciones && (
                                    <section className="border-t border-gray-100 pt-3">
                                        <h3 className="mb-1 text-xs font-semibold tracking-wide text-gray-500 uppercase">Observaciones</h3>
                                        <p className="text-sm break-words whitespace-pre-line text-gray-700">{e.observaciones}</p>
                                    </section>
                                )}
                            </div>

                            <div className="flex flex-col-reverse gap-2 border-t border-gray-200 px-4 py-3 sm:flex-row sm:justify-end sm:px-6">
                                <button
                                    type="button"
                                    onClick={onClose}
                                    className="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50"
                                >
                                    Cerrar
                                </button>
                                {puedeEditar && (
                                    <Link
                                        href={route('panel.equipos.edit', { equipo: e.id, volver })}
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
