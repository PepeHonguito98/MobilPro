/**
 * Por pagar (/panel/finanzas/por-pagar) — plan maestro económico, etapa 2.
 *
 * Compras abiertas por antigüedad de vencimiento (los pagos se aplican a las compras más antiguas
 * primero: es una estimación de gestión) y gastos recurrentes, que avisan pero nunca se
 * registran solos.
 */
import { router, useForm } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { AvisoExito, botonPrimario, botonSecundario, Campo, inputClase, Modal } from '@/components/clientes/ui';
import { AvisoDemo, Opciones, PestanasFinanzas } from '@/components/finanzas/Comun';
import AdminLayout from '@/layouts/AdminLayout';
import { soloImporte } from '@/lib/importe';
import { usePuede } from '@/lib/permisos';
import { moneda } from '@/types/clientes';

type Op = { valor: string; texto: string };
type Documento = {
    id: number;
    proveedor_id: number;
    proveedor: string;
    fecha: string;
    comprobante: string;
    vencimiento: string | null;
    dias: number | null;
    tramo: string;
    pendiente: string;
    importe: string;
};
type Recurrente = {
    id: number;
    descripcion: string;
    categoria: string | null;
    proveedor: string | null;
    importe: string | null;
    medio: string | null;
    periodicidad: string;
    proxima: string;
    proxima_texto: string;
    activo: boolean;
    toca: boolean;
};
type Props = {
    tramos: Record<string, string>;
    resumen: { tramos: Record<string, string>; documentos: Documento[]; total: string };
    recurrentes_disponible: boolean;
    recurrentes: Recurrente[];
    categorias: Op[];
    proveedores: Op[];
    medios: Op[];
    periodicidades: Op[];
    hoy: string;
    demo: boolean;
};

