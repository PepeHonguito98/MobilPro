/**
 * Etapa 22: bandeja de solicitudes de aprobación (pactos y datos protegidos).
 * Pendientes, aclaraciones, aprobadas y rechazadas, con el dato original, quién lo fijó y
 * con qué nivel, el cambio pedido, quién lo pidió, el motivo y la resolución.
 * Quien supervisa, pacta o resuelve ve todas; el resto, las suyas.
 */
import { router } from '@inertiajs/react';
import { route } from 'ziggy-js';
import { AvisoExito } from '@/components/clientes/ui';
import { Paginacion } from '@/components/finanzas/Comun';
import { ListaSolicitudes } from '@/components/ordenes/PactoOrden';
import AdminLayout from '@/layouts/AdminLayout';
import type { Paginado } from '@/types/inventario';
import type { Solicitud } from '@/types/pactos';

type Props = {
    solicitudes: Paginado<Solicitud>;
    filtros: { estado: string; ambito: string };
    estados: Record<string, string>;
    ambitos: Record<string, string>;
    conteos: Record<string, number>;
    todas: boolean;
    demo: boolean;
};

export default function Index({ solicitudes, filtros, estados, ambitos, conteos, todas, demo }: Props) {
    const ir = (cambios: Partial<Props['filtros']> & { page?: number }) =>
        router.get(route('panel.solicitudes'), { ...filtros, ...cambios }, { preserveState: true, preserveScroll: true, replace: true });

    return (
        <AdminLayout title="Solicitudes">
            <AvisoExito />
            <div className="mb-4">
                <h2 className="text-xl font-semibold text-gray-800">Solicitudes de aprobación</h2>
                <p className="text-sm text-gray-500">
                    {todas ? 'Todas las solicitudes del taller.' : 'Las solicitudes que pediste vos.'} Un cambio pedido no se aplica hasta que alguien con
                    autoridad lo aprueba.
                    {demo && ' Estás viendo la base de demostración.'}
                </p>
            </div>

            <div className="mb-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div role="tablist" aria-label="Estado" className="flex flex-wrap gap-1.5">
                    {Object.entries(estados).map(([clave, texto]) => (
                        <button
                            key={clave}
                            type="button"
                            role="tab"
                            aria-selected={filtros.estado === clave}
                            onClick={() => ir({ estado: clave, page: 1 })}
                            className={`rounded-full border px-3 py-1 text-sm font-medium ${
                                filtros.estado === clave ? 'border-brand-500 bg-brand-50 text-brand-700' : 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50'
                            }`}
                        >
                            {texto}
                            <span className="ml-1.5 text-xs text-gray-500">{conteos[clave] ?? 0}</span>
                        </button>
                    ))}
                </div>
                {Object.keys(ambitos).length > 0 && (
                    <label className="flex items-center gap-2 text-sm text-gray-600">
                        Tipo
                        <select
                            value={filtros.ambito}
                            onChange={(e) => ir({ ambito: e.target.value, page: 1 })}
                            className="h-9 rounded-lg border border-gray-300 bg-white px-2 text-sm text-gray-700"
                        >
                            {Object.entries(ambitos).map(([clave, texto]) => (
                                <option key={clave} value={clave}>
                                    {texto}
                                </option>
                            ))}
                        </select>
                    </label>
                )}
            </div>

            <div className="rounded-2xl border border-gray-200 bg-white">
                <div className="p-4 md:p-5">
                    {solicitudes.data.length === 0 ? (
                        <p className="text-sm text-gray-500">No hay solicitudes en esta vista.</p>
                    ) : (
                        <ListaSolicitudes solicitudes={solicitudes.data} conOrden />
                    )}
                </div>
                <Paginacion datos={solicitudes} onPagina={(page) => ir({ page })} />
            </div>
        </AdminLayout>
    );
}
