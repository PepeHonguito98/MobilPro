/**
 * Situación económica y rentabilidad (/panel/finanzas/rentabilidad) — plan maestro económico, etapa 6.
 * Panel con lo que hay, lo que se debe y lo que se gana, más el margen de las reparaciones por orden,
 * técnico y cliente. Solo lectura. El margen usa el costo registrado: no estima el que falta.
 */
import { AvisoDemo, PestanasFinanzas, SelectorPeriodo } from '@/components/finanzas/Comun';
import AdminLayout from '@/layouts/AdminLayout';
import { moneda } from '@/types/clientes';

type Fila = { id?: number | null; orden_id?: number; numero?: string; nombre?: string; cliente?: string; ingreso: string; costo: string; margen: string; cantidad?: number; sin_costo?: boolean };
type Props = {
    filtros: { desde: string; hasta: string };
    panel: {
        dinero: string;
        por_cobrar: string;
        por_pagar: string;
        vencido: string;
        ingresos: string;
        resultado: string;
        resultado_bruto: string;
        margen_bruto_pct: string | null;
        flujo: { dias: number; saldo: string }[];
        alertas: string[];
    };
    rentabilidad: { ordenes: Fila[]; tecnicos: Fila[]; clientes: Fila[]; sin_costo: number };
    demo: boolean;
};

export default function Rentabilidad({ filtros, panel, rentabilidad, demo }: Props) {
    const dato = (titulo: string, valor: string, rojo = false) => (
        <div className="rounded-xl border border-gray-100 bg-gray-50 px-3 py-2">
            <p className="text-xs text-gray-500">{titulo}</p>
            <p className={`text-base font-semibold tabular-nums ${rojo ? 'text-red-700' : 'text-gray-800'}`}>{valor}</p>
        </div>
    );
    return (
        <AdminLayout title="Situación económica">
            <PestanasFinanzas actual="panel.finanzas.rentabilidad" />
            <AvisoDemo demo={demo} />
            <SelectorPeriodo ruta="panel.finanzas.rentabilidad" filtros={filtros} />
            {panel.alertas.length > 0 && (
                <ul className="mb-4 list-disc space-y-1 rounded-xl border border-amber-200 bg-amber-50 p-3 pl-7 text-sm text-amber-800">
                    {panel.alertas.map((a) => (
                        <li key={a}>{a}</li>
                    ))}
                </ul>
            )}
            <section className="mb-4 grid grid-cols-2 gap-3 rounded-2xl border border-gray-200 bg-white p-4 sm:grid-cols-4">
                {dato('Dinero hoy', moneda(panel.dinero))}
                {dato('Por cobrar (cuentas corrientes)', moneda(panel.por_cobrar))}
                {dato('Por pagar a proveedores', moneda(panel.por_pagar))}
                {dato('Vencido con proveedores', moneda(panel.vencido), panel.vencido !== '0.00')}
                {dato('Ingresos del período', moneda(panel.ingresos))}
                {dato('Resultado bruto', moneda(panel.resultado_bruto))}
                {dato('Margen bruto', panel.margen_bruto_pct ? `${panel.margen_bruto_pct} %` : '—')}
                {dato('Resultado neto', moneda(panel.resultado), panel.resultado.startsWith('-'))}
            </section>
            <p className="mb-2 text-xs text-gray-500">
                Dinero estimado a 30/60/90 días: {panel.flujo.map((f) => `${f.dias}d ${moneda(f.saldo)}`).join(' · ')} (solo pagos y gastos recurrentes cargados; no estima cobranzas).
            </p>

            <p className="mb-2 rounded-xl border border-gray-200 bg-white p-3 text-xs text-gray-600">
                Rentabilidad de reparaciones entregadas: ingreso menos el costo registrado de repuestos y costos de la orden.
                {rentabilidad.sin_costo > 0 && ` ${rentabilidad.sin_costo} orden(es) tienen repuestos sin costo registrado: su margen está sobreestimado.`} No incluye gastos generales ni costo laboral.
            </p>
            <div className="grid gap-4 lg:grid-cols-3">
                <Tabla titulo="Por técnico" filas={rentabilidad.tecnicos} nombre={(f) => f.nombre ?? '—'} />
                <Tabla titulo="Por cliente" filas={rentabilidad.clientes} nombre={(f) => f.nombre ?? '—'} />
                <Tabla titulo="Por orden" filas={rentabilidad.ordenes} nombre={(f) => `${f.numero} · ${f.cliente}${f.sin_costo ? ' (sin costo)' : ''}`} />
            </div>
        </AdminLayout>
    );
}

function Tabla({ titulo, filas, nombre }: { titulo: string; filas: Fila[]; nombre: (f: Fila) => string }) {
    return (
        <section className="rounded-2xl border border-gray-200 bg-white">
            <h2 className="border-b border-gray-100 px-4 py-3 text-sm font-semibold text-gray-800">{titulo}</h2>
            {filas.length === 0 ? (
                <p className="p-4 text-sm text-gray-500">Sin entregas en el período.</p>
            ) : (
                <ul className="divide-y divide-gray-100 text-sm">
                    {filas.map((f, i) => (
                        <li key={i} className="flex items-center justify-between gap-2 px-4 py-2">
                            <span className="min-w-0 truncate">
                                {nombre(f)}
                                {f.cantidad !== undefined && <span className="block text-xs text-gray-500">{f.cantidad} entrega(s) · ingreso {moneda(f.ingreso)}</span>}
                            </span>
                            <span className={`font-semibold tabular-nums ${f.margen.startsWith('-') ? 'text-red-700' : ''}`}>{moneda(f.margen)}</span>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}
