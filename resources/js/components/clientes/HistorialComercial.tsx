/**
 * Etapa 22: pestañas de la ficha del cliente (Cuenta, Órdenes, Compras, Pagos, Devoluciones).
 * Cada pestaña llega del servidor solo con el permiso que la habilita; sin permiso no se muestra.
 */
import { Link } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { BotonEstrella, ListaEstrellas } from '@/components/ordenes/Estrellas';
import type { EstrellaOrden } from '@/components/ordenes/Estrellas';
import { moneda } from '@/types/clientes';

export type HistorialCliente = {
    ordenes: { id: number; numero: string; fecha: string | null; equipo: string; estado: string; estado_texto: string; estrellas?: EstrellaOrden[] | null }[] | null;
    compras: { id: number; numero: string; fecha: string | null; productos: number; total: string; estado: string; estado_texto: string; abrible?: boolean; enlace?: string }[] | null;
    pagos: { clave: string; origen: 'venta' | 'orden'; origen_id: number; numero: string; medio: string; importe: string; fecha: string | null; abrible?: boolean; enlace?: string }[] | null;
    devoluciones:
        | {
              id: number;
              venta_id: number;
              numero: string;
              fecha: string | null;
              motivo: string | null;
              importe: string;
              modalidad: string | null;
              estado_texto: string | null;
              abrible?: boolean;
              enlace?: string;
          }[]
        | null;
    saldo_aplicado: { id: number; fecha: string | null; concepto: string; importe: string; venta_id: number | null; revertido: boolean; enlace?: string | null }[] | null;
};

type Pestaña = 'cuenta' | 'ordenes' | 'compras' | 'pagos' | 'devoluciones';

/** Caja, etapa D: sin el historial completo de ventas, las ventas de otros días se muestran sin enlace. */
function Enlace({ abrible = true, href, className, children }: { abrible?: boolean; href: string; className: string; children: ReactNode }) {
    return abrible ? (
        <Link href={href} className={className}>
            {children}
        </Link>
    ) : (
        <span className={className.replace(/text-brand-\d+|hover:underline/g, '').concat(' text-gray-700')} title="Solo socios y Programador ven el historial completo de ventas.">
            {children}
        </span>
    );
}

const vacio = (texto: string) => <p className="px-5 py-6 text-center text-sm text-gray-500">{texto}</p>;

export default function PestanasCliente({ historial, cuenta }: { historial?: HistorialCliente; cuenta: ReactNode | null }) {
    const disponibles: [Pestaña, string, number | null][] = [];
    if (cuenta) disponibles.push(['cuenta', 'Cuenta', null]);
    if (historial?.ordenes) disponibles.push(['ordenes', 'Órdenes', historial.ordenes.length]);
    if (historial?.compras) disponibles.push(['compras', 'Compras', historial.compras.length]);
    if (historial?.pagos) disponibles.push(['pagos', 'Pagos', historial.pagos.length]);
    if (historial?.devoluciones) disponibles.push(['devoluciones', 'Devoluciones', historial.devoluciones.length]);
    const [activa, setActiva] = useState<Pestaña>(disponibles[0]?.[0] ?? 'cuenta');

    if (disponibles.length === 0) return null;
    if (disponibles.length === 1 && cuenta) return <>{cuenta}</>;

    return (
        <div>
            <div role="tablist" aria-label="Historial del cliente" className="mb-3 flex gap-1 overflow-x-auto rounded-xl bg-gray-100 p-1">
                {disponibles.map(([clave, texto, n]) => (
                    <button
                        key={clave}
                        type="button"
                        role="tab"
                        id={`tab-${clave}`}
                        aria-selected={activa === clave}
                        aria-controls={`panel-${clave}`}
                        onClick={() => setActiva(clave)}
                        className={`rounded-lg px-3 py-1.5 text-sm font-medium whitespace-nowrap ${activa === clave ? 'bg-white text-gray-800 shadow-theme-xs' : 'text-gray-600 hover:text-gray-800'}`}
                    >
                        {texto}
                        {n !== null && <span className="ml-1 text-xs text-gray-500">({n})</span>}
                    </button>
                ))}
            </div>
            <div role="tabpanel" id={`panel-${activa}`} aria-labelledby={`tab-${activa}`}>
                {activa === 'cuenta' && cuenta}
                {activa !== 'cuenta' && historial && (
                    <section className="overflow-hidden rounded-2xl border border-gray-200 bg-white">
                        {activa === 'ordenes' && <Ordenes filas={historial.ordenes ?? []} />}
                        {activa === 'compras' && <Compras filas={historial.compras ?? []} />}
                        {activa === 'pagos' && <Pagos filas={historial.pagos ?? []} />}
                        {activa === 'devoluciones' && <Devoluciones filas={historial.devoluciones ?? []} aplicado={historial.saldo_aplicado} />}
                    </section>
                )}
            </div>
        </div>
    );
}

function Ordenes({ filas }: { filas: NonNullable<HistorialCliente['ordenes']> }) {
    if (filas.length === 0) return vacio('Este cliente no tiene órdenes de reparación.');
    return (
        <ul className="divide-y divide-gray-100">
            {filas.map((o) => (
                <li key={o.id} className="flex flex-wrap items-center justify-between gap-2 px-5 py-3 text-sm">
                    <span className="min-w-0">
                        <Link href={route('panel.ordenes.show', o.id)} className="font-mono font-semibold text-brand-700 hover:underline">
                            {o.numero}
                        </Link>
                        <span className="ml-2 text-gray-700">{o.equipo}</span>
                        {o.estrellas && o.estrellas.length > 0 && <ListaEstrellas estrellas={o.estrellas} />}
                    </span>
                    <span className="flex items-center gap-3 text-xs text-gray-500">
                        {o.estrellas && <BotonEstrella ordenId={o.id} numero={o.numero} estrellas={o.estrellas} compacto />}
                        <span className="rounded-full bg-gray-100 px-2 py-0.5 font-medium text-gray-700">{o.estado_texto}</span>
                        {o.fecha}
                    </span>
                </li>
            ))}
        </ul>
    );
}

