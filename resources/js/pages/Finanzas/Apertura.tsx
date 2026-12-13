/**
 * Puesta en marcha contable (/panel/finanzas/puesta-en-marcha) — plan maestro económico, hito H.
 *
 * Paso 1: fecha de inicio (una sola vez). Paso 2: asiento de apertura con los saldos iniciales
 * (una sola vez). Todos los importes los carga una persona; el sistema no propone ni calcula saldos.
 */
import { router, useForm } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
import { route } from 'ziggy-js';
import { AvisoExito, botonPrimario, botonSecundario, Campo, inputClase } from '@/components/clientes/ui';
import { AvisoDemo, Opciones, PestanasFinanzas } from '@/components/finanzas/Comun';
import AdminLayout from '@/layouts/AdminLayout';
import { soloImporte } from '@/lib/importe';
import { moneda } from '@/types/clientes';

type Op = { valor: string; texto: string };
type Props = {
    disponible: boolean;
    inicio: string | null;
    fecha: string;
    impacto: { asientos: number; ventas: number; entregas: number; caja: number; cuenta_corriente: number; periodos_cerrados: string[] } | null;
    apertura: { numero: number; total: string; fecha: string } | null;
    cuentas_financieras: Op[];
    cuentas: Op[];
    demo: boolean;
};
type Dinero = { cuenta_financiera_id: string; importe: string };
type Otra = { cuenta_id: string; debe: string; haber: string; detalle: string };

export default function Apertura(p: Props) {
    return (
        <AdminLayout title="Puesta en marcha">
            <PestanasFinanzas actual="panel.finanzas.apertura" />
            <AvisoDemo demo={p.demo} />
            <AvisoExito />
            {!p.disponible ? (
                <p className="rounded-2xl border border-gray-200 bg-white p-6 text-sm text-gray-600">Esta base todavía no tiene la actualización de la contabilidad.</p>
            ) : p.inicio === null ? (
                <PasoInicio fecha={p.fecha} impacto={p.impacto} />
            ) : (
                <>
                    <p className="mb-4 rounded-2xl border border-gray-200 bg-white p-4 text-sm text-gray-700">
                        La contabilidad rige desde el <strong>{p.inicio.split('-').reverse().join('/')}</strong>. Lo anterior se conserva pero no se asienta.
                    </p>
                    {p.apertura ? (
                        <p className="rounded-2xl border border-green-200 bg-green-50 p-4 text-sm text-green-800">
                            Asiento de apertura n.º {p.apertura.numero} del {p.apertura.fecha} por {moneda(p.apertura.total)}. No se modifica ni se repite.
                        </p>
                    ) : (
                        <PasoApertura financieras={p.cuentas_financieras} cuentas={p.cuentas} />
                    )}
                </>
            )}
        </AdminLayout>
    );
}

function PasoInicio({ fecha, impacto }: { fecha: string; impacto: Props['impacto'] }) {
    const f = useForm({ fecha, observaciones: '', confirmo: false });
    return (
        <section className="space-y-3 rounded-2xl border border-gray-200 bg-white p-4">
            <h2 className="text-sm font-semibold text-gray-800">Paso 1 · Fecha de inicio de la contabilidad</h2>
            <p className="text-xs text-gray-500">
                Desde esta fecha se contabilizan las operaciones. Lo anterior queda en sus registros pero no en los libros. Una vez fijada no se puede cambiar: miralo primero con la vista previa.
            </p>
            <div className="flex flex-wrap items-end gap-3">
                <Campo label="Fecha de inicio" error={f.errors.fecha}>
                    <input type="date" value={f.data.fecha} onChange={(e) => f.setData('fecha', e.target.value)} className={inputClase} />
                </Campo>
                <button type="button" className={botonSecundario} onClick={() => router.get(route('panel.finanzas.apertura'), { fecha: f.data.fecha }, { preserveScroll: true, replace: true })}>
                    Ver qué quedaría fuera
                </button>
            </div>
            {impacto && (
                <ul className="list-disc space-y-0.5 pl-5 text-sm text-gray-700">
                    <li>{impacto.asientos} asiento(s) anteriores</li>
                    <li>{impacto.ventas} venta(s), {impacto.entregas} entrega(s), {impacto.caja} movimiento(s) de caja y {impacto.cuenta_corriente} de cuenta corriente anteriores</li>
                    {impacto.periodos_cerrados.length > 0 && <li>Períodos cerrados anteriores: {impacto.periodos_cerrados.join(', ')}</li>}
                </ul>
            )}
            <Campo label="Observaciones (opcional)" error={f.errors.observaciones}>
                <input value={f.data.observaciones} onChange={(e) => f.setData('observaciones', e.target.value)} className={inputClase} maxLength={500} />
            </Campo>
            <label className="flex items-center gap-2 text-sm text-gray-700">
                <input type="checkbox" checked={f.data.confirmo} onChange={(e) => f.setData('confirmo', e.target.checked)} />
                Entiendo que la fecha de inicio no se puede cambiar
            </label>
            {f.errors.confirmo && <p className="text-xs text-red-700">{f.errors.confirmo}</p>}
            <button type="button" className={botonPrimario} disabled={f.processing} onClick={() => f.post(route('panel.finanzas.apertura.inicio'), { preserveScroll: true })}>
                Fijar fecha de inicio
            </button>
        </section>
    );
}

