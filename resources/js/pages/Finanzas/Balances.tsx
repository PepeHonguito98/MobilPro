/**
 * Balances (/panel/finanzas/balances) — plan maestro económico, etapa 5.
 * Situación patrimonial a una fecha, cierre de ejercicio y flujo proyectado de dinero (solo con
 * vencimientos y plantillas ya cargados; no estima cobranzas).
 */
import { router, useForm } from '@inertiajs/react';
import { route } from 'ziggy-js';
import { AvisoExito, botonPrimario, Campo, inputClase } from '@/components/clientes/ui';
import { AvisoDemo, PestanasFinanzas } from '@/components/finanzas/Comun';
import AdminLayout from '@/layouts/AdminLayout';
import { usePuede } from '@/lib/permisos';
import { moneda } from '@/types/clientes';

type Fila = { id: number; codigo: string; nombre: string; saldo: string };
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
};

export default function Balances({ hasta, hoy, situacion, flujo, ultimo_cierre, demo }: Props) {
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
            <section className="mb-4 rounded-2xl border border-gray-200 bg-white p-4">
                <div className="mb-3 flex flex-wrap items-end justify-between gap-3">
                    <h2 className="text-sm font-semibold text-gray-800">Situación patrimonial</h2>
                    <label className="text-xs text-gray-600">
                        Al
                        <input type="date" value={hasta} max={hoy} onChange={(e) => router.get(route('panel.finanzas.balances'), { hasta: e.target.value }, { preserveScroll: true, replace: true })} className={inputClase} />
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
