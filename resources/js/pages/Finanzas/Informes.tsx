/**
 * Informes financieros (/panel/finanzas/informes) — etapa 19F.
 *
 * El RESULTADO (lo ganado o perdido, desde la contabilidad) se muestra separado del FLUJO DE
 * EFECTIVO (el dinero que entró y salió de la caja): una venta a cuenta es resultado sin
 * flujo, y cobrar una deuda vieja es flujo sin resultado. Comparación con el período
 * anterior de igual duración, evolución de 12 meses, deudas, caja por medio y márgenes.
 */
import { AlertTriangle } from 'lucide-react';
import { useState } from 'react';
import { AvisoGestion, PestanasFinanzas, SelectorPeriodo } from '@/components/finanzas/Comun';
import { BarrasConSigno, BarrasHorizontales, Cifra, Panel, etiquetaFecha } from '@/components/graficos/Graficos';
import AdminLayout from '@/layouts/AdminLayout';
import { SoloAvanzado } from '@/lib/modo';
import { moneda } from '@/types/clientes';
import type { Deudas, Flujo, MargenAcumulado, Resultado, SaldoMedio } from '@/types/finanzas';
import AvisoFallo from '@/components/finanzas/AvisoFalloSincronizacion';
import LibroIngresosEgresos, { TablaFlujo } from '@/components/finanzas/LibroIngresosEgresos';
import type { LibroDatos, TablaFlujoDatos } from '@/components/finanzas/LibroIngresosEgresos';
import SelectorCuentas from '@/components/finanzas/SelectorCuentas';
import type { CuentaSeleccion } from '@/components/finanzas/SelectorCuentas';

type Props = {
    filtros: { desde: string; hasta: string };
    informe: {
        resultado: Resultado;
        flujo: Flujo;
        caja_por_medio: SaldoMedio[];
        deudas: Deudas;
        margenes: { ventas: MargenAcumulado; reparaciones: MargenAcumulado };
    };
    anterior: { desde: string; hasta: string; resultado: Resultado; flujo: Flujo };
    evolucion: { clave: string; ingresos: string; egresos: string; resultado: string; flujo: string }[];
    tabla_flujo: TablaFlujoDatos;
    libro: LibroDatos;
    seleccion: CuentaSeleccion[];
    sin_sincronizar: number;
    fallo_sincronizacion: { mensaje: string; fecha: string } | null;
};

const n = Number;
const pesos = (x: number) => moneda(x.toFixed(2));
const fecha = (iso: string) => iso.split('-').reverse().join('/');

