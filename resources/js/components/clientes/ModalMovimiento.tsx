/**
 * Registrar un movimiento de cuenta corriente (dinero a favor, deuda o cargo, pago,
 * devolución o ajuste). Dos pasos: completar y confirmar, porque un movimiento
 * confirmado no se edita ni se borra (se corrige con una reversión o un ajuste).
 * Laravel valida y calcula el saldo (CuentaCorriente::registrar).
 */
import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useEffect, useState } from 'react';
import { route } from 'ziggy-js';
import { moneda } from '@/types/clientes';
import type { Cuenta } from '@/types/clientes';
import { Campo, Modal, botonPrimario, botonSecundario, inputClase } from './ui';
import { soloImporte } from '@/lib/importe';
import { opcionesCuenta } from '@/components/finanzas/LineasPago';
import type { CuentaCobro } from '@/types/finanzas';

export type TipoManual = 'credito' | 'cargo' | 'pago' | 'devolucion' | 'ajuste';

const TEXTOS: Record<TipoManual, { titulo: string; ayuda: string; concepto: string; boton: string }> = {
    credito: {
        titulo: 'Registrar dinero a favor',
        ayuda: 'El cliente deja dinero (anticipo, seña…). Aumenta su saldo a favor.',
        concepto: 'Anticipo',
        boton: 'Registrar dinero a favor',
    },
    cargo: {
        titulo: 'Registrar deuda o cargo',
        ayuda: 'Algo que el cliente debe (reparación, compra…). Si tiene dinero a favor, se descuenta de ahí.',
        concepto: '',
        boton: 'Registrar cargo',
    },
    pago: {
        titulo: 'Registrar pago',
        ayuda: 'El cliente paga su deuda. Si paga de más, el excedente queda como dinero a favor.',
        concepto: 'Pago de deuda',
        boton: 'Registrar pago',
    },
    devolucion: {
        titulo: 'Registrar devolución',
        ayuda: 'Se le devuelve al cliente dinero que tenía a favor.',
        concepto: 'Devolución de dinero a favor',
        boton: 'Registrar devolución',
    },
    ajuste: {
        titulo: 'Registrar ajuste',
        ayuda: 'Corrección manual justificada. Queda en el historial con su motivo.',
        concepto: 'Ajuste',
        boton: 'Registrar ajuste',
    },
};

type Props = {
    abierto: boolean;
    clienteId: number;
    tipo: TipoManual;
    ahora: string; // "2026-12-03T10:30" en la hora del negocio
    cuenta: Cuenta;
    /** Etapa 17A: medios de pago (un pago o una devolución mueven dinero de la caja). */
    medios: { valor: string; texto: string }[];
    /** Cuentas en las que puede entrar un pago o de las que sale una devolución (vacío = la por defecto del medio). */
    cuentas?: CuentaCobro[];
    onClose: () => void;
};

const inicial = (tipo: TipoManual, ahora: string, medio: string) => ({
    medio,
    cuenta_financiera_id: '',
    tipo,
    importe: '',
    fecha: ahora,
    concepto: TEXTOS[tipo].concepto,
    observaciones: '',
    sentido: '' as '' | 'a_favor' | 'en_contra',
});

