/** Finanzas › Cuentas: transferencias, acreditaciones, cierre de una cuenta y traspaso del saldo sin asignar. */
import { useForm } from '@inertiajs/react';
import { route } from 'ziggy-js';
import { Campo, inputClase, Modal } from '@/components/clientes/ui';
import { Opciones } from '@/components/finanzas/Comun';
import { Importe, Pie } from '@/components/finanzas/cuentas/campos';
import type { Cuenta, Op, SinAsignar } from '@/components/finanzas/cuentas/tipos';
import { cotizacionPropuesta, enMoneda } from '@/components/finanzas/Divisa';
import type { DivisaOpcion } from '@/components/finanzas/Divisa';
import { normalizarImporte } from '@/lib/importe';
import { moneda } from '@/types/clientes';

/** Pasa el saldo sin cuenta asignada a «Efectivo desconocido» y «Cuenta desconocida», con vista previa y confirmación. */
export function ModalTraspasoSistema({ filas, onClose }: { filas: SinAsignar[]; onClose: () => void }) {
    const f = useForm({ confirmo: false });
    return (
        <Modal abierto titulo="Pasar el dinero sin cuenta a las cuentas del sistema" onClose={onClose}>
            <div className="space-y-3">
                <p className="text-sm text-gray-600">
                    Se registra una transferencia por medio, con fecha de hoy, desde «sin cuenta asignada» hacia la cuenta del sistema. Los movimientos
                    viejos no se modifican. Después podés transferir ese dinero a la cuenta real o registrar un retiro.
                </p>
                <ul className="divide-y divide-gray-100 rounded-xl border border-gray-200 text-sm">
                    {filas.map((x) => (
                        <li key={x.medio} className="flex justify-between gap-3 px-3 py-2">
                            <span>
                                {x.texto} ({x.movimientos} movimientos) → «{x.cuenta}»
                            </span>
                            <span className={`font-semibold tabular-nums ${x.saldo.startsWith('-') ? 'text-red-700' : ''}`}>{moneda(x.saldo)}</span>
                        </li>
                    ))}
                </ul>
                {filas.some((x) => x.saldo.startsWith('-')) && (
                    <p className="text-xs text-amber-800">Un saldo negativo pasa como faltante: la cuenta del sistema queda en negativo hasta que se compense.</p>
                )}
                <label className="flex items-center gap-2 text-sm text-gray-700">
                    <input type="checkbox" checked={f.data.confirmo} onChange={(e) => f.setData('confirmo', e.target.checked)} />
                    Confirmo el traspaso
                </label>
                {f.errors.confirmo && <p className="text-xs text-red-700">{f.errors.confirmo}</p>}
                <Pie
                    enviando={f.processing}
                    onClose={onClose}
                    texto="Pasar el saldo"
                    onEnviar={() => f.post(route('panel.finanzas.cuentas_sistema.traspaso'), { preserveScroll: true, onSuccess: onClose })}
                />
            </div>
        </Modal>
    );
}

