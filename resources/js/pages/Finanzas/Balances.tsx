/**
 * Balances (/panel/finanzas/balances) — plan maestro económico, etapa 5.
 * Situación patrimonial a una fecha, cierre de ejercicio y flujo proyectado de dinero (solo con
 * vencimientos y plantillas ya cargados; no estima cobranzas).
 */
import { router, useForm } from '@inertiajs/react';
import { route } from 'ziggy-js';
import { AvisoExito, botonPrimario, Campo, inputClase } from '@/components/clientes/ui';
import { AvisoDemo, PestanasFinanzas } from '@/components/finanzas/Comun';
import GraficoLinea from '@/components/finanzas/GraficoLinea';
import { enMoneda } from '@/components/finanzas/Divisa';
import SelectorCuentas from '@/components/finanzas/SelectorCuentas';
import type { CuentaSeleccion } from '@/components/finanzas/SelectorCuentas';
import AdminLayout from '@/layouts/AdminLayout';
import { usePuede } from '@/lib/permisos';
import { moneda } from '@/types/clientes';

type Fila = { id: number; codigo: string; nombre: string; saldo: string };
type Tendencia = {
    desde: string;
    hasta: string;
    dias: { fecha: string; saldo: string }[];
    saldo: string;
    saldo_anterior: string;
    variacion: string | null;
    /** saldo en pesos (una divisa, a su valor actual); saldo_moneda, en la moneda de la cuenta. */
    por_cuenta: { id: number; nombre: string; color: string; saldo: string; moneda: string; saldo_moneda: string }[];
};
type Props = {
    hasta: string;
    hoy: string;
    situacion: {
        activo: string;
        pasivo: string;
        patrimonio: string;
        resultado_sin_cerrar: string;
        diferencia: string;
        detalle: { activo: Fila[]; pasivo: Fila[]; patrimonio: Fila[] };
    };
    flujo: {
        saldo_actual: string;
        horizontes: { dias: number; proveedores: string; recurrentes: string; saldo: string }[];
        sin_vencimiento: string;
        recurrentes_sin_importe: number;
        por_cobrar: string;
    };
    ultimo_cierre: { numero: number; fecha: string } | null;
    demo: boolean;
    tendencia: Tendencia | null;
    seleccion: CuentaSeleccion[];
    filtros_tendencia: { desde: string; hasta: string };
};

const iso = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
const fechaCorta = (v: string) => v.split('-').reverse().join('/');

/**
 * Tendencia del saldo (gráfico de línea) y saldo por cuenta (barras con su color), de las cuentas marcadas. El saldo
 * incluye las transferencias entre cuentas: muestra dónde está el dinero.
 */
