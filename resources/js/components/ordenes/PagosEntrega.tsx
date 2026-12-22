/**
 * Pagos de una orden (señas, parciales, final y devoluciones) y entrega del equipo.
 * Todo queda en la cuenta corriente del cliente con origen = la orden: lo cobrado y lo
 * pendiente se calculan desde esos movimientos. Una cotización sin aprobar no genera deuda.
 */
import { Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { PackageCheck } from 'lucide-react';
import { useEffect, useState } from 'react';
import { route } from 'ziggy-js';
import BilleteraCliente, { armarConBilletera, MEDIO_BILLETERA, useBilletera } from '@/components/clientes/BilleteraCliente';
import type { DatosBilletera } from '@/components/clientes/BilleteraCliente';
import { Campo, Modal, botonPrimario, botonSecundario, inputClase } from '@/components/clientes/ui';
import AvisoMargen from '@/components/finanzas/AvisoMargen';
import LineasPago, { opcionesCuenta, textoCuenta } from '@/components/finanzas/LineasPago';
import { faltaLlegada, ListaTransferencias, textoLlegada } from '@/components/finanzas/LlegadaTransferencia';
import ExcedentePago, { excedenteValido, textoExcedente } from '@/components/operaciones/ExcedentePago';
import type { DestinoExcedente } from '@/components/operaciones/ExcedentePago';
import type { LineaPago } from '@/components/finanzas/LineasPago';
import { Dato, Select, Tarjeta, areaClase } from '@/components/ordenes/comun';
import { ResumenConfirmacion, ResumenPagosPanel, filasOrden, nuevoToken, useEnvioUnico } from '@/components/ordenes/Correcciones';
import { usePuede } from '@/lib/permisos';
import { moneda } from '@/types/clientes';
import { centavos } from '@/types/operaciones';
import type { OpcionesOrden, OrdenDetalle, ResumenPagos, Totales } from '@/types/operaciones';
import { soloImporte } from '@/lib/importe';

/** Etapa 16B: sin "ordenes.importes" los totales llegan en null; los modales de cobro no se abren. */
const SIN_TOTALES: Totales & { aprobado: string | null } = { cargado: '0.00', pagado: '0.00', pendiente: '0.00', a_favor: '0.00', aprobado: null };

export function Pagos({ orden, opciones }: { orden: OrdenDetalle; opciones: OpcionesOrden }) {
    const [modal, setModal] = useState<'pago' | 'devolucion' | null>(null);
    const t = orden.totales ?? SIN_TOTALES;
    // Etapa 16A: cobrar y devolver dinero, según la capacidad (Laravel lo vuelve a controlar).
    const puede = usePuede();
    // Etapa 16B: sin "ordenes.importes" la tarjeta de pagos no se muestra (Laravel no envía los datos).
    if (orden.totales === null) {
        return null;
    }

    return (
        <Tarjeta
            id="pagos"
            titulo="Pagos"
            acciones={
                <>
                    {!orden.cliente_dado_de_baja && puede('ordenes.cobrar') && (
                        <button type="button" onClick={() => setModal('pago')} className={botonPrimario}>
                            Registrar pago o seña
                        </button>
                    )}
                    {centavos(t.pagado) > 0 && puede('ordenes.devolver_dinero') && (
                        <button type="button" onClick={() => setModal('devolucion')} className={botonSecundario}>
                            Devolver dinero
                        </button>
                    )}
                </>
            }
        >
            {orden.pagos_resumen && <ResumenPagosPanel resumen={orden.pagos_resumen} />}
            {(orden.transferencias ?? []).length > 0 && (
                <div className="mb-3 rounded-lg border border-gray-200">
                    <p className="border-b border-gray-100 px-4 py-2 text-xs font-semibold text-gray-600">Transferencias</p>
                    <ListaTransferencias filas={orden.transferencias ?? []} />
                </div>
            )}
            <dl className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                <Resumen label="Aprobado" valor={t.aprobado ?? '0.00'} />
                <Resumen label="Cargado en cuenta" valor={t.cargado} />
                <Resumen label="Pagado" valor={t.pagado} clase="text-green-700" />
                {centavos(t.a_favor) > 0 ? (
                    <Resumen label="A favor del cliente" valor={t.a_favor} clase="text-green-700" />
                ) : (
                    <Resumen label="Pendiente" valor={t.pendiente} clase={centavos(t.pendiente) > 0 ? 'text-red-600' : ''} />
                )}
            </dl>
            {orden.movimientos.length > 0 && (
                <ul className="mt-4 divide-y divide-gray-100 text-sm">
                    {orden.movimientos.map((m) => (
                        <li key={m.id} className="flex items-start justify-between gap-2 py-1.5">
                            <span className={m.revertido ? 'text-gray-400 line-through' : ''}>
                                {m.concepto}
                                <span className="block text-xs text-gray-500">
                                    {m.tipo} · {m.fecha}
                                    {m.observaciones && ` · ${m.observaciones}`}
                                </span>
                            </span>
                            <span className={`shrink-0 font-medium ${m.signo > 0 ? 'text-green-700' : 'text-red-600'}`}>
                                {m.signo > 0 ? '+' : '−'} {moneda(m.importe)}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
            <p className="mt-3 text-xs text-gray-500">
                Los movimientos están en la{' '}
                <Link href={route('panel.clientes.show', orden.cliente_id)} className="text-brand-600 underline">
                    cuenta corriente del cliente
                </Link>
                ; un error se corrige revirtiéndolo desde ahí (nunca se borra).
            </p>
            {modal === 'pago' && <ModalPago orden={orden} opciones={opciones} onClose={() => setModal(null)} />}
            {modal === 'devolucion' && <ModalDevolucion orden={orden} opciones={opciones} onClose={() => setModal(null)} />}
        </Tarjeta>
    );
}

function Resumen({ label, valor, clase = '' }: { label: string; valor: string; clase?: string }) {
    return (
        <div className="rounded-lg bg-gray-50 px-3 py-2">
            <dt className="text-xs text-gray-500">{label}</dt>
            <dd className={`text-base font-semibold text-gray-800 ${clase}`}>{moneda(valor)}</dd>
        </div>
    );
}

/** «15.000,50» → 15000.5 (para la vista previa; el servidor vuelve a calcular todo). */
/** Medios de cobro y, si el cliente tiene dinero a favor, su billetera (Laravel vuelve a controlar el disponible). */
function conBilletera(medios: { valor: string; texto: string }[], billetera: DatosBilletera | null): { valor: string; texto: string }[] {
    return billetera && Number(billetera.billetera) > 0 ? [...medios, { valor: 'saldo', texto: `Billetera (${moneda(billetera.billetera)})` }] : medios;
}

/**
 * La billetera en el cobro de la orden, igual que en Nueva venta: el botón arma el pago con la billetera (y el resto en
 * efectivo) y elegir «Billetera» como medio completa el importe. aCobrar en centavos.
 */
function usoBilletera(billetera: DatosBilletera | null, aCobrar: number, setLineas: (l: LineaPago[]) => void) {
    const disponible = billetera ? centavos(billetera.billetera) : 0;
    const aCentavos = (t: string) => Math.round(aNumero(t) * 100);
    const alElegirMedio = (lista: LineaPago[], i: number, medio: string) =>
        medio === MEDIO_BILLETERA && disponible > 0 ? armarConBilletera(lista, i, disponible, aCobrar, aCentavos) : null;
    const accion =
        disponible > 0 && aCobrar <= 0 ? (
            <span className="text-sm font-medium text-gray-600">Nada que cobrar: la orden ya está pagada</span>
        ) : disponible > 0 ? (
            <button
                type="button"
                onClick={() => setLineas(armarConBilletera([{ medio: MEDIO_BILLETERA, importe: '' }], 0, disponible, aCobrar, aCentavos))}
                className={botonPrimario}
            >
                Usar billetera para pagar
            </button>
        ) : undefined;
    return { alElegirMedio, accion };
}

/** Orden sin nada pendiente: lo dice, con lo cobrado, en lugar de mostrar «$ 0» y un botón apagado. */
function AvisoSinCobro({ resumen, reingreso }: { resumen: ResumenPagos | null | undefined; reingreso: boolean }) {
    const pagada = !!resumen && centavos(resumen.pagado) > 0;
    return (
        <div role="status" className="rounded-lg border border-green-200 bg-green-50 px-3 py-2">
            <p className="text-sm font-medium text-green-800">
                {pagada ? '✓ Esta orden ya está pagada: no hay nada que cobrar.' : 'No hay nada que cobrar en esta orden.'}
            </p>
            {pagada && resumen?.total != null && (
                <p className="text-xs text-green-700">
                    Cobrado {moneda(resumen.pagado)} de {moneda(resumen.total)}
                </p>
            )}
            {reingreso && <p className="text-xs text-green-700">Reingreso por garantía: sin cargo nuevo.</p>}
        </div>
    );
}

function aNumero(v: string): number {
    const t = v.trim().replace(/\s/g, '');
    const n = /^\d{1,3}(\.\d{3})+(,\d{1,2})?$/.test(t) ? t.replace(/\./g, '').replace(',', '.') : t.replace(',', '.');
    const x = Number(n);
    return Number.isFinite(x) ? x : 0;
}

function ModalPago({ orden, opciones, onClose }: { orden: OrdenDetalle; opciones: OpcionesOrden; onClose: () => void }) {
    const r = orden.pagos_resumen;
    const saldo = r ? (r.saldo ?? '0.00') : (orden.totales ?? SIN_TOTALES).pendiente;
    const pendiente = centavos(saldo) > 0 ? saldo.replace('.', ',').replace(/,00$/, '') : '';
    // Etapa 17A: uno o varios medios (pago combinado); el servidor registra todo junto o nada.
    // Correcciones funcionales: seña o pago, observaciones y token contra el doble envío.
    const { data, setData, post, processing, errors } = useForm<{
        pagos: LineaPago[];
        tipo: 'sena' | 'pago';
        observaciones: string;
        token: string;
        excedente: DestinoExcedente | null;
    }>({
        pagos: [{ importe: pendiente, medio: opciones.medios_pago[0]?.valor ?? 'efectivo' }],
        tipo: r?.tipo_sugerido ?? 'pago',
        observaciones: '',
        token: nuevoToken(),
        excedente: null,
    });
    const [revisando, setRevisando] = useState(false);
    const envio = useEnvioUnico();
    const billetera = useBilletera(orden.cliente_id);
    const medios = conBilletera(opciones.medios_pago, billetera);
    const conBilleteraUso = usoBilletera(billetera, centavos(saldo), (l) => setData('pagos', l));
    const recargos = opciones.recargos_medios ?? {};
    const lineas = data.pagos.map((p) => {
        const importe = aNumero(p.importe);
        const pct = Number(recargos[p.medio] ?? 0);
        const recargo = Math.round(importe * pct) / 100;
        return { ...p, importe, pct, recargo, total: importe + recargo };
    });
    const suma = lineas.reduce((s, l) => s + l.importe, 0);
    const err = errors as Record<string, string | undefined>;
    // Pago mayor que el saldo: se elige vuelto o a cuenta del cliente (Excedente en el servidor).
    const sobra = r?.saldo != null && centavos(r.saldo) > 0 ? Math.max(0, Math.round(suma * 100) - centavos(r.saldo)) : 0;
    const efectivo = Math.round(lineas.filter((l) => l.medio === 'efectivo').reduce((s, l) => s + l.importe, 0) * 100);
    const conBilleteraPago = Math.round(lineas.filter((l) => l.medio === 'saldo').reduce((s, l) => s + l.importe, 0) * 100);
    const supera = r?.saldo != null && suma > Number(r.saldo) + 0.004 && (sobra === 0 || !excedenteValido(data.excedente, sobra, efectivo, true, false, conBilleteraPago));
    const nombreMedio = (m: string) => medios.find((x) => x.valor === m)?.texto ?? m;
    const fmt = (n: number) => moneda(n.toFixed(2));
    const enviar = (e: FormEvent) => {
        e.preventDefault();
        if (!supera && suma > 0) setRevisando(true);
    };
    return (
        <Modal abierto titulo={`Seña o pago · ${orden.numero}`} onClose={onClose}>
            <form onSubmit={enviar} className="space-y-4">
                <div role="radiogroup" aria-label="Tipo" className="flex gap-2">
                    {(
                        [
                            ['sena', 'Seña'],
                            ['pago', 'Pago'],
                        ] as const
                    ).map(([v, t]) => (
                        <button
                            key={v}
                            type="button"
                            role="radio"
                            aria-checked={data.tipo === v}
                            disabled={v === 'sena' && r?.tipo_sugerido === 'pago'}
                            onClick={() => setData('tipo', v)}
                            className={`h-9 rounded-lg border px-3 text-sm font-medium disabled:opacity-40 ${
                                data.tipo === v ? 'border-brand-500 bg-brand-50 text-brand-700' : 'border-gray-300 bg-white text-gray-700'
                            }`}
                        >
                            {t}
                        </button>
                    ))}
                </div>
                {err.tipo && <p className="text-xs text-red-600">{err.tipo}</p>}
                {r?.saldo != null && centavos(r.saldo) <= 0 && <AvisoSinCobro resumen={r} reingreso={!!orden.reingreso?.abierto} />}
                <BilleteraCliente datos={billetera} compacta destacada accion={conBilleteraUso.accion} />
                <LineasPago
                    lineas={data.pagos}
                    onChange={(l) => setData('pagos', l)}
                    alElegirMedio={conBilleteraUso.alElegirMedio}
                    medios={medios}
                    cuentas={opciones.cuentas_cobro}
                    pideLlegada={opciones.pide_llegada}
                    errores={err}
                />
                {lineas.some((l) => l.recargo > 0) && (
                    <ul className="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-900">
                        {lineas
                            .filter((l) => l.recargo > 0)
                            .map((l, i) => (
                                <li key={i}>
                                    {nombreMedio(l.medio)}: {fmt(l.importe)} + recargo {l.pct.toLocaleString('es-AR')}% ({fmt(l.recargo)}) = cobrar{' '}
                                    {fmt(l.total)}
                                </li>
                            ))}
                    </ul>
                )}
                {r && (
                    <p className="text-xs text-gray-600">
                        Saldo de la orden: <strong>{r.saldo === null ? 'sin importe de referencia' : moneda(r.saldo)}</strong>. El recargo se cobra
                        aparte y no cambia el saldo.
                    </p>
                )}
                {sobra > 0 && (
                    <ExcedentePago
                        excedente={sobra}
                        efectivo={efectivo}
                        conCliente
                        valor={data.excedente}
                        onChange={(v) => setData('excedente', v)}
                        billetera={conBilleteraPago}
                        error={err.excedente}
                    />
                )}
                {supera && sobra === 0 && <p className="text-xs text-red-600">El pago supera el saldo pendiente.</p>}
                {err.importe && <p className="text-xs text-red-600">{err.importe}</p>}
                <Campo label="Observaciones (opcional)" error={err.observaciones}>
                    <input
                        value={data.observaciones}
                        onChange={(e) => setData('observaciones', e.target.value)}
                        maxLength={255}
                        className={inputClase}
                    />
                </Campo>
                <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="submit" disabled={processing || supera || suma <= 0 || faltaLlegada(data.pagos, opciones.pide_llegada)} className={botonPrimario}>
                        Revisar
                    </button>
                </div>
            </form>
            <ResumenConfirmacion
                abierto={revisando}
                titulo={`Confirmar ${data.tipo === 'sena' ? 'seña' : 'pago'}`}
                cambios={[
                    ['Tipo', data.tipo === 'sena' ? 'Seña' : 'Pago'],
                    ...lineas.map(
                        (l, i) =>
                            [
                                `Medio ${lineas.length > 1 ? i + 1 : ''}`.trim(),
                                `${nombreMedio(l.medio)}: ${fmt(l.importe)}${l.recargo > 0 ? ` + recargo ${fmt(l.recargo)} = ${fmt(l.total)}` : ''}${textoCuenta(opciones.cuentas_cobro, l.medio, l.cuenta_financiera_id)}${textoLlegada(l.llegada)}`,
                            ] as [string, string],
                    ),
                    ['Total a cobrar', fmt(lineas.reduce((s, l) => s + l.total, 0))],
                    ['Saldo después', r?.saldo != null ? fmt(Math.max(0, Number(r.saldo) - suma)) : '—'],
                    ...(sobra > 0 ? [['Diferencia', textoExcedente(data.excedente, sobra)] as [string, string]] : []),
                    ['Observaciones', data.observaciones || '—'],
                ]}
                filas={filasOrden(orden)}
                procesando={processing}
                onConfirmar={() => {
                    if (!envio.intentar()) return;
                    post(route('panel.ordenes.pagos', orden.id), {
                        preserveScroll: true,
                        onSuccess: onClose,
                        onError: () => setRevisando(false),
                        onFinish: () => envio.liberar(),
                    });
                }}
                onEditar={() => setRevisando(false)}
                onCancelar={onClose}
            />
        </Modal>
    );
}

function ModalDevolucion({ orden, opciones, onClose }: { orden: OrdenDetalle; opciones: OpcionesOrden; onClose: () => void }) {
    // Etapa 17A: por qué medio sale el dinero (queda en la caja).
    // D1: además del medio, de qué cuenta sale (vacío = la por defecto del medio).
    const { data, setData, post, processing, errors } = useForm({
        importe: '',
        motivo: '',
        medio: opciones.medios_pago[0]?.valor ?? 'efectivo',
        cuenta_financiera_id: '',
    });
    const cuentasDelMedio = opcionesCuenta(opciones.cuentas_cobro, data.medio);
    const enviar = (e: FormEvent) => {
        e.preventDefault();
        post(route('panel.ordenes.devolucion', orden.id), { preserveScroll: true, onSuccess: onClose });
    };
    return (
        <Modal abierto titulo="Devolver dinero al cliente" onClose={onClose}>
            <form onSubmit={enviar} className="space-y-4">
                <p className="text-sm text-gray-600">
                    Pagado por esta orden: {moneda((orden.totales ?? SIN_TOTALES).pagado)}. No se puede devolver más que eso.
                </p>
                <div className="grid grid-cols-2 gap-3">
                    <Campo label="Importe $" error={errors.importe}>
                        <input
                            value={data.importe}
                            onChange={(e) => setData('importe', soloImporte(e.target.value))}
                            inputMode="decimal"
                            className={inputClase}
                        />
                    </Campo>
                    <Campo label="Se devuelve por" error={errors.medio}>
                        <Select
                            valor={data.medio}
                            onChange={(v) => setData((d) => ({ ...d, medio: v, cuenta_financiera_id: '' }))}
                            opciones={opciones.medios_pago}
                        />
                    </Campo>
                    {cuentasDelMedio.length > 0 && (
                        <Campo label="Sale de la cuenta" error={errors.cuenta_financiera_id}>
                            <Select valor={data.cuenta_financiera_id} onChange={(v) => setData('cuenta_financiera_id', v)} opciones={cuentasDelMedio} />
                        </Campo>
                    )}
                </div>
                <Campo label="Motivo (opcional)" error={errors.motivo}>
                    <input value={data.motivo} onChange={(e) => setData('motivo', e.target.value)} className={inputClase} />
                </Campo>
                <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="submit" disabled={processing} className={botonPrimario}>
                        {processing ? 'Guardando…' : 'Registrar devolución'}
                    </button>
                </div>
            </form>
        </Modal>
    );
}

export function Entrega({ orden, opciones }: { orden: OrdenDetalle; opciones: OpcionesOrden }) {
    const [abierto, setAbierto] = useState(false);
    const e = orden.entrega;
    const entrega = usePuede()('ordenes.entregar');

    return (
        <Tarjeta
            id="entrega"
            titulo="Entrega"
            acciones={
                e ? (
                    <span className="flex flex-wrap gap-2">
                        <a
                            href={route('panel.ordenes.comprobante', [orden.id, 'entrega'])}
                            target="_blank"
                            rel="noreferrer"
                            className={botonSecundario}
                        >
                            Comprobante de entrega
                        </a>
                        {/* Reingreso por garantía abierto: se vuelve a entregar (cierra el reingreso, la entrega original queda). */}
                        {orden.reingreso?.abierto && orden.entregable && entrega && (
                            <button type="button" onClick={() => setAbierto(true)} className={botonPrimario}>
                                Registrar entrega del reingreso
                            </button>
                        )}
                    </span>
                ) : (
                    orden.entregable &&
                    entrega && (
                        <button type="button" onClick={() => setAbierto(true)} className={botonPrimario}>
                            Registrar entrega
                        </button>
                    )
                )
            }
        >
            {e ? (
                <dl className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <Dato label="Fecha">{e.fecha}</Dato>
                    <Dato label="Entregó">{e.entregado_por}</Dato>
                    <Dato label="Retiró">{`${e.retirado_por}${e.retirado_documento ? ` (doc. ${e.retirado_documento})` : ''}`}</Dato>
                    <Dato label="Estado al entregar">{e.estado_final}</Dato>
                    <Dato label="Trabajos realizados">{e.trabajos_realizados}</Dato>
                    {e.importe_final !== null && (
                        <Dato label="Importes">{`Total ${moneda(e.importe_final)} · pagado ${moneda(e.importe_pagado ?? '0')} · pendiente ${moneda(e.saldo_pendiente ?? '0')}`}</Dato>
                    )}
                    <Dato label="Garantía">
                        {e.garantia_dias ? `${e.garantia_dias} días${e.garantia_alcance ? ` · ${e.garantia_alcance}` : ''}` : 'Sin garantía indicada'}
                    </Dato>
                    <Dato label="Conformidad del cliente">{e.conformidad ? 'Sí' : 'No registrada'}</Dato>
                    <Dato label="Observaciones">{e.observaciones}</Dato>
                    <AvisoMargen margen={orden.margen?.vigente} className="sm:col-span-2" />
                </dl>
            ) : (
                <p className="text-sm text-gray-500">
                    {orden.entregable ? 'El equipo se puede entregar.' : 'Se entrega cuando está listo para retirar, sin reparación o cancelado.'}
                </p>
            )}
            {abierto && <ModalEntrega orden={orden} opciones={opciones} onClose={() => setAbierto(false)} />}
        </Tarjeta>
    );
}

/**
 * P01d — «REGISTRAR ENTREGA» grande en la cabecera de la ficha apenas la orden está lista para
 * retirar (o sin reparación / cancelada). Abre directo el mismo formulario de entrega de
 * «Pagos y entrega» (equipo, estado, conformidad, quién retira, pago): una sola operación, sin
 * pagos ni movimientos duplicados. Desde el tablero se llega con «#entregar» y se abre solo.
 */
export function BotonEntrega({ orden, opciones, className = '' }: { orden: OrdenDetalle; opciones: OpcionesOrden; className?: string }) {
    const puede = usePuede()('ordenes.entregar');
    // Reingreso por garantía abierto: la orden ya tuvo una entrega y se vuelve a entregar.
    const disponible = puede && orden.entregable && (!orden.entrega || !!orden.reingreso?.abierto);
    const [abierto, setAbierto] = useState(() => disponible && typeof window !== 'undefined' && window.location.hash === '#entregar');
    useEffect(() => {
        if (typeof window !== 'undefined' && window.location.hash === '#entregar') {
            window.history.replaceState(window.history.state, '', window.location.pathname + window.location.search);
        }
    }, []);
    if (!disponible) return null;
    return (
        <div className={className}>
            <button
                type="button"
                onClick={() => setAbierto(true)}
                className="inline-flex h-14 w-full items-center justify-center gap-2 rounded-xl bg-emerald-600 px-6 text-base font-bold text-white shadow-theme-xs hover:bg-emerald-700 focus-visible:ring-4 focus-visible:ring-emerald-200 focus-visible:outline-none sm:w-auto"
            >
                <PackageCheck className="size-5" aria-hidden /> REGISTRAR ENTREGA
            </button>
            {abierto && <ModalEntrega orden={orden} opciones={opciones} onClose={() => setAbierto(false)} />}
        </div>
    );
}

export function ModalEntrega({ orden, opciones, onClose }: { orden: OrdenDetalle; opciones: OpcionesOrden; onClose: () => void }) {
    const t = orden.totales ?? SIN_TOTALES;
    // Etapa 16A: quien entrega sin "ordenes.cobrar" (asistente) no cobra en la entrega.
    const puede = usePuede();
    const cobra = puede('ordenes.cobrar');
    const apruebaPrecio = puede('cotizaciones.aprobar');
    // O2: cancelada o sin reparación (no un reingreso): se decide cuánto se cobra y qué pasa con lo que queda a favor.
    const cierre = ['sin_reparacion', 'cancelado'].includes(orden.estado) && !orden.reingreso?.abierto && !orden.entrega;
    const cargadoOrden = centavos(t.cargado);
    const pideCargo = cierre && orden.totales !== null && cargadoOrden > 0;
    const decideCargo = cobra && apruebaPrecio;
    const { data, setData, post, processing, errors } = useForm({
        retirado_por: orden.cliente_snapshot?.nombre ?? orden.cliente,
        retirado_documento: '',
        estado_final: '',
        // P01 v2: lo que se le hizo al equipo es lo que registró el técnico (no se vuelve a escribir).
        trabajos_realizados: '',
        garantia_dias: '',
        garantia_alcance: '',
        observaciones: '',
        conformidad: false,
        excedente: null as DestinoExcedente | null,
        cobrar_cierre: '',
        // Sin ver importes (asistente) no se sabe si quedó plata a favor: queda en la billetera, sin mover dinero.
        favor: cierre && orden.totales === null ? 'billetera' : '',
        favor_medio: opciones.medios_pago[0]?.valor ?? 'efectivo',
        favor_cuenta_id: '',
        // Etapa 17A: cobro opcional en uno o varios medios.
        pagos: [
            {
                importe: cobra && !pideCargo && centavos(t.pendiente) > 0 ? t.pendiente.replace('.', ',').replace(/,00$/, '') : '',
                medio: opciones.medios_pago[0]?.valor ?? 'efectivo',
            },
        ] as LineaPago[],
    });
    const err = errors as Record<string, string | undefined>;
    // Con precio aprobado, lo que se cobra reemplaza al cargo (vacío = todavía no se decidió).
    const cobrarCierre = pideCargo && data.cobrar_cierre.trim() !== '' ? Math.round(aNumero(data.cobrar_cierre) * 100) : null;
    const cargoFinal = pideCargo ? (cobrarCierre ?? cargadoOrden) : cargadoOrden;
    const pendiente = cierre ? Math.max(0, cargoFinal - centavos(t.pagado)) : centavos(t.pendiente);
    const aFavorCierre = cierre && orden.totales !== null && (!pideCargo || cobrarCierre !== null) ? Math.max(0, centavos(t.pagado) - cargoFinal) : 0;
    const cargoListo = !pideCargo || (decideCargo && cobrarCierre !== null && cobrarCierre <= cargadoOrden);
    const favorListo = aFavorCierre === 0 || data.favor !== '';
    const devuelve = puede('ordenes.devolver_dinero');
    const cuentasFavor = opcionesCuenta(opciones.cuentas_cobro, data.favor_medio);
    const billetera = useBilletera(cobra && orden.totales !== null ? orden.cliente_id : null);
    const conBilleteraUso = usoBilletera(billetera, pendiente, (l) => setData('pagos', l));
    const delTecnico = orden.reparacion.trabajo?.trim() || null;
    // Cobro mayor que lo pendiente: vuelto o a cuenta del cliente.
    const cobrado = data.pagos.reduce((s, p) => s + Math.round(aNumero(p.importe) * 100), 0);
    const sobraEntrega = cobra && orden.totales !== null && pendiente > 0 ? Math.max(0, cobrado - pendiente) : 0;
    const efectivoEntrega = data.pagos.filter((p) => p.medio === 'efectivo').reduce((s, p) => s + Math.round(aNumero(p.importe) * 100), 0);
    // Corrección de costo: con el precio ya aprobado, permiso para cotizar y sin un reingreso por garantía abierto.
    const resumenPagos = orden.pagos_resumen;
    const corregible = apruebaPrecio && resumenPagos?.total != null && Number(resumenPagos.cargado_base) > 0 && !orden.reingreso?.abierto;
    const billeteraEntrega = data.pagos.filter((p) => p.medio === 'saldo').reduce((s, p) => s + Math.round(aNumero(p.importe) * 100), 0);
    const excedenteOk = sobraEntrega === 0 || excedenteValido(data.excedente, sobraEntrega, efectivoEntrega, true, corregible, billeteraEntrega);
    const enviar = (ev: FormEvent) => {
        ev.preventDefault();
        post(route('panel.ordenes.entrega', orden.id), { preserveScroll: true, onSuccess: onClose });
    };

    return (
        <Modal abierto titulo={`Entrega · ${orden.numero}`} onClose={onClose}>
            <form onSubmit={enviar} className="space-y-3">
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-[1fr_10rem]">
                    <Campo label="Retira" error={err.retirado_por}>
                        <input value={data.retirado_por} onChange={(e) => setData('retirado_por', e.target.value)} className={inputClase} />
                    </Campo>
                    <Campo label="Documento (opcional)" error={err.retirado_documento}>
                        <input
                            value={data.retirado_documento}
                            onChange={(e) => setData('retirado_documento', e.target.value)}
                            className={inputClase}
                        />
                    </Campo>
                </div>
                {delTecnico ? (
                    <div className="rounded-lg border border-gray-200 bg-gray-50 px-3 py-2">
                        <p className="text-xs font-medium text-gray-500">Trabajos realizados (los registró el técnico en la orden)</p>
                        <p className="text-sm font-medium whitespace-pre-line text-gray-900">{delTecnico}</p>
                    </div>
                ) : (
                    <Campo
                        label="Trabajos realizados (opcional)"
                        ayuda="El técnico no registró el trabajo en la orden."
                        error={err.trabajos_realizados}
                    >
                        <textarea
                            value={data.trabajos_realizados}
                            onChange={(e) => setData('trabajos_realizados', e.target.value)}
                            rows={2}
                            className={areaClase}
                        />
                    </Campo>
                )}
                <Campo label="Estado en que se entrega (opcional)" error={err.estado_final}>
                    <textarea value={data.estado_final} onChange={(e) => setData('estado_final', e.target.value)} rows={2} className={areaClase} />
                </Campo>
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-[8rem_1fr]">
                    <Campo label="Garantía (días)" error={err.garantia_dias}>
                        <input
                            type="number"
                            min={0}
                            value={data.garantia_dias}
                            onChange={(e) => setData('garantia_dias', e.target.value)}
                            className={inputClase}
                        />
                    </Campo>
                    <Campo
                        label="Alcance de la garantía"
                        ayuda="Escribí lo que ofrece el taller; el sistema no agrega condiciones."
                        error={err.garantia_alcance}
                    >
                        <input
                            value={data.garantia_alcance}
                            onChange={(e) => setData('garantia_alcance', e.target.value)}
                            placeholder="Ej.: módulo reemplazado, no cubre golpes"
                            className={inputClase}
                        />
                    </Campo>
                </div>
                {pideCargo && (
                    <div className="space-y-2 rounded-lg border border-amber-200 bg-amber-50 p-3">
                        <p className="text-sm text-amber-900">
                            La orden está {orden.estado === 'cancelado' ? 'cancelada' : 'sin reparación'} y tenía un precio aprobado de{' '}
                            <strong>{moneda(t.cargado)}</strong>. ¿Cuánto se cobra? Escribí 0 si no se cobra nada, o solo la revisión.
                        </p>
                        {decideCargo ? (
                            <Campo label="Se cobra $" error={err.cobrar_cierre}>
                                <input
                                    inputMode="decimal"
                                    value={data.cobrar_cierre}
                                    onChange={(e) => setData('cobrar_cierre', soloImporte(e.target.value))}
                                    className={inputClase}
                                    placeholder="0"
                                />
                            </Campo>
                        ) : (
                            <p className="text-sm text-gray-700">Lo decide quien puede cobrar y aprobar presupuestos: pedile que registre la entrega.</p>
                        )}
                        {cobrarCierre !== null && cobrarCierre > cargadoOrden && (
                            <p className="text-xs text-red-600">No puede pasar el precio aprobado.</p>
                        )}
                        {cobrarCierre !== null && cobrarCierre < cargadoOrden && (
                            <p className="text-xs text-gray-600">Lo que no se cobra se revierte en la cuenta del cliente; el cargo original queda en el historial.</p>
                        )}
                    </div>
                )}
                {cierre && aFavorCierre > 0 && (
                    <div className="space-y-2 rounded-lg border border-emerald-200 bg-emerald-50 p-3">
                        <p className="text-sm text-emerald-900">
                            Quedan <strong>{moneda((aFavorCierre / 100).toFixed(2))}</strong> a favor del cliente (seña o lo que pagó). ¿Qué se hace?
                        </p>
                        <div role="radiogroup" aria-label="Plata a favor" className="flex flex-col gap-1.5 sm:flex-row sm:gap-4">
                            <label className="flex items-center gap-2 text-sm">
                                <input type="radio" checked={data.favor === 'billetera'} onChange={() => setData('favor', 'billetera')} />
                                Dejarla en su billetera
                            </label>
                            <label className={`flex items-center gap-2 text-sm ${devuelve ? '' : 'opacity-50'}`}>
                                <input type="radio" disabled={!devuelve} checked={data.favor === 'devolver'} onChange={() => setData('favor', 'devolver')} />
                                Devolverla ahora
                            </label>
                        </div>
                        {!devuelve && <p className="text-xs text-gray-600">Devolver dinero lo hace quien tiene permiso.</p>}
                        {data.favor === 'devolver' && (
                            <div className="grid gap-3 sm:grid-cols-2">
                                <Campo label="Se devuelve por" error={err.favor_medio}>
                                    <Select
                                        valor={data.favor_medio}
                                        onChange={(v) => setData((d) => ({ ...d, favor_medio: v, favor_cuenta_id: '' }))}
                                        opciones={opciones.medios_pago}
                                    />
                                </Campo>
                                {cuentasFavor.length > 0 && (
                                    <Campo label="Sale de la cuenta" error={err.favor_cuenta_id ?? err.cuenta_financiera_id}>
                                        <Select valor={data.favor_cuenta_id} onChange={(v) => setData('favor_cuenta_id', v)} opciones={cuentasFavor} />
                                    </Campo>
                                )}
                            </div>
                        )}
                        {err.favor && <p className="text-xs text-red-600">{err.favor}</p>}
                    </div>
                )}
                {cierre && orden.totales === null && (
                    <p className="text-xs text-gray-600">Si el cliente dejó una seña, queda a su favor en la billetera.</p>
                )}
                {err.cobrar_cierre && !pideCargo && <p className="text-xs text-red-600">{err.cobrar_cierre}</p>}
                {cierre && err.importe && <p className="text-xs text-red-600">{err.importe}</p>}
                {orden.totales !== null && pendiente <= 0 && <AvisoSinCobro resumen={resumenPagos} reingreso={!!orden.reingreso?.abierto} />}
                {orden.totales !== null && pendiente > 0 && (
                    <div className="rounded-lg bg-gray-50 p-3">
                        <p className="text-sm text-gray-700">
                            Pendiente de esta orden:{' '}
                            <span className={`font-semibold ${pendiente > 0 ? 'text-red-600' : ''}`}>
                                {moneda((pendiente / 100).toFixed(2))}
                            </span>
                        </p>
                        {cobra ? (
                            <div className="mt-2 space-y-2">
                                <BilleteraCliente datos={billetera} compacta destacada accion={conBilleteraUso.accion} />
                                <LineasPago
                                    lineas={data.pagos}
                                    onChange={(l) => setData('pagos', l)}
                                    alElegirMedio={conBilleteraUso.alElegirMedio}
                                    medios={conBilletera(opciones.medios_pago, billetera)}
                                    cuentas={opciones.cuentas_cobro}
                                    pideLlegada={opciones.pide_llegada}
                                    errores={{ ...err, importe: err.pago_importe ?? err.importe, medio: err.pago_medio ?? err.medio }}
                                    etiquetaImporte="Cobrar ahora $ (opcional)"
                                />
                            </div>
                        ) : (
                            <p className="mt-1 text-sm text-gray-600">El cobro lo registra quien tiene permiso para cobrar.</p>
                        )}
                        {sobraEntrega > 0 && (
                            <div className="mt-2">
                                <ExcedentePago
                                    excedente={sobraEntrega}
                                    efectivo={efectivoEntrega}
                                    conCliente
                                    precioCorregido={corregible ? centavos(resumenPagos?.total ?? '0') + sobraEntrega : null}
                                    valor={data.excedente}
                                    onChange={(v) => setData('excedente', v)}
                                    billetera={billeteraEntrega}
                                    error={err.excedente}
                                />
                            </div>
                        )}
                        {err.pago_importe && !cobra && <p className="mt-1 text-xs text-red-600">{err.pago_importe}</p>}
                        <p className="mt-1 text-xs text-gray-500">Si queda saldo, sigue como deuda en la cuenta corriente.</p>
                    </div>
                )}
                <AvisoMargen margen={orden.margen?.vigente} />
                <Campo label="Observaciones" error={err.observaciones}>
                    <textarea value={data.observaciones} onChange={(e) => setData('observaciones', e.target.value)} rows={2} className={areaClase} />
                </Campo>
                {/* P01 v2: la única confirmación obligatoria de la entrega. */}
                <label
                    className={`flex items-center gap-3 rounded-lg border-2 px-3 py-3 text-sm font-semibold ${data.conformidad ? 'border-emerald-500 bg-emerald-50 text-emerald-900' : err.conformidad ? 'border-red-400 bg-red-50 text-red-800' : 'border-gray-300 text-gray-800'}`}
                >
                    <input
                        type="checkbox"
                        checked={data.conformidad}
                        onChange={(e) => setData('conformidad', e.target.checked)}
                        className="size-5"
                        aria-invalid={Boolean(err.conformidad)}
                    />
                    <span>
                        El cliente revisó el equipo y está conforme <span className="text-red-500">*</span>
                    </span>
                </label>
                {err.conformidad && <p className="-mt-2 text-xs text-red-600">{err.conformidad}</p>}
                <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="submit" disabled={processing || !data.conformidad || !excedenteOk || !cargoListo || !favorListo || (cobra && faltaLlegada(data.pagos, opciones.pide_llegada))} className={botonPrimario}>
                        {processing ? 'Guardando…' : 'Entregar equipo'}
                    </button>
                </div>
            </form>
        </Modal>
    );
}
