/** Recepción: vista previa antes de guardar la orden. */
import { botonPrimario, botonSecundario, Modal } from '@/components/clientes/ui';
import { pesos } from '@/components/ordenes/recepcion/precio';

export function VistaPrevia({
    numero,
    filas,
    precio,
    pago,
    procesando,
    onVolver,
    onConfirmar,
}: {
    numero: string;
    filas: [string, string][];
    precio: string | null; // null = sin permiso "ordenes.importes" (etapa 16B)
    // Seña cargada en el formulario (solo se muestra; el pago lo registra PagosOrden al confirmar). null = sin permiso de cobro.
    pago: { sena: number; medio: string | null; referencia: number | null; sobreMaximo: boolean } | null;
    procesando: boolean;
    onVolver: () => void;
    onConfirmar: () => void;
}) {
    return (
        <Modal abierto titulo="Revisá la orden antes de crearla" onClose={procesando ? () => undefined : onVolver}>
            <div className="space-y-4">
                <div className="rounded-xl bg-gray-50 px-4 py-3">
                    <p className="text-xs font-medium tracking-wide text-gray-500 uppercase">Número reservado</p>
                    <p className="text-2xl font-bold text-gray-800">{numero}</p>
                </div>
                <dl className="divide-y divide-gray-100 text-sm">
                    {filas.map(([e, v]) => (
                        <div key={e} className="grid grid-cols-[8rem_1fr] gap-2 py-1.5">
                            <dt className="text-gray-500">{e}</dt>
                            <dd className="break-words text-gray-800">{v}</dd>
                        </div>
                    ))}
                </dl>
                {precio !== null && (
                    <div className="rounded-xl border border-brand-200 bg-brand-50 px-4 py-3">
                        <p className="text-xs font-medium tracking-wide text-brand-700 uppercase">Precio{pago ? ' total' : ''}</p>
                        <p className="text-xl font-bold text-brand-800">{precio || 'Sin precio informado'}</p>
                        {pago && (
                            <dl className="mt-2 space-y-1 border-t border-brand-200 pt-2 text-sm">
                                <div className="flex justify-between gap-2">
                                    <dt className="text-gray-600">Seña</dt>
                                    <dd className="font-semibold text-gray-800">
                                        {pago.sena > 0 ? `${pesos(pago.sena)}${pago.medio ? ` · ${pago.medio}` : ''}` : 'Sin seña'}
                                    </dd>
                                </div>
                                {pago.referencia !== null && (
                                    <div className="flex justify-between gap-2">
                                        <dt className="text-gray-600">Saldo pendiente{pago.sobreMaximo ? ' (sobre el máximo)' : ''}</dt>
                                        <dd className="font-semibold text-gray-800">{pesos(Math.max(pago.referencia - pago.sena, 0))}</dd>
                                    </div>
                                )}
                            </dl>
                        )}
                    </div>
                )}
                <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onVolver} disabled={procesando} className={botonSecundario}>
                        Volver a corregir
                    </button>
                    <button type="button" onClick={onConfirmar} disabled={procesando} autoFocus className={botonPrimario}>
                        {procesando ? 'Creando…' : 'Confirmar creación'}
                    </button>
                </div>
            </div>
        </Modal>
    );
}
