/**
 * Clientes (/panel/clientes): listado compacto.
 *
 * Lo renderiza ClienteController::index(). Búsqueda (nombre, apellido, teléfono, DNI o CUIT),
 * filtros, orden y paginación los resuelve Laravel; acá solo se muestran.
 * Cada fila: nombre (abre la ficha), contacto principal con sus acciones directas
 * (llamar, WhatsApp…) y el estado de la cuenta corriente con su saldo.
 */
import { Link, router } from '@inertiajs/react';
import { ChevronRight, Plus, User } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import AccionesContacto from '@/components/clientes/AccionesContacto';
import SaldoSeparado from '@/components/clientes/SaldoSeparado';
import { AvisoExito, botonPrimario } from '@/components/clientes/ui';
import FiltrosPanel from '@/components/ui/Filtros';
import Paginacion from '@/components/ui/Paginacion';
import VistaRegistros, { SelectorVista, useModoVista } from '@/components/ui/VistaRegistros';
import type { Registro } from '@/components/ui/VistaRegistros';
import AdminLayout from '@/layouts/AdminLayout';
import { useAlEscribir } from '@/lib/busqueda';
import { usePuede } from '@/lib/permisos';
import { ESTADOS_CUENTA } from '@/types/clientes';
import type { ClienteListado, EstadoCuenta } from '@/types/clientes';
import type { Paginado } from '@/types/inventario';

type Filtros = {
    buscar: string;
    cuenta: '' | EstadoCuenta;
    baja: '' | 'baja' | 'todos';
    orden: 'apellido' | 'nombre' | 'deuda' | 'a_favor' | 'recientes';
    dir: 'asc' | 'desc';
    por_pagina: number;
};

type Props = {
    clientes: Paginado<ClienteListado>;
    filtros: Filtros;
    estados: Record<EstadoCuenta, string>;
    /** null sin la capacidad "cuentas.ver" (etapa 16A): no se muestran saldos. */
    totales: { con_deuda: number; a_favor: number } | null;
};

/** Estado de la cuenta, separado: puede tener dinero a favor y deber a la vez. */
function etiquetasCuenta(c: ClienteListado): { texto: string; clase: string }[] {
    if (!c.cuenta) return [];
    const b = c.billetera;
    const estados: EstadoCuenta[] = b ? [...(Number(b.a_favor) > 0 ? (['a_favor'] as const) : []), ...(Number(b.debe) > 0 ? (['deuda'] as const) : [])] : [];
    return (estados.length > 0 ? estados : [c.cuenta.estado]).map((e) => ESTADOS_CUENTA[e]);
}

const ORDENES: { valor: string; texto: string }[] = [
    { valor: 'apellido:asc', texto: 'Apellido (A→Z)' },
    { valor: 'apellido:desc', texto: 'Apellido (Z→A)' },
    { valor: 'nombre:asc', texto: 'Nombre (A→Z)' },
    { valor: 'deuda:asc', texto: 'Mayor deuda primero' },
    { valor: 'a_favor:asc', texto: 'Más dinero a favor primero' },
    { valor: 'recientes:asc', texto: 'Últimos agregados' },
];

const selectClase =
    'h-10 rounded-lg border border-gray-300 bg-white px-3 text-sm text-gray-700 shadow-theme-xs focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 focus:outline-none';

