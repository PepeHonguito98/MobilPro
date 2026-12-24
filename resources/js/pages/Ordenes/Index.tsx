/**
 * Órdenes de reparación (/panel/ordenes): panel del taller.
 *
 * Etapa 13:
 * - Exactamente cuatro indicadores (Pendientes, En espera, En reparación, Listos para
 *   retirar), cada uno con cantidad, ícono y enlace al listado filtrado por ese grupo.
 * - Debajo, tarjetas compactas de las órdenes que requieren atención (primero las
 *   atrasadas, después las que llevan más tiempo). Cada tarjeta abre la orden.
 * - Búsqueda arriba de todo; al buscar, los resultados quedan justo debajo. El resto de los filtros en un panel
 *   plegable, y «Fallas y trabajos» con casillas en otro. El historial completo sigue en la vista "Todas".
 * Laravel filtra y pagina; acá solo se muestra. Lo atrasado se marca con texto e ícono.
 */
import { Link, router } from '@inertiajs/react';
import { AlertTriangle, CalendarClock, Hourglass, Inbox, PackageCheck, Plus, User, Wrench, X } from 'lucide-react';
import type { ReactNode } from 'react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { AvisoExito, botonPrimario, inputClase } from '@/components/clientes/ui';
import BuscadorOrdenes, { CAMPOS_BUSQUEDA } from '@/components/ordenes/BuscadorOrdenes';
import type { CampoBusqueda } from '@/components/ordenes/BuscadorOrdenes';
import FiltroFallas, { fallasMarcadas } from '@/components/ordenes/FiltroFallas';
import type { OpcionesFallas } from '@/components/ordenes/FiltroFallas';
import { BotonEstrella, ListaEstrellas } from '@/components/ordenes/Estrellas';
import { AvisoPausa, BotonLiberar, ClienteInformadoControl } from '@/components/ordenes/Seguimiento';
import FiltrosPanel from '@/components/ui/Filtros';
import Paginacion from '@/components/ui/Paginacion';
import VistaRegistros, { SelectorVista, useModoVista } from '@/components/ui/VistaRegistros';
import type { Registro } from '@/components/ui/VistaRegistros';
import AdminLayout from '@/layouts/AdminLayout';
import { useAlEscribir } from '@/lib/busqueda';
import { usePuede } from '@/lib/permisos';
import { moneda } from '@/types/clientes';
import type { Paginado } from '@/types/inventario';
import { CLASE_ESTADO, centavos } from '@/types/operaciones';
import type { IndicadorOrdenes, OrdenFila } from '@/types/operaciones';

type Filtros = {
    buscar: string;
    /** Dónde buscar; «todo» por defecto. */
    campo: CampoBusqueda;
    estado: string;
    vista: 'abiertas' | 'atrasadas' | 'todas';
    tecnico: string;
    desde: string;
    hasta: string;
    orden: string;
    grupo: string;
    fallas: string;
    trabajos: string;
    /** Etapa 22: accesos rápidos por responsabilidad. */
    cargo?: string;
};

type Props = {
    ordenes: Paginado<OrdenFila>;
    filtros: Filtros;
    indicadores: IndicadorOrdenes[];
    opciones_fallas: OpcionesFallas;
    atrasadas: number;
    /** Buscando en «En el taller»: entregadas o abandonadas que también coinciden. */
    entregadas_coinciden?: number;
    solicitudes_catalogo: number;
    tecnicos: { id: number; name: string }[];
    estados: Record<string, string>;
    cargos?: { valor: string; texto: string; cantidad: number }[];
};

const ESTILO_GRUPO: Record<IndicadorOrdenes['grupo'], { icono: ReactNode; color: string }> = {
    pendientes: { icono: <Inbox className="size-6" />, color: 'bg-brand-50 text-brand-600' },
    en_espera: { icono: <Hourglass className="size-6" />, color: 'bg-amber-50 text-amber-600' },
    en_reparacion: { icono: <Wrench className="size-6" />, color: 'bg-acento-suave text-acento-texto' },
    listos: { icono: <PackageCheck className="size-6" />, color: 'bg-green-50 text-green-600' },
};

const FILTROS_PLEGABLES: (keyof Filtros)[] = ['estado', 'tecnico', 'desde', 'hasta'];