export function ModalTransferir({ cuentas, divisas, onClose }: { cuentas: (Op & { moneda: string })[]; divisas: DivisaOpcion[]; onClose: () => void }) {
    const f = useForm({
        cuenta_origen_id: cuentas[0]?.valor ?? '',
        cuenta_destino_id: cuentas[1]?.valor ?? '',
        importe: '',
        cantidad_origen: '',
        cantidad_destino: '',
        observaciones: '',
    });
    // «Hacia» nunca ofrece la cuenta de origen; si se elige como origen la que estaba de destino, el destino pasa a otra.
    const destinos = cuentas.filter((c) => c.valor !== f.data.cuenta_origen_id);
    const elegirOrigen = (valor: string) =>
        f.setData((d) => ({
            ...d,
            cuenta_origen_id: valor,
            cuenta_destino_id: d.cuenta_destino_id === valor ? (cuentas.find((c) => c.valor !== valor)?.valor ?? '') : d.cuenta_destino_id,
        }));
    const origen = cuentas.find((c) => c.valor === f.data.cuenta_origen_id)?.moneda ?? 'ARS';
    const destino = cuentas.find((c) => c.valor === f.data.cuenta_destino_id)?.moneda ?? 'ARS';
    const mismaMoneda = origen === destino;
    // Cotización resultante (pesos por unidad) de una compra o venta de divisa.
    const divisa = origen !== 'ARS' ? origen : destino;
    const cantidad = Number(normalizarImporte(origen !== 'ARS' ? f.data.cantidad_origen : f.data.cantidad_destino));
    const pesos = Number(normalizarImporte(f.data.importe));
    const cotizacion = !mismaMoneda && cantidad > 0 && pesos > 0 ? pesos / cantidad : null;
    const usarCotizacion = () => {
        const valor = Number(normalizarImporte(cotizacionPropuesta(divisas, divisa)));
        if (valor > 0 && cantidad > 0) {
            f.setData('importe', (Math.round(valor * cantidad * 100) / 100).toFixed(2).replace('.', ','));
        }
    };
    return (
        <Modal abierto titulo="Transferir entre cuentas" onClose={onClose}>
            <div className="space-y-3">
                <div className="grid gap-3 sm:grid-cols-2">
                    <Campo label="Desde" error={f.errors.cuenta_origen_id}>
                        <select value={f.data.cuenta_origen_id} onChange={(e) => elegirOrigen(e.target.value)} className={inputClase}>
                            <Opciones opciones={cuentas} />
                        </select>
                    </Campo>
                    <Campo label="Hacia" error={f.errors.cuenta_destino_id}>
                        <select value={f.data.cuenta_destino_id} onChange={(e) => f.setData('cuenta_destino_id', e.target.value)} className={inputClase}>
                            <Opciones opciones={destinos} />
                        </select>
                    </Campo>
                </div>
                {origen !== 'ARS' && (
                    <Importe
                        label={`Sale (${origen})`}
                        valor={f.data.cantidad_origen}
                        onChange={(v) => f.setData('cantidad_origen', v)}
                        error={f.errors.cantidad_origen ?? (f.errors as Record<string, string | undefined>).importe_moneda}
                    />
                )}
                {destino !== 'ARS' && !mismaMoneda && (
                    <Importe label={`Entra (${destino})`} valor={f.data.cantidad_destino} onChange={(v) => f.setData('cantidad_destino', v)} error={f.errors.cantidad_destino} />
                )}
                {mismaMoneda && origen !== 'ARS' && f.errors.importe && (
                    <p className="text-sm text-red-700" role="alert">
                        {f.errors.importe}
                    </p>
                )}
                {(origen === 'ARS' || destino === 'ARS' || !mismaMoneda) && (
                    <Importe
                        label={
                            mismaMoneda ? 'Importe' : origen === 'ARS' ? 'Pesos que salen' : destino === 'ARS' ? 'Pesos que entran' : 'Valor en pesos de la operación'
                        }
                        valor={f.data.importe}
                        onChange={(v) => f.setData('importe', v)}
                        error={f.errors.importe}
                    />
                )}
                {!mismaMoneda && (
                    <p className="text-xs text-gray-600">
                        {cotizacion === null
                            ? `Cargá la cantidad de ${divisa} y los pesos: la cotización resulta de los dos.`
                            : `Cotización: ${moneda(cotizacion.toFixed(2))} por ${divisa}.`}{' '}
                        {cotizacionPropuesta(divisas, divisa) !== '' && cantidad > 0 && (
                            <button type="button" className="font-medium text-brand-600 hover:underline" onClick={usarCotizacion}>
                                Usar la cargada en Divisas ({moneda(normalizarImporte(cotizacionPropuesta(divisas, divisa)))})
                            </button>
                        )}
                        {origen !== 'ARS' && ' Lo que sale de la divisa se da de baja a lo que costó; la diferencia va a «Diferencia de cambio».'}
                    </p>
                )}
                {mismaMoneda && origen !== 'ARS' && (
                    <p className="text-xs text-gray-600">Pasa al valor en pesos que tenía en la cuenta de origen (sin diferencia de cambio).</p>
                )}
                <Campo label="Observaciones (opcional)" error={f.errors.observaciones}>
                    <input value={f.data.observaciones} onChange={(e) => f.setData('observaciones', e.target.value)} className={inputClase} maxLength={500} />
                </Campo>
                <Pie enviando={f.processing} onClose={onClose} texto="Transferir" onEnviar={() => f.post(route('panel.finanzas.transferencias.store'), { preserveScroll: true, onSuccess: onClose })} />
            </div>
        </Modal>
    );
}