export default function Index({ clientes, filtros, estados, totales }: Props) {
    const [buscar, setBuscar] = useState(filtros.buscar);
    const puede = usePuede();
    const verCuentas = totales !== null;
    const ordenes = verCuentas ? ORDENES : ORDENES.filter((o) => !o.valor.startsWith('deuda') && !o.valor.startsWith('a_favor'));
    const filtrosActivos = [filtros.cuenta, filtros.baja].filter((v) => v !== '').length;

    const aplicar = (cambios: Partial<Filtros> & { page?: number }) => {
        const params = { ...filtros, page: 1, ...cambios };
        const limpios = Object.fromEntries(Object.entries(params).filter(([, v]) => v !== '' && v !== null));
        // Cambiar solo de página no recalcula los totales: se piden solo los clientes.
        const soloPagina = Object.keys(cambios).every((k) => k === 'page');
        router.get(route('panel.clientes.index'), limpios, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            ...(soloPagina ? { only: ['clientes', 'filtros'] } : {}),
        });
    };

    // Modo de vista; «Detalles» es la lista de siempre (contacto, acciones y cuenta corriente).
    const [modo, setModo] = useModoVista('clientes', 'detalles');

    // Buscador: espera 400 ms después de la última tecla.
    useAlEscribir(buscar, () => aplicar({ buscar }));

    const vacio =
        clientes.total === 0 && filtros.buscar === '' && filtrosActivos === 0
            ? 'Todavía no hay clientes. Usá «Nuevo cliente» para cargar el primero.'
            : 'No hay clientes que coincidan con la búsqueda o los filtros.';

    const registros: Registro[] = clientes.data.map((c) => ({
        id: c.id,
        titulo: c.nombre_completo,
        subtitulo: c.contacto ? `${c.contacto.tipo_texto}: ${c.contacto.valor}` : 'Sin contacto',
        icono: <User />,
        etiquetas: [
            ...(c.dado_de_baja ? [{ texto: 'De baja' }] : []),
            ...etiquetasCuenta(c),
        ],
        destacado: c.cuenta && c.cuenta.estado !== 'sin_movimientos' ? <SaldoSeparado billetera={c.billetera} cuenta={c.cuenta} /> : undefined,
        datos: c.contacto?.etiqueta ? [{ etiqueta: 'Contacto', valor: c.contacto.etiqueta }] : [],
        href: route('panel.clientes.show', c.id),
    }));

    return (
        <AdminLayout title="Clientes">
            <AvisoExito />

            <div id="listado-clientes" className="scroll-mt-20 rounded-2xl border border-gray-200 bg-white">
                <div className="flex flex-col gap-4 border-b border-gray-200 p-5 md:p-6">
                    <div className="flex items-start justify-between gap-3">
                        <div>
                            <h2 className="text-lg font-semibold text-gray-800">Clientes</h2>
                            <p className="text-sm text-gray-500">
                                {clientes.total} {clientes.total === 1 ? 'cliente' : 'clientes'}
                                {totales && totales.con_deuda > 0 && ` · ${totales.con_deuda} con deuda`}
                                {totales && totales.a_favor > 0 && ` · ${totales.a_favor} con dinero a favor`}
                            </p>
                        </div>
                        <div className="flex shrink-0 items-center gap-2">
                            <SelectorVista modo={modo} onCambiar={setModo} />
                            {puede('clientes.crear') && (
                                <Link href={route('panel.clientes.create')} className={`${botonPrimario} shrink-0`}>
                                    <Plus className="size-4" aria-hidden="true" />
                                    <span className="hidden sm:inline">Nuevo cliente</span>
                                </Link>
                            )}
                        </div>
                    </div>

                    {/* Búsqueda (siempre visible) y panel de filtros (etapa 14: componente común) */}
                    <FiltrosPanel
                        activos={filtrosActivos}
                        onLimpiar={() => aplicar({ cuenta: '', baja: '' })}
                        buscador={
                            <input
                                type="search"
                                value={buscar}
                                onChange={(e) => setBuscar(e.target.value)}
                                placeholder="Buscar nombre, teléfono, DNI o CUIT…"
                                aria-label="Buscar cliente"
                                className={`${selectClase} w-full`}
                            />
                        }
                    >
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                            {verCuentas && (
                                <select
                                    value={filtros.cuenta}
                                    aria-label="Filtrar por cuenta corriente"
                                    onChange={(e) => aplicar({ cuenta: e.target.value as Filtros['cuenta'] })}
                                    className={selectClase}
                                >
                                    <option value="">Todas las cuentas</option>
                                    {(Object.keys(estados) as EstadoCuenta[]).map((e) => (
                                        <option key={e} value={e}>
                                            {estados[e]}
                                        </option>
                                    ))}
                                </select>
                            )}
                            <select
                                value={filtros.baja}
                                aria-label="Clientes activos o dados de baja"
                                onChange={(e) => aplicar({ baja: e.target.value as Filtros['baja'] })}
                                className={selectClase}
                            >
                                <option value="">Clientes activos</option>
                                <option value="baja">Dados de baja</option>
                                <option value="todos">Todos</option>
                            </select>
                            <select
                                value={`${filtros.orden}:${filtros.dir}`}
                                aria-label="Ordenar"
                                onChange={(e) => {
                                    const [orden, dir] = e.target.value.split(':') as [Filtros['orden'], Filtros['dir']];
                                    aplicar({ orden, dir });
                                }}
                                className={selectClase}
                            >
                                {ordenes.map((o) => (
                                    <option key={o.valor} value={o.valor}>
                                        {o.texto}
                                    </option>
                                ))}
                            </select>
                        </div>
                    </FiltrosPanel>
                </div>

                <div className="border-b border-gray-100 px-4 py-2.5 sm:px-6">
                    <Paginacion pagina={clientes} onIr={(page) => aplicar({ page })} nombre={['cliente', 'clientes']} ubicacion="arriba" />
                </div>

                <VistaRegistros
                    modo={modo}
                    registros={registros}
                    vacio={vacio}
                    detalles={
                        <ul className="divide-y divide-gray-100">
                            {clientes.data.map((c) => (
                                <li key={c.id} className="flex items-center gap-3 px-4 py-3 sm:px-6">
                                    <Link
                                        href={route('panel.clientes.show', c.id)}
                                        className="group min-w-0 flex-1 focus-visible:rounded focus-visible:ring-2 focus-visible:ring-brand-500/30 focus-visible:outline-none"
                                    >
                                        <span className="flex items-center gap-1.5">
                                            <span className="truncate text-sm font-medium text-gray-800 group-hover:text-brand-600">
                                                {c.nombre_completo}
                                            </span>
                                            {c.dado_de_baja && (
                                                <span className="shrink-0 rounded-full bg-gray-100 px-2 py-0.5 text-[11px] font-medium text-gray-500">
                                                    De baja
                                                </span>
                                            )}
                                        </span>
                                        <span className="block truncate text-xs text-gray-500">
                                            {c.contacto ? (
                                                <>
                                                    {c.contacto.tipo_texto}: {c.contacto.valor}
                                                    {c.contacto.etiqueta && <span className="text-gray-400"> · {c.contacto.etiqueta}</span>}
                                                </>
                                            ) : (
                                                <span className="text-gray-400">Sin contacto</span>
                                            )}
                                        </span>
                                    </Link>
                                    {c.contacto && (
                                        <span className="hidden sm:inline-flex">
                                            <AccionesContacto acciones={c.contacto.acciones} valor={c.contacto.valor} />
                                        </span>
                                    )}
                                    {c.cuenta && (
                                        <div className="flex shrink-0 flex-col items-end gap-0.5 text-right">
                                            <SaldoSeparado billetera={c.billetera} cuenta={c.cuenta} className="text-sm font-medium whitespace-nowrap tabular-nums" />
                                            <span className="flex gap-1">
                                                {etiquetasCuenta(c).map((e) => (
                                                    <span key={e.texto} className={`rounded-full px-2 py-0.5 text-[11px] font-medium ${e.clase}`}>
                                                        {e.texto}
                                                    </span>
                                                ))}
                                            </span>
                                        </div>
                                    )}
                                    <Link
                                        href={route('panel.clientes.show', c.id)}
                                        aria-label={`Ver ficha de ${c.nombre_completo}`}
                                        className="shrink-0 text-gray-400 hover:text-brand-600"
                                    >
                                        <ChevronRight className="size-5" aria-hidden="true" />
                                    </Link>
                                </li>
                            ))}
                            {clientes.data.length === 0 && <li className="px-4 py-10 text-center text-sm text-gray-500">{vacio}</li>}
                        </ul>
                    }
                />

                <Paginacion
                    pagina={clientes}
                    onIr={(page) => aplicar({ page })}
                    nombre={['cliente', 'clientes']}
                    porPagina={{ valor: filtros.por_pagina, onCambiar: (n) => aplicar({ por_pagina: n }) }}
                    ancla="listado-clientes"
                />
            </div>
        </AdminLayout>
    );
}
