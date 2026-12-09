/**
 * Cambio de estado de una orden. Muestra solo los estados permitidos desde el actual;
 * los que tienen un requisito pendiente (aprobación, control de calidad) se ven
 * deshabilitados con el motivo. La excepción administrativa permite saltear las reglas
 * (P01d: la explicación es opcional) y queda marcada en el historial con usuario y fecha.
 * «Entregado» no está acá: se registra con la entrega.
 */
import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { Campo, Modal, botonPrimario, botonSecundario } from '@/components/clientes/ui';
import { ErroresForm, areaClase } from '@/components/ordenes/comun';
import { usePuede } from '@/lib/permisos';
import type { Opcion } from '@/types/clientes';
import type { OrdenDetalle } from '@/types/operaciones';

export default function CambioEstado({
    orden,
    estados,
    abierto,
    onClose,
}: {
    orden: OrdenDetalle;
    estados: Opcion[];
    abierto: boolean;
    onClose: () => void;
}) {
    const [excepcion, setExcepcion] = useState(false);
    const { data, setData, post, processing, errors, reset, clearErrors } = useForm({ estado: '', observacion: '', excepcion: false });
    // Etapa 17A: las excepciones administrativas son solo de quien tiene el permiso (Laravel lo vuelve a controlar).
    const puedeExcepcion = usePuede()('ordenes.excepciones');

    const cerrar = () => {
        reset();
        clearErrors();
        setExcepcion(false);
        onClose();
    };

    const enviar = (e: FormEvent) => {
        e.preventDefault();
        post(route('panel.ordenes.estado', orden.id), { preserveScroll: true, onSuccess: cerrar });
    };

    const opciones = excepcion
        ? estados
              .filter((e) => e.valor !== orden.estado && e.valor !== 'entregado')
              .map((e) => ({ estado: e.valor, texto: e.texto, bloqueo: null as string | null }))
        : orden.transiciones;

    return (
        <Modal abierto={abierto} titulo={`Cambiar estado · ${orden.estado_texto}`} onClose={cerrar}>
            <form onSubmit={enviar} className="space-y-4">
                {opciones.length === 0 ? (
                    <p className="text-sm text-gray-600">
                        Desde «{orden.estado_texto}» no hay cambios posibles. {orden.entregable && 'Solo queda registrar la entrega.'}
                    </p>
                ) : (
                    <fieldset className="space-y-2">
                        <legend className="mb-1 text-sm font-medium text-gray-700">Nuevo estado</legend>
                        {opciones.map((t) => (
                            <label
                                key={t.estado}
                                className={`flex items-start gap-2 rounded-lg border px-3 py-2 text-sm ${
                                    t.bloqueo
                                        ? 'border-gray-200 bg-gray-50 text-gray-400'
                                        : data.estado === t.estado
                                          ? 'border-brand-300 bg-brand-50'
                                          : 'border-gray-200'
                                }`}
                            >
                                <input
                                    type="radio"
                                    name="estado"
                                    value={t.estado}
                                    disabled={!!t.bloqueo}
                                    checked={data.estado === t.estado}
                                    onChange={() => setData('estado', t.estado)}
                                    className="mt-0.5"
                                />
                                <span>
                                    <span className="font-medium text-gray-800">{t.texto}</span>
                                    {t.bloqueo && <span className="block text-xs text-amber-700">🔒 {t.bloqueo}</span>}
                                </span>
                            </label>
                        ))}
                    </fieldset>
                )}
                <Campo label={excepcion ? 'Motivo de la excepción (opcional)' : 'Observación (opcional)'} error={errors.observacion}>
                    <textarea value={data.observacion} onChange={(e) => setData('observacion', e.target.value)} rows={2} className={areaClase} />
                </Campo>
                {(errors as Record<string, string | undefined>).excepcion && (
                    <p className="text-xs text-red-600">{(errors as Record<string, string | undefined>).excepcion}</p>
                )}
                {puedeExcepcion && (
                    <label className="flex items-start gap-2 text-sm text-gray-700">
                        <input
                            type="checkbox"
                            checked={excepcion}
                            onChange={(e) => {
                                setExcepcion(e.target.checked);
                                setData((d) => ({ ...d, excepcion: e.target.checked, estado: '' }));
                            }}
                            className="mt-0.5 size-4"
                        />
                        <span>
                            Excepción administrativa
                            <span className="block text-xs text-gray-500">
                                Permite saltear las reglas (por ejemplo, corregir un error). Queda registrada con tu usuario y el motivo.
                            </span>
                        </span>
                    </label>
                )}
                <ErroresForm errores={{ estado: errors.estado }} />
                <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={cerrar} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="submit" disabled={processing || data.estado === ''} className={botonPrimario}>
                        {processing ? 'Guardando…' : 'Cambiar estado'}
                    </button>
                </div>
            </form>
        </Modal>
    );
}
