/**
 * Rendimiento (/panel/rendimiento) — etapa 17E.
 *
 * Panel general para socio y admin: cifras del período comparadas con el período anterior
 * de igual duración, un gráfico por métrica (día, semana o mes) y las tablas de técnicos y
 * vendedores. Todos los números vienen del servidor (registros reales de la base en uso).
 */
import { Link, router } from '@inertiajs/react';
import { FlaskConical } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { inputClase } from '@/components/clientes/ui';
import { PestanasFinanzas } from '@/components/finanzas/Comun';
import { BarrasSerie, Cifra, Panel, Tabla, etiquetaFecha } from '@/components/graficos/Graficos';
import AdminLayout from '@/layouts/AdminLayout';
import { fechaIso } from '@/lib/fecha';
import { SoloAvanzado } from '@/lib/modo';
import { duracion } from '@/lib/reloj';
import { moneda } from '@/types/clientes';

type Totales = {
    ventas: string;
    cantidad_ventas: number;
    cobrado: string;
    ingresadas: number;
    finalizadas: number;
    segundos: number;
    ticket: string;
};
type Fila = Omit<Totales, 'ticket'> & { clave: string };
type Tecnico = {
    id: number;
    nombre: string;
    tomadas: number;
    asignadas: number;
    finalizadas: number;
    segundos: number;
    promedio_segundos: number | null;
    pendientes: number;
};
type Vendedor = {
    id: number;
    nombre: string;
    ventas: number;
    vendido: string;
    cobrado: string;
    ordenes: number;
    aceptados: number;
    devoluciones: number;
    devuelto: string;
    ticket: string;
};
type Props = {
    filtros: { desde: string; hasta: string; agrupar: string };
    anterior: { desde: string; hasta: string; totales: Totales };
    actual: { serie: Fila[]; totales: Totales };
    tecnicos: Tecnico[];
    vendedores: Vendedor[];
    agrupaciones: Record<string, string>;
    demo: boolean;
};

const METRICAS = {
    ventas: { texto: 'Ventas ($)', formato: (n: number) => moneda(n.toFixed(2)) },
    cobrado: { texto: 'Cobrado neto ($)', formato: (n: number) => moneda(n.toFixed(2)) },
    ingresadas: { texto: 'Órdenes ingresadas', formato: (n: number) => String(n) },
    finalizadas: { texto: 'Órdenes finalizadas', formato: (n: number) => String(n) },
    segundos: { texto: 'Tiempo efectivo', formato: (n: number) => duracion(n) },
} as const;
type Metrica = keyof typeof METRICAS;


