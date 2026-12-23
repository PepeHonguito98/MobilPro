/**
 * Análisis → Estadísticas del equipo (/panel/estadisticas-equipo). Compara lo que hizo cada empleado en un período:
 * ranking y evolución de cada indicador, tipos de trabajo reparados (cuántos ISP, FRP, módulos…), efectividad del taller,
 * perfiles en radar, horarios de actividad y una tabla completa contra el período anterior. La ve todo usuario con rol;
 * los importes llegan solo a quien tiene «analisis.ver» (el servidor los quita).
 */
import { router } from '@inertiajs/react';
import { ArrowDown, ArrowUp } from 'lucide-react';
import { useState } from 'react';
import {
    Bar,
    BarChart,
    CartesianGrid,
    Cell,
    Legend,
    Line,
    LineChart,
    Pie,
    PieChart,
    PolarAngleAxis,
    PolarGrid,
    PolarRadiusAxis,
    Radar,
    RadarChart,
    ResponsiveContainer,
    Tooltip,
    XAxis,
    YAxis,
} from 'recharts';
import { route } from 'ziggy-js';
import { inputClase } from '@/components/clientes/ui';
import { color, ejeEstilo, formato, IMPORTES, NOMBRES, numero, tooltipEstilo, variacion } from '@/components/estadisticas/comun';
import type { Indicador, PuntoSerie, Totales } from '@/components/estadisticas/comun';
import { Cifra, Panel } from '@/components/graficos/Graficos';
import AdminLayout from '@/layouts/AdminLayout';

type Persona = Totales & {
    id: number;
    nombre: string;
    rol: string | null;
    anterior: Totales;
    por_tipo: Record<string, number> | [];
    por_modulo: Record<string, number> | [];
};

type Props = {
    filtros: { desde: string; hasta: string; agrupar: string };
    anterior: { desde: string; hasta: string };
    agrupaciones: Record<string, string>;
    indicadores: Partial<Record<Indicador, { nombre: string; grupo: string; importe: boolean }>>;
    importes: boolean;
    yo: number;
    tipos_trabajo: string[];
    datos: { personas: Persona[]; serie: PuntoSerie[]; tipos: Record<string, number> | []; calor: { dia: number; hora: number; n: number }[]; modulos: Record<string, string> };
    demo: boolean;
};

const MAX_VISIBLES = 8;
const MAX_RADAR = 4;
const DIAS = ['Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'];
const PERFIL: Indicador[] = ['reparadas', 'cotizadas', 'entregadas', 'recibidas', 'ventas', 'segundos', 'acciones'];

/** Nombre en una línea para los ejes (el detalle muestra el completo). */
const corto = (n: string) => (n.length > 22 ? `${n.slice(0, 21)}…` : n);

const iso = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;

function rapidos(): { texto: string; desde: string; hasta: string }[] {
    const hoy = new Date();
    const lunes = new Date(hoy);
    lunes.setDate(hoy.getDate() - ((hoy.getDay() + 6) % 7));
    const mes = new Date(hoy.getFullYear(), hoy.getMonth(), 1);
    const mesAntIni = new Date(hoy.getFullYear(), hoy.getMonth() - 1, 1);
    const mesAntFin = new Date(hoy.getFullYear(), hoy.getMonth(), 0);
    return [
        { texto: 'Hoy', desde: iso(hoy), hasta: iso(hoy) },
        { texto: 'Esta semana', desde: iso(lunes), hasta: iso(hoy) },
        { texto: 'Este mes', desde: iso(mes), hasta: iso(hoy) },
        { texto: 'Mes anterior', desde: iso(mesAntIni), hasta: iso(mesAntFin) },
        { texto: 'Este año', desde: iso(new Date(hoy.getFullYear(), 0, 1)), hasta: iso(hoy) },
    ];
}

/** Los primeros 7 nombres por total y el resto sumado en «Otros» (nunca más de 8 colores). */
function agrupados(totales: Record<string, number>): string[] {
    return Object.entries(totales)
        .sort((a, b) => b[1] - a[1])
        .slice(0, 7)
        .map(([k]) => k);
}