export default function ModalMovimiento({ abierto, clienteId, tipo, ahora, cuenta, medios, cuentas = [], onClose }: Props) {
    const [paso, setPaso] = useState<'editar' | 'confirmar'>('editar');
    const medioInicial = medios[0]?.valor ?? 'efectivo';
    const mueveDinero = tipo === 'pago' || tipo === 'devolucion';
    const { data, setData, post, processing, errors, clearErrors } = useForm(inicial(tipo, ahora, medioInicial));
    const textos = TEXTOS[tipo];
    const cuentasDelMedio = mueveDinero ? opcionesCuenta(cuentas, data.medio) : [];
    const cuentaTexto = cuentasDelMedio.find((o) => o.valor === data.cuenta_financiera_id)?.texto;

    useEffect(() => {
        if (abierto) {
            setData(inicial(tipo, ahora, medioInicial));
            clearErrors();
            setPaso('editar');
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [abierto, tipo]);

    const revisar = (e: FormEvent) => {
        e.preventDefault();
        setPaso('confirmar');
    };

    const confirmar = () =>
        post(route('panel.clientes.movimientos.store', clienteId), {
            preserveScroll: true,
            onSuccess: () => onClose(),
            onError: () => setPaso('editar'),
        });

    const err = errors as Record<string, string | undefined>;
    // Solo para mostrar en la confirmación; Laravel valida el importe real.
    const importeNormalizado = data.importe.trim().replace(',', '.');
    const importeTexto = importeNormalizado === '' ? '—' : Number.isFinite(Number(importeNormalizado)) ? moneda(importeNormalizado) : data.importe;
    const fechaTexto = data.fecha ? data.fecha.replace(/^(\d{4})-(\d{2})-(\d{2})T/, '$3/$2/$1 ') : '—';

    return (
        <Modal abierto={abierto} titulo={paso === 'editar' ? textos.titulo : 'Confirmar movimiento'} onClose={onClose}>
            {paso === 'editar' ? (
                <form onSubmit={revisar} className="space-y-4">
                    <p className="text-sm text-gray-600">{textos.ayuda}</p>
                    {(tipo === 'pago' || tipo === 'devolucion') && (
                        <p className="rounded-lg bg-gray-50 px-3 py-2 text-sm text-gray-700">
                            {tipo === 'pago' ? 'Deuda pendiente: ' : 'Dinero a favor: '}
                            <span className="font-semibold tabular-nums">{moneda(tipo === 'pago' ? cuenta.deuda : cuenta.a_favor)}</span>
                        </p>
                    )}
                    {mueveDinero && (
                        <label className="block text-sm">
                            <span className="mb-1 block font-medium text-gray-700">{tipo === 'pago' ? 'Medio de pago' : 'Se devuelve por'}</span>
                            <select value={data.medio} onChange={(e) => setData((d) => ({ ...d, medio: e.target.value, cuenta_financiera_id: '' }))} className={inputClase}>
                                {medios.map((m) => (
                                    <option key={m.valor} value={m.valor}>
                                        {m.texto}
                                    </option>
                                ))}
                            </select>
                            {err.medio && <span className="text-xs text-red-500">{err.medio}</span>}
                        </label>
                    )}
                    {cuentasDelMedio.length > 0 && (
                        <label className="block text-sm">
                            <span className="mb-1 block font-medium text-gray-700">{tipo === 'pago' ? 'Cuenta donde entra' : 'Cuenta de la que sale'}</span>
                            <select value={data.cuenta_financiera_id} onChange={(e) => setData('cuenta_financiera_id', e.target.value)} className={inputClase}>
                                {cuentasDelMedio.map((o) => (
                                    <option key={o.valor} value={o.valor}>
                                        {o.texto}
                                    </option>
                                ))}
                            </select>
                            {err.cuenta_financiera_id && <span className="text-xs text-red-500">{err.cuenta_financiera_id}</span>}
                        </label>
                    )}
                    {tipo === 'ajuste' && (
                        <fieldset>
                            <legend className="mb-1.5 text-sm font-medium text-gray-700">El ajuste es…</legend>
                            <div className="flex flex-col gap-2 sm:flex-row sm:gap-4">
                                {(
                                    [
                                        ['a_favor', 'A favor del cliente (suma a su saldo)'],
                                        ['en_contra', 'En contra del cliente (suma deuda)'],
                                    ] as const
                                ).map(([valor, texto]) => (
                                    <label key={valor} className="flex items-center gap-2 text-sm text-gray-700">
                                        <input
                                            type="radio"
                                            name="sentido"
                                            checked={data.sentido === valor}
                                            onChange={() => setData('sentido', valor)}
                                            className="size-4 accent-brand-500"
                                        />
                                        {texto}
                                    </label>
                                ))}
                            </div>
                            {err.sentido && <span className="mt-1 block text-xs text-red-500">{err.sentido}</span>}
                        </fieldset>
                    )}
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <Campo label="Importe" error={err.importe}>
                            <input
                                type="text"
                                inputMode="decimal"
                                value={data.importe}
                                onChange={(e) => setData('importe', soloImporte(e.target.value))}
                                placeholder="Ej.: 15000 o 15000,50"
                                autoFocus
                                className={inputClase}
                            />
                        </Campo>
                        <Campo label="Fecha y hora" error={err.fecha}>
                            <input
                                type="datetime-local"
                                value={data.fecha}
                                max={ahora}
                                onChange={(e) => setData('fecha', e.target.value)}
                                className={inputClase}
                            />
                        </Campo>
                    </div>
                    <Campo label="Concepto" error={err.concepto}>
                        <input
                            type="text"
                            maxLength={160}
                            value={data.concepto}
                            onChange={(e) => setData('concepto', e.target.value)}
                            placeholder={tipo === 'cargo' ? 'Ej.: Cambio de pantalla Galaxy A13' : undefined}
                            className={inputClase}
                        />
                    </Campo>
                    <Campo label={tipo === 'ajuste' ? 'Motivo del ajuste' : 'Observaciones (opcional)'} error={err.observaciones}>
                        <textarea
                            rows={2}
                            maxLength={2000}
                            value={data.observaciones}
                            onChange={(e) => setData('observaciones', e.target.value)}
                            className={`${inputClase} h-auto py-2`}
                        />
                    </Campo>
                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <button type="button" onClick={onClose} className={botonSecundario}>
                            Cancelar
                        </button>
                        <button type="submit" className={botonPrimario}>
                            Revisar y confirmar
                        </button>
                    </div>
                </form>
            ) : (
                <div className="space-y-4 text-sm">
                    <dl className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2 rounded-xl border border-gray-200 p-4">
                        <dt className="text-gray-500">Movimiento</dt>
                        <dd className="font-medium text-gray-800">
                            {textos.titulo.replace('Registrar ', '')}
                            {tipo === 'ajuste' &&
                                data.sentido &&
                                ` (${data.sentido === 'a_favor' ? 'a favor del cliente' : 'en contra del cliente'})`}
                        </dd>
                        <dt className="text-gray-500">Importe</dt>
                        <dd className="font-semibold text-gray-800 tabular-nums">{importeTexto}</dd>
                        {mueveDinero && (
                            <>
                                <dt className="text-gray-500">Medio</dt>
                                <dd className="text-gray-800">
                                    {medios.find((m) => m.valor === data.medio)?.texto ?? data.medio}
                                    {cuentaTexto && ` → ${cuentaTexto}`}
                                </dd>
                            </>
                        )}
                        <dt className="text-gray-500">Fecha</dt>
                        <dd className="text-gray-800">{fechaTexto}</dd>
                        <dt className="text-gray-500">Concepto</dt>
                        <dd className="break-words text-gray-800">{data.concepto || '—'}</dd>
                        {data.observaciones && (
                            <>
                                <dt className="text-gray-500">{tipo === 'ajuste' ? 'Motivo' : 'Observaciones'}</dt>
                                <dd className="break-words whitespace-pre-line text-gray-800">{data.observaciones}</dd>
                            </>
                        )}
                    </dl>
                    <p className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-amber-800">
                        Una vez registrado no se puede editar ni borrar. Si hay un error, se corrige con una reversión.
                    </p>
                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <button type="button" onClick={() => setPaso('editar')} className={botonSecundario}>
                            Volver a editar
                        </button>
                        <button type="button" onClick={confirmar} disabled={processing} className={botonPrimario}>
                            {processing ? 'Registrando…' : textos.boton}
                        </button>
                    </div>
                </div>
            )}
        </Modal>
    );
}
