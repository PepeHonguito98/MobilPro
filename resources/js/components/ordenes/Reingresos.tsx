/**
 * Reingreso por garantía: el cliente vuelve con el mismo equipo y se reabre ESTA orden (no se
 * crea otra). El motivo es obligatorio y queda registrado con la fecha, quién reabrió y la
 * situación de la garantía; el historial anterior no se toca. La orden vuelve a «Pendiente» y
 * sigue el flujo de siempre; al volver a entregarla se cierra el reingreso.
 */
import { useForm } from '@inertiajs/react';
import { RotateCcw } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { Modal, botonPrimario, botonSecundario } from '@/components/clientes/ui';
import { areaClase } from '@/components/ordenes/comun';
import type { OrdenDetalle, ReingresoOrden } from '@/types/operaciones';

/** «2026-12-09» → «09/12/2026». */
function fecha(iso: string): string {
    const [a, m, d] = iso.split('-');
    return `${d}/${m}/${a}`;
}

function textoGarantia(en: boolean | null, vence: string | null): string {
    if (en === null || vence === null) return 'Sin garantía cargada en la entrega';
    return en ? `Garantía vigente hasta el ${vence}` : `Garantía vencida el ${vence}`;
}

export function BotonReingreso({ orden }: { orden: OrdenDetalle }) {
    const [abierto, setAbierto] = useState(false);
    if (!orden.reingreso?.puede) return null;
    return (
        <>
            <button type="button" onClick={() => setAbierto(true)} className={botonSecundario}>
                <RotateCcw className="size-4" aria-hidden />
                Reingreso por garantía
            </button>
            {abierto && <ModalReingreso orden={orden} onClose={() => setAbierto(false)} />}
        </>
    );
}

function ModalReingreso({ orden, onClose }: { orden: OrdenDetalle; onClose: () => void }) {
    const { data, setData, post, processing, errors } = useForm({ motivo: '' });
    const g = orden.reingreso?.garantia ?? null;
    const garantia = textoGarantia(g?.vigente ?? null, g?.vence ? fecha(g.vence) : null);
    return (
        <Modal abierto titulo={`Reingreso por garantía · ${orden.numero}`} onClose={onClose}>
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    post(route('panel.ordenes.reingreso', orden.id), { preserveScroll: true, onSuccess: onClose });
                }}
                className="space-y-3"
            >
                <p className="text-sm text-gray-700">
                    Se reabre <strong>esta misma orden</strong>: no se crea una orden nueva y todo lo registrado (reparación, entrega, pagos,
                    historial) se conserva. La orden vuelve a «Pendiente» para que el técnico siga trabajando en ella.
                </p>
                <p
                    className={`rounded-lg px-3 py-2 text-sm font-medium ${g?.vigente ? 'bg-emerald-50 text-emerald-800' : g?.vigente === false ? 'bg-amber-50 text-amber-900' : 'bg-gray-50 text-gray-700'}`}
                >
                    {garantia}
                    {g?.dias != null && ` (${g.dias} días desde la entrega)`}. Reabrir no aprueba el reclamo: el motivo queda registrado para
                    evaluarlo.
                </p>
                <label className="block text-sm font-medium text-gray-700">
                    Motivo del reingreso <span className="text-red-500">*</span>
                    <textarea
                        value={data.motivo}
                        onChange={(e) => setData('motivo', e.target.value)}
                        rows={3}
                        maxLength={2000}
                        placeholder="Qué informa el cliente. Ej.: el módulo dejó de dar imagen."
                        className={`mt-1 ${areaClase}`}
                        aria-invalid={Boolean(errors.motivo)}
                    />
                </label>
                {errors.motivo && <p className="text-xs text-red-600">{errors.motivo}</p>}
                <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="submit" disabled={processing || data.motivo.trim().length < 5} className={botonPrimario}>
                        {processing ? 'Reabriendo…' : 'Reabrir la orden'}
                    </button>
                </div>
            </form>
        </Modal>
    );
}

/** Cartel del reingreso abierto (la orden está otra vez en el taller). */
export function AvisoReingreso({ orden }: { orden: OrdenDetalle }) {
    const r = orden.reingresos?.find((x) => x.abierto);
    if (!r) return null;
    return (
        <div className="mt-4 rounded-xl border-2 border-amber-300 bg-amber-50 p-4" role="status">
            <p className="flex flex-wrap items-center gap-2 text-sm font-bold text-amber-900">
                <RotateCcw className="size-5" aria-hidden /> REINGRESO POR GARANTÍA N.º {r.numero}
                <span className="font-normal">
                    · {r.fecha}
                    {r.reabrio && ` · reabrió ${r.reabrio}`}
                </span>
            </p>
            <p className="mt-1 text-sm text-amber-950">
                <span className="font-medium">Motivo:</span> {r.motivo}
            </p>
            <p className="mt-1 text-xs text-amber-900">
                {textoGarantia(r.en_garantia, r.garantia_vence)}. Al entregar el equipo se cierra este reingreso; la entrega original se conserva.
            </p>
        </div>
    );
}

/** Historial de reingresos de la orden (debajo de la entrega). */
export function HistorialReingresos({ reingresos }: { reingresos: ReingresoOrden[] }) {
    if (reingresos.length === 0) return null;
    return (
        <div className="mt-3 border-t border-gray-200 pt-3">
            <p className="text-xs font-semibold text-gray-600">Reingresos por garantía</p>
            <ul className="mt-1 space-y-2 text-sm">
                {reingresos.map((r) => (
                    <li key={r.id} className="rounded-lg bg-gray-50 px-3 py-2">
                        <p className="font-medium text-gray-800">
                            N.º {r.numero} · {r.fecha}
                            {r.reabrio && <span className="font-normal text-gray-600"> · reabrió {r.reabrio}</span>}
                            {r.abierto && (
                                <span className="ml-2 inline-block rounded-full bg-amber-400 px-2 py-0.5 text-xs font-bold whitespace-nowrap text-amber-950">
                                    En curso
                                </span>
                            )}
                        </p>
                        <p className="text-gray-700">Motivo: {r.motivo}</p>
                        <p className="text-xs text-gray-500">{textoGarantia(r.en_garantia, r.garantia_vence)}</p>
                        {r.entregado && (
                            <p className="mt-1 text-xs text-gray-600">
                                Entregado otra vez el {r.entregado}
                                {r.retirado_por && ` · retiró ${r.retirado_por}`}
                                {r.entrego && ` · entregó ${r.entrego}`}
                                {r.trabajos_realizados && ` · trabajos: ${r.trabajos_realizados}`}
                            </p>
                        )}
                    </li>
                ))}
            </ul>
        </div>
    );
}
