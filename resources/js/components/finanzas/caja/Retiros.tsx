/** Caja del día: retiros de efectivo y su rendición. */
import { useForm, usePage } from '@inertiajs/react';
import { route } from 'ziggy-js';
import { botonPrimario, botonSecundario, Campo, inputClase, Modal } from '@/components/clientes/ui';
import type { Compra, Devolucion, Retiro } from '@/components/finanzas/caja/tipos';
import { Opciones } from '@/components/finanzas/Comun';
import { soloImporte } from '@/lib/importe';
import { moneda } from '@/types/clientes';
import type { Opcion } from '@/types/finanzas';

/** Acciones de cada retiro (cargar lo comprado, rendir, anular): botones chicos. */
export const botonAccion =
    'inline-flex items-center justify-center rounded-lg border border-gray-300 bg-white px-2.5 py-1 text-xs font-medium text-gray-700 shadow-theme-xs hover:bg-gray-50';

export const botonAccionPeligro =
    'inline-flex items-center justify-center rounded-lg border border-red-200 bg-white px-2.5 py-1 text-xs font-medium text-red-700 shadow-theme-xs hover:bg-red-50';

const ESTADO_RETIRO = {
    pendiente: 'bg-amber-50 text-amber-800',
    rendido: 'bg-emerald-50 text-emerald-800',
    anulado: 'bg-gray-100 text-gray-600',
} as const;

export function ListaRetiros({
    retiros,
    acciones,
    onRevertir,
}: {
    retiros: Retiro[];
    acciones?: (r: Retiro) => React.ReactNode;
    onRevertir?: (c: Compra | { vuelto: Devolucion }) => void;
}) {
    if (retiros.length === 0) return <p className="text-sm text-gray-500">No hay retiros.</p>;
    return (
        <ul className="divide-y divide-gray-100">
            {retiros.map((r) => (
                <li key={r.id} className="flex flex-col gap-1 py-2 sm:flex-row sm:items-center sm:justify-between">
                    <div className="min-w-0 text-sm">
                        <p className="font-medium text-gray-800">
                            {r.motivo}
                            <span className={`ml-2 rounded px-1.5 py-0.5 text-[11px] font-medium ${ESTADO_RETIRO[r.estado]}`}>{r.estado}</span>
                        </p>
                        <p className="text-xs text-gray-500">
                            {r.fecha} · {r.responsable}
                            {r.cargado_por && ` (cargó ${r.cargado_por})`}
                            {r.comprobante && (
                                <>
                                    {' · '}
                                    <a
                                        href={route('panel.caja_dia.retiros.comprobante', r.id)}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="text-brand-700 hover:underline"
                                    >
                                        comprobante
                                    </a>
                                </>
                            )}
                        </p>
                        {(r.compras.length > 0 || r.devoluciones.length > 0) && (
                            <ul className="mt-1 space-y-0.5 text-xs text-gray-600">
                                {r.compras.map((c) => (
                                    <li key={c.id} className={c.revertida ? 'line-through' : ''}>
                                        Compró {c.cantidad} × {c.articulo} · {moneda(c.importe)}
                                        {c.proveedor && ` · a ${c.proveedor}`}
                                        {c.en_orden && ' · usado en una orden'}
                                        {c.revertida && ' (revertida)'}
                                        {!c.revertida && r.estado !== 'anulado' && onRevertir && (
                                            <button type="button" onClick={() => onRevertir(c)} className="ml-2 font-medium text-red-700 no-underline hover:underline">
                                                Revertir
                                            </button>
                                        )}
                                    </li>
                                ))}
                                {r.devoluciones.map((d) => (
                                    <li key={`v${d.id}`} className={d.revertida ? 'line-through' : ''}>
                                        Devolvió a la caja {moneda(d.importe)}
                                        {d.revertida && ' (revertido)'}
                                        {!d.revertida && r.estado !== 'anulado' && onRevertir && (
                                            <button
                                                type="button"
                                                onClick={() => onRevertir({ vuelto: d })}
                                                className="ml-2 font-medium text-red-700 no-underline hover:underline"
                                            >
                                                Revertir
                                            </button>
                                        )}
                                    </li>
                                ))}
                                {r.estado === 'pendiente' && <li className="font-medium text-gray-700">Falta rendir: {moneda(r.falta)}</li>}
                            </ul>
                        )}
                    </div>
                    <div className="flex shrink-0 flex-wrap items-center justify-end gap-2">
                        <span className="font-semibold text-red-700 tabular-nums">−{moneda(r.importe)}</span>
                        {acciones?.(r)}
                    </div>
                </li>
            ))}
        </ul>
    );
}