export function ModalAcreditar({ cuentas, cargos, onClose }: { cuentas: Op[]; cargos: Op[]; onClose: () => void }) {
    const f = useForm({
        cuenta_origen_id: cuentas[0]?.valor ?? '',
        cuenta_destino_id: cuentas[1]?.valor ?? '',
        bruto: '',
        comision: '',
        retenciones: '',
        cuenta_comision_id: '',
        cuenta_retencion_id: '',
        observaciones: '',
    });
    return (
        <Modal abierto titulo="Acreditación entre cuentas" onClose={onClose}>
            <div className="space-y-3">
                <p className="text-xs text-gray-500">
                    Por ejemplo, lo cobrado con tarjeta que el procesador acredita en el banco. Se carga el importe bruto; la comisión y las retenciones se cargan a mano, con la cuenta contable que
                    indique el contador.
                </p>
                <div className="grid gap-3 sm:grid-cols-2">
                    <Campo label="Sale de" error={f.errors.cuenta_origen_id}>
                        <select value={f.data.cuenta_origen_id} onChange={(e) => f.setData('cuenta_origen_id', e.target.value)} className={inputClase}>
                            <Opciones opciones={cuentas} />
                        </select>
                    </Campo>
                    <Campo label="Se acredita en" error={f.errors.cuenta_destino_id}>
                        <select value={f.data.cuenta_destino_id} onChange={(e) => f.setData('cuenta_destino_id', e.target.value)} className={inputClase}>
                            <Opciones opciones={cuentas} />
                        </select>
                    </Campo>
                </div>
                <Importe label="Importe bruto" valor={f.data.bruto} onChange={(v) => f.setData('bruto', v)} error={f.errors.bruto ?? (f.errors as Record<string, string | undefined>).importe} />
                <div className="grid gap-3 sm:grid-cols-2">
                    <Importe label="Comisión" valor={f.data.comision} onChange={(v) => f.setData('comision', v)} error={f.errors.comision} />
                    <Campo label="Cuenta de la comisión" error={f.errors.cuenta_comision_id}>
                        <select value={f.data.cuenta_comision_id} onChange={(e) => f.setData('cuenta_comision_id', e.target.value)} className={inputClase}>
                            <Opciones opciones={cargos} vacia="Elegir" />
                        </select>
                    </Campo>
                    <Importe label="Retenciones" valor={f.data.retenciones} onChange={(v) => f.setData('retenciones', v)} error={f.errors.retenciones} />
                    <Campo label="Cuenta de las retenciones" error={f.errors.cuenta_retencion_id}>
                        <select value={f.data.cuenta_retencion_id} onChange={(e) => f.setData('cuenta_retencion_id', e.target.value)} className={inputClase}>
                            <Opciones opciones={cargos} vacia="Elegir" />
                        </select>
                    </Campo>
                </div>
                <Campo label="Observaciones (opcional)" error={f.errors.observaciones}>
                    <input value={f.data.observaciones} onChange={(e) => f.setData('observaciones', e.target.value)} className={inputClase} maxLength={500} />
                </Campo>
                <Pie enviando={f.processing} onClose={onClose} texto="Registrar" onEnviar={() => f.post(route('panel.finanzas.acreditaciones.store'), { preserveScroll: true, onSuccess: onClose })} />
            </div>
        </Modal>
    );
}

export function ModalCierre({ cuenta, onClose }: { cuenta: Cuenta; onClose: () => void }) {
    const f = useForm({ saldo_contado: '', observaciones: '', ajustar: false });
    return (
        <Modal abierto titulo={`Cerrar caja: ${cuenta.nombre}`} onClose={onClose}>
            <div className="space-y-3">
                <p className="text-sm text-gray-600">El sistema registra {enMoneda(cuenta.moneda, cuenta.saldo)}. Contá lo que hay realmente y cargalo.</p>
                <Importe label={cuenta.moneda && cuenta.moneda !== 'ARS' ? `Saldo contado (${cuenta.moneda})` : 'Saldo contado'} valor={f.data.saldo_contado} onChange={(v) => f.setData('saldo_contado', v)} error={f.errors.saldo_contado} />
                <Campo label="Motivo de la diferencia (obligatorio si hay)" error={f.errors.observaciones}>
                    <input value={f.data.observaciones} onChange={(e) => f.setData('observaciones', e.target.value)} className={inputClase} maxLength={500} />
                </Campo>
                <label className="flex items-center gap-2 text-sm text-gray-700">
                    <input type="checkbox" checked={f.data.ajustar} onChange={(e) => f.setData('ajustar', e.target.checked)} />
                    Registrar un ajuste de caja por la diferencia
                </label>
                <Pie enviando={f.processing} onClose={onClose} texto="Registrar cierre" onEnviar={() => f.post(route('panel.finanzas.cuentas.cierre', cuenta.id), { preserveScroll: true, onSuccess: onClose })} />
            </div>
        </Modal>
    );
}
