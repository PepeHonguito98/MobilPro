/** Caja del día: apertura, cierre y conciliación de los otros medios. */
import { useForm } from '@inertiajs/react';
import { Lock } from 'lucide-react';
import { route } from 'ziggy-js';
import { botonPeligro, botonPrimario, botonSecundario, Campo, inputClase, Modal } from '@/components/clientes/ui';
import { CasillaAjuste, Cifra, conteoCompleto, ConteoEfectivo, diferenciaDe } from '@/components/finanzas/caja/Conteo';
import type { CuentaEfectivo, MedioCierre, Props } from '@/components/finanzas/caja/tipos';
import { soloImporte } from '@/lib/importe';
import { moneda } from '@/types/clientes';

export function FormApertura({ cuentas }: { cuentas: CuentaEfectivo[] }) {
    const form = useForm<{ cuentas: Record<string, string>; observaciones: string }>({ cuentas: {}, observaciones: '' });
    const errores = form.errors as Record<string, string | undefined>;
    const abrir = () => {
        form.transform((d) => ({ ...d, cuentas: conteoCompleto(cuentas, d.cuentas) }));
        form.post(route('panel.caja_dia.apertura'), { preserveScroll: true });
    };
    return (
        <section className="rounded-2xl border border-gray-200 bg-white p-4">
            <h2 className="mb-1 text-sm font-semibold text-gray-800">Abrir la caja</h2>
            <p className="mb-3 text-xs text-gray-500">
                Contá el efectivo al empezar el día. Si no coincide con el sistema, explicá el motivo: la diferencia se registra como ajuste y el cierre parte de
                lo que contaste.
            </p>
            <ConteoEfectivo cuentas={cuentas} contado={form.data.cuentas} errores={errores} onChange={(v) => form.setData('cuentas', v)} />
            <Campo label="Motivo de la diferencia" error={errores.observaciones} className="mt-3">
                <input value={form.data.observaciones} onChange={(e) => form.setData('observaciones', e.target.value)} className={inputClase} maxLength={500} />
            </Campo>
            {errores.importe && <p className="mt-2 text-sm text-red-700">{errores.importe}</p>}
            <div className="mt-3 flex justify-end">
                <button type="button" className={botonPrimario} disabled={form.processing} onClick={abrir}>
                    Abrir caja
                </button>
            </div>
        </section>
    );
}

export function IniciarCierre() {
    const form = useForm({});
    const errores = form.errors as Record<string, string>;
    return (
        <section className="rounded-2xl border border-gray-200 bg-white p-4">
            <h2 className="mb-1 text-sm font-semibold text-gray-800">Cerrar la caja</h2>
            <p className="mb-3 text-xs text-gray-500">
                Al iniciar el cierre, nadie más puede registrar dinero (cobros, ventas, gastos, retiros) hasta que lo termines. Solo un socio o el Programador
                puede desbloquearlo.
            </p>
            <p className="mb-3 rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900">
                Si alguien se lleva efectivo de la caja, cargalo antes en «Retirar efectivo». Si no, al contar va a aparecer como faltante.
            </p>
            {errores.cierre && <p className="mb-2 text-sm text-red-700">{errores.cierre}</p>}
            <div className="flex justify-end">
                <button
                    type="button"
                    className={botonPeligro}
                    disabled={form.processing}
                    onClick={() =>
                        form.post(route('panel.caja_dia.cierre.iniciar'), {
                            preserveScroll: true,
                        })
                    }
                >
                    <Lock className="size-4" aria-hidden /> Iniciar cierre
                </button>
            </div>
        </section>
    );
}