export default function Index({ filtros, anterior, actual, tecnicos, vendedores, agrupaciones, demo }: Props) {
    const [metrica, setMetrica] = useState<Metrica>('ventas');
    const a = actual.totales;
    const b = anterior.totales;
    const aplicar = (c: Partial<Props['filtros']>) =>
        router.get(route('panel.rendimiento'), { ...filtros, ...c }, { preserveScroll: true, replace: true });
    const hoy = new Date();
    const atajo = (desde: Date, hasta: Date = hoy) => aplicar({ desde: fechaIso(desde), hasta: fechaIso(hasta) });
    const lunes = new Date(hoy);
    lunes.setDate(hoy.getDate() - ((hoy.getDay() + 6) % 7));

    return (
        <AdminLayout title="Rendimiento">
            <PestanasFinanzas actual="panel.rendimiento" />
            <p className="mb-3 text-sm text-gray-600">
                Para comparar persona por persona, con gráficos y tipos de trabajo:{' '}
                <Link href={route('panel.estadisticas.equipo')} className="font-medium text-brand-600 hover:underline">
                    Estadísticas del equipo
                </Link>
            </p>
            {demo && (
                <p
                    className="mb-3 flex items-center gap-2 rounded-xl border border-amber-200 bg-amber-50 px-4 py-2 text-sm text-amber-900"
                    role="note"
                >
                    <FlaskConical className="size-4" aria-hidden /> Números de la base de demostración, no del negocio real.
                </p>
            )}
            <div className="mb-4 flex flex-col gap-3 rounded-2xl border border-gray-200 bg-white p-4">
                <div className="flex flex-wrap gap-2">
                    {(
                        [
                            ['Hoy', () => atajo(hoy)],
                            ['Esta semana', () => atajo(lunes)],
                            ['Este mes', () => atajo(new Date(hoy.getFullYear(), hoy.getMonth(), 1))],
                            [
                                'Mes anterior',
                                () => atajo(new Date(hoy.getFullYear(), hoy.getMonth() - 1, 1), new Date(hoy.getFullYear(), hoy.getMonth(), 0)),
                            ],
                            ['Este año', () => atajo(new Date(hoy.getFullYear(), 0, 1))],
                        ] as [string, () => void][]
                    ).map(([t, f]) => (
                        <button
                            key={t}
                            type="button"
                            onClick={f}
                            className="rounded-full border border-gray-300 bg-white px-3 py-1 text-sm text-gray-700 hover:bg-gray-100"
                        >
                            {t}
                        </button>
                    ))}
                </div>
                <div className="grid grid-cols-2 gap-2 sm:flex sm:items-end">
                    <label className="text-xs text-gray-600">
                        Desde
                        <input
                            type="date"
                            value={filtros.desde}
                            onChange={(e) => e.target.value && aplicar({ desde: e.target.value })}
                            className={`${inputClase} mt-1`}
                        />
                    </label>
                    <label className="text-xs text-gray-600">
                        Hasta
                        <input
                            type="date"
                            value={filtros.hasta}
                            onChange={(e) => e.target.value && aplicar({ hasta: e.target.value })}
                            className={`${inputClase} mt-1`}
                        />
                    </label>
                    <label className="col-span-2 text-xs text-gray-600 sm:col-span-1">
                        Agrupar
                        <select value={filtros.agrupar} onChange={(e) => aplicar({ agrupar: e.target.value })} className={`${inputClase} mt-1`}>
                            {Object.entries(agrupaciones).map(([v, t]) => (
                                <option key={v} value={v}>
                                    {t}
                                </option>
                            ))}
                        </select>
                    </label>
                </div>
                <p className="text-xs text-gray-500">
                    Se compara con el período anterior de la misma duración: del {etiquetaFecha(anterior.desde)} al {etiquetaFecha(anterior.hasta)}.
                </p>
            </div>

            <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-3 xl:grid-cols-6">
                <Cifra
                    titulo="Ventas"
                    valor={moneda(a.ventas)}
                    detalle={`${a.cantidad_ventas} ventas`}
                    actual={Number(a.ventas)}
                    anterior={Number(b.ventas)}
                />
                <Cifra titulo="Ticket promedio" valor={moneda(a.ticket)} actual={Number(a.ticket)} anterior={Number(b.ticket)} />
                <Cifra titulo="Cobrado neto" valor={moneda(a.cobrado)} actual={Number(a.cobrado)} anterior={Number(b.cobrado)} />
                <Cifra titulo="Órdenes ingresadas" valor={String(a.ingresadas)} actual={a.ingresadas} anterior={b.ingresadas} />
                <Cifra titulo="Órdenes finalizadas" valor={String(a.finalizadas)} actual={a.finalizadas} anterior={b.finalizadas} />
                <Cifra titulo="Tiempo efectivo" valor={duracion(a.segundos)} actual={a.segundos} anterior={b.segundos} />
            </div>

            <div className="mb-4">
                <SoloAvanzado aviso="El gráfico por día, semana o mes está en el modo avanzado.">
                    <Panel
                        titulo={METRICAS[metrica].texto}
                        acciones={
                            <select
                                value={metrica}
                                onChange={(e) => setMetrica(e.target.value as Metrica)}
                                aria-label="Métrica del gráfico"
                                className={`${inputClase} h-8 w-auto text-xs`}
                            >
                                {Object.entries(METRICAS).map(([k, m]) => (
                                    <option key={k} value={k}>
                                        {m.texto}
                                    </option>
                                ))}
                            </select>
                        }
                    >
                        <BarrasSerie
                            nombre={METRICAS[metrica].texto}
                            puntos={actual.serie.map((f) => ({ clave: f.clave, etiqueta: etiquetaFecha(f.clave), valor: Number(f[metrica]) }))}
                            formato={METRICAS[metrica].formato}
                            vacio="Sin datos en este período."
                        />
                    </Panel>
                </SoloAvanzado>
            </div>

            <div className="grid gap-4 xl:grid-cols-2">
                <Panel
                    titulo="Técnicos"
                    ayuda="Tomadas y asignadas en el período; finalizadas = pasaron a «Listo para retirar» o «Sin reparación». Pendientes: lo que tiene hoy."
                >
                    <Tabla
                        columnas={['Técnico', 'Tomadas', 'Asignadas', 'Finalizadas', 'Tiempo efectivo', 'Promedio', 'Pendientes']}
                        filas={tecnicos.map((t) => [
                            t.nombre,
                            t.tomadas,
                            t.asignadas,
                            t.finalizadas,
                            duracion(t.segundos),
                            t.promedio_segundos === null ? '—' : duracion(t.promedio_segundos),
                            t.pendientes,
                        ])}
                        vacio="No hay técnicos con actividad."
                    />
                </Panel>
                <Panel
                    titulo="Vendedores"
                    ayuda="Por quien registró cada operación. Cobrado = cobros registrados en la caja (ventas, órdenes y cuentas), neto de reversiones."
                >
                    <Tabla
                        columnas={['Usuario', 'Ventas', 'Vendido', 'Cobrado', 'Ticket', 'Órdenes', 'Presup. aceptados', 'Devoluciones']}
                        filas={vendedores.map((v) => [
                            v.nombre,
                            v.ventas,
                            moneda(v.vendido),
                            moneda(v.cobrado),
                            moneda(v.ticket),
                            v.ordenes,
                            v.aceptados,
                            v.devoluciones > 0 ? `${v.devoluciones} (${moneda(v.devuelto)})` : '0',
                        ])}
                        vacio="Sin operaciones en el período."
                    />
                </Panel>
            </div>
        </AdminLayout>
    );
}