function Compras({ filas }: { filas: NonNullable<HistorialCliente['compras']> }) {
    if (filas.length === 0) return vacio('Este cliente no tiene compras registradas.');
    return (
        <ul className="divide-y divide-gray-100">
            {filas.map((v) => (
                <li key={v.id} className="flex flex-wrap items-center justify-between gap-2 px-5 py-3 text-sm">
                    <span>
                        <Enlace abrible={v.abrible} href={v.enlace ?? route('panel.ventas.show', v.id)} className="font-mono font-semibold text-brand-700 hover:underline">
                            {v.numero}
                        </Enlace>
                        <span className="ml-2 text-gray-600">
                            {v.productos} {v.productos === 1 ? 'producto' : 'productos'}
                        </span>
                    </span>
                    <span className="flex items-center gap-3">
                        <span className={`rounded-full px-2 py-0.5 text-xs font-medium ${v.estado === 'anulada' ? 'bg-gray-100 text-gray-500' : v.estado === 'pendiente' ? 'bg-amber-50 text-amber-800' : 'bg-green-50 text-green-700'}`}>
                            {v.estado_texto}
                        </span>
                        <span className={`font-semibold ${v.estado === 'anulada' ? 'text-gray-400 line-through' : 'text-gray-800'}`}>{moneda(v.total)}</span>
                        <span className="text-xs text-gray-500">{v.fecha}</span>
                    </span>
                </li>
            ))}
        </ul>
    );
}

function Pagos({ filas }: { filas: NonNullable<HistorialCliente['pagos']> }) {
    if (filas.length === 0) return vacio('Este cliente no tiene pagos registrados.');
    return (
        <ul className="divide-y divide-gray-100">
            {filas.map((p) => (
                <li key={p.clave} className="flex flex-wrap items-center justify-between gap-2 px-5 py-3 text-sm">
                    <span>
                        <span className="text-gray-800">{p.medio}</span>
                        <span className="ml-2 text-xs text-gray-500">
                            {p.origen === 'venta' ? 'Venta' : 'Orden'}{' '}
                            <Enlace
                                abrible={p.abrible}
                                href={p.enlace ?? route(p.origen === 'venta' ? 'panel.ventas.show' : 'panel.ordenes.show', p.origen_id)}
                                className="font-mono text-brand-700 hover:underline"
                            >
                                {p.numero}
                            </Enlace>
                        </span>
                    </span>
                    <span className="flex items-center gap-3">
                        <span className="font-semibold text-gray-800">{moneda(p.importe)}</span>
                        <span className="text-xs text-gray-500">{p.fecha}</span>
                    </span>
                </li>
            ))}
        </ul>
    );
}

function Devoluciones({ filas, aplicado }: { filas: NonNullable<HistorialCliente['devoluciones']>; aplicado: HistorialCliente['saldo_aplicado'] }) {
    return (
        <>
            {filas.length === 0 ? (
                vacio('Este cliente no tiene devoluciones.')
            ) : (
                <ul className="divide-y divide-gray-100">
                    {filas.map((d) => (
                        <li key={d.id} className="px-5 py-3 text-sm">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <span>
                                    Devolución de la venta{' '}
                                    <Enlace abrible={d.abrible} href={d.enlace ?? route('panel.ventas.show', d.venta_id)} className="font-mono font-semibold text-brand-700 hover:underline">
                                        {d.numero}
                                    </Enlace>
                                    {d.modalidad && <span className="ml-2 rounded-full bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-700">{d.modalidad}</span>}
                                    {d.estado_texto && <span className="ml-1.5 text-xs text-gray-500">{d.estado_texto}</span>}
                                </span>
                                <span className="flex items-center gap-3">
                                    <span className="font-semibold text-gray-800">{moneda(d.importe)}</span>
                                    <span className="text-xs text-gray-500">{d.fecha}</span>
                                </span>
                            </div>
                            {d.motivo && <p className="text-xs text-gray-600">{d.motivo}</p>}
                        </li>
                    ))}
                </ul>
            )}
            {aplicado && aplicado.length > 0 && (
                <div className="border-t border-gray-200 px-5 py-3">
                    <p className="mb-2 text-xs font-semibold text-gray-600">Saldo a favor usado en compras</p>
                    <ul className="space-y-1.5 text-sm">
                        {aplicado.map((a) => (
                            <li key={a.id} className="flex flex-wrap justify-between gap-2">
                                <span className={a.revertido ? 'text-gray-400 line-through' : 'text-gray-800'}>
                                    {a.enlace ? (
                                        <Link href={a.enlace} className="text-brand-700 hover:underline">
                                            {a.concepto}
                                        </Link>
                                    ) : (
                                        a.concepto
                                    )}
                                    {a.revertido && ' (venta anulada: el saldo volvió)'}
                                </span>
                                <span className="text-gray-700">
                                    {moneda(a.importe)} <span className="text-xs text-gray-500">{a.fecha}</span>
                                </span>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
        </>
    );
}