export default function Index({
    ordenes,
    filtros,
    indicadores,
    opciones_fallas,
    atrasadas,
    entregadas_coinciden = 0,
    solicitudes_catalogo,
    tecnicos,
    estados,
    cargos = [],
}: Props) {
    const puede = usePuede();
    const [buscar, setBuscar] = useState(filtros.buscar);
    const activosPlegables = FILTROS_PLEGABLES.filter((k) => filtros[k] !== '').length + (filtros.vista !== 'abiertas' ? 1 : 0);

    const aplicar = (cambios: Partial<Filtros> & { page?: number }) => {
        const params = { ...filtros, page: 1, ...cambios };
        const limpios = Object.fromEntries(
            Object.entries(params).filter(
                ([k, v]) => v !== '' && v !== null && !(k === 'vista' && v === 'abiertas') && !(k === 'orden' && v === 'atencion') && !(k === 'campo' && v === 'todo'),
            ),
        );
        // Cambiar solo de página no recalcula indicadores ni accesos: se piden solo las órdenes.
        const soloPagina = Object.keys(cambios).every((k) => k === 'page');
        router.get(route('panel.ordenes.index'), limpios, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            ...(soloPagina ? { only: ['ordenes', 'filtros'] } : {}),
        });
    };

    // Modo de vista; «Mosaicos» son las tarjetas de siempre.
    const [modo, setModo] = useModoVista('ordenes', 'mosaicos');

    useAlEscribir(buscar, () => aplicar({ buscar }), 300);

    const registros: Registro[] = ordenes.data.map((o) => ({
        id: o.id,
        titulo: `${o.numero} · ${o.cliente}`,
        subtitulo: o.equipo,
        icono: <Wrench />,
        punto: o.atrasada ? { clase: 'bg-red-500', texto: 'Atrasada' } : null,
        etiquetas: [
            { texto: o.estado_texto, clase: CLASE_ESTADO[o.estado] ?? 'bg-gray-100 text-gray-700' },
            ...(o.estrellas ?? []).map((e) => ({ texto: `★ ${e.nombre}${e.fecha ? ` · ${e.fecha}` : ''}`, clase: 'bg-amber-100 text-amber-900' })),
        ],
        destacado: o.pendiente !== null ? (o.cotizacion?.total ? moneda(o.cotizacion.total) : (o.precio ?? undefined)) : undefined,
        descripcion: o.falla,
        datos: [{ etiqueta: 'Antigüedad', valor: o.antiguedad }],
        href: route('panel.ordenes.show', o.id),
    }));

    const grupoActivo = indicadores.find((i) => i.grupo === filtros.grupo);
    // Con un filtro puesto, la búsqueda se hace dentro de ese filtro: se avisa y se puede quitar.
    const acotada = FILTROS_PLEGABLES.some((k) => filtros[k] !== '') || filtros.vista === 'atrasadas' || filtros.grupo !== '' || !!filtros.cargo || filtros.fallas !== '' || filtros.trabajos !== '';
    const buscando = filtros.buscar !== '';
    const campoElegido = CAMPOS_BUSQUEDA.find((c) => c.valor === filtros.campo);
    const dondeSeBusco = campoElegido && campoElegido.valor !== 'todo' ? ` (buscando por ${campoElegido.texto.toLowerCase()})` : '';
    const marcadas = fallasMarcadas(filtros, opciones_fallas);

    return (
        <AdminLayout title="Órdenes de reparación">
            <AvisoExito />

            <BuscadorOrdenes
                valor={buscar}
                campo={filtros.campo ?? 'todo'}
                // Con texto escrito, cambiar dónde buscar vuelve a buscar.
                onCampo={(campo) => aplicar({ buscar, campo })}
                onCambiar={setBuscar}
                onBuscar={() => aplicar({ buscar })}
            />

            {/* Cuatro indicadores: cada uno lleva al listado de su grupo. Al buscar dejan lugar a los resultados. */}
            <div hidden={buscando} className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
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
            {!buscando && cargos.length > 0 && (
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

            {!buscando && (atrasadas > 0 || solicitudes_catalogo > 0) && (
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

            <div id="listado-ordenes" className="scroll-mt-20 rounded-2xl border border-gray-200 bg-white">
                <div className="space-y-3 border-b border-gray-200 p-4 md:p-5">
                    <div className="flex items-start justify-between gap-3">
                        <div>
                            <h2 className="text-lg font-semibold text-gray-800">{filtros.buscar ? 'Resultados' : grupoActivo ? grupoActivo.texto : 'Requieren atención'}</h2>
                            <p className="text-sm text-gray-500">
                                {ordenes.total} {ordenes.total === 1 ? 'orden' : 'órdenes'}
                                {buscando && !acotada && <span className="hidden sm:inline"> · en todas las órdenes, en cualquier estado</span>}
                                {!filtros.buscar && filtros.orden === 'atencion' && ' · primero las atrasadas y las que llevan más tiempo'}
                            </p>
                        </div>
                        <div className="flex shrink-0 items-center gap-2">
                            <SelectorVista modo={modo} onCambiar={setModo} />
                            {puede('ordenes.crear') && (
                                <Link href={route('panel.ordenes.create')} className={`${botonPrimario} shrink-0`}>
                                    <Plus className="size-4" aria-hidden="true" />
                                    <span className="hidden sm:inline">Nueva orden</span>
                                </Link>
                            )}
                        </div>
                    </div>
                    <FiltrosPanel
                        activos={activosPlegables}
                        onLimpiar={() => {
                            setBuscar('');
                            router.get(route('panel.ordenes.index'), {}, { preserveScroll: true });
                        }}
                        extra={<FiltroFallas elegidas={filtros} opciones={opciones_fallas} onCambiar={aplicar} />}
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

                    {filtros.buscar && acotada && (
                        <p className="flex flex-wrap items-center gap-x-2 text-sm text-gray-600">
                            Buscando solo dentro de los filtros aplicados.
                            <button
                                type="button"
                                onClick={() => aplicar({ buscar, grupo: '', cargo: '', estado: '', tecnico: '', fallas: '', trabajos: '', desde: '', hasta: '', vista: 'abiertas' })}
                                className="min-h-10 font-medium text-brand-600 underline"
                            >
                                Buscar en todas las órdenes
                            </button>
                        </p>
                    )}
                    {entregadas_coinciden > 0 && (
                        <p className="flex flex-wrap items-center gap-x-2 text-sm text-gray-600">
                            {entregadas_coinciden === 1 ? 'Hay 1 entregada que coincide.' : `Hay ${entregadas_coinciden} entregadas que coinciden.`}
                            <button type="button" onClick={() => aplicar({ vista: 'todas' })} className="min-h-10 font-medium text-brand-600 underline">
                                Ver en el historial
                            </button>
                        </p>
                    )}
                    {(grupoActivo || marcadas.length > 0) && (
                        <div className="flex flex-wrap gap-2">
                            {grupoActivo && <Chip texto={grupoActivo.texto} onQuitar={() => aplicar({ grupo: '' })} />}
                            {marcadas.map((m) => (
                                <Chip key={m.clave} texto={m.texto} onQuitar={() => aplicar(m.sin)} />
                            ))}
                        </div>
                    )}
                </div>

                <div className={`border-b border-gray-100 px-4 py-2.5 md:px-5 ${buscando && ordenes.last_page === 1 ? 'hidden' : ''}`}>
                    <Paginacion pagina={ordenes} onIr={(page) => aplicar({ page })} nombre={['orden', 'órdenes']} ubicacion="arriba" />
                </div>

                <VistaRegistros
                    modo={modo}
                    registros={registros}
                    vacio={
                        filtros.buscar
                            ? `Ninguna orden coincide con «${filtros.buscar}»${dondeSeBusco}.`
                            : 'No hay órdenes con estos filtros.'
                    }
                    mosaico={(i) => <TarjetaOrden o={ordenes.data[i]} />}
                    detalles={<TablaOrdenes ordenes={ordenes.data} />}
                />

                <Paginacion pagina={ordenes} onIr={(page) => aplicar({ page })} nombre={['orden', 'órdenes']} ancla="listado-ordenes" />
            </div>
        </AdminLayout>
    );
}

/** Modo «Detalles»: una fila por orden con las columnas principales. */
function TablaOrdenes({ ordenes }: { ordenes: OrdenFila[] }) {
    if (ordenes.length === 0) return <p className="p-6 text-center text-sm text-gray-500">No hay órdenes con estos filtros.</p>;
    return (
        <div className="custom-scrollbar overflow-x-auto">
            <table className="w-full min-w-[760px]">
                <thead className="border-b border-gray-200 bg-gray-50">
                    <tr className="text-left text-xs font-medium text-gray-500">
                        <th className="px-4 py-3">Número</th>
                        <th className="px-4 py-3">Estado</th>
                        <th className="px-4 py-3">Cliente</th>
                        <th className="px-4 py-3">Equipo</th>
                        <th className="px-4 py-3">Falla</th>
                        <th className="px-4 py-3 text-right">Precio</th>
                        <th className="px-4 py-3 text-right">Antigüedad</th>
                        <th className="px-4 py-3">
                            <span className="sr-only">Acciones</span>
                        </th>
                    </tr>
                </thead>
                <tbody className="divide-y divide-gray-100 text-sm text-gray-700">
                    {ordenes.map((o) => {
                        const situacion = o.estado === 'entregado' ? situacionEntrega(o) : null;
                        const precio = o.cotizacion?.total ? moneda(o.cotizacion.total) : (o.precio ?? null);
                        return (
                            <tr key={o.id} className={`group relative hover:bg-gray-50 [&_button]:relative [&_button]:z-10 ${o.atrasada ? 'bg-red-50/40' : ''}`}>
                                <td className="px-4 py-2.5 font-mono font-semibold whitespace-nowrap">
                                    {/* El enlace cubre toda la fila; los botones quedan por encima. */}
                                    <Link
                                        href={route('panel.ordenes.show', o.id)}
                                        className="text-gray-900 group-hover:text-brand-600 group-hover:underline after:absolute after:inset-0"
                                    >
                                        {o.numero}
                                    </Link>
                                </td>
                                <td className="px-4 py-2.5">
                                    <span className="flex flex-wrap gap-1">
                                        <span
                                            className={`rounded-md px-2 py-0.5 text-xs font-bold ${CLASE_ESTADO[o.estado] ?? 'bg-gray-100 text-gray-700'}`}
                                        >
                                            {o.estado_texto}
                                        </span>
                                        {o.pausa && (
                                            <span className="rounded-md bg-amber-100 px-2 py-0.5 text-xs font-bold text-amber-950">
                                                En pausa: {o.pausa.texto}
                                            </span>
                                        )}
                                        {situacion && (
                                            <span className={`rounded-md px-2 py-0.5 text-xs font-bold ${situacion.clase}`}>{situacion.texto}</span>
                                        )}
                                    </span>
                                </td>
                                <td className="max-w-48 truncate px-4 py-2.5 font-medium text-gray-900">{o.cliente}</td>
                                <td className="max-w-48 truncate px-4 py-2.5">{o.equipo}</td>
                                <td className="max-w-64 truncate px-4 py-2.5 text-gray-500">{o.falla}</td>
                                <td className="px-4 py-2.5 text-right whitespace-nowrap tabular-nums">
                                    {o.pendiente !== null ? (precio ?? '—') : ''}
                                </td>
                                <td className="px-4 py-2.5 text-right whitespace-nowrap text-gray-500">{o.antiguedad}</td>
                                <td className="relative z-10 px-4 py-2.5">
                                    <span className="flex flex-wrap items-center gap-2">
                                        {o.estrellas && <BotonEstrella ordenId={o.id} numero={o.numero} estrellas={o.estrellas} compacto />}
                                        {o.puede_liberar && <BotonLiberar orden={o} compacto />}
                                        <ClienteInformadoControl orden={o} dato={o.cliente_informado} compacto />
                                    </span>
                                    {o.estrellas && o.estrellas.length > 0 && <ListaEstrellas estrellas={o.estrellas} />}
                                </td>
                            </tr>
                        );
                    })}
                </tbody>
            </table>
        </div>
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

/** Situación de pago de una orden entregada (con importes visibles). */
export function situacionEntrega(o: OrdenFila): { texto: string; clase: string } | null {
    if (o.pendiente === null || o.pagado === null) return null;
    const debe = centavos(o.pendiente);
    const pago = centavos(o.pagado);
    if (debe <= 0) return { texto: 'Pagada', clase: 'bg-emerald-600 text-white' };
    if (pago > 0) return { texto: 'Pago parcial', clase: 'bg-amber-400 text-amber-950' };
    return { texto: 'Con deuda', clase: 'bg-red-600 text-white' };
}

/**
 * P01 v2: tarjeta de una orden con jerarquía: estado, número, cliente, modelo, precio y falla.
 * Las entregadas muestran además lo cobrado, el medio, el saldo y la fecha de entrega.
 */
function TarjetaOrden({ o }: { o: OrdenFila }) {
    const entregada = o.estado === 'entregado';
    const lista = o.estado === 'listo_para_retirar';
    const situacion = entregada ? situacionEntrega(o) : null;
    const precio = o.cotizacion?.total ? moneda(o.cotizacion.total) : (o.precio ?? null);
    // P01 v3: lista para retirar → verde claro; entregada → gris, con pago y «Sin reparación» en color.
    const fondo = entregada
        ? 'border-gray-400 bg-gray-200'
        : lista
          ? 'border-emerald-400 bg-emerald-100'
          : o.atrasada
            ? 'border-red-200 bg-red-50/40'
            : 'border-gray-200 bg-white';
    // Los botones van fuera del enlace que abre la orden.
    const puede = usePuede();
    const conEstrella = !!o.estrellas && (puede('ordenes.pactar') || o.estrellas.length > 0);
    const acciones = o.puede_liberar || o.cliente_informado || conEstrella;
    return (
        <div className={`flex h-full flex-col rounded-xl border transition-shadow hover:shadow-theme-md ${fondo}`}>
        <Link href={route('panel.ordenes.show', o.id)} className="flex grow flex-col gap-2 p-4">
            <div className="flex flex-wrap items-center gap-1.5">
                {entregada ? (
                    <>
                        <span className="rounded-md bg-gray-700 px-2.5 py-1 text-xs font-extrabold tracking-wide text-white">ENTREGADA</span>
                        {o.entregada?.sin_reparacion && (
                            <span className="rounded-md bg-violet-600 px-2 py-1 text-xs font-bold text-white">Sin reparación</span>
                        )}
                    </>
                ) : lista ? (
                    <span className="rounded-md bg-emerald-600 px-2.5 py-1 text-xs font-extrabold tracking-wide text-white">LISTA PARA RETIRAR</span>
                ) : (
                    <span className={`rounded-md px-2.5 py-1 text-xs font-bold ${CLASE_ESTADO[o.estado] ?? 'bg-gray-100 text-gray-700'}`}>
                        {o.estado_texto}
                    </span>
                )}
                {situacion && <span className={`rounded-md px-2 py-1 text-xs font-bold ${situacion.clase}`}>{situacion.texto}</span>}
                <span className="ml-auto text-xs text-gray-500">{o.antiguedad}</span>
            </div>

            {o.pausa && <AvisoPausa pausa={o.pausa} />}

            <p className="font-mono text-base font-bold text-gray-900">{o.numero}</p>
            <div className="-mt-1 min-w-0">
                <p className="truncate text-base font-semibold text-gray-900">{o.cliente}</p>
                <p className="truncate text-sm font-medium text-gray-700">
                    {o.equipo}
                    {o.no_catalogado && <span className="ml-1 text-xs font-normal text-amber-700">(fuera del catálogo)</span>}
                </p>
            </div>
            {o.pendiente !== null && (
                <p className="text-base font-bold text-gray-900">
                    {precio ?? <span className="text-sm font-medium text-gray-500">Sin precio</span>}
                    {o.cotizacion && o.cotizacion.total && <span className="ml-1 text-xs font-normal text-gray-500">({o.cotizacion.estado})</span>}
                </p>
            )}
            <p className="line-clamp-2 text-xs text-gray-600">{o.falla}</p>

            {entregada && o.entregada && (
                <dl className="grid grid-cols-2 gap-x-3 gap-y-1 rounded-lg bg-white/80 p-2 text-xs ring-1 ring-gray-200">
                    {o.pagado !== null && (
                        <div>
                            <dt className="text-gray-500">Cobrado</dt>
                            <dd className="font-bold text-gray-900">{moneda(o.pagado)}</dd>
                        </div>
                    )}
                    {o.pendiente !== null && (
                        <div>
                            <dt className="text-gray-500">Saldo</dt>
                            <dd className={`font-bold ${centavos(o.pendiente) > 0 ? 'text-red-600' : 'text-gray-900'}`}>
                                {centavos(o.pendiente) > 0 ? `Debe ${moneda(o.pendiente)}` : 'Sin deuda'}
                            </dd>
                        </div>
                    )}
                    {o.entregada.medios.length > 0 && (
                        <div>
                            <dt className="text-gray-500">Medio</dt>
                            <dd className="font-medium text-gray-800">{o.entregada.medios.join(', ')}</dd>
                        </div>
                    )}
                    <div>
                        <dt className="text-gray-500">Entregada</dt>
                        <dd className="font-medium text-gray-800">{o.entregada.fecha}</dd>
                    </div>
                </dl>
            )}

            {!entregada && (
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
                    {o.pendiente !== null && centavos(o.pendiente) > 0 && (
                        <span className="col-span-2 font-medium text-red-600">Debe {moneda(o.pendiente)}</span>
                    )}
                </div>
            )}
        </Link>
            {acciones && (
                <div className="flex flex-wrap items-center gap-2 px-4 pb-4">
                    {o.estrellas && <BotonEstrella ordenId={o.id} numero={o.numero} estrellas={o.estrellas} compacto />}
                    {o.puede_liberar && <BotonLiberar orden={o} compacto />}
                    <ClienteInformadoControl orden={o} dato={o.cliente_informado} compacto />
                    {o.estrellas && o.estrellas.length > 0 && (
                        <div className="w-full">
                            <ListaEstrellas estrellas={o.estrellas} />
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}
