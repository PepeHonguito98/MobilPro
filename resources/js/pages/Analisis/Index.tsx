/**
 * Análisis e informes (/panel/analisis) — etapa 14.
 *
 * Resumen del período con datos de la base en uso (la demo, con la simulación activa):
 * ventas y cobros, ventas por día, órdenes (ingresadas, entregadas, abiertas por
 * estado, días promedio), módulos más usados y stock bajo. Solo lectura.
 * El período se elige en el panel «Filtros» (cerrado al entrar).
 */
import { Link, router } from '@inertiajs/react';
import { FlaskConical } from 'lucide-react';
import type { ReactNode } from 'react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { inputClase } from '@/components/clientes/ui';
import { PestanasFinanzas } from '@/components/finanzas/Comun';
import EconomiaPeriodo from '@/components/finanzas/EconomiaPeriodo';
import Filtros from '@/components/ui/Filtros';
import AdminLayout from '@/layouts/AdminLayout';
import { fechaIso } from '@/lib/fecha';
import { usePuede } from '@/lib/permisos';
import { moneda } from '@/types/clientes';
import type { EconomiaPeriodo as EconomiaDatos } from '@/types/finanzas';

type Props = {
    filtros: { desde: string; hasta: string };
    demo: boolean;
    ventas: {
        cantidad: number;
        total: string;
        ticket_promedio: string;
        cobrado_ventas: string;
        cobrado_ordenes: string;
        anuladas: number;
        pendientes: number;
        modulos_vendidos: number;
        equipos_vendidos: number;
    };
    ventas_por_dia: { dia: string; total: string; cantidad: number }[];
    economia: EconomiaDatos;
    ordenes: {
        ingresadas: number;
        entregadas: number;
        dias_promedio: number | null;
        abiertas: { estado: string; texto: string; cantidad: number }[];
        total_abiertas: number;
    };
    modulos_usados: { id: number; nombre: string; reparaciones: number; ventas: number; total: number; stock: number | null }[];
    stock: {
        sin_stock: number;
        bajo: number;
        unidades: number;
        en_camino: number;
        lista_bajo: { id: number; nombre: string; stock: number; stock_minimo: number }[];
    };
};

const fechaCorta = (iso: string) => {
    const [, m, d] = iso.split('-');
    return `${d}/${m}`;
};