export function FormCierre({ efectivo_esperado, cuentas_efectivo, medios }: Props) {
    const form = useForm<{
        cuentas: Record<string, string>;
        observaciones: string;
        ajustar: boolean;
        medios: Record<string, string>;
    }>({
        cuentas: {},
        observaciones: '',
        ajustar: true,
        medios: {},
    });
    const errores = form.errors as Record<string, string>;
    const diferencias = cuentas_efectivo.map((c) => diferenciaDe(c, form.data.cuentas));
    const diferencia = diferencias.includes(null) ? null : diferencias.reduce<number>((a, d) => a + (d ?? 0), 0);
    const contado = diferencia === null ? null : Number(efectivo_esperado) + diferencia;
    return (
        <section className="rounded-2xl border border-amber-200 bg-white p-4">
            <h2 className="mb-1 text-sm font-semibold text-gray-800">Cierre en curso (la caja está bloqueada para los demás)</h2>
            <p className="mb-3 text-xs text-gray-500">
                {medios.length > 0
                    ? 'El efectivo es obligatorio. Transferencias y tarjetas pueden quedar en borrador para conciliarlas después.'
                    : 'Contá el efectivo de cada cuenta. Las transferencias y tarjetas las concilia después un socio.'}
            </p>
            <dl className="mb-3 grid grid-cols-3 gap-2 text-sm">
                <Cifra etiqueta="Esperado" valor={efectivo_esperado} />
                <Cifra etiqueta="Contado" valor={contado === null ? null : contado.toFixed(2)} />
                <Cifra etiqueta="Diferencia" valor={diferencia === null ? null : diferencia.toFixed(2)} resaltar />
            </dl>
            <ConteoEfectivo cuentas={cuentas_efectivo} contado={form.data.cuentas} errores={errores} onChange={(v) => form.setData('cuentas', v)} />
            <Campo label={medios.length > 0 ? 'Motivo de la diferencia (efectivo u otros medios)' : 'Motivo de la diferencia'} error={errores.observaciones} className="mt-3">
                <input value={form.data.observaciones} onChange={(e) => form.setData('observaciones', e.target.value)} className={inputClase} maxLength={500} />
            </Campo>
            <CasillaAjuste valor={form.data.ajustar} onChange={(v) => form.setData('ajustar', v)} />
            {medios.length > 0 && (
                <div className="mt-3 space-y-2">
                    <p className="text-xs font-semibold text-gray-600">Otros medios (opcional: vacío = borrador)</p>
                    {medios.map((m) => (
                        <Campo key={m.medio} label={`${m.nombre} · esperado ${moneda(m.esperado)}`} error={errores[`medios.${m.medio}`]}>
                            <input
                                inputMode="decimal"
                                value={form.data.medios[m.medio] ?? ''}
                                onChange={(e) =>
                                    form.setData('medios', {
                                        ...form.data.medios,
                                        [m.medio]: soloImporte(e.target.value),
                                    })
                                }
                                className={inputClase}
                            />
                        </Campo>
                    ))}
                </div>
            )}
            <div className="mt-3 flex justify-end">
                <button
                    type="button"
                    className={botonPrimario}
                    disabled={form.processing}
                    onClick={() => {
                        form.transform((d) => ({ ...d, cuentas: conteoCompleto(cuentas_efectivo, d.cuentas) }));
                        form.post(route('panel.caja_dia.cierre'), { preserveScroll: true });
                    }}
                >
                    Cerrar la caja
                </button>
            </div>
        </section>
    );
}

export function ModalConciliar({ medio, onClose }: { medio: MedioCierre; onClose: () => void }) {
    const form = useForm({ contado: '', observaciones: '' });
    return (
        <Modal abierto titulo={`Conciliar ${medio.nombre}`} onClose={onClose}>
            <div className="space-y-3 text-sm">
                <p>Esperado al cierre: {moneda(medio.esperado ?? '0')}. Si lo verificado no coincide, explicá el motivo.</p>
                <Campo label="Importe verificado" error={form.errors.contado}>
                    <input
                        inputMode="decimal"
                        value={form.data.contado}
                        onChange={(e) => form.setData('contado', soloImporte(e.target.value))}
                        className={inputClase}
                    />
                </Campo>
                <Campo label="Motivo de la diferencia" error={form.errors.observaciones}>
                    <input
                        value={form.data.observaciones}
                        onChange={(e) => form.setData('observaciones', e.target.value)}
                        className={inputClase}
                        maxLength={500}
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
                        onClick={() => form.post(route('panel.caja_dia.medios.conciliar', medio.id), { preserveScroll: true, onSuccess: onClose })}
                    >
                        Conciliar
                    </button>
                </div>
            </div>
        </Modal>
    );
}