export default function Equipo({ filtros, anterior, agrupaciones, indicadores, importes, yo, tipos_trabajo, datos }: Props) {
    const personas = datos.personas;
    // Cada persona elegida ocupa uno de los 8 colores y lo conserva mientras siga elegida: el color sigue a la persona,
    // nunca a su puesto en un ranking, y sacar a otra no repinta a las demás.
    const activos = personas.filter((p) => p.reparadas + p.ventas + p.acciones + p.recibidas + p.cotizadas + p.entregadas > 0);
    const [lugares, setLugares] = useState<(number | null)[]>(() => {
        const ids = (activos.length > 0 ? activos : personas).slice(0, MAX_VISIBLES).map((p) => p.id);
        return Array.from({ length: MAX_VISIBLES }, (_, i) => ids[i] ?? null);
    });
    const elegidos = lugares.filter((id): id is number => id !== null);
    const colorDe = (id: number) => color(lugares.indexOf(id));
    const visibles = personas.filter((p) => elegidos.includes(p.id));
    const disponibles = Object.keys(indicadores) as Indicador[];
    const [indicador, setIndicador] = useState<Indicador>('reparadas');
    const [tipo, setTipo] = useState(tipos_trabajo.includes('ISP') ? 'ISP' : (tipos_trabajo[0] ?? ''));
    const [radar, setRadar] = useState<number[]>(() => visibles.slice(0, 3).map((p) => p.id));
    const [orden, setOrden] = useState<{ col: Indicador | 'nombre'; desc: boolean }>({ col: 'reparadas', desc: true });

    const ir = (cambios: Partial<Props['filtros']>) =>
        router.get(route('panel.estadisticas.equipo'), { ...filtros, ...cambios }, { preserveState: false, preserveScroll: true });
    const alternar = (id: number) =>
        setLugares((l) => {
            if (l.includes(id)) {
                return l.map((x) => (x === id ? null : x));
            }
            const libre = l.indexOf(null);
            return libre === -1 ? l : l.map((x, i) => (i === libre ? id : x));
        });

    const suma = (ind: Indicador, de: 'actual' | 'anterior') => visibles.reduce((a, p) => a + numero(de === 'actual' ? p[ind] : p.anterior[ind]), 0);
    const tiposDe = (p: Persona) => (Array.isArray(p.por_tipo) ? {} : p.por_tipo);
    const modulosDe = (p: Persona) => (Array.isArray(p.por_modulo) ? {} : p.por_modulo);

    // Ranking y evolución del indicador elegido.
    const ranking = [...visibles].sort((a, b) => numero(b[indicador]) - numero(a[indicador])).map((p) => ({ id: p.id, nombre: p.nombre, valor: numero(p[indicador]) }));
    const evolucion = datos.serie.map((s) => ({
        etiqueta: s.etiqueta,
        ...Object.fromEntries(visibles.map((p) => [`p${p.id}`, numero(s.valores[indicador]?.[String(p.id)])])),
    }));

    // Tipos de trabajo.
    const totalTipos = Array.isArray(datos.tipos) ? {} : datos.tipos;
    const principales = agrupados(totalTipos);
    const hayOtros = Object.keys(totalTipos).length > principales.length;
    const apilado = visibles
        .filter((p) => p.reparadas > 0)
        .map((p) => {
            const t = tiposDe(p);
            const fila: Record<string, number | string> = { nombre: p.nombre };
            principales.forEach((k) => (fila[k] = t[k] ?? 0));
            if (hayOtros) {
                fila.Otros = Object.entries(t).reduce((a, [k, n]) => a + (principales.includes(k) ? 0 : n), 0);
            }
            return fila;
        });
    const torta = [
        ...principales.map((k, i) => ({ nombre: k, valor: totalTipos[k], fill: color(i) })),
        ...(hayOtros
            ? [{ nombre: 'Otros', valor: Object.entries(totalTipos).reduce((a, [k, n]) => a + (principales.includes(k) ? 0 : n), 0), fill: color(8) }]
            : []),
    ];
    const delTipo = [...visibles].map((p) => ({ id: p.id, nombre: p.nombre, valor: tiposDe(p)[tipo] ?? 0 })).sort((a, b) => b.valor - a.valor);

    // Efectividad del taller.
    const efectividad = visibles
        .filter((p) => p.reparadas + p.no_reparadas > 0)
        .map((p) => ({ nombre: p.nombre, Reparadas: p.reparadas, 'No reparadas': p.no_reparadas, pct: Math.round((p.reparadas / (p.reparadas + p.no_reparadas)) * 100) }));

    // Perfiles: cada eje al máximo del equipo = 100.
    const maximos = Object.fromEntries(PERFIL.map((i) => [i, Math.max(1, ...personas.map((p) => numero(p[i])))]));
    const perfil = PERFIL.map((i) => ({
        eje: i === 'segundos' ? 'Horas' : NOMBRES[i],
        ...Object.fromEntries(radar.map((id) => {
            const p = personas.find((x) => x.id === id);
            return [`p${id}`, p ? Math.round((numero(p[i]) / maximos[i]) * 100) : 0];
        })),
    }));

    // Actividad: mapa de calor y acciones por módulo.
    const calor = new Map(datos.calor.map((c) => [`${c.dia}-${c.hora}`, c.n]));
    const maxCalor = Math.max(1, ...datos.calor.map((c) => c.n));
    const totalModulos: Record<string, number> = {};
    visibles.forEach((p) => Object.entries(modulosDe(p)).forEach(([m, n]) => (totalModulos[m] = (totalModulos[m] ?? 0) + n)));
    const modulos = agrupados(totalModulos);
    const modulosOtros = Object.keys(totalModulos).length > modulos.length;
    const porModulo = visibles
        .filter((p) => p.acciones > 0)
        .map((p) => {
            const m = modulosDe(p);
            const fila: Record<string, number | string> = { nombre: p.nombre };
            modulos.forEach((k) => (fila[datos.modulos[k] ?? k] = m[k] ?? 0));
            if (modulosOtros) {
                fila.Otros = Object.entries(m).reduce((a, [k, n]) => a + (modulos.includes(k) ? 0 : n), 0);
            }
            return fila;
        });
    const nombresModulos = [...modulos.map((k) => datos.modulos[k] ?? k), ...(modulosOtros ? ['Otros'] : [])];

    // Tabla.
    const columnas = disponibles;
    const filas = [...visibles].sort((a, b) => {
        const d = orden.col === 'nombre' ? a.nombre.localeCompare(b.nombre) : numero(a[orden.col]) - numero(b[orden.col]);
        return orden.desc ? -d : d;
    });

    const alto = (n: number) => Math.max(160, n * 34 + 40);

    return (
        <AdminLayout title="Estadísticas del equipo">
            <div className="mx-auto max-w-7xl space-y-4">
                <section className="space-y-3 rounded-2xl border border-gray-200 bg-white p-4 md:p-5">
                    <div>
                        <h1 className="text-lg font-semibold text-gray-800">Estadísticas del equipo</h1>
                        <p className="text-sm text-gray-600">
                            Lo que hizo cada persona en el período, comparado con el período anterior ({anterior.desde} al {anterior.hasta}).
                            {!importes && ' Se muestran solo cantidades.'}
                        </p>
                    </div>
                    <div className="flex flex-wrap items-end gap-2">
                        {rapidos().map((r) => (
                            <button
                                key={r.texto}
                                type="button"
                                onClick={() => ir({ desde: r.desde, hasta: r.hasta, agrupar: '' })}
                                aria-pressed={filtros.desde === r.desde && filtros.hasta === r.hasta}
                                className={`rounded-full px-3 py-1 text-sm ${filtros.desde === r.desde && filtros.hasta === r.hasta ? 'bg-brand-500 text-white' : 'bg-gray-100 text-gray-700'}`}
                            >
                                {r.texto}
                            </button>
                        ))}
                        <label className="text-xs text-gray-600">
                            Desde
                            <input type="date" value={filtros.desde} onChange={(e) => e.target.value && ir({ desde: e.target.value, agrupar: '' })} className={`${inputClase} mt-1 w-40`} />
                        </label>
                        <label className="text-xs text-gray-600">
                            Hasta
                            <input type="date" value={filtros.hasta} onChange={(e) => e.target.value && ir({ hasta: e.target.value, agrupar: '' })} className={`${inputClase} mt-1 w-40`} />
                        </label>
                        <label className="text-xs text-gray-600">
                            Agrupar
                            <select value={filtros.agrupar} onChange={(e) => ir({ agrupar: e.target.value })} className={`${inputClase} mt-1 w-36`}>
                                {Object.entries(agrupaciones).map(([k, v]) => (
                                    <option key={k} value={k}>
                                        {v}
                                    </option>
                                ))}
                            </select>
                        </label>
                    </div>
                    <div>
                        <p className="mb-1 text-xs text-gray-500">Personas (hasta {MAX_VISIBLES} a la vez)</p>
                        <div className="flex flex-wrap gap-2">
                            {personas.map((p) => {
                                const activo = elegidos.includes(p.id);
                                return (
                                    <button
                                        key={p.id}
                                        type="button"
                                        onClick={() => alternar(p.id)}
                                        aria-pressed={activo}
                                        className={`flex items-center gap-1.5 rounded-full border px-3 py-1 text-sm ${activo ? 'border-gray-300 bg-white text-gray-800' : 'border-transparent bg-gray-100 text-gray-400'}`}
                                    >
                                        <span className="size-2.5 rounded-full" style={{ background: activo ? colorDe(p.id) : 'var(--color-gray-300)' }} aria-hidden="true" />
                                        {p.nombre}
                                        {p.id === yo && ' (vos)'}
                                    </button>
                                );
                            })}
                        </div>
                    </div>
                </section>

                <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
                    {(['reparadas', 'cotizadas', 'entregadas', 'recibidas', 'ventas', 'acciones', 'segundos', ...(importes ? IMPORTES : [])] as Indicador[]).map((i) => (
                        <Cifra key={i} titulo={NOMBRES[i]} valor={formato(i, suma(i, 'actual'))} actual={suma(i, 'actual')} anterior={suma(i, 'anterior')} detalle="Las personas elegidas" />
                    ))}
                </div>

                <Panel titulo="Ranking y evolución" ayuda="Elegí qué comparar.">
                    <div className="mb-3 flex flex-wrap gap-2">
                        {disponibles.map((i) => (
                            <button
                                key={i}
                                type="button"
                                onClick={() => setIndicador(i)}
                                aria-pressed={indicador === i}
                                className={`rounded-full px-3 py-1 text-xs font-medium ${indicador === i ? 'bg-brand-500 text-white' : 'bg-gray-100 text-gray-700'}`}
                            >
                                {NOMBRES[i]}
                            </button>
                        ))}
                    </div>
                    <div className="grid gap-4 lg:grid-cols-2">
                        <div>
                            <p className="mb-1 text-xs font-medium text-gray-600">{NOMBRES[indicador]} por persona</p>
                            <ResponsiveContainer width="100%" height={alto(ranking.length)}>
                                <BarChart data={ranking} layout="vertical" margin={{ left: 8, right: 24 }}>
                                    <CartesianGrid stroke="var(--color-gray-100)" horizontal={false} />
                                    <XAxis type="number" allowDecimals={false} tickFormatter={(v) => (indicador === 'segundos' ? `${Math.round(Number(v) / 3600)} h` : String(v))} {...ejeEstilo} />
                                    <YAxis type="category" dataKey="nombre" width={150} tickFormatter={corto} {...ejeEstilo} />
                                    <Tooltip {...tooltipEstilo} cursor={{ fill: 'var(--color-gray-100)' }} formatter={(v) => [formato(indicador, Number(v)), NOMBRES[indicador]]} />
                                    <Bar dataKey="valor" radius={[0, 4, 4, 0]} barSize={18}>
                                        {ranking.map((r) => (
                                            <Cell key={r.id} fill={colorDe(r.id)} />
                                        ))}
                                    </Bar>
                                </BarChart>
                            </ResponsiveContainer>
                        </div>
                        <div>
                            <p className="mb-1 text-xs font-medium text-gray-600">{NOMBRES[indicador]} en el tiempo</p>
                            <ResponsiveContainer width="100%" height={280}>
                                <LineChart data={evolucion} margin={{ left: -8, right: 8, top: 8 }}>
                                    <CartesianGrid stroke="var(--color-gray-100)" vertical={false} />
                                    <XAxis dataKey="etiqueta" interval="preserveStartEnd" minTickGap={16} {...ejeEstilo} />
                                    <YAxis allowDecimals={false} tickFormatter={(v) => (indicador === 'segundos' ? `${Math.round(Number(v) / 3600)} h` : IMPORTES.includes(indicador) ? `${Math.round(Number(v) / 1000)}k` : String(v))} {...ejeEstilo} />
                                    <Tooltip {...tooltipEstilo} formatter={(v, n) => [formato(indicador, Number(v)), String(n)]} />
                                    <Legend wrapperStyle={{ fontSize: 12 }} />
                                    {visibles.map((p) => (
                                        <Line
                                            key={p.id}
                                            type="linear"
                                            dataKey={`p${p.id}`}
                                            name={p.nombre}
                                            stroke={colorDe(p.id)}
                                            strokeWidth={2}
                                            dot={evolucion.length <= 16 ? { r: 3, strokeWidth: 0, fill: colorDe(p.id) } : false}
                                            activeDot={{ r: 5 }}
                                        />
                                    ))}
                                </LineChart>
                            </ResponsiveContainer>
                        </div>
                    </div>
                </Panel>

                <Panel
                    titulo="Tipos de trabajo reparados"
                    ayuda="Cada orden reparada suma a cada tipo que tiene. Elegí un tipo para ver cuántos hizo cada uno."
                    acciones={
                        <select value={tipo} onChange={(e) => setTipo(e.target.value)} className={`${inputClase} w-48`} aria-label="Tipo de trabajo">
                            {tipos_trabajo.map((t) => (
                                <option key={t} value={t}>
                                    {t}
                                </option>
                            ))}
                        </select>
                    }
                >
                    <div className="grid gap-4 lg:grid-cols-3">
                        <div>
                            <p className="mb-1 text-xs font-medium text-gray-600">{tipo}: reparadas por persona</p>
                            <ResponsiveContainer width="100%" height={alto(delTipo.length)}>
                                <BarChart data={delTipo} layout="vertical" margin={{ left: 8, right: 24 }}>
                                    <XAxis type="number" allowDecimals={false} {...ejeEstilo} />
                                    <YAxis type="category" dataKey="nombre" width={150} tickFormatter={corto} {...ejeEstilo} />
                                    <Tooltip {...tooltipEstilo} cursor={{ fill: 'var(--color-gray-100)' }} formatter={(v) => [String(v), tipo]} />
                                    <Bar dataKey="valor" radius={[0, 4, 4, 0]} barSize={18}>
                                        {delTipo.map((r) => (
                                            <Cell key={r.id} fill={colorDe(r.id)} />
                                        ))}
                                    </Bar>
                                </BarChart>
                            </ResponsiveContainer>
                        </div>
                        <div className="lg:col-span-2">
                            <p className="mb-1 text-xs font-medium text-gray-600">Qué reparó cada uno</p>
                            {apilado.length === 0 ? (
                                <p className="py-10 text-center text-sm text-gray-500">No hay reparaciones en el período.</p>
                            ) : (
                                <ResponsiveContainer width="100%" height={alto(apilado.length)}>
                                    <BarChart data={apilado} layout="vertical" margin={{ left: 8, right: 24 }}>
                                        <XAxis type="number" allowDecimals={false} {...ejeEstilo} />
                                        <YAxis type="category" dataKey="nombre" width={150} tickFormatter={corto} {...ejeEstilo} />
                                        <Tooltip {...tooltipEstilo} cursor={{ fill: 'var(--color-gray-100)' }} />
                                        <Legend wrapperStyle={{ fontSize: 12 }} />
                                        {[...principales, ...(hayOtros ? ['Otros'] : [])].map((k, i) => (
                                            <Bar key={k} dataKey={k} stackId="t" fill={color(k === 'Otros' ? 8 : i)} stroke="var(--color-gray-50)" strokeWidth={2} barSize={18} />
                                        ))}
                                    </BarChart>
                                </ResponsiveContainer>
                            )}
                        </div>
                    </div>
                    {torta.length > 0 && (
                        <div className="mt-4 grid items-center gap-4 lg:grid-cols-3">
                            <div>
                                <p className="mb-1 text-xs font-medium text-gray-600">Total del equipo, por tipo</p>
                                <ResponsiveContainer width="100%" height={240}>
                                    <PieChart>
                                        <Pie data={torta} dataKey="valor" nameKey="nombre" innerRadius={55} outerRadius={95} stroke="var(--color-gray-50)" strokeWidth={2}>
                                            {torta.map((t) => (
                                                <Cell key={t.nombre} fill={t.fill} />
                                            ))}
                                        </Pie>
                                        <Tooltip {...tooltipEstilo} />
                                    </PieChart>
                                </ResponsiveContainer>
                            </div>
                            <ul className="space-y-1 text-sm lg:col-span-2">
                                {torta.map((t) => (
                                    <li key={t.nombre} className="flex items-center gap-2">
                                        <span className="size-2.5 rounded-full" style={{ background: t.fill }} aria-hidden="true" />
                                        <span className="text-gray-700">{t.nombre}</span>
                                        <span className="font-medium text-gray-800 tabular-nums">{t.valor}</span>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}
                </Panel>

                <div className="grid gap-4 lg:grid-cols-2">
                    <Panel titulo="Efectividad del taller" ayuda="De lo que cada técnico cerró, cuánto quedó reparado y cuánto sin reparación.">
                        {efectividad.length === 0 ? (
                            <p className="py-10 text-center text-sm text-gray-500">No hay órdenes cerradas en el período.</p>
                        ) : (
                            <ResponsiveContainer width="100%" height={alto(efectividad.length)}>
                                <BarChart data={efectividad} layout="vertical" stackOffset="expand" margin={{ left: 8, right: 24 }}>
                                    <XAxis type="number" tickFormatter={(v) => `${Math.round(Number(v) * 100)} %`} {...ejeEstilo} />
                                    <YAxis type="category" dataKey="nombre" width={150} tickFormatter={corto} {...ejeEstilo} />
                                    <Tooltip {...tooltipEstilo} cursor={{ fill: 'var(--color-gray-100)' }} />
                                    <Legend wrapperStyle={{ fontSize: 12 }} />
                                    <Bar dataKey="Reparadas" stackId="e" fill={color(0)} stroke="var(--color-gray-50)" strokeWidth={2} barSize={18} />
                                    <Bar dataKey="No reparadas" stackId="e" fill={color(1)} stroke="var(--color-gray-50)" strokeWidth={2} barSize={18} />
                                </BarChart>
                            </ResponsiveContainer>
                        )}
                    </Panel>

                    <Panel titulo="Perfiles comparados" ayuda={`Elegí hasta ${MAX_RADAR}. Cada eje: 100 = lo más alto del equipo en el período.`}>
                        <div className="mb-2 flex flex-wrap gap-1.5">
                            {visibles.map((p) => {
                                const activo = radar.includes(p.id);
                                return (
                                    <button
                                        key={p.id}
                                        type="button"
                                        aria-pressed={activo}
                                        onClick={() => setRadar((r) => (activo ? r.filter((x) => x !== p.id) : r.length >= MAX_RADAR ? r : [...r, p.id]))}
                                        className={`flex items-center gap-1 rounded-full px-2.5 py-0.5 text-xs ${activo ? 'bg-gray-800 text-white' : 'bg-gray-100 text-gray-600'}`}
                                    >
                                        <span className="size-2 rounded-full" style={{ background: colorDe(p.id) }} aria-hidden="true" />
                                        {p.nombre}
                                    </button>
                                );
                            })}
                        </div>
                        <ResponsiveContainer width="100%" height={300}>
                            <RadarChart data={perfil} outerRadius="72%">
                                <PolarGrid stroke="var(--color-gray-200)" />
                                <PolarAngleAxis dataKey="eje" tick={{ fill: 'var(--color-gray-600)', fontSize: 11 }} />
                                <PolarRadiusAxis domain={[0, 100]} tick={false} axisLine={false} />
                                <Tooltip {...tooltipEstilo} formatter={(v, n) => [`${v} de 100`, String(n)]} />
                                <Legend wrapperStyle={{ fontSize: 12 }} />
                                {radar.map((id) => (
                                    <Radar
                                        key={id}
                                        dataKey={`p${id}`}
                                        name={personas.find((p) => p.id === id)?.nombre ?? ''}
                                        stroke={colorDe(id)}
                                        fill={colorDe(id)}
                                        fillOpacity={0.15}
                                        strokeWidth={2}
                                    />
                                ))}
                            </RadarChart>
                        </ResponsiveContainer>
                    </Panel>
                </div>

                <div className="grid gap-4 lg:grid-cols-2">
                    <Panel titulo="Cuándo se trabaja" ayuda="Acciones registradas por día de la semana y hora (todas las personas).">
                        <div className="overflow-x-auto">
                            <table className="text-[10px] text-gray-500">
                                <thead>
                                    <tr>
                                        <th />
                                        {Array.from({ length: 24 }, (_, h) => (
                                            <th key={h} className="w-5 font-normal">
                                                {h % 3 === 0 ? h : ''}
                                            </th>
                                        ))}
                                    </tr>
                                </thead>
                                <tbody>
                                    {DIAS.map((d, i) => (
                                        <tr key={d}>
                                            <th className="pr-1 text-right font-normal">{d}</th>
                                            {Array.from({ length: 24 }, (_, h) => {
                                                const n = calor.get(`${i + 1}-${h}`) ?? 0;
                                                return (
                                                    <td key={h} className="p-px">
                                                        <div
                                                            title={`${d} ${h}:00 — ${n} acciones`}
                                                            className="size-5 rounded-sm"
                                                            style={{
                                                                background: n === 0 ? 'var(--color-gray-100)' : `color-mix(in oklab, var(--serie-1) ${Math.round(15 + (n / maxCalor) * 85)}%, transparent)`,
                                                            }}
                                                        />
                                                    </td>
                                                );
                                            })}
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                        <p className="mt-2 text-xs text-gray-500">Más oscuro = más acciones. Máximo en una hora: {maxCalor}.</p>
                    </Panel>

                    <Panel titulo="Acciones por sección" ayuda="En qué parte del sistema registró acciones cada uno.">
                        {porModulo.length === 0 ? (
                            <p className="py-10 text-center text-sm text-gray-500">No hay acciones en el período.</p>
                        ) : (
                            <ResponsiveContainer width="100%" height={alto(porModulo.length)}>
                                <BarChart data={porModulo} layout="vertical" margin={{ left: 8, right: 24 }}>
                                    <XAxis type="number" allowDecimals={false} {...ejeEstilo} />
                                    <YAxis type="category" dataKey="nombre" width={150} tickFormatter={corto} {...ejeEstilo} />
                                    <Tooltip {...tooltipEstilo} cursor={{ fill: 'var(--color-gray-100)' }} />
                                    <Legend wrapperStyle={{ fontSize: 12 }} />
                                    {nombresModulos.map((k, i) => (
                                        <Bar key={k} dataKey={k} stackId="m" fill={color(k === 'Otros' ? 8 : i)} stroke="var(--color-gray-50)" strokeWidth={2} barSize={18} />
                                    ))}
                                </BarChart>
                            </ResponsiveContainer>
                        )}
                    </Panel>
                </div>

                <Panel titulo="Tabla completa" ayuda="Tocá una columna para ordenar. Debajo de cada número, la variación contra el período anterior.">
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead className="text-left text-xs text-gray-500">
                                <tr>
                                    {(['nombre', ...columnas] as (Indicador | 'nombre')[]).map((c) => (
                                        <th key={c} className={`px-2 py-2 align-bottom ${c === 'nombre' ? '' : 'text-right'}`}>
                                            <button
                                                type="button"
                                                onClick={() => setOrden((o) => ({ col: c, desc: o.col === c ? !o.desc : c !== 'nombre' }))}
                                                className="inline-flex items-center gap-1 hover:text-gray-800"
                                            >
                                                {c === 'nombre' ? 'Persona' : NOMBRES[c]}
                                                {orden.col === c && (orden.desc ? <ArrowDown className="size-3" aria-hidden="true" /> : <ArrowUp className="size-3" aria-hidden="true" />)}
                                            </button>
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-gray-100">
                                {filas.map((p) => (
                                    <tr key={p.id} className={p.id === yo ? 'bg-brand-50/40' : ''}>
                                        <td className="min-w-48 px-2 py-2">
                                            <span className="flex items-center gap-2 font-medium text-gray-800">
                                                <span className="size-2.5 shrink-0 rounded-full" style={{ background: colorDe(p.id) }} aria-hidden="true" />
                                                {p.nombre}
                                            </span>
                                            {p.rol && <span className="ml-4.5 text-xs text-gray-500">{p.rol}</span>}
                                        </td>
                                        {columnas.map((c) => {
                                            const v = variacion(numero(p[c]), numero(p.anterior[c]));
                                            return (
                                                <td key={c} className="px-2 py-2 text-right whitespace-nowrap tabular-nums">
                                                    <span className="text-gray-800">{formato(c, p[c])}</span>
                                                    {v !== null && v !== 0 && (
                                                        <span className={`block text-[11px] ${v > 0 ? 'text-emerald-700' : 'text-red-600'}`}>
                                                            {v > 0 ? '+' : ''}
                                                            {v} %
                                                        </span>
                                                    )}
                                                </td>
                                            );
                                        })}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </Panel>
            </div>
        </AdminLayout>
    );
}