export default function PorPagar(p: Props) {
    const puede = usePuede();
    const [alta, setAlta] = useState(false);
    const [confirmar, setConfirmar] = useState<Recurrente | null>(null);

    return (
        <AdminLayout title="Por pagar">
            <PestanasFinanzas actual="panel.finanzas.por_pagar" />
            <AvisoDemo demo={p.demo} />
            <AvisoExito />

            <section className="mb-4 rounded-2xl border border-gray-200 bg-white">
                <h2 className="border-b border-gray-100 px-4 py-3 text-sm font-semibold text-gray-800">Compras pendientes de pago: {moneda(p.resumen.total)}</h2>
                <div className="grid grid-cols-2 gap-3 p-4 text-sm sm:grid-cols-5">
                    {Object.entries(p.tramos).map(([k, texto]) => (
                        <div key={k}>
                            <p className="text-xs text-gray-500">{texto}</p>
                            <p className={`font-semibold tabular-nums ${k === 'vencido' && p.resumen.tramos[k] !== '0.00' ? 'text-red-700' : 'text-gray-800'}`}>{moneda(p.resumen.tramos[k] ?? '0.00')}</p>
                        </div>
                    ))}
                </div>
                {p.resumen.documentos.length === 0 ? (
                    <p className="border-t border-gray-100 p-4 text-center text-sm text-gray-500">No hay compras pendientes.</p>
                ) : (
                    <ul className="divide-y divide-gray-100 border-t border-gray-100 text-sm">
                        {p.resumen.documentos.map((d) => (
                            <li key={d.id} className="flex flex-wrap items-center justify-between gap-2 px-4 py-2">
                                <span>
                                    <a href={route('panel.finanzas.proveedores.show', d.proveedor_id)} className="font-medium text-brand-600 hover:underline">
                                        {d.proveedor}
                                    </a>{' '}
                                    · {d.comprobante} · {d.fecha}
                                    <span className={`block text-xs ${d.tramo === 'vencido' ? 'text-red-700' : 'text-gray-500'}`}>
                                        {d.vencimiento ? `Vence ${d.vencimiento}${d.dias !== null && d.dias < 0 ? ` (hace ${-d.dias} días)` : ''}` : 'Sin vencimiento'}
                                    </span>
                                </span>
                                <span className="font-semibold tabular-nums">{moneda(d.pendiente)}</span>
                            </li>
                        ))}
                    </ul>
                )}
                <p className="border-t border-gray-100 px-4 py-2 text-xs text-gray-500">Los pagos se aplican a las compras más antiguas primero. Se paga desde la cuenta de cada proveedor.</p>
            </section>

            {p.recurrentes_disponible && (
                <section className="mb-4 rounded-2xl border border-gray-200 bg-white">
                    <div className="flex items-center justify-between border-b border-gray-100 px-4 py-3">
                        <h2 className="text-sm font-semibold text-gray-800">Gastos recurrentes</h2>
                        {puede('finanzas.registrar') && (
                            <button type="button" className={botonPrimario} onClick={() => setAlta(true)}>
                                <Plus className="size-4" aria-hidden /> Nuevo
                            </button>
                        )}
                    </div>
                    {p.recurrentes.length === 0 ? (
                        <p className="p-4 text-sm text-gray-500">No hay gastos recurrentes. Cargá los que se repiten (alquiler, servicios…): avisan cuándo tocan y los confirmás vos.</p>
                    ) : (
                        <ul className="divide-y divide-gray-100 text-sm">
                            {p.recurrentes.map((g) => (
                                <li key={g.id} className={`flex flex-wrap items-center justify-between gap-2 px-4 py-2 ${g.activo ? '' : 'opacity-60'}`}>
                                    <span>
                                        {g.descripcion}
                                        <span className="block text-xs text-gray-500">
                                            {g.categoria} · {g.periodicidad} · próximo {g.proxima_texto}
                                            {g.importe && ` · ${moneda(g.importe)} habitual`}
                                            {g.proveedor && ` · ${g.proveedor}`}
                                        </span>
                                    </span>
                                    {puede('finanzas.registrar') && (
                                        <span className="flex items-center gap-3">
                                            {g.toca && (
                                                <button type="button" className={botonPrimario} onClick={() => setConfirmar(g)}>
                                                    Registrar
                                                </button>
                                            )}
                                            <button
                                                type="button"
                                                className="text-xs font-medium text-gray-600 hover:underline"
                                                onClick={() => router.put(route('panel.finanzas.recurrentes.activo', g.id), { activo: !g.activo }, { preserveScroll: true })}
                                            >
                                                {g.activo ? 'Pausar' : 'Reanudar'}
                                            </button>
                                        </span>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            )}

            {alta && <ModalAlta p={p} onClose={() => setAlta(false)} />}
            {confirmar && <ModalRegistrar g={confirmar} medios={p.medios} onClose={() => setConfirmar(null)} />}
        </AdminLayout>
    );
}

function ModalAlta({ p, onClose }: { p: Props; onClose: () => void }) {
    const f = useForm({ descripcion: '', categoria_id: p.categorias[0]?.valor ?? '', proveedor_id: '', importe: '', medio: '', periodicidad: 'mensual', proxima_fecha: p.hoy });
    return (
        <Modal abierto titulo="Nuevo gasto recurrente" onClose={onClose}>
            <div className="space-y-3">
                <Campo label="Descripción" error={f.errors.descripcion}>
                    <input value={f.data.descripcion} onChange={(e) => f.setData('descripcion', e.target.value)} className={inputClase} maxLength={255} />
                </Campo>
                <div className="grid gap-3 sm:grid-cols-2">
                    <Campo label="Categoría" error={f.errors.categoria_id}>
                        <select value={f.data.categoria_id} onChange={(e) => f.setData('categoria_id', e.target.value)} className={inputClase}>
                            <Opciones opciones={p.categorias} />
                        </select>
                    </Campo>
                    <Campo label="Proveedor (opcional)" error={f.errors.proveedor_id}>
                        <select value={f.data.proveedor_id} onChange={(e) => f.setData('proveedor_id', e.target.value)} className={inputClase}>
                            <Opciones opciones={p.proveedores} vacia="Ninguno" />
                        </select>
                    </Campo>
                    <Campo label="Cada" error={f.errors.periodicidad}>
                        <select value={f.data.periodicidad} onChange={(e) => f.setData('periodicidad', e.target.value)} className={inputClase}>
                            <Opciones opciones={p.periodicidades} />
                        </select>
                    </Campo>
                    <Campo label="Próxima fecha" error={f.errors.proxima_fecha}>
                        <input type="date" value={f.data.proxima_fecha} onChange={(e) => f.setData('proxima_fecha', e.target.value)} className={inputClase} />
                    </Campo>
                    <Campo label="Importe habitual (opcional)" error={f.errors.importe}>
                        <input inputMode="decimal" value={f.data.importe} onChange={(e) => f.setData('importe', soloImporte(e.target.value))} className={inputClase} placeholder="0,00" />
                    </Campo>
                    <Campo label="Medio habitual (opcional)" error={f.errors.medio}>
                        <select value={f.data.medio} onChange={(e) => f.setData('medio', e.target.value)} className={inputClase}>
                            <Opciones opciones={p.medios} vacia="Elegir al registrar" />
                        </select>
                    </Campo>
                </div>
                <div className="flex justify-end gap-2">
                    <button type="button" className={botonSecundario} onClick={onClose}>
                        Cancelar
                    </button>
                    <button type="button" className={botonPrimario} disabled={f.processing} onClick={() => f.post(route('panel.finanzas.recurrentes.store'), { preserveScroll: true, onSuccess: onClose })}>
                        Guardar
                    </button>
                </div>
            </div>
        </Modal>
    );
}

function ModalRegistrar({ g, medios, onClose }: { g: Recurrente; medios: Op[]; onClose: () => void }) {
    const f = useForm({ importe: g.importe ? g.importe.replace('.', ',') : '', medio: g.medio ?? medios[0]?.valor ?? '', omitir: false });
    const enviar = (omitir: boolean) => {
        f.transform((d) => ({ ...d, omitir }));
        f.post(route('panel.finanzas.recurrentes.registrar', g.id), { preserveScroll: true, onSuccess: onClose });
    };
    return (
        <Modal abierto titulo={`Registrar: ${g.descripcion}`} onClose={onClose}>
            <div className="space-y-3">
                <p className="text-xs text-gray-500">Confirmá el importe real de este período. Se registra como un gasto común y la plantilla pasa al próximo vencimiento ({g.periodicidad.toLowerCase()}).</p>
                <div className="grid gap-3 sm:grid-cols-2">
                    <Campo label="Importe" error={f.errors.importe}>
                        <input inputMode="decimal" value={f.data.importe} onChange={(e) => f.setData('importe', soloImporte(e.target.value))} className={inputClase} />
                    </Campo>
                    <Campo label="Pagado con" error={f.errors.medio}>
                        <select value={f.data.medio} onChange={(e) => f.setData('medio', e.target.value)} className={inputClase}>
                            <Opciones opciones={medios} />
                        </select>
                    </Campo>
                </div>
                <div className="flex justify-between gap-2">
                    <button type="button" className={botonSecundario} onClick={() => enviar(true)}>
                        Saltear este vencimiento
                    </button>
                    <button type="button" className={botonPrimario} disabled={f.processing} onClick={() => enviar(false)}>
                        Registrar gasto
                    </button>
                </div>
            </div>
        </Modal>
    );
}
