/**
 * Revertir un movimiento: Laravel registra uno nuevo con el efecto opuesto, enlazado
 * al original, que queda intacto en el historial. Pide el motivo.
 */
import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useEffect } from 'react';
import { route } from 'ziggy-js';
import { moneda } from '@/types/clientes';
import type { Movimiento } from '@/types/clientes';
import { Campo, Modal, botonPeligro, botonSecundario, inputClase } from './ui';

type Props = {
    clienteId: number;
    movimiento: Movimiento | null;
    onClose: () => void;
};

export default function ModalReversion({ clienteId, movimiento, onClose }: Props) {
    const { data, setData, post, processing, errors, reset, clearErrors } = useForm({ motivo: '' });

    useEffect(() => {
        reset();
        clearErrors();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [movimiento?.id]);

    const enviar = (e: FormEvent) => {
        e.preventDefault();
        if (movimiento) {
            post(route('panel.clientes.movimientos.revertir', { cliente: clienteId, movimiento: movimiento.id }), {
                preserveScroll: true,
                onSuccess: () => onClose(),
            });
        }
    };

    return (
        <Modal abierto={movimiento !== null} titulo="Revertir movimiento" onClose={onClose}>
            {movimiento && (
                <form onSubmit={enviar} className="space-y-4 text-sm">
                    <div className="rounded-xl border border-gray-200 p-4">
                        <p className="font-medium text-gray-800">
                            #{movimiento.id} · {movimiento.tipo_texto} · {movimiento.signo > 0 ? '+' : '−'}
                            {moneda(movimiento.importe)}
                        </p>
                        <p className="text-gray-600">
                            {movimiento.fecha} · {movimiento.concepto}
                        </p>
                    </div>
                    <p className="text-gray-600">
                        Se registra un movimiento nuevo por {moneda(movimiento.importe)} con el efecto contrario. El original queda en el historial,
                        marcado como revertido. No se puede deshacer.
                    </p>
                    <Campo label="Motivo" error={errors.motivo}>
                        <textarea
                            rows={2}
                            maxLength={2000}
                            value={data.motivo}
                            onChange={(e) => setData('motivo', e.target.value)}
                            placeholder="Ej.: se cargó por error a este cliente"
                            autoFocus
                            className={`${inputClase} h-auto py-2`}
                        />
                    </Campo>
                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <button type="button" onClick={onClose} className={botonSecundario}>
                            Cancelar
                        </button>
                        <button type="submit" disabled={processing} className={botonPeligro}>
                            {processing ? 'Revirtiendo…' : 'Revertir movimiento'}
                        </button>
                    </div>
                </form>
            )}
        </Modal>
    );
}
