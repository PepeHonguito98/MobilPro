/**
 * Personal y costo laboral (/panel/finanzas/personal) — plan maestro económico, etapa 4.
 * Registra lo que cuesta cada persona en cada período con importes cargados a mano. No liquida sueldos
 * ni calcula aportes: cada costo se paga como un gasto común.
 */
import { router, useForm } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { AvisoExito, botonPrimario, botonSecundario, Campo, inputClase, Modal } from '@/components/clientes/ui';
import { AvisoDemo, ModalMotivo, Opciones, PestanasFinanzas } from '@/components/finanzas/Comun';
import CuentaPago from '@/components/finanzas/CuentaPago';
import type { CuentaPagoOpcion } from '@/components/finanzas/CuentaPago';
import type { DivisaOpcion } from '@/components/finanzas/Divisa';
import AdminLayout from '@/layouts/AdminLayout';
import { usePuede } from '@/lib/permisos';
import { moneda } from '@/types/clientes';

type Op = { valor: string; texto: string };
type Props = {
    disponible: boolean;
    filtros: { desde: string; hasta: string };
    resumen: { filas: { id: number; nombre: string; puesto: string | null; total: string; periodos: Record<string, string> }[]; periodos: string[]; total: string };
    personal: { id: number; nombre: string; puesto: string | null; activo: boolean }[];
    costos: { id: number; persona: string | null; periodo: string; concepto: string; importe: string; anulado: boolean; motivo: string | null }[];
    usuarios: Op[];
    categorias: Op[];
    medios: Op[];
    cuentas: CuentaPagoOpcion[];
    divisas: DivisaOpcion[];
    periodo_actual: string;
    demo: boolean;
};