export function ModalRetiro({ ahora, personal, onClose }: { ahora: string; personal: { id: number; nombre: string }[]; onClose: () => void }) {
    const { props } = usePage();
    const yo = props.auth?.user?.id;
    const form = useForm<{
        importe: string;
        motivo: string;
        fecha: string;
        comprobante: File | null;
        responsable_id: string;
    }>({ importe: '', motivo: '', fecha: ahora, comprobante: null, responsable_id: yo ? String(yo) : '' });
    return (
        <Modal abierto titulo="Retirar efectivo de la caja" onClose={onClose}>
            <div className="space-y-3">
                <p className="text-xs text-gray-600">
                    Queda pendiente de rendir. Si con el dinero se compra algo, quien se lo lleva lo carga al volver y entra al inventario.
                </p>
                {personal.length > 0 && (
                    <Campo label="¿Quién se lleva el dinero?" error={(form.errors as Record<string, string>).responsable_id}>
                        <select value={form.data.responsable_id} onChange={(e) => form.setData('responsable_id', e.target.value)} className={inputClase}>
                            {personal.map((p) => (
                                <option key={p.id} value={p.id}>
                                    {p.nombre}
                                </option>
                            ))}
                        </select>
                    </Campo>
                )}
                <div className="grid gap-3 sm:grid-cols-2">
                    <Campo label="Importe" error={form.errors.importe}>
                        <input
                            inputMode="decimal"
                            value={form.data.importe}
                            onChange={(e) => form.setData('importe', soloImporte(e.target.value))}
                            className={inputClase}
                        />
                    </Campo>
                    <Campo label="Fecha y hora" error={form.errors.fecha}>
                        <input
                            type="datetime-local"
                            value={form.data.fecha}
                            max={ahora}
                            onChange={(e) => form.setData('fecha', e.target.value)}
                            className={inputClase}
                        />
                    </Campo>
                </div>
                <Campo label="Motivo" error={form.errors.motivo}>
                    <input value={form.data.motivo} onChange={(e) => form.setData('motivo', e.target.value)} className={inputClase} maxLength={255} />
                </Campo>
                <Campo label="Comprobante (opcional)" error={form.errors.comprobante}>
                    <input
                        type="file"
                        accept=".pdf,.jpg,.jpeg,.png,.webp"
                        onChange={(e) => form.setData('comprobante', e.target.files?.[0] ?? null)}
                        className="text-sm"
                    />
                </Campo>
                <div className="flex flex-col-reverse gap-2 pt-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button
                        type="button"
                        className={botonPrimario}
                        disabled={form.processing}
                        onClick={() =>
                            form.post(route('panel.caja_dia.retiros.store'), {
                                preserveScroll: true,
                                forceFormData: true,
                                onSuccess: onClose,
                            })
                        }
                    >
                        Registrar retiro
                    </button>
                </div>
            </div>
        </Modal>
    );
}

type LineaRendicion = {
    tipo: 'devolucion' | 'gasto';
    importe: string;
    categoria_id: string;
};

