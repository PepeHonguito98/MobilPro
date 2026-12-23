/**
 * Inicio: estadísticas propias de quien entra (hoy, semana y mes), los tipos de trabajo que más reparó en el mes y los
 * últimos 30 días. Lo arma EstadisticasPersonas::persona; los importes llegan solo a quien ya ve las ventas.
 */
import { Link } from '@inertiajs/react';
import { useState } from 'react';
import { Bar, BarChart, CartesianGrid, Legend, Line, LineChart, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import { route } from 'ziggy-js';
import { color, ejeEstilo, formato, NOMBRES, numero, tooltipEstilo } from '@/components/estadisticas/comun';
import type { Indicador, PuntoSerie, Totales } from '@/components/estadisticas/comun';

export type BloqueMisEstadisticas = {
    hoy: Totales;
    semana: Totales;
    mes: Totales;
    tipos_mes: Record<string, number> | [];
    serie: PuntoSerie[];
    taller: boolean;
    ventas: boolean;
};

const PERIODOS = { hoy: 'Hoy', semana: 'Esta semana', mes: 'Este mes' } as const;

export default function MisEstadisticas({ bloque }: { bloque: BloqueMisEstadisticas }) {
    const [periodo, setPeriodo] = useState<keyof typeof PERIODOS>('hoy');
    const t = bloque[periodo];
    const cifras: Indicador[] = [
        ...(bloque.taller ? (['reparadas', 'no_reparadas', 'cotizadas', 'segundos'] as Indicador[]) : []),
        ...(bloque.ventas ? (['ventas', 'recibidas', 'entregadas'] as Indicador[]) : []),
        ...(bloque.ventas && t.vendido !== undefined ? (['vendido', 'cobrado'] as Indicador[]) : []),
        'acciones',
    ];
    const lineas: Indicador[] = [...(bloque.taller ? (['reparadas'] as Indicador[]) : []), ...(bloque.ventas ? (['ventas', 'recibidas'] as Indicador[]) : [])];
    const dias = bloque.serie.map((p) => ({
        etiqueta: p.etiqueta,
        ...Object.fromEntries(lineas.map((i) => [i, numero(Object.values(p.valores[i] ?? {})[0])])),
    }));
    const tipos = Object.entries(bloque.tipos_mes).map(([tipo, n]) => ({ tipo, n }));

    return (
        <section className="mb-4 rounded-2xl border border-gray-200 bg-white p-4 md:p-5">
            <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                <h3 className="text-sm font-semibold text-gray-800">Mis estadísticas</h3>
                <div className="flex flex-wrap items-center gap-2">
                    {(Object.keys(PERIODOS) as (keyof typeof PERIODOS)[]).map((p) => (
                        <button
                            key={p}
                            type="button"
                            onClick={() => setPeriodo(p)}
                            aria-pressed={periodo === p}
                            className={`rounded-full px-3 py-1 text-xs font-medium ${periodo === p ? 'bg-brand-500 text-white' : 'bg-gray-100 text-gray-700'}`}
                        >
                            {PERIODOS[p]}
                        </button>
                    ))}
                    <Link href={route('panel.estadisticas.equipo')} className="text-xs font-medium text-brand-600 hover:underline">
                        Comparar con el equipo
                    </Link>
                </div>
            </div>

            <div className="grid grid-cols-2 gap-2 sm:grid-cols-4 lg:grid-cols-5">
                {cifras.map((i) => (
                    <div key={i} className="rounded-xl border border-gray-100 bg-gray-50 px-3 py-2">
                        <p className="text-xs text-gray-500">{NOMBRES[i]}</p>
                        <p className="text-lg font-semibold text-gray-800 tabular-nums">{formato(i, t[i])}</p>
                    </div>
                ))}
            </div>

            <div className="mt-4 grid gap-4 lg:grid-cols-2">
                {bloque.taller && (
                    <div>
                        <p className="mb-1 text-xs font-medium text-gray-600">Reparadas este mes, por tipo de trabajo</p>
                        {tipos.length === 0 ? (
                            <p className="py-8 text-center text-sm text-gray-500">Todavía no hay reparaciones este mes.</p>
                        ) : (
                            <ResponsiveContainer width="100%" height={Math.max(120, tipos.length * 30)}>
                                <BarChart data={tipos} layout="vertical" margin={{ left: 8, right: 24 }}>
                                    <XAxis type="number" allowDecimals={false} {...ejeEstilo} />
                                    <YAxis type="category" dataKey="tipo" width={130} {...ejeEstilo} />
                                    <Tooltip {...tooltipEstilo} formatter={(v) => [String(v), 'Reparadas']} cursor={{ fill: 'var(--color-gray-100)' }} />
                                    <Bar dataKey="n" name="Reparadas" fill={color(0)} radius={[0, 4, 4, 0]} barSize={16} />
                                </BarChart>
                            </ResponsiveContainer>
                        )}
                    </div>
                )}
                {lineas.length > 0 && (
                    <div className={bloque.taller ? '' : 'lg:col-span-2'}>
                        <p className="mb-1 text-xs font-medium text-gray-600">Últimos 30 días</p>
                        <ResponsiveContainer width="100%" height={200}>
                            <LineChart data={dias} margin={{ left: -16, right: 8, top: 8 }}>
                                <CartesianGrid stroke="var(--color-gray-100)" vertical={false} />
                                <XAxis dataKey="etiqueta" interval="preserveStartEnd" minTickGap={16} {...ejeEstilo} />
                                <YAxis allowDecimals={false} {...ejeEstilo} />
                                <Tooltip {...tooltipEstilo} />
                                {lineas.length > 1 && <Legend wrapperStyle={{ fontSize: 12 }} />}
                                {lineas.map((i, n) => (
                                    <Line key={i} type="monotone" dataKey={i} name={NOMBRES[i]} stroke={color(n)} strokeWidth={2} dot={false} activeDot={{ r: 4 }} />
                                ))}
                            </LineChart>
                        </ResponsiveContainer>
                    </div>
                )}
            </div>
        </section>
    );
}