export default function Nomina(p: Props) {
    const puede = usePuede();
    const [modo, setModo] = useState<'persona' | 'costo' | null>(null);
    const [anular, setAnular] = useState<number | null>(null);
    const ir = (c: Partial<{ desde: string; hasta: string }>) => router.get(route('panel.finanzas.nomina'), { ...p.filtros, ...c }, { preserveScroll: true, replace: true });

    if (!p.disponible) {
        return (
            <AdminLayout title="Personal">
                <PestanasFinanzas actual="panel.finanzas.nomina" />
                <p className="rounded-2xl border border-gray-200 bg-white p-6 text-sm text-gray-600">Esta base todavía no tiene el costo laboral preparado.</p>
            </AdminLayout>
        );
    }
    return (
        <AdminLayout title="Personal">
            <PestanasFinanzas actual="panel.finanzas.nomina" />
            <AvisoDemo demo={p.demo} />
            <AvisoExito />
            <p className="mb-4 rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs text-amber-800">
                Costo laboral de gestión: no es una liquidación de sueldos ni calcula aportes, cargas o aguinaldo. Se registra el costo real de cada período con el importe que se pagó.
            </p>
            <div className="mb-4 flex flex-wrap items-end gap-3">
                <label className="text-xs text-gray-600">
                    Desde
                    <input type="month" value={p.filtros.desde} onChange={(e) => ir({ desde: e.target.value })} className={inputClase} />
                </label>
                <label className="text-xs text-gray-600">
                    Hasta
                    <input type="month" value={p.filtros.hasta} onChange={(e) => ir({ hasta: e.target.value })} className={inputClase} />
                </label>
                {puede('finanzas.registrar') && p.personal.some((x) => x.activo) && (
                    <button type="button" className={botonPrimario} onClick={() => setModo('costo')}>
                        <Plus className="size-4" aria-hidden /> Registrar costo
                    </button>
                )}
                <button type="button" className={botonSecundario} onClick={() => setModo('persona')}>
                    Nueva persona
                </button>
            </div>

            <section className="mb-4 rounded-2xl border border-gray-200 bg-white">
                <h2 className="border-b border-gray-100 px-4 py-3 text-sm font-semibold text-gray-800">Costo laboral del período: {moneda(p.resumen.total)}</h2>
                {p.resumen.filas.length === 0 ? (
                    <p className="p-4 text-sm text-gray-500">No hay costos registrados en el período.</p>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="min-w-full text-sm">
                            <thead>
                                <tr className="text-left text-xs text-gray-500">
                                    <th className="px-4 py-2">Persona</th>
                                    {p.resumen.periodos.map((m) => (
                                        <th key={m} className="px-2 py-2 text-right">
                                            {m}
                                        </th>
                                    ))}
                                    <th className="px-4 py-2 text-right">Total</th>
                                </tr>
                            </thead>
                            <tbody>
                                {p.resumen.filas.map((f) => (
                                    <tr key={f.id} className="border-t border-gray-100">
                                        <td className="px-4 py-2">
                                            {f.nombre}
                                            {f.puesto && <span className="block text-xs text-gray-500">{f.puesto}</span>}
                                        </td>
                                        {p.resumen.periodos.map((m) => (
                                            <td key={m} className="px-2 py-2 text-right tabular-nums">
                                                {f.periodos[m] ? moneda(f.periodos[m]) : '—'}
                                            </td>
                                        ))}
                                        <td className="px-4 py-2 text-right font-semibold tabular-nums">{moneda(f.total)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </section>

            <section className="mb-4 rounded-2xl border border-gray-200 bg-white">
                <h2 className="border-b border-gray-100 px-4 py-3 text-sm font-semibold text-gray-800">Últimos costos registrados</h2>
                <ul className="divide-y divide-gray-100 text-sm">
                    {p.costos.length === 0 && <li className="p-4 text-gray-500">Todavía no hay costos.</li>}
                    {p.costos.map((c) => (
                        <li key={c.id} className={`flex flex-wrap items-center justify-between gap-2 px-4 py-2 ${c.anulado ? 'opacity-60' : ''}`}>
                            <span className={c.anulado ? 'line-through' : ''}>
                                {c.persona} · {c.periodo} · {c.concepto} · {moneda(c.importe)}
                                {c.anulado && <span className="block text-xs text-red-700 no-underline">Anulado — {c.motivo}</span>}
                            </span>
                            {!c.anulado && puede('finanzas.anular') && (
                                <button type="button" className="text-xs font-medium text-red-700 hover:underline" onClick={() => setAnular(c.id)}>
                                    Anular
                                </button>
                            )}
                        </li>
                    ))}
                </ul>
            </section>

            {modo === 'persona' && <ModalPersona usuarios={p.usuarios} onClose={() => setModo(null)} />}
            {modo === 'costo' && <ModalCosto p={p} onClose={() => setModo(null)} />}
            {anular !== null && (
                <ModalMotivo
                    abierto
                    titulo="Anular costo laboral"
                    url={route('panel.finanzas.nomina.anular', anular)}
                    boton="Anular"
                    onClose={() => setAnular(null)}
                    texto={<p>Se anula el costo y también el gasto con el que se pagó (el dinero vuelve a la caja con una reversión).</p>}
                />
            )}
        </AdminLayout>
    );
}

function ModalPersona({ usuarios, onClose }: { usuarios: Op[]; onClose: () => void }) {
    const f = useForm({ nombre: '', puesto: '', user_id: '' });
    return (
        <Modal abierto titulo="Nueva persona" onClose={onClose}>
            <div className="space-y-3">
                <Campo label="Nombre" error={f.errors.nombre}>
                    <input value={f.data.nombre} onChange={(e) => f.setData('nombre', e.target.value)} className={inputClase} maxLength={120} />
                </Campo>
                <Campo label="Puesto (opcional)" error={f.errors.puesto}>
                    <input value={f.data.puesto} onChange={(e) => f.setData('puesto', e.target.value)} className={inputClase} maxLength={80} />
                </Campo>
                <Campo label="Usuario del sistema (opcional)" error={f.errors.user_id}>
                    <select value={f.data.user_id} onChange={(e) => f.setData('user_id', e.target.value)} className={inputClase}>
                        <Opciones opciones={usuarios} vacia="Sin usuario" />
                    </select>
                </Campo>
                <div className="flex justify-end">
                    <button type="button" className={botonPrimario} disabled={f.processing} onClick={() => f.post(route('panel.finanzas.nomina.persona'), { preserveScroll: true, onSuccess: onClose })}>
                        Guardar
                    </button>
                </div>
            </div>
        </Modal>
    );
}

function ModalCosto({ p, onClose }: { p: Props; onClose: () => void }) {
    const activos = p.personal.filter((x) => x.activo).map((x) => ({ valor: String(x.id), texto: x.nombre }));
    const f = useForm({
        personal_id: activos[0]?.valor ?? '',
        periodo: p.periodo_actual,
        concepto: 'Sueldo',
        importe: '',
        categoria_id: p.categorias.find((c) => c.texto === 'Sueldos y cargas')?.valor ?? p.categorias[0]?.valor ?? '',
        medio: p.medios[0]?.valor ?? '',
        observaciones: '',
        cuenta_financiera_id: '',
        importe_moneda: '',
        cotizacion: '',
    });
    return (
        <Modal abierto titulo="Registrar costo laboral" onClose={onClose}>
            <div className="space-y-3">
                <div className="grid gap-3 sm:grid-cols-2">
                    <Campo label="Persona" error={f.errors.personal_id}>
                        <select value={f.data.personal_id} onChange={(e) => f.setData('personal_id', e.target.value)} className={inputClase}>
                            <Opciones opciones={activos} />
                        </select>
                    </Campo>
                    <Campo label="Período" error={f.errors.periodo}>
                        <input type="month" value={f.data.periodo} onChange={(e) => f.setData('periodo', e.target.value)} className={inputClase} />
                    </Campo>
                    <Campo label="Concepto" error={f.errors.concepto}>
                        <input value={f.data.concepto} onChange={(e) => f.setData('concepto', e.target.value)} className={inputClase} maxLength={80} />
                    </Campo>
                    <Campo label="Categoría del gasto" error={f.errors.categoria_id}>
                        <select value={f.data.categoria_id} onChange={(e) => f.setData('categoria_id', e.target.value)} className={inputClase}>
                            <Opciones opciones={p.categorias} />
                        </select>
                    </Campo>
                    <CuentaPago
                        cuentas={p.cuentas}
                        medios={p.medios}
                        divisas={p.divisas}
                        valor={f.data}
                        errores={f.errors}
                        etiqueta="Importe pagado"
                        onChange={(v) => f.setData((d) => ({ ...d, ...v }))}
                    />
                </div>
                <div className="flex justify-end">
                    <button type="button" className={botonPrimario} disabled={f.processing} onClick={() => f.post(route('panel.finanzas.nomina.costo'), { preserveScroll: true, onSuccess: onClose })}>
                        Registrar y pagar
                    </button>
                </div>
            </div>
        </Modal>
    );
}