function TendenciaSaldo({ t, seleccion, filtros, hasta }: { t: Tendencia; seleccion: CuentaSeleccion[]; filtros: { desde: string; hasta: string }; hasta: string }) {
    const ir = (d: string, h: string) => router.get(route('panel.finanzas.balances'), { hasta, t_desde: d, t_hasta: h }, { preserveScroll: true, replace: true });
    const hoy = new Date();
    const atajos: [string, Date, Date][] = [
        ['Este mes', new Date(hoy.getFullYear(), hoy.getMonth(), 1), hoy],
        ['Mes pasado', new Date(hoy.getFullYear(), hoy.getMonth() - 1, 1), new Date(hoy.getFullYear(), hoy.getMonth(), 0)],
        ['Últimos 3 meses', new Date(hoy.getFullYear(), hoy.getMonth() - 2, 1), hoy],
        ['Este año', new Date(hoy.getFullYear(), 0, 1), hoy],
    ];
    const v = t.variacion === null ? null : Number(t.variacion);
    const max = Math.max(1, ...t.por_cuenta.map((c) => Math.abs(Number(c.saldo))));
    const color = seleccion.length > 0 && seleccion.filter((c) => c.marcada).length === 1 ? seleccion.find((c) => c.marcada)!.color : '#3b82f6';

    return (
        <>
            <div className="mb-3 flex flex-wrap items-end justify-between gap-2">
                <div className="flex flex-wrap gap-2">
                    {atajos.map(([texto, d, h]) => {
                        const activo = filtros.desde === iso(d) && filtros.hasta === iso(h);
                        return (
                            <button
                                key={texto}
                                type="button"
                                aria-pressed={activo}
                                onClick={() => ir(iso(d), iso(h))}
                                className={`rounded-full border px-3 py-1 text-sm ${activo ? 'border-brand-300 bg-brand-50 text-brand-700' : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-100'}`}
                            >
                                {texto}
                            </button>
                        );
                    })}
                </div>
                <div className="flex gap-2">
                    <label className="text-xs text-gray-600">
                        Desde
                        <input type="date" value={filtros.desde} max={filtros.hasta} onChange={(e) => e.target.value && ir(e.target.value, filtros.hasta)} className={inputClase} />
                    </label>
                    <label className="text-xs text-gray-600">
                        Hasta
                        <input type="date" value={filtros.hasta} min={filtros.desde} onChange={(e) => e.target.value && ir(filtros.desde, e.target.value)} className={inputClase} />
                    </label>
                </div>
            </div>
            <SelectorCuentas cuentas={seleccion} conSaldo />
            <div className="mb-4 grid gap-4 lg:grid-cols-3">
                <section className="rounded-2xl border border-gray-200 bg-white p-4 lg:col-span-2">
                    <h2 className="text-sm font-semibold text-gray-800">Tendencia del saldo</h2>
                    <div className="mt-1 flex flex-wrap items-baseline gap-x-4 gap-y-1">
                        <p className="text-2xl font-semibold tabular-nums text-gray-900">{moneda(t.saldo)}</p>
                        <p className="text-sm">
                            {v === null ? (
                                <span className="text-gray-500">Sin saldo antes del {fechaCorta(t.desde)} para comparar</span>
                            ) : (
                                <span className={v > 0 ? 'text-green-700' : v < 0 ? 'text-red-700' : 'text-gray-500'}>
                                    {v > 0 ? '+' : ''}
                                    {t.variacion}% <span className="text-gray-500">vs. saldo al inicio ({moneda(t.saldo_anterior)})</span>
                                </span>
                            )}
                        </p>
                    </div>
                    <GraficoLinea puntos={t.dias} color={color} />
                    <p className="text-xs text-gray-500">Saldo al cierre de cada día, del {fechaCorta(t.desde)} al {fechaCorta(t.dias.at(-1)?.fecha ?? t.hasta)}.</p>
                </section>
                <section className="rounded-2xl border border-gray-200 bg-white p-4">
                    <h2 className="mb-3 text-sm font-semibold text-gray-800">Saldo por cuenta</h2>
                    {t.por_cuenta.length === 0 ? (
                        <p className="text-sm text-gray-500">No hay cuentas marcadas.</p>
                    ) : (
                        <ul className="space-y-2.5">
                            {t.por_cuenta.map((c) => (
                                <li key={c.id}>
                                    <div className="flex justify-between gap-2 text-sm">
                                        <span className="flex min-w-0 items-center gap-1.5 text-gray-700">
                                            <span className="size-2.5 shrink-0 rounded-full" style={{ backgroundColor: c.color }} aria-hidden="true" />
                                            <span className="truncate">
                                                {c.nombre}
                                                {c.moneda !== 'ARS' && <span className="text-gray-500"> · {enMoneda(c.moneda, c.saldo_moneda)}</span>}
                                            </span>
                                        </span>
                                        <span className={`tabular-nums ${c.saldo.startsWith('-') ? 'text-red-700' : 'text-gray-900'}`}>{moneda(c.saldo)}</span>
                                    </div>
                                    <div className="mt-1 h-2 rounded-full bg-gray-100">
                                        <div className="h-2 rounded-full" style={{ width: `${(Math.abs(Number(c.saldo)) / max) * 100}%`, backgroundColor: c.color }} />
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                    <p className="mt-3 text-xs text-gray-500">Al {fechaCorta(t.dias.at(-1)?.fecha ?? t.hasta)}.</p>
                </section>
            </div>
        </>
    );
}

export default function Balances({ hasta, hoy, situacion, flujo, ultimo_cierre, demo, tendencia, seleccion, filtros_tendencia }: Props) {
    const puede = usePuede();
    const f = useForm({ fecha: hoy, observaciones: '', confirmo: false });
    const bloque = (titulo: string, total: string, filas: Fila[]) => (
        <div>
            <h3 className="flex justify-between text-sm font-semibold text-gray-800">
                <span>{titulo}</span>
                <span className="tabular-nums">{moneda(total)}</span>
            </h3>
            <ul className="mt-1 space-y-0.5 text-xs text-gray-600">
                {filas.map((x) => (
                    <li key={x.id} className="flex justify-between">
                        <span>
                            {x.codigo} {x.nombre}
                        </span>
                        <span className="tabular-nums">{moneda(x.saldo)}</span>
                    </li>
                ))}
            </ul>
        </div>
    );
    return (
        <AdminLayout title="Balances">
            <PestanasFinanzas actual="panel.finanzas.balances" />
            <AvisoDemo demo={demo} />
            <AvisoExito />
            {tendencia && <TendenciaSaldo t={tendencia} seleccion={seleccion} filtros={filtros_tendencia} hasta={hasta} />}
            <section className="mb-4 rounded-2xl border border-gray-200 bg-white p-4">
                <div className="mb-3 flex flex-wrap items-end justify-between gap-3">
                    <h2 className="text-sm font-semibold text-gray-800">Situación patrimonial</h2>
                    <label className="text-xs text-gray-600">
                        Al
                        <input type="date" value={hasta} max={hoy} onChange={(e) => router.get(route('panel.finanzas.balances'), { hasta: e.target.value, t_desde: filtros_tendencia.desde, t_hasta: filtros_tendencia.hasta }, { preserveScroll: true, replace: true })} className={inputClase} />
                    </label>
                </div>
                <div className="grid gap-6 md:grid-cols-2">
                    {bloque('Activo', situacion.activo, situacion.detalle.activo)}
                    <div className="space-y-4">
                        {bloque('Pasivo', situacion.pasivo, situacion.detalle.pasivo)}
                        {bloque('Patrimonio neto', situacion.patrimonio, situacion.detalle.patrimonio)}
                        <p className="flex justify-between text-sm font-semibold text-gray-800">
                            <span>Resultado sin cerrar</span>
                            <span className="tabular-nums">{moneda(situacion.resultado_sin_cerrar)}</span>
                        </p>
                    </div>
                </div>
                <p className={`mt-3 text-xs ${situacion.diferencia === '0.00' ? 'text-green-700' : 'text-red-700'}`}>
                    {situacion.diferencia === '0.00' ? 'El balance cuadra: activo = pasivo + patrimonio + resultado.' : `Diferencia sin explicar: ${moneda(situacion.diferencia)}.`}
                </p>
                <p className="mt-1 text-xs text-gray-500">Informe de gestión. Muestra lo asentado desde el inicio de la contabilidad.</p>
            </section>

            <section className="mb-4 rounded-2xl border border-gray-200 bg-white p-4">
                <h2 className="mb-2 text-sm font-semibold text-gray-800">Flujo proyectado de dinero</h2>
                <p className="mb-2 text-sm text-gray-700">Dinero hoy: {moneda(flujo.saldo_actual)}</p>
                <table className="min-w-full text-sm">
                    <thead>
                        <tr className="text-left text-xs text-gray-500">
                            <th className="py-1">Horizonte</th>
                            <th className="py-1 text-right">Pagos a proveedores</th>
                            <th className="py-1 text-right">Gastos recurrentes</th>
                            <th className="py-1 text-right">Dinero estimado</th>
                        </tr>
                    </thead>
                    <tbody>
                        {flujo.horizontes.map((h) => (
                            <tr key={h.dias} className="border-t border-gray-100">
                                <td className="py-1">{h.dias} días</td>
                                <td className="py-1 text-right tabular-nums">−{moneda(h.proveedores)}</td>
                                <td className="py-1 text-right tabular-nums">−{moneda(h.recurrentes)}</td>
                                <td className={`py-1 text-right font-semibold tabular-nums ${h.saldo.startsWith('-') ? 'text-red-700' : ''}`}>{moneda(h.saldo)}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
                <p className="mt-2 text-xs text-gray-500">
                    No incluye cobranzas ni ventas futuras (hoy hay {moneda(flujo.por_cobrar)} por cobrar en cuentas corrientes, sin fecha). Compras sin vencimiento: {moneda(flujo.sin_vencimiento)}.
                    {flujo.recurrentes_sin_importe > 0 && ` ${flujo.recurrentes_sin_importe} gasto(s) recurrente(s) sin importe habitual no se suman.`} Lo vencido figura en el primer horizonte.
                </p>
            </section>

            {puede('contabilidad.administrar') && (
                <section className="space-y-3 rounded-2xl border border-gray-200 bg-white p-4">
                    <h2 className="text-sm font-semibold text-gray-800">Cierre de ejercicio</h2>
                    <p className="text-xs text-gray-500">
                        Registra un asiento que salda ingresos y egresos contra «Resultados acumulados». {ultimo_cierre ? `Último cierre: asiento ${ultimo_cierre.numero} del ${ultimo_cierre.fecha}.` : 'Todavía no hay cierres.'} Se
                        revierte como cualquier asiento; no cierra períodos.
                    </p>
                    <div className="flex flex-wrap items-end gap-3">
                        <Campo label="Cerrar al" error={f.errors.fecha}>
                            <input type="date" value={f.data.fecha} max={hoy} onChange={(e) => f.setData('fecha', e.target.value)} className={inputClase} />
                        </Campo>
                        <Campo label="Observaciones (opcional)" error={f.errors.observaciones}>
                            <input value={f.data.observaciones} onChange={(e) => f.setData('observaciones', e.target.value)} className={inputClase} maxLength={500} />
                        </Campo>
                    </div>
                    <label className="flex items-center gap-2 text-sm text-gray-700">
                        <input type="checkbox" checked={f.data.confirmo} onChange={(e) => f.setData('confirmo', e.target.checked)} />
                        Confirmo que quiero registrar el cierre
                    </label>
                    {f.errors.confirmo && <p className="text-xs text-red-700">{f.errors.confirmo}</p>}
                    <button type="button" className={botonPrimario} disabled={f.processing} onClick={() => f.post(route('panel.finanzas.balances.cierre'), { preserveScroll: true })}>
                        Cerrar ejercicio
                    </button>
                </section>
            )}
        </AdminLayout>
    );
}