export default function Index({ filtros, demo, ventas, ventas_por_dia, economia, ordenes, modulos_usados, stock }: Props) {
    const hoy = new Date();
    // Etapa 16A: sin "inventario.editar" el módulo se abre en el listado (solo consulta).
    const puedeEditar = usePuede()('inventario.editar');
    const enlaceModulo = (id: number, nombre: string) =>
        puedeEditar ? route('panel.inventario.edit', id) : route('panel.inventario', { buscar: nombre });
    const inicioMes = fechaIso(new Date(hoy.getFullYear(), hoy.getMonth(), 1));
    const porDefecto = filtros.desde === inicioMes && filtros.hasta === fechaIso(hoy);

    const aplicar = (cambios: Partial<Props['filtros']>) =>
        router.get(route('panel.analisis'), { ...filtros, ...cambios }, { preserveState: true, preserveScroll: true, replace: true });

    const rango = (dias: number) => {
        const d = new Date(hoy);
        d.setDate(d.getDate() - (dias - 1));
        aplicar({ desde: fechaIso(d), hasta: fechaIso(hoy) });
    };

    return (
        <AdminLayout title="Análisis e informes">
            <PestanasFinanzas actual="panel.analisis" />
            {demo && (
                <div
                    className="mb-4 flex items-start gap-2 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900"
                    role="note"
                >
                    <FlaskConical className="mt-0.5 size-4 shrink-0" aria-hidden />
                    <p>Estos números son de la base de demostración (entorno DEMO), no del negocio real.</p>
                </div>
            )}

            <div className="mb-4 flex flex-col gap-3 rounded-2xl border border-gray-200 bg-white p-4 md:p-5">
                <div className="flex flex-wrap items-baseline justify-between gap-2">
                    <h2 className="text-lg font-semibold text-gray-800">
                        Del {fechaCorta(filtros.desde)} al {fechaCorta(filtros.hasta)}
                    </h2>
                    <p className="text-xs text-gray-500">Las fechas son las de cada operación (hora de Argentina).</p>
                </div>
                <Filtros activos={porDefecto ? 0 : 1} onLimpiar={() => aplicar({ desde: inicioMes, hasta: fechaIso(hoy) })}>
                    <div className="flex flex-col gap-3">
                        <div className="flex flex-wrap gap-2">
                            {[
                                ['Hoy', 1],
                                ['Últimos 7 días', 7],
                                ['Últimos 30 días', 30],
                            ].map(([t, d]) => (
                                <button
                                    key={t}
                                    type="button"
                                    onClick={() => rango(d as number)}
                                    className="rounded-full border border-gray-300 bg-white px-3 py-1 text-sm text-gray-700 hover:bg-gray-100"
                                >
                                    {t}
                                </button>
                            ))}
                            <button
                                type="button"
                                onClick={() => aplicar({ desde: inicioMes, hasta: fechaIso(hoy) })}
                                className="rounded-full border border-gray-300 bg-white px-3 py-1 text-sm text-gray-700 hover:bg-gray-100"
                            >
                                Este mes
                            </button>
                        </div>
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <label className="flex items-center gap-2 text-xs text-gray-500">
                                Desde
                                <input
                                    type="date"
                                    value={filtros.desde}
                                    onChange={(e) => e.target.value && aplicar({ desde: e.target.value })}
                                    className={inputClase}
                                />
                            </label>
                            <label className="flex items-center gap-2 text-xs text-gray-500">
                                Hasta
                                <input
                                    type="date"
                                    value={filtros.hasta}
                                    onChange={(e) => e.target.value && aplicar({ hasta: e.target.value })}
                                    className={inputClase}
                                />
                            </label>
                        </div>
                    </div>
                </Filtros>
            </div>

            {/* Cifras clave */}
            <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
                <Cifra
                    titulo="Vendido"
                    valor={moneda(ventas.total)}
                    detalle={`${ventas.cantidad} ${ventas.cantidad === 1 ? 'venta' : 'ventas'} · ticket ${moneda(ventas.ticket_promedio)}`}
                />
                <Cifra
                    titulo="Cobrado (neto)"
                    valor={moneda(sumar(ventas.cobrado_ventas, ventas.cobrado_ordenes))}
                    detalle={`Ventas ${moneda(ventas.cobrado_ventas)} · Órdenes ${moneda(ventas.cobrado_ordenes)} · dinero que entró`}
                />
                <Cifra titulo="Órdenes ingresadas" valor={String(ordenes.ingresadas)} detalle={`${ordenes.entregadas} entregadas en el período`} />
                <Cifra
                    titulo="Días promedio de reparación"
                    valor={ordenes.dias_promedio === null ? '—' : String(ordenes.dias_promedio).replace('.', ',')}
                    detalle="Desde el ingreso hasta la entrega"
                />
            </div>

            {/* Etapa 17A: valor comercial separado del dinero efectivamente cobrado. */}
            <div className="mb-4">
                <EconomiaPeriodo datos={economia} />
            </div>

            <div className="grid grid-cols-1 gap-4 xl:grid-cols-[1.4fr_1fr]">
                <Panel
                    titulo="Ventas por día"
                    ayuda={`${ventas.modulos_vendidos} módulos y ${ventas.equipos_vendidos} equipos vendidos · ${ventas.pendientes} con pago pendiente · ${ventas.anuladas} anuladas`}
                >
                    <BarrasPorDia dias={ventas_por_dia} />
                </Panel>

                <Panel titulo="Órdenes abiertas ahora" ayuda={`${ordenes.total_abiertas} en el taller (sin entregar ni cancelar)`}>
                    {ordenes.abiertas.length === 0 ? (
                        <p className="text-sm text-gray-500">No hay órdenes abiertas.</p>
                    ) : (
                        <BarrasHorizontales
                            filas={ordenes.abiertas.map((o) => ({
                                clave: o.estado,
                                texto: o.texto,
                                valor: o.cantidad,
                                enlace: route('panel.ordenes.index', { estado: o.estado, vista: 'todas' }),
                            }))}
                        />
                    )}
                </Panel>

                <Panel titulo="Módulos más usados" ayuda="En reparaciones y ventas del período">
                    {modulos_usados.length === 0 ? (
                        <p className="text-sm text-gray-500">No se usaron módulos en este período.</p>
                    ) : (
                        <>
                            {/* Celulares: una fila compacta por módulo, el nombre completo arriba y las cifras debajo. */}
                            <ul className="divide-y divide-gray-100 text-sm sm:hidden">
                                {modulos_usados.map((m) => (
                                    <li key={m.id} className="py-2">
                                        <Link
                                            href={enlaceModulo(m.id, m.nombre)}
                                            className="block font-medium wrap-break-word text-gray-800 hover:text-brand-600"
                                        >
                                            {m.nombre}
                                        </Link>
                                        <p className="mt-0.5 text-xs text-gray-500 tabular-nums">
                                            {m.reparaciones} reparac. · {m.ventas} ventas · stock {m.stock ?? '—'}
                                        </p>
                                    </li>
                                ))}
                            </ul>
                            <div className="-mx-1 hidden overflow-x-auto sm:block">
                                <table className="w-full text-sm">
                                    <thead>
                                        <tr className="text-left text-xs text-gray-500">
                                            <th className="px-1 py-1.5 font-medium">Módulo</th>
                                            <th className="px-1 py-1.5 text-right font-medium">Reparac.</th>
                                            <th className="px-1 py-1.5 text-right font-medium">Ventas</th>
                                            <th className="px-1 py-1.5 text-right font-medium">Stock</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-gray-100">
                                        {modulos_usados.map((m) => (
                                            <tr key={m.id}>
                                                <td className="max-w-0 px-1 py-1.5">
                                                    <Link
                                                        href={enlaceModulo(m.id, m.nombre)}
                                                        className="block truncate text-gray-800 hover:text-brand-600"
                                                        title={m.nombre}
                                                    >
                                                        {m.nombre}
                                                    </Link>
                                                </td>
                                                <td className="px-1 py-1.5 text-right tabular-nums">{m.reparaciones}</td>
                                                <td className="px-1 py-1.5 text-right tabular-nums">{m.ventas}</td>
                                                <td className="px-1 py-1.5 text-right text-gray-500 tabular-nums">{m.stock ?? '—'}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </>
                    )}
                </Panel>

                <Panel titulo="Stock de módulos" ayuda={`${stock.unidades} unidades · ${stock.en_camino} en camino`}>
                    <div className="mb-3 flex flex-wrap gap-2 text-sm">
                        <Link
                            href={route('panel.inventario', { estado: 'sin_stock' })}
                            className="inline-flex items-center gap-1.5 rounded-lg border border-gray-200 px-3 py-1.5 hover:bg-gray-50"
                        >
                            <span className="font-semibold text-gray-800">{stock.sin_stock}</span> sin stock
                        </Link>
                        <Link
                            href={route('panel.inventario', { estado: 'bajo' })}
                            className="inline-flex items-center gap-1.5 rounded-lg border border-gray-200 px-3 py-1.5 hover:bg-gray-50"
                        >
                            <span className="font-semibold text-gray-800">{stock.bajo}</span> con stock bajo
                        </Link>
                    </div>
                    {stock.lista_bajo.length > 0 && (
                        <ul className="divide-y divide-gray-100 text-sm">
                            {stock.lista_bajo.map((a) => (
                                <li key={a.id} className="flex items-center justify-between gap-2 py-1.5">
                                    <Link
                                        href={enlaceModulo(a.id, a.nombre)}
                                        className="min-w-0 truncate text-gray-800 hover:text-brand-600"
                                        title={a.nombre}
                                    >
                                        {a.nombre}
                                    </Link>
                                    <span className="shrink-0 text-xs text-gray-500 tabular-nums">
                                        {a.stock} / mín. {a.stock_minimo}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    )}
                </Panel>
            </div>
        </AdminLayout>
    );
}

function sumar(a: string, b: string): string {
    return ((Math.round(Number(a) * 100) + Math.round(Number(b) * 100)) / 100).toFixed(2);
}

function Cifra({ titulo, valor, detalle }: { titulo: string; valor: string; detalle?: string }) {
    return (
        <div className="rounded-2xl border border-gray-200 bg-white p-4">
            <p className="text-xs font-medium text-gray-600">{titulo}</p>
            <p className="mt-1 text-2xl font-semibold text-gray-800 tabular-nums">{valor}</p>
            {detalle && <p className="mt-0.5 text-xs text-gray-500">{detalle}</p>}
        </div>
    );
}

function Panel({ titulo, ayuda, children }: { titulo: string; ayuda?: string; children: ReactNode }) {
    return (
        <section className="rounded-2xl border border-gray-200 bg-white p-4 md:p-5">
            <h3 className="text-sm font-semibold text-gray-800">{titulo}</h3>
            {ayuda && <p className="mb-3 text-xs text-gray-500">{ayuda}</p>}
            {children}
        </section>
    );
}

/**
 * Columnas de ventas por día: una sola serie (color de marca), barras finas con 2 px de
 * separación, esquinas superiores redondeadas sobre la línea base, eje y cuadrícula
 * tenues. Al pasar el mouse (o tocar) cada día muestra su total y cantidad; la tabla
 * debajo permite leer los mismos datos sin el gráfico.
 */
function BarrasPorDia({ dias }: { dias: Props['ventas_por_dia'] }) {
    const [activo, setActivo] = useState<number | null>(null);
    const [verTabla, setVerTabla] = useState(false);
    const valores = dias.map((d) => Number(d.total));
    const maximo = Math.max(...valores, 0);
    if (dias.length === 0 || maximo === 0) {
        return <p className="text-sm text-gray-500">No hubo ventas en este período.</p>;
    }
    const tope = escalaRedonda(maximo);
    const seleccionado = activo !== null ? dias[activo] : null;
    const etiquetaCada = Math.max(1, Math.ceil(dias.length / 8));

    return (
        <div>
            <div className="mb-1 h-5 text-xs text-gray-600" aria-live="polite">
                {seleccionado ? (
                    <span>
                        <strong className="text-gray-800">{fechaCorta(seleccionado.dia)}</strong> · {moneda(seleccionado.total)} ·{' '}
                        {seleccionado.cantidad} {seleccionado.cantidad === 1 ? 'venta' : 'ventas'}
                    </span>
                ) : (
                    <span className="text-gray-400">Pasá el mouse o tocá un día para ver el detalle.</span>
                )}
            </div>
            <div className="flex gap-2">
                <div className="flex h-40 w-14 shrink-0 flex-col justify-between text-right text-[10px] text-gray-400 tabular-nums" aria-hidden>
                    <span>{moneda(String(tope))}</span>
                    <span>{moneda(String(tope / 2))}</span>
                    <span>$ 0</span>
                </div>
                <div
                    className="relative h-40 min-w-0 flex-1 border-b border-gray-300"
                    role="img"
                    aria-label={`Ventas por día: máximo ${moneda(String(maximo))}`}
                >
                    <div className="pointer-events-none absolute inset-x-0 top-0 border-t border-dashed border-gray-100" aria-hidden />
                    <div className="pointer-events-none absolute inset-x-0 top-1/2 border-t border-dashed border-gray-100" aria-hidden />
                    <div className="absolute inset-0 flex items-end gap-0.5" onMouseLeave={() => setActivo(null)}>
                        {dias.map((d, i) => {
                            const alto = (Number(d.total) / tope) * 100;
                            return (
                                <button
                                    key={d.dia}
                                    type="button"
                                    onMouseEnter={() => setActivo(i)}
                                    onFocus={() => setActivo(i)}
                                    onClick={() => setActivo(i)}
                                    className="group flex h-full min-w-0 flex-1 items-end focus:outline-none"
                                    aria-label={`${fechaCorta(d.dia)}: ${moneda(d.total)}, ${d.cantidad} ventas`}
                                >
                                    <span
                                        className={`block w-full rounded-t-[4px] transition-colors ${activo === i ? 'bg-brand-600' : 'bg-brand-500'} ${Number(d.total) === 0 ? 'opacity-0' : ''}`}
                                        style={{ height: `${Math.max(alto, Number(d.total) > 0 ? 1.5 : 0)}%` }}
                                    />
                                </button>
                            );
                        })}
                    </div>
                </div>
            </div>
            <div className="ml-16 flex gap-0.5 pt-1 text-[10px] text-gray-400" aria-hidden>
                {dias.map((d, i) => (
                    <span key={d.dia} className="min-w-0 flex-1 overflow-visible text-center whitespace-nowrap">
                        {i % etiquetaCada === 0 && <span className={(i / etiquetaCada) % 2 === 1 ? 'max-sm:hidden' : ''}>{fechaCorta(d.dia)}</span>}
                    </span>
                ))}
            </div>
            <button type="button" onClick={() => setVerTabla(!verTabla)} className="mt-3 text-xs font-medium text-brand-600 hover:underline">
                {verTabla ? 'Ocultar tabla' : 'Ver como tabla'}
            </button>
            {verTabla && (
                <table className="mt-2 w-full text-sm">
                    <thead>
                        <tr className="text-left text-xs text-gray-500">
                            <th className="py-1 font-medium">Día</th>
                            <th className="py-1 text-right font-medium">Ventas</th>
                            <th className="py-1 text-right font-medium">Total</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-gray-100">
                        {dias
                            .filter((d) => d.cantidad > 0)
                            .map((d) => (
                                <tr key={d.dia}>
                                    <td className="py-1">{fechaCorta(d.dia)}</td>
                                    <td className="py-1 text-right tabular-nums">{d.cantidad}</td>
                                    <td className="py-1 text-right tabular-nums">{moneda(d.total)}</td>
                                </tr>
                            ))}
                    </tbody>
                </table>
            )}
        </div>
    );
}

/** Barras horizontales de una sola serie (cantidad por estado), con el número al lado. */
function BarrasHorizontales({ filas }: { filas: { clave: string; texto: string; valor: number; enlace?: string }[] }) {
    const maximo = Math.max(...filas.map((f) => f.valor), 1);
    return (
        <ul className="space-y-2">
            {filas.map((f) => (
                <li key={f.clave}>
                    <Link href={f.enlace ?? '#'} className="group block rounded-md hover:bg-gray-50" title={`${f.texto}: ${f.valor}`}>
                        <span className="flex items-center justify-between gap-2 text-sm">
                            <span className="truncate text-gray-700 group-hover:text-brand-600">{f.texto}</span>
                            <span className="shrink-0 font-medium text-gray-800 tabular-nums">{f.valor}</span>
                        </span>
                        <span className="mt-1 block h-2 rounded-full bg-gray-100">
                            <span className="block h-2 rounded-full bg-brand-500" style={{ width: `${(f.valor / maximo) * 100}%` }} />
                        </span>
                    </Link>
                </li>
            ))}
        </ul>
    );
}

/** Tope del eje: el máximo redondeado hacia arriba a un número "lindo". */
function escalaRedonda(maximo: number): number {
    const potencia = 10 ** Math.floor(Math.log10(maximo));
    for (const m of [1, 1.5, 2, 2.5, 3, 4, 5, 6, 8, 10]) {
        if (m * potencia >= maximo) return m * potencia;
    }
    return 10 * potencia;
}