export default function Informes({ filtros, informe, anterior, evolucion, tabla_flujo, libro, seleccion, sin_sincronizar, fallo_sincronizacion }: Props) {
    const r = informe.resultado;
    const ra = anterior.resultado;
    const f = informe.flujo;
    const fa = anterior.flujo;
    const d = informe.deudas;
    const [serie, setSerie] = useState<'resultado' | 'flujo'>('resultado');

    return (
        <AdminLayout title="Informes financieros">
            <PestanasFinanzas actual="panel.finanzas.informes" />
            <AvisoGestion />
            <SelectorPeriodo ruta="panel.finanzas.informes" filtros={filtros} />
            <p className="mb-4 text-xs text-gray-500">
                Las comparaciones son contra el período anterior de igual duración ({fecha(anterior.desde)} al {fecha(anterior.hasta)}).
            </p>
            {fallo_sincronizacion && <AvisoFallo fallo={fallo_sincronizacion} />}
            {sin_sincronizar > 0 && (
                <p
                    className="mb-4 flex items-start gap-2 rounded-xl border border-amber-200 bg-amber-50 px-4 py-2 text-sm text-amber-900"
                    role="alert"
                >
                    <AlertTriangle className="mt-0.5 size-4 shrink-0" aria-hidden />
                    {sin_sincronizar} operaciones todavía no tienen asiento, así que el resultado no las incluye. Se asientan solas al confirmar cada
                    operación; si quedaron pendientes, se ponen al día con «Sincronizar» en Contabilidad (las de períodos cerrados, solo reabriendo el
                    período). Esta pantalla no modifica datos.
                </p>
            )}

            <h2 className="mb-2 text-sm font-semibold text-gray-800">Resultado del período (lo ganado o perdido)</h2>
            <div className="mb-2 grid grid-cols-2 gap-3 lg:grid-cols-5">
                <Cifra
                    titulo="Ventas y servicios"
                    valor={moneda(r.ingresos_operativos)}
                    actual={n(r.ingresos_operativos)}
                    anterior={n(ra.ingresos_operativos)}
                />
                <Cifra titulo="Costo de lo vendido" valor={moneda(r.costos)} actual={n(r.costos)} anterior={n(ra.costos)} inverso />
                <Cifra titulo="Resultado bruto" valor={moneda(r.resultado_bruto)} actual={n(r.resultado_bruto)} anterior={n(ra.resultado_bruto)} />
                <Cifra
                    titulo="Gastos"
                    valor={moneda(r.gastos)}
                    detalle={n(r.otros_ingresos) !== 0 ? `Otros ingresos: ${moneda(r.otros_ingresos)}` : undefined}
                    actual={n(r.gastos)}
                    anterior={n(ra.gastos)}
                    inverso
                />
                <Cifra
                    titulo="Resultado neto"
                    valor={moneda(r.resultado_neto)}
                    actual={n(r.resultado_neto)}
                    anterior={n(ra.resultado_neto)}
                    tono={n(r.resultado_neto) < 0 ? 'mal' : 'bien'}
                />
            </div>
            <p className="mb-5 text-xs text-gray-500">
                El costo solo incluye lo que tiene costo registrado (ver Costos y márgenes). Neto = bruto + otros ingresos − gastos.
            </p>

            <h2 className="mb-2 text-sm font-semibold text-gray-800">Flujo de efectivo (dinero que entró y salió)</h2>
            <SelectorCuentas cuentas={seleccion} />
            <div className="mb-5 grid gap-3 lg:grid-cols-3">
                <Cifra titulo="Entradas" valor={moneda(f.entradas)} actual={n(f.entradas)} anterior={n(fa.entradas)} />
                <Cifra titulo="Salidas" valor={moneda(f.salidas)} actual={n(f.salidas)} anterior={n(fa.salidas)} inverso />
                <Cifra
                    titulo="Flujo neto"
                    valor={moneda(f.neto)}
                    actual={n(f.neto)}
                    anterior={n(fa.neto)}
                    tono={n(f.neto) < 0 ? 'alerta' : undefined}
                />
            </div>

            <TablaFlujo datos={tabla_flujo} />
            <LibroIngresosEgresos libro={libro} />

            <SoloAvanzado aviso="La evolución de 12 meses y el flujo por tipo de movimiento están en el modo avanzado.">
                <div className="mb-4 grid gap-4 lg:grid-cols-2">
                    <Panel
                        titulo="Evolución de los últimos 12 meses"
                        acciones={
                            <div className="flex gap-1" role="tablist">
                                {(
                                    [
                                        ['resultado', 'Resultado neto'],
                                        ['flujo', 'Flujo neto'],
                                    ] as const
                                ).map(([v, t]) => (
                                    <button
                                        key={v}
                                        type="button"
                                        role="tab"
                                        aria-selected={serie === v}
                                        onClick={() => setSerie(v)}
                                        className={`rounded-lg px-2.5 py-1 text-xs font-medium ${serie === v ? 'bg-brand-50 text-brand-700' : 'text-gray-600 hover:bg-gray-50'}`}
                                    >
                                        {t}
                                    </button>
                                ))}
                            </div>
                        }
                    >
                        <BarrasConSigno
                            nombre={serie === 'resultado' ? 'Resultado neto mensual' : 'Flujo neto mensual'}
                            puntos={evolucion.map((m) => ({
                                clave: m.clave,
                                etiqueta: etiquetaFecha(m.clave),
                                valor: n(serie === 'resultado' ? m.resultado : m.flujo),
                                detalle: serie === 'resultado' ? `Ingresos ${moneda(m.ingresos)} · Egresos ${moneda(m.egresos)}` : undefined,
                            }))}
                            formato={pesos}
                            vacio="Sin movimientos en los últimos 12 meses."
                        />
                    </Panel>

                    <Panel titulo="Flujo por tipo de movimiento" ayuda="Neto de cada tipo en el período (sin transferencias entre medios).">
                        {f.por_tipo.length === 0 ? (
                            <p className="text-sm text-gray-500">Sin movimientos en el período.</p>
                        ) : (
                            <BarrasHorizontales
                                filas={f.por_tipo.map((t) => ({ clave: t.tipo, texto: t.texto, valor: n(t.neto) }))}
                                formato={pesos}
                            />
                        )}
                    </Panel>
                </div>
            </SoloAvanzado>

            <div className="grid gap-4 lg:grid-cols-3">
                <Panel titulo="Caja por medio" ayuda={`Saldo al ${fecha(filtros.hasta)}.`}>
                    <ul className="divide-y divide-gray-100 text-sm">
                        {informe.caja_por_medio.map((s) => (
                            <li key={s.medio || 'sin'} className="flex justify-between py-1.5">
                                <span className="text-gray-700">{s.nombre}</span>
                                <span className={`font-medium tabular-nums ${n(s.saldo) < 0 ? 'text-red-700' : 'text-gray-800'}`}>
                                    {moneda(s.saldo)}
                                </span>
                            </li>
                        ))}
                        {informe.caja_por_medio.length === 0 && <li className="py-1.5 text-gray-500">Sin movimientos.</li>}
                    </ul>
                </Panel>

                <Panel
                    titulo="Deudas a hoy"
                    ayuda="Según las cuentas corrientes: incluyen órdenes aprobadas que todavía no se entregaron. El resultado reconoce esas reparaciones al entregarlas."
                >
                    <dl className="space-y-2 text-sm">
                        <div className="flex justify-between">
                            <dt className="text-gray-700">Clientes que deben ({d.clientes_cantidad})</dt>
                            <dd className="font-medium tabular-nums">{moneda(d.clientes_deben)}</dd>
                        </div>
                        <div className="flex justify-between">
                            <dt className="text-gray-700">Saldo a favor de clientes</dt>
                            <dd className="font-medium tabular-nums">{moneda(d.clientes_a_favor)}</dd>
                        </div>
                        <div className="flex justify-between border-t border-gray-100 pt-2">
                            <dt className="text-gray-700">Deuda con proveedores</dt>
                            <dd className="font-medium tabular-nums">{moneda(d.proveedores_total)}</dd>
                        </div>
                        <div className="flex justify-between">
                            <dt className="text-gray-700">De eso, vencido</dt>
                            <dd className={`font-medium tabular-nums ${n(d.proveedores_vencido) > 0 ? 'text-red-700' : ''}`}>
                                {moneda(d.proveedores_vencido)}
                            </dd>
                        </div>
                    </dl>
                </Panel>

                <Panel titulo="Márgenes del período">
                    <dl className="space-y-2 text-sm">
                        {(
                            [
                                ['Ventas', informe.margenes.ventas],
                                ['Reparaciones', informe.margenes.reparaciones],
                            ] as const
                        ).map(([t, m]) => (
                            <div key={t}>
                                <div className="flex justify-between">
                                    <dt className="text-gray-700">
                                        {t} ({m.cantidad})
                                    </dt>
                                    <dd className={`font-medium tabular-nums ${n(m.margen) < 0 ? 'text-red-700' : ''}`}>{moneda(m.margen)}</dd>
                                </div>
                                <p className="text-xs text-gray-500">
                                    Ingreso {moneda(m.ingreso)} − costo {moneda(m.costo)}
                                    {m.sin_costo > 0 && ` · ${m.sin_costo} sin costo completo`}
                                </p>
                            </div>
                        ))}
                    </dl>
                </Panel>
            </div>
        </AdminLayout>
    );
}