export function ModalRendir({ retiro, categorias, onClose }: { retiro: Retiro; categorias: Opcion[]; onClose: () => void }) {
    // Lo comprado con el retiro ya está rendido (entró al inventario): se rinde lo que falta.
    const sinResto = Number(retiro.falta) === 0;
    const form = useForm<{ lineas: LineaRendicion[] }>({
        lineas: sinResto
            ? []
            : [
                  {
                      tipo: 'gasto',
                      importe: retiro.falta,
                      categoria_id: categorias[0]?.valor ?? '',
                  },
              ],
    });
    const errores = form.errors as Record<string, string>;
    const total = form.data.lineas.reduce((s, l) => s + (Number(l.importe.replace(',', '.')) || 0), 0);
    const cambiar = (i: number, c: Partial<LineaRendicion>) =>
        form.setData(
            'lineas',
            form.data.lineas.map((l, j) => (j === i ? { ...l, ...c } : l)),
        );
    return (
        <Modal abierto titulo="Rendir retiro" onClose={onClose}>
            <div className="space-y-3 text-sm">
                <p>
                    {retiro.responsable} retiró {moneda(retiro.importe)} el {retiro.fecha}: «{retiro.motivo}».{' '}
                    {Number(retiro.importe) - Number(retiro.falta) > 0.005
                        ? `Ya se cargaron ${moneda((Number(retiro.importe) - Number(retiro.falta)).toFixed(2))} entre compras y vuelto: la rendición tiene que sumar lo que falta, ${moneda(retiro.falta)}.`
                        : 'La rendición tiene que sumar lo retirado.'}
                </p>
                {sinResto && <p className="text-emerald-700">Lo comprado cubre todo el retiro: solo falta cerrar la rendición.</p>}
                {Object.entries(errores).map(([k, v]) => (
                    <p key={k} role="alert" className="text-red-700">
                        {v}
                    </p>
                ))}
                {form.data.lineas.map((l, i) => (
                    <div key={i} className="grid gap-2 sm:grid-cols-3">
                        <select
                            value={l.tipo}
                            onChange={(e) =>
                                cambiar(i, {
                                    tipo: e.target.value as LineaRendicion['tipo'],
                                })
                            }
                            className={inputClase}
                        >
                            <option value="gasto">Gasto</option>
                            <option value="devolucion">Devolución a la caja</option>
                        </select>
                        <input
                            inputMode="decimal"
                            value={l.importe}
                            onChange={(e) =>
                                cambiar(i, {
                                    importe: soloImporte(e.target.value),
                                })
                            }
                            className={inputClase}
                        />
                        {l.tipo === 'gasto' ? (
                            <select value={l.categoria_id} onChange={(e) => cambiar(i, { categoria_id: e.target.value })} className={inputClase}>
                                <Opciones opciones={categorias} />
                            </select>
                        ) : (
                            <span />
                        )}
                    </div>
                ))}
                <div className="flex items-center justify-between">
                    <button
                        type="button"
                        className="text-xs font-medium text-brand-700 hover:underline"
                        onClick={() =>
                            form.setData('lineas', [
                                ...form.data.lineas,
                                {
                                    tipo: 'devolucion',
                                    importe: '',
                                    categoria_id: categorias[0]?.valor ?? '',
                                },
                            ])
                        }
                    >
                        + Agregar línea
                    </button>
                    <span className={Math.abs(total - Number(retiro.falta)) < 0.005 ? 'text-emerald-700' : 'text-red-700'}>
                        Suma: {moneda(total.toFixed(2))}
                    </span>
                </div>
                <div className="flex flex-col-reverse gap-2 pt-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button
                        type="button"
                        className={botonPrimario}
                        disabled={form.processing}
                        onClick={() => form.post(route('panel.caja_dia.retiros.rendir', retiro.id), { preserveScroll: true, onSuccess: onClose })}
                    >
                        {sinResto && form.data.lineas.length === 0 ? 'Cerrar rendición' : 'Rendir'}
                    </button>
                </div>
            </div>
        </Modal>
    );
}
