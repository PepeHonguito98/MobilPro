/**
 * Tarjeta «Flujo de efectivo» (Finanzas → Cuentas): dinero que entró y salió en el período, sin transferencias ni
 * acreditaciones entre cuentas (mismo criterio que Informes), y la variación contra el mismo tramo del período anterior.
 */
import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { moneda } from '@/types/clientes';

export type Flujo = {
    periodo: 'mes' | 'mes_anterior' | 'anio';
    desde: string;
    hasta: string;
    actual: { entradas: string; salidas: string; neto: string; por_tipo: { tipo: string; texto: string; neto: string }[] };
    anterior: { desde: string; hasta: string; neto: string };
    /** % contra el neto anterior (null si el anterior fue 0). */
    variacion: string | null;
};

const PERIODOS: { valor: Flujo['periodo']; texto: string; titulo: string }[] = [
    { valor: 'mes', texto: 'Este mes', titulo: 'Este mes' },
    { valor: 'mes_anterior', texto: 'Mes pasado', titulo: 'Mes pasado' },
    { valor: 'anio', texto: 'Este año', titulo: 'Este año' },
];

const fecha = (iso: string) => iso.split('-').reverse().join('/');

export default function FlujoEfectivo({ flujo }: { flujo: Flujo }) {
    const [detalle, setDetalle] = useState(false);
    const { entradas, salidas, neto, por_tipo } = flujo.actual;
    const mayor = Math.max(Number(entradas), Number(salidas), 0.01);
    const ancho = (v: string) => `${Math.max((Number(v) / mayor) * 100, Number(v) > 0 ? 1 : 0)}%`;
    const negativo = Number(neto) < 0;
    const variacion = flujo.variacion === null ? null : Number(flujo.variacion);
    const cambiar = (periodo: string) => router.get(route('panel.finanzas.cuentas'), { flujo: periodo }, { preserveState: true, preserveScroll: true, only: ['flujo'] });

    return (
        <section className="mb-4 rounded-2xl border border-gray-200 bg-white" aria-label="Flujo de efectivo">
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-gray-100 px-4 py-3">
                <h2 className="text-sm font-semibold text-gray-800">Flujo de efectivo</h2>
                <div className="flex gap-1 rounded-lg bg-gray-100 p-0.5" role="group" aria-label="Período">
                    {PERIODOS.map((p) => (
                        <button
                            key={p.valor}
                            type="button"
                            onClick={() => cambiar(p.valor)}
                            aria-pressed={flujo.periodo === p.valor}
                            className={`rounded-md px-2.5 py-1 text-xs font-medium ${flujo.periodo === p.valor ? 'bg-white text-gray-900 shadow-sm' : 'text-gray-600 hover:text-gray-900'}`}
                        >
                            {p.texto}
                        </button>
                    ))}
                </div>
            </div>

            <div className="space-y-4 p-4">
                <div className="flex items-end justify-between gap-3">
                    <div>
                        <p className="text-xs font-medium tracking-wide text-gray-500 uppercase">
                            {PERIODOS.find((p) => p.valor === flujo.periodo)?.titulo} · {fecha(flujo.desde)} al {fecha(flujo.hasta)}
                        </p>
                        <p className={`text-2xl font-bold tabular-nums sm:text-3xl ${negativo ? 'text-red-600' : 'text-gray-900'}`}>{moneda(neto)}</p>
                    </div>
                    <div className="text-right">
                        <p className="text-xs text-gray-500" title={`Del ${fecha(flujo.anterior.desde)} al ${fecha(flujo.anterior.hasta)}: ${moneda(flujo.anterior.neto)}`}>
                            vs período anterior
                        </p>
                        <p className={`text-xl font-semibold tabular-nums ${variacion === null ? 'text-gray-400' : variacion >= 0 ? 'text-green-600' : 'text-red-600'}`}>
                            {variacion === null ? '—' : `${variacion > 0 ? '+' : ''}${variacion}%`}
                        </p>
                    </div>
                </div>

                <div>
                    <div className="mb-1 flex justify-between text-sm">
                        <span className="text-gray-700">Ingresos</span>
                        <span className="font-semibold text-gray-900 tabular-nums">{moneda(entradas)}</span>
                    </div>
                    <div className="h-3 overflow-hidden rounded-full bg-gray-100">
                        <div className="h-full rounded-full bg-emerald-500" style={{ width: ancho(entradas) }} />
                    </div>
                </div>
                <div>
                    <div className="mb-1 flex justify-between text-sm">
                        <span className="text-gray-700">Egresos</span>
                        <span className="font-semibold text-gray-900 tabular-nums">-{moneda(salidas)}</span>
                    </div>
                    <div className="h-3 overflow-hidden rounded-full bg-gray-100">
                        <div className="h-full rounded-full bg-red-500" style={{ width: ancho(salidas) }} />
                    </div>
                </div>

                {detalle && (
                    <ul className="divide-y divide-gray-100 border-t border-gray-100 text-sm">
                        {por_tipo.length === 0 && <li className="py-2 text-gray-500">Sin movimientos de dinero en el período.</li>}
                        {por_tipo.map((t) => (
                            <li key={t.tipo} className="flex justify-between py-2">
                                <span className="text-gray-700">{t.texto}</span>
                                <span className={`tabular-nums ${Number(t.neto) < 0 ? 'text-red-600' : 'text-emerald-700'}`}>{moneda(t.neto)}</span>
                            </li>
                        ))}
                    </ul>
                )}
                <div className="flex items-center justify-between border-t border-gray-100 pt-3 text-sm">
                    <button type="button" onClick={() => setDetalle(!detalle)} className="font-medium text-brand-600 hover:underline" aria-expanded={detalle}>
                        {detalle ? 'Ver menos' : 'Ver más'}
                    </button>
                    <Link href={route('panel.finanzas.informes')} className="text-xs text-gray-500 hover:underline">
                        Informes completos
                    </Link>
                </div>
            </div>
        </section>
    );
}
