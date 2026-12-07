/**
 * Órdenes de reparación (/panel/ordenes): panel del taller.
 *
 * Etapa 13:
 * - Exactamente cuatro indicadores (Pendientes, En espera, En reparación, Listos para
 *   retirar), cada uno con cantidad, ícono y enlace al listado filtrado por ese grupo.
 * - Debajo, tarjetas compactas de las órdenes que requieren atención (primero las
 *   atrasadas, después las que llevan más tiempo). Cada tarjeta abre la orden.
 * - Búsqueda siempre visible; el resto de los filtros (incluido el tipo de trabajo)
 *   en un panel plegable. El historial completo sigue en la vista "Todas".
 * Laravel filtra y pagina; acá solo se muestra. Lo atrasado se marca con texto e ícono.
 */
import { Link, router } from '@inertiajs/react';
import { AlertTriangle, CalendarClock, Hourglass, Inbox, PackageCheck, Plus, User, Wrench, X } from 'lucide-react';
import type { ReactNode } from 'react';
import { useEffect, useRef, useState } from 'react';
import { route } from 'ziggy-js';
import { AvisoExito, botonPrimario, inputClase } from '@/components/clientes/ui';
import FiltrosPanel from '@/components/ui/Filtros';
import AdminLayout from '@/layouts/AdminLayout';
import { usePuede } from '@/lib/permisos';
import { moneda } from '@/types/clientes';
import type { Paginado } from '@/types/inventario';
import { CLASE_ESTADO, centavos } from '@/types/operaciones';
import type { IndicadorOrdenes, OrdenFila } from '@/types/operaciones';

type Filtros = {
    buscar: string;
    estado: string;
    vista: 'abiertas' | 'atrasadas' | 'todas';
    tecnico: string;
    desde: string;
    hasta: string;
    orden: string;
    grupo: string;
    tipo: string;
    /** Etapa 22: accesos rápidos por responsabilidad. */
    cargo?: string;
};

type Props = {
    ordenes: Paginado<OrdenFila>;
    filtros: Filtros;
    indicadores: IndicadorOrdenes[];
    tipos_trabajo: { valor: string; texto: string }[];
    atrasadas: number;
    solicitudes_catalogo: number;
    tecnicos: { id: number; name: string }[];
    estados: Record<string, string>;
    cargos?: { valor: string; texto: string; cantidad: number }[];
};

const ESTILO_GRUPO: Record<IndicadorOrdenes['grupo'], { icono: ReactNode; color: string }> = {
    pendientes: { icono: <Inbox className="size-6" />, color: 'bg-brand-50 text-brand-600' },
    en_espera: { icono: <Hourglass className="size-6" />, color: 'bg-amber-50 text-amber-600' },
    en_reparacion: { icono: <Wrench className="size-6" />, color: 'bg-acento-suave text-acento' },
    listos: { icono: <PackageCheck className="size-6" />, color: 'bg-green-50 text-green-600' },
};

const FILTROS_PLEGABLES: (keyof Filtros)[] = ['estado', 'tecnico', 'desde', 'hasta', 'tipo'];