function PasoApertura({ financieras, cuentas }: { financieras: Op[]; cuentas: Op[] }) {
    const f = useForm<{ dinero: Dinero[]; otras: Otra[]; observaciones: string; confirmo: boolean }>({
        dinero: financieras.map((c) => ({ cuenta_financiera_id: c.valor, importe: '' })),
        otras: [],
        observaciones: '',
        confirmo: false,
    });
    const err = f.errors as Record<string, string>;
    const nombre = (id: string) => financieras.find((c) => c.valor === id)?.texto ?? id;
    const otra = (i: number, k: keyof Otra, v: string) => f.setData('otras', f.data.otras.map((o, j) => (j === i ? { ...o, [k]: v } : o)));
    return (
        <section className="space-y-4 rounded-2xl border border-gray-200 bg-white p-4">
            <h2 className="text-sm font-semibold text-gray-800">Paso 2 · Asiento de apertura</h2>
            <p className="text-xs text-gray-500">
                Cargá los saldos con los que arranca la contabilidad, con su respaldo (extractos, arqueo, inventario, lo que indique el contador). El asiento tiene que cuadrar solo: el sistema no
                completa diferencias.
            </p>
            <div>
                <h3 className="mb-1 text-xs font-semibold text-gray-600">Dinero en cuentas financieras</h3>
                {financieras.length === 0 ? (
                    <p className="text-sm text-gray-500">No hay cuentas financieras. Creá las cuentas en la pestaña «Cuentas» para cargar su saldo inicial.</p>
                ) : (
                    <div className="space-y-2">
                        {f.data.dinero.map((d, i) => (
                            <div key={d.cuenta_financiera_id} className="flex items-center justify-between gap-3">
                                <span className="text-sm text-gray-700">{nombre(d.cuenta_financiera_id)}</span>
                                <input
                                    inputMode="decimal"
                                    aria-label={`Saldo inicial de ${nombre(d.cuenta_financiera_id)}`}
                                    value={d.importe}
                                    onChange={(e) => f.setData('dinero', f.data.dinero.map((x, j) => (j === i ? { ...x, importe: soloImporte(e.target.value) } : x)))}
                                    className={`${inputClase} max-w-40 text-right`}
                                    placeholder="0,00"
                                />
                            </div>
                        ))}
                    </div>
                )}
            </div>
            <div>
                <h3 className="mb-1 text-xs font-semibold text-gray-600">Otras cuentas (mercadería, deudas, capital…)</h3>
                <div className="space-y-2">
                    {f.data.otras.map((o, i) => (
                        <div key={i} className="grid gap-2 sm:grid-cols-[1fr_8rem_8rem_auto]">
                            <select aria-label="Cuenta" value={o.cuenta_id} onChange={(e) => otra(i, 'cuenta_id', e.target.value)} className={inputClase}>
                                <Opciones opciones={cuentas} vacia="Elegir cuenta" />
                            </select>
                            <input inputMode="decimal" aria-label="Debe" placeholder="Debe" value={o.debe} onChange={(e) => otra(i, 'debe', soloImporte(e.target.value))} className={`${inputClase} text-right`} />
                            <input inputMode="decimal" aria-label="Haber" placeholder="Haber" value={o.haber} onChange={(e) => otra(i, 'haber', soloImporte(e.target.value))} className={`${inputClase} text-right`} />
                            <button type="button" aria-label="Quitar línea" className="text-red-700" onClick={() => f.setData('otras', f.data.otras.filter((_, j) => j !== i))}>
                                <Trash2 className="size-4" aria-hidden />
                            </button>
                        </div>
                    ))}
                </div>
                <button type="button" className={`${botonSecundario} mt-2`} onClick={() => f.setData('otras', [...f.data.otras, { cuenta_id: '', debe: '', haber: '', detalle: '' }])}>
                    <Plus className="size-4" aria-hidden /> Agregar cuenta
                </button>
            </div>
            {(err.lineas || err.dinero) && <p className="text-sm text-red-700">{err.lineas ?? err.dinero}</p>}
            <Campo label="Observaciones (opcional)" error={f.errors.observaciones}>
                <input value={f.data.observaciones} onChange={(e) => f.setData('observaciones', e.target.value)} className={inputClase} maxLength={500} />
            </Campo>
            <label className="flex items-center gap-2 text-sm text-gray-700">
                <input type="checkbox" checked={f.data.confirmo} onChange={(e) => f.setData('confirmo', e.target.checked)} />
                Verifiqué los saldos: el asiento de apertura no se modifica
            </label>
            {f.errors.confirmo && <p className="text-xs text-red-700">{f.errors.confirmo}</p>}
            <button type="button" className={botonPrimario} disabled={f.processing} onClick={() => f.post(route('panel.finanzas.apertura.store'), { preserveScroll: true })}>
                Registrar asiento de apertura
            </button>
        </section>
    );
}
