/**
 * Pagar con la billetera lo que el cliente debe de una orden o una venta, desde su ficha.
 * Usa los cobros de siempre con el medio «saldo» (RegistroVentas::MEDIO_SALDO): Laravel controla que no pase de la
 * billetera ni de lo que se debe, y deja el par de movimientos «aplicacion» (no pasa por la caja).
 */
import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useEffect } from 'react';
import { route } from 'ziggy-js';
import { MEDIO_BILLETERA } from '@/components/clientes/BilleteraCliente';
import type { DatosBilletera } from '@/components/clientes/BilleteraCliente';
import {
    Campo,
    Modal,
    botonPrimario,
    botonSecundario,
    inputClase,
} from '@/components/clientes/ui';
import { normalizarImporte, soloImporte } from '@/lib/importe';
import { moneda } from '@/types/clientes';

export type PendienteBilletera = DatosBilletera['pendientes'][number];

type Props = {
    pendiente: PendienteBilletera | null;
    /** Lo que hay en la billetera (texto decimal del servidor). */
    billetera: string;
    onClose: () => void;
};

/** Lo que se propone pagar: lo que alcance de la billetera, sin pasar de lo que se debe. */
const propuesta = (billetera: string, debe: string): string => {
    const centavos = Math.min(
        Math.round(Number(billetera) * 100),
        Math.round(Number(debe) * 100),
    );
    return centavos > 0 ? (centavos / 100).toFixed(2).replace('.', ',') : '';
};

export default function ModalPagoBilletera({
    pendiente,
    billetera,
    onClose,
}: Props) {
    const { data, setData, transform, post, processing, errors, clearErrors } =
        useForm({ importe: '', medio: MEDIO_BILLETERA });

    useEffect(() => {
        if (pendiente) {
            setData({
                importe: propuesta(billetera, pendiente.debe),
                medio: MEDIO_BILLETERA,
            });
            clearErrors();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [pendiente]);

    if (!pendiente) {
        return null;
    }

    const enviar = (e: FormEvent) => {
        e.preventDefault();
        transform((d) => ({ ...d, importe: normalizarImporte(d.importe) }));
        post(
            pendiente.tipo === 'orden'
                ? route('panel.ordenes.pagos', pendiente.id)
                : route('panel.ventas.pagos', pendiente.id),
            {
                preserveScroll: true,
                onSuccess: () => onClose(),
            },
        );
    };
    const err = errors as Record<string, string | undefined>;
    const importe = normalizarImporte(data.importe);

    return (
        <Modal
            abierto
            titulo={`Pagar ${pendiente.numero} con la billetera`}
            onClose={onClose}
        >
            <form onSubmit={enviar} className="space-y-4">
                <dl className="grid grid-cols-2 gap-3 rounded-lg bg-gray-50 px-3 py-2 text-sm">
                    <div>
                        <dt className="text-xs text-gray-500">Debe</dt>
                        <dd className="font-semibold text-red-600 tabular-nums">
                            {moneda(pendiente.debe)}
                        </dd>
                    </div>
                    <div>
                        <dt className="text-xs text-gray-500">
                            En la billetera
                        </dt>
                        <dd className="font-semibold text-green-700 tabular-nums">
                            {moneda(billetera)}
                        </dd>
                    </div>
                </dl>
                <Campo
                    label="Importe a pagar con la billetera"
                    error={err.importe ?? err.medio ?? err.pagos}
                >
                    <input
                        inputMode="decimal"
                        value={data.importe}
                        onChange={(e) =>
                            setData('importe', soloImporte(e.target.value))
                        }
                        className={inputClase}
                        autoFocus
                    />
                </Campo>
                <p className="text-xs text-gray-500">
                    No pasa por la caja: se usa la plata que el cliente ya tiene
                    a favor.
                </p>
                <div className="flex justify-end gap-2">
                    <button
                        type="button"
                        onClick={onClose}
                        className={botonSecundario}
                    >
                        Cancelar
                    </button>
                    <button
                        type="submit"
                        disabled={processing || importe === ''}
                        className={botonPrimario}
                    >
                        {processing
                            ? 'Pagando…'
                            : `Pagar ${importe === '' ? '' : moneda(importe)}`}
                    </button>
                </div>
            </form>
        </Modal>
    );
}