export default function Index({ ordenes, filtros, indicadores, tipos_trabajo, atrasadas, solicitudes_catalogo, tecnicos, estados, cargos = [] }: Props) {
    const puede = usePuede();
    const [buscar, setBuscar] = useState(filtros.buscar);
    const activosPlegables = FILTROS_PLEGABLES.filter((k) => filtros[k] !== '').length + (filtros.vista !== 'abiertas' ? 1 : 0);

    const aplicar = (cambios: Partial<Filtros> & { page?: number }) => {
        const params = { ...filtros, page: 1, ...cambios };
        const limpios = Object.fromEntries(
            Object.entries(params).filter(
                ([k, v]) => v !== '' && v !== null && !(k === 'vista' && v === 'abiertas') && !(k === 'orden' && v === 'atencion'),
            ),
        );
        router.get(route('panel.ordenes.index'), limpios, { preserveState: true, preserveScroll: true, replace: true });
    };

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

    const grupoActivo = indicadores.find((i) => i.grupo === filtros.grupo);
    const tipoActivo = tipos_trabajo.find((t) => t.valor === filtros.tipo);

    return (
        <AdminLayout title="Órdenes de reparación">
            <AvisoExito />

            {/* Cuatro indicadores: cada uno lleva al listado de su grupo. */}
            <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
                {indicadores.map((i) => {
                    const activo = filtros.grupo === i.grupo;
                    const estilo = ESTILO_GRUPO[i.grupo];
                    return (
                        <Link
                            key={i.grupo}
                            href={route('panel.ordenes.index', activo ? {} : { grupo: i.grupo })}
                            preserveScroll
                            aria-current={activo ? 'true' : undefined}
                            title={`Incluye: ${i.estados.join(', ')}`}
                            className={`flex items-center gap-3 rounded-2xl border bg-white p-4 transition-shadow hover:shadow-theme-md md:p-5 ${
                                activo ? 'border-brand-400 ring-2 ring-brand-400/40' : 'border-gray-200'
                            }`}
                        >
                            <span className={`flex size-11 shrink-0 items-center justify-center rounded-xl md:size-12 ${estilo.color}`}>
                                {estilo.icono}
                            </span>
                            <span className="min-w-0">
                                <span className="block text-2xl font-semibold text-gray-800">{i.cantidad}</span>
                                <span className="block text-sm leading-tight text-gray-600">{i.texto}</span>
                            </span>
                        </Link>
                    );
                })}
            </div>

            {/* Etapa 22: accesos rápidos por responsabilidad (sobre las órdenes en el taller). */}
            {cargos.length > 0 && (
                <nav aria-label="Accesos rápidos" className="mb-4 flex flex-wrap gap-1.5">
                    {cargos.map((c) => {
                        const activo = filtros.cargo === c.valor;
                        return (
                            <button
                                key={c.valor}
                                type="button"
                                aria-pressed={activo}
                                onClick={() => aplicar({ cargo: activo ? '' : c.valor })}
                                className={`rounded-full border px-3 py-1 text-sm font-medium ${
                                    activo ? 'border-brand-500 bg-brand-50 text-brand-700' : 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50'
                                } ${c.valor === 'intervencion' && c.cantidad > 0 && !activo ? 'border-amber-300 text-amber-800' : ''}`}
                            >
                                {c.texto}
                                <span className="ml-1.5 text-xs text-gray-500">{c.cantidad}</span>
                            </button>
                        );
                    })}
                </nav>
            )}

            {(atrasadas > 0 || solicitudes_catalogo > 0) && (
                <div className="mb-4 flex flex-col gap-2 sm:flex-row">
                    {atrasadas > 0 && (
                        <button
                            type="button"
                            onClick={() => aplicar({ vista: filtros.vista === 'atrasadas' ? 'abiertas' : 'atrasadas', estado: '', grupo: '' })}
                            className="flex items-center gap-2 rounded-xl border border-red-200 bg-red-50 px-4 py-2.5 text-left text-sm text-red-800 hover:bg-red-100"
                        >
                            <AlertTriangle className="size-4 shrink-0" aria-hidden="true" />
                            {atrasadas === 1 ? '1 orden atrasada' : `${atrasadas} órdenes atrasadas`}
                            <span className="font-medium underline">{filtros.vista === 'atrasadas' ? 'Ver todas' : 'Ver solo esas'}</span>
                        </button>
                    )}
                    {solicitudes_catalogo > 0 && (
                        <p className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-2.5 text-sm text-amber-800">
                            {solicitudes_catalogo === 1 ? '1 orden' : `${solicitudes_catalogo} órdenes`} con un modelo fuera del catálogo: vinculalo
                            desde la ficha.
                        </p>
                    )}
                </div>
            )}

            <div className="rounded-2xl border border-gray-200 bg-white">
                <div className="space-y-3 border-b border-gray-200 p-4 md:p-5">
                    <div className="flex items-start justify-between gap-3">
                        <div>
                            <h2 className="text-lg font-semibold text-gray-800">{grupoActivo ? grupoActivo.texto : 'Requieren atención'}</h2>
                            <p className="text-sm text-gray-500">
                                {ordenes.total} {ordenes.total === 1 ? 'orden' : 'órdenes'}
                                {filtros.orden === 'atencion' && ' · primero las atrasadas y las que llevan más tiempo'}
                            </p>
                        </div>
                        {puede('ordenes.crear') && (
                            <Link href={route('panel.ordenes.create')} className={`${botonPrimario} shrink-0`}>
                                <Plus className="size-4" aria-hidden="true" />
                                <span className="hidden sm:inline">Nueva orden</span>
                            </Link>
                        )}
                    </div>
                    <FiltrosPanel
                        activos={activosPlegables}
                        onLimpiar={() => {
                            setBuscar('');
                            router.get(route('panel.ordenes.index'), {}, { preserveScroll: true });
                        }}
                        buscador={
                            <input
                                type="search"
                                value={buscar}
                                onChange={(e) => setBuscar(e.target.value)}
                                placeholder="Buscar por número, cliente, teléfono, IMEI o serie…"
                                aria-label="Buscar orden"
                                className={inputClase}
                            />
                        }
                    >
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                            <select
                                value={filtros.vista}
                                onChange={(e) => aplicar({ vista: e.target.value as Filtros['vista'] })}
                                aria-label="Vista"
                                className={inputClase}
                            >
                                <option value="abiertas">En el taller (sin entregar)</option>
                                <option value="atrasadas">Atrasadas</option>
                                <option value="todas">Todas (historial completo)</option>
                            </select>
                            <select
                                value={filtros.estado}
                                onChange={(e) => aplicar({ estado: e.target.value })}
                                aria-label="Estado"
                                className={inputClase}
                            >
                                <option value="">Todos los estados</option>
                                {Object.entries(estados).map(([v, t]) => (
                                    <option key={v} value={v}>
                                        {t}
                                    </option>
                                ))}
                            </select>
                            <select
                                value={filtros.tipo}
                                onChange={(e) => aplicar({ tipo: e.target.value })}
                                aria-label="Tipo de trabajo"
                                className={inputClase}
                            >
                                <option value="">Todos los tipos de trabajo</option>
                                {tipos_trabajo.map((t) => (
                                    <option key={t.valor} value={t.valor}>
                                        {t.texto}
                                    </option>
                                ))}
                            </select>
                            <select
                                value={filtros.tecnico}
                                onChange={(e) => aplicar({ tecnico: e.target.value })}
                                aria-label="Técnico"
                                className={inputClase}
                            >
                                <option value="">Todos los técnicos</option>
                                {tecnicos.map((t) => (
                                    <option key={t.id} value={String(t.id)}>
                                        {t.name}
                                    </option>
                                ))}
                            </select>
                            <label className="flex items-center gap-2 text-xs text-gray-500">
                                Desde
                                <input
                                    type="date"
                                    value={filtros.desde}
                                    onChange={(e) => aplicar({ desde: e.target.value })}
                                    className={inputClase}
                                />
                            </label>
                            <label className="flex items-center gap-2 text-xs text-gray-500">
                                Hasta
                                <input
                                    type="date"
                                    value={filtros.hasta}
                                    onChange={(e) => aplicar({ hasta: e.target.value })}
                                    className={inputClase}
                                />
                            </label>
                            <select
                                value={filtros.orden}
                                onChange={(e) => aplicar({ orden: e.target.value })}
                                aria-label="Orden"
                                className={inputClase}
                            >
                                <option value="atencion">Primero lo que requiere atención</option>
                                <option value="recientes">Más recientes primero</option>
                                <option value="antiguas">Más antiguas primero</option>
                                <option value="estimada">Por entrega estimada</option>
                            </select>
                        </div>
                    </FiltrosPanel>

                    {(grupoActivo || tipoActivo) && (
                        <div className="flex flex-wrap gap-2">
                            {grupoActivo && <Chip texto={grupoActivo.texto} onQuitar={() => aplicar({ grupo: '' })} />}
                            {tipoActivo && <Chip texto={tipoActivo.texto} onQuitar={() => aplicar({ tipo: '' })} />}
                        </div>
                    )}
                </div>

                {ordenes.data.length === 0 ? (
                    <p className="p-6 text-center text-sm text-gray-500">No hay órdenes con estos filtros.</p>
                ) : (
                    <ul className="grid grid-cols-1 gap-3 p-4 sm:grid-cols-2 md:p-5 2xl:grid-cols-3">
                        {ordenes.data.map((o) => (
                            <li key={o.id}>
                                <TarjetaOrden o={o} />
                            </li>
                        ))}
                    </ul>
                )}

                {ordenes.last_page > 1 && (
                    <div className="flex items-center justify-between border-t border-gray-200 px-5 py-3 text-sm">
                        <button
                            type="button"
                            disabled={ordenes.current_page <= 1}
                            onClick={() => aplicar({ page: ordenes.current_page - 1 })}
                            className="rounded-lg border border-gray-300 px-3 py-1.5 disabled:opacity-40"
                        >
                            Anterior
                        </button>
                        <span className="text-gray-600">
                            Página {ordenes.current_page} de {ordenes.last_page}
                        </span>
                        <button
                            type="button"
                            disabled={ordenes.current_page >= ordenes.last_page}
                            onClick={() => aplicar({ page: ordenes.current_page + 1 })}
                            className="rounded-lg border border-gray-300 px-3 py-1.5 disabled:opacity-40"
                        >
                            Siguiente
                        </button>
                    </div>
                )}
            </div>
        </AdminLayout>
    );
}

function Chip({ texto, onQuitar }: { texto: string; onQuitar: () => void }) {
    return (
        <span className="inline-flex items-center gap-1 rounded-full bg-brand-50 py-1 pr-1 pl-3 text-xs font-medium text-brand-700">
            {texto}
            <button type="button" onClick={onQuitar} aria-label={`Quitar filtro ${texto}`} className="rounded-full p-0.5 hover:bg-brand-100">
                <X className="size-3.5" />
            </button>
        </span>
    );
}

/** Tarjeta compacta de una orden: número, cliente, equipo, falla, tipo, estado, antigüedad, fecha, técnico y cotización. */
function TarjetaOrden({ o }: { o: OrdenFila }) {
    return (
        <Link
            href={route('panel.ordenes.show', o.id)}
            className={`flex h-full flex-col gap-2 rounded-xl border p-4 transition-shadow hover:shadow-theme-md ${
                o.atrasada ? 'border-red-200 bg-red-50/40' : 'border-gray-200 bg-white'
            }`}
        >
            <div className="flex items-start justify-between gap-2">
                <div className="min-w-0">
                    <p className="font-mono text-sm font-semibold text-gray-800">{o.numero}</p>
                    <p className="text-xs text-gray-500">{o.antiguedad}</p>
                </div>
                <span className={`shrink-0 rounded-full px-2.5 py-0.5 text-xs font-medium ${CLASE_ESTADO[o.estado] ?? 'bg-gray-100 text-gray-700'}`}>
                    {o.estado_texto}
                </span>
            </div>

            <div className="min-w-0">
                <p className="truncate text-sm font-semibold text-gray-800">{o.cliente}</p>
                <p className="truncate text-sm text-gray-700">
                    {o.equipo}
                    {o.no_catalogado && <span className="ml-1 text-xs font-normal text-amber-700">(fuera del catálogo)</span>}
                </p>
                <p className="line-clamp-2 text-xs text-gray-500">{o.falla}</p>
            </div>

            {o.tipos_trabajo.length > 0 && (
                <div className="flex flex-wrap gap-1">
                    {o.tipos_trabajo.map((t) => (
                        <span key={t} className="rounded-full bg-gray-100 px-2 py-0.5 text-[11px] font-medium text-gray-700">
                            {t}
                        </span>
                    ))}
                </div>
            )}

            <div className="mt-auto grid grid-cols-2 gap-x-3 gap-y-1 border-t border-gray-100 pt-2 text-xs text-gray-600">
                <span className="flex min-w-0 items-center gap-1">
                    <User className="size-3.5 shrink-0" aria-hidden="true" />
                    <span className="truncate">{o.tecnico ?? 'Sin técnico'}</span>
                </span>
                <span className={`flex items-center gap-1 ${o.atrasada ? 'font-semibold text-red-700' : ''}`}>
                    {o.atrasada ? (
                        <AlertTriangle className="size-3.5 shrink-0" aria-hidden="true" />
                    ) : (
                        <CalendarClock className="size-3.5 shrink-0" aria-hidden="true" />
                    )}
                    {o.fecha_estimada ? `${o.atrasada ? 'Atrasada: ' : ''}${o.fecha_estimada}` : 'Sin fecha'}
                </span>
                <span className="col-span-2 flex flex-wrap justify-between gap-1">
                    {/* Etapa 16B: sin "ordenes.importes" llega el estado de la cotización pero no el total. */}
                    {o.cotizacion ? (
                        <span>
                            Cotización:{' '}
                            {o.cotizacion.total !== null ? (
                                <>
                                    <span className="font-medium text-gray-800">{moneda(o.cotizacion.total)}</span> ({o.cotizacion.estado})
                                </>
                            ) : (
                                <span className="font-medium text-gray-800">{o.cotizacion.estado}</span>
                            )}
                        </span>
                    ) : (
                        <span className="text-gray-400">Sin cotizar</span>
                    )}
                    {o.pendiente !== null && centavos(o.pendiente) > 0 && (
                        <span className="font-medium text-red-600">Debe {moneda(o.pendiente)}</span>
                    )}
                </span>
            </div>
        </Link>
    );
}
