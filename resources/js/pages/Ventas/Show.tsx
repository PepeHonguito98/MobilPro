/**
 * Ficha de una venta: /panel/ventas/{id}. Productos con precios históricos, pagos,
 * devoluciones, movimientos de stock y de cuenta corriente. Acciones: cobrar un saldo
 * pendiente, devolución parcial (al stock o separado para revisión) y anulación con
 * motivo. Nada se borra.
 */
import { Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { AvisoExito, Campo, Modal, botonPeligro, botonPrimario, botonSecundario, inputClase } from '@/components/clientes/ui';
import AsistenteDevolucion from '@/components/ventas/AsistenteDevolucion';
import { BotonAvatar } from '@/components/avatar/Avatar';
import AvisoMargen from '@/components/finanzas/AvisoMargen';
import { cuentaElegida, DatosTransferencia, opcionesCuenta } from '@/components/finanzas/LineasPago';
import { faltaLlegada, ListaTransferencias, LlegadaTransferencia, MEDIO_TRANSFERENCIA } from '@/components/finanzas/LlegadaTransferencia';
import type { Llegada } from '@/components/finanzas/LlegadaTransferencia';
import EnviarComprobante from '@/components/ventas/EnviarComprobante';
import type { ComprobanteParaEnviar } from '@/components/ventas/EnviarComprobante';
import type { CuentaCobro } from '@/types/finanzas';
import AdminLayout from '@/layouts/AdminLayout';
import { usePuede } from '@/lib/permisos';
import { moneda } from '@/types/clientes';
import { CLASE_VENTA, centavos, desdeCentavos } from '@/types/operaciones';
import type { VentaDetalle } from '@/types/operaciones';
import { soloImporte } from '@/lib/importe';

type Props = {
    venta: VentaDetalle;
    medios: Record<string, string>;
    /** Cuentas para elegir dónde entra el pago (Cobrar saldo). */
    cuentas_cobro?: CuentaCobro[];
    /** Medios cuya cuenta sin elegir sale de la categoría de lo vendido. */
    medios_por_categoria?: string[];
    /** Con transferencia hay que elegir «Ya llegó» o «Llega más tarde». */
    pide_llegada?: boolean;
    /** Etapa 22: flujo guiado de devolución (con la base actualizada). */
    devolucion_guiada?: boolean;
    modalidades?: Record<string, string>;
    destinos?: Record<string, string>;
    saldo_cliente?: string | null;
    puede_cambio?: boolean;
    /** V2: comprobante para mandarle al cliente (texto con emojis e imagen). */
    para_enviar?: ComprobanteParaEnviar;
};

export default function Show({
    venta,
    medios,
    cuentas_cobro = [],
    medios_por_categoria = [],
    pide_llegada = false,
    devolucion_guiada = false,
    modalidades = {},
    destinos = {},
    saldo_cliente = null,
    puede_cambio = false,
    para_enviar,
}: Props) {
    const [enviando, setEnviando] = useState(false);
    const [resolviendo, setResolviendo] = useState<{ id: number; descripcion: string | null } | null>(null);
    const [modal, setModal] = useState<'pago' | 'devolucion' | 'anular' | null>(null);
    const anulada = venta.estado === 'anulada';
    const pendiente = venta.totales ? centavos(venta.totales.pendiente) : 0;
    // Etapa 22: «Pagado» es lo cobrado (pagos de la venta). Las devoluciones se muestran aparte:
    // en la cuenta corriente acreditan a la venta y no son un cobro.
    const cobrado = venta.pagos.reduce((t, p) => t + centavos(p.importe), 0);
    const devuelto = venta.devoluciones.reduce((t, d) => t + centavos(d.importe), 0);
    const aFavorVenta = venta.totales ? centavos(venta.totales.a_favor) : 0;
    const devolvible = venta.detalles.some((d) => d.cantidad > d.cantidad_devuelta);
    // Etapa 16A: cobrar, devolver y anular, según la capacidad (Laravel lo vuelve a controlar).
    const puede = usePuede();

    return (
        <AdminLayout title={`Venta ${venta.numero}`}>
            <AvisoExito />
            <div className="mx-auto max-w-4xl space-y-4">
                <BotonAvatar modulo="venta" id={venta.id} />
                <div className="rounded-2xl border border-gray-200 bg-white p-5 md:p-6">
                    <Link href={route('panel.ventas.index')} className="text-sm text-gray-500 hover:text-gray-700">
                        ← Ventas
                    </Link>
                    <div className="mt-1 flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <h2 className="font-mono text-xl font-semibold text-gray-800">{venta.numero}</h2>
                            {venta.numero_anterior && <p className="text-xs text-gray-500">Número anterior {venta.numero_anterior}</p>}
                            <p className="text-sm text-gray-600">
                                {venta.fecha} · {venta.vendedor}
                            </p>
                            <p className="text-sm text-gray-700">
                                Cliente:{' '}
                                {venta.cliente ? (
                                    <Link
                                        href={route('panel.clientes.show', venta.cliente.id)}
                                        className="font-medium text-brand-700 hover:underline"
                                    >
                                        {venta.cliente.nombre}
                                    </Link>
                                ) : (
                                    'Sin cliente'
                                )}
                            </p>
                            <span className={`mt-2 inline-block rounded-full px-2.5 py-0.5 text-sm font-medium ${CLASE_VENTA[venta.estado]}`}>
                                {venta.estado_texto}
                            </span>
                        </div>
                        <div className="flex flex-wrap gap-2">
                            {/* Complemento P01: comprobante para imprimir o guardar como PDF (también de una venta anulada). */}
                            <a href={route('panel.ventas.comprobante', venta.id)} target="_blank" rel="noreferrer" className={botonSecundario}>
                                Comprobante
                            </a>
                            {para_enviar && (
                                <>
                                    <button type="button" onClick={() => setEnviando(true)} className={botonSecundario}>
                                        Enviar comprobante
                                    </button>
                                    <EnviarComprobante abierto={enviando} onClose={() => setEnviando(false)} comprobante={para_enviar} />
                                </>
                            )}
                            {!anulada && (
                                <>
                                    {pendiente > 0 && puede('ventas.cobrar') && (
                                        <button type="button" onClick={() => setModal('pago')} className={botonPrimario}>
                                            Cobrar saldo
                                        </button>
                                    )}
                                    {devolvible && puede('ventas.devolver') && (
                                        <button type="button" onClick={() => setModal('devolucion')} className={botonSecundario}>
                                            Devolución
                                        </button>
                                    )}
                                    {puede('ventas.anular') && (
                                        <button type="button" onClick={() => setModal('anular')} className={botonSecundario}>
                                            Anular
                                        </button>
                                    )}
                                </>
                            )}
                        </div>
                    </div>
                    {venta.anulada && (
                        <p role="status" className="mt-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800">
                            Anulada el {venta.anulada.fecha} por {venta.anulada.por}. Motivo: {venta.anulada.motivo}
                        </p>
                    )}
                </div>

                <section className="rounded-2xl border border-gray-200 bg-white p-5 md:p-6">
                    <h3 className="mb-2 text-base font-semibold text-gray-800">Productos</h3>
                    <table className="w-full text-sm">
                        <thead>
                            <tr className="text-left text-xs text-gray-500">
                                <th className="py-1 font-medium">Producto</th>
                                <th className="py-1 text-right font-medium">Cant.</th>
                                <th className="py-1 text-right font-medium">Precio</th>
                                <th className="py-1 text-right font-medium">Subtotal</th>
                            </tr>
                        </thead>
                        <tbody>
                            {venta.detalles.map((d) => (
                                <tr key={d.id} className="border-t border-gray-100">
                                    <td className="py-1.5">
                                        {d.descripcion}
                                        <span className="block text-xs text-gray-500">
                                            {d.tipo === 'equipo' ? 'Equipo' : d.tipo === 'otro' ? 'Otro (fuera del inventario)' : 'Del inventario'}
                                            {d.cantidad_devuelta > 0 && ` · ${d.cantidad_devuelta} devuelto${d.cantidad_devuelta > 1 ? 's' : ''}`}
                                        </span>
                                    </td>
                                    <td className="py-1.5 text-right">{d.cantidad}</td>
                                    <td className="py-1.5 text-right">{moneda(d.precio_unitario)}</td>
                                    <td className="py-1.5 text-right">{moneda(d.subtotal)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                    <dl className="mt-3 ml-auto max-w-xs space-y-0.5 text-sm">
                        <div className="flex justify-between">
                            <dt>Subtotal</dt>
                            <dd>{moneda(venta.subtotal)}</dd>
                        </div>
                        {centavos(venta.descuento) > 0 && (
                            <div className="flex justify-between text-gray-600">
                                <dt>
                                    Descuento
                                    <span className="block text-xs">
                                        {venta.descuento_motivo} · autorizó {venta.descuento_autorizado_por}
                                    </span>
                                </dt>
                                <dd>− {moneda(venta.descuento)}</dd>
                            </div>
                        )}
                        {(venta.desglose ?? []).map((l, n) => (
                            <div key={n} className="flex justify-between text-xs text-gray-600">
                                <dt>
                                    {l.alicuota} ({Number(l.tasa)} %)
                                </dt>
                                <dd>
                                    neto {moneda(l.neto)} · impuesto {moneda(l.impuesto)}
                                </dd>
                            </div>
                        ))}
                        <div className="flex justify-between text-base font-semibold">
                            <dt>Total</dt>
                            <dd>{moneda(venta.total)}</dd>
                        </div>
                        {venta.totales && (
                            <>
                                <div className="flex justify-between text-green-700">
                                    <dt>Pagado</dt>
                                    <dd>{moneda(desdeCentavos(cobrado))}</dd>
                                </div>
                                {devuelto > 0 && (
                                    <div className="flex justify-between text-gray-600">
                                        <dt>Devuelto</dt>
                                        <dd>− {moneda(desdeCentavos(devuelto))}</dd>
                                    </div>
                                )}
                                {aFavorVenta > 0 && (
                                    <div
                                        className="flex justify-between font-medium text-brand-700"
                                        title="Lo generado por esta venta; el saldo disponible está en la ficha del cliente."
                                    >
                                        <dt>Acreditado en la cuenta</dt>
                                        <dd>{moneda(venta.totales.a_favor)}</dd>
                                    </div>
                                )}
                                {pendiente > 0 && (
                                    <div className="flex justify-between font-medium text-red-600">
                                        <dt>Pendiente</dt>
                                        <dd>{moneda(venta.totales.pendiente)}</dd>
                                    </div>
                                )}
                            </>
                        )}
                    </dl>
                    <AvisoMargen margen={venta.margen} className="mt-3 ml-auto max-w-xs" />
                    {venta.observaciones && <p className="mt-3 text-sm whitespace-pre-line text-gray-600">{venta.observaciones}</p>}
                </section>

                <section className="rounded-2xl border border-gray-200 bg-white p-5 md:p-6">
                    <h3 className="mb-2 text-base font-semibold text-gray-800">Pagos</h3>
                    {venta.pagos.length === 0 ? (
                        <p className="text-sm text-gray-500">Sin pagos.</p>
                    ) : (
                        <ul className="divide-y divide-gray-100 text-sm">
                            {venta.pagos.map((p) => (
                                <li key={p.id} className="flex justify-between py-1.5">
                                    <span>
                                        {p.medio}
                                        <span className="block text-xs text-gray-500">
                                            {p.fecha} · {p.usuario}
                                        </span>
                                    </span>
                                    <span className="font-medium">{moneda(p.importe)}</span>
                                </li>
                            ))}
                        </ul>
                    )}
                    {(venta.transferencias ?? []).length > 0 && (
                        <div className="-mx-5 mt-3 border-t border-gray-100 pt-2 md:-mx-6">
                            <p className="px-4 text-xs font-semibold text-gray-600">Transferencias</p>
                            <ListaTransferencias filas={venta.transferencias ?? []} />
                        </div>
                    )}
                </section>

                {venta.devoluciones.length > 0 && (
                    <section className="rounded-2xl border border-gray-200 bg-white p-5 md:p-6">
                        <h3 className="mb-2 text-base font-semibold text-gray-800">Devoluciones</h3>
                        <ul className="space-y-2 text-sm">
                            {venta.devoluciones.map((d) => (
                                <li key={d.id} className="rounded-lg bg-gray-50 px-3 py-2">
                                    <p className="flex justify-between">
                                        <span>
                                            {d.fecha} · {d.usuario}
                                        </span>
                                        <span className="font-medium">{moneda(d.importe)}</span>
                                    </p>
                                    {(d.modalidad || d.estado_texto) && (
                                        <p className="mt-0.5 flex flex-wrap gap-1.5 text-xs">
                                            {d.modalidad && (
                                                <span className="rounded-full bg-white px-2 py-0.5 font-medium text-gray-700 ring-1 ring-gray-200">
                                                    {d.modalidad}
                                                </span>
                                            )}
                                            {d.estado_texto && (
                                                <span
                                                    className={`rounded-full px-2 py-0.5 font-medium ${d.estado === 'pendiente_revision' ? 'bg-amber-50 text-amber-800' : 'bg-white text-gray-600 ring-1 ring-gray-200'}`}
                                                >
                                                    {d.estado_texto}
                                                </span>
                                            )}
                                            {d.venta_cambio && (
                                                <Link
                                                    href={route('panel.ventas.show', d.venta_cambio.id)}
                                                    className="font-medium text-brand-700 hover:underline"
                                                >
                                                    Venta del cambio {d.venta_cambio.numero}
                                                </Link>
                                            )}
                                        </p>
                                    )}
                                    <p className="text-xs text-gray-600">Motivo: {d.motivo}</p>
                                    <ul className="text-xs text-gray-600">
                                        {d.items.map((i, n) => (
                                            <li key={i.id ?? n} className="flex flex-wrap items-center justify-between gap-2">
                                                <span>
                                                    {i.cantidad} × {i.descripcion}: {i.destino}
                                                    {i.resolucion && <span className="text-gray-500"> ({i.resolucion})</span>}
                                                </span>
                                                {i.pendiente && i.id && puede('ventas.devolver') && (
                                                    <button
                                                        type="button"
                                                        onClick={() => setResolviendo({ id: i.id!, descripcion: i.descripcion })}
                                                        className="font-medium text-brand-600 underline"
                                                    >
                                                        Resolver
                                                    </button>
                                                )}
                                            </li>
                                        ))}
                                    </ul>
                                </li>
                            ))}
                        </ul>
                    </section>
                )}

                <section className="rounded-2xl border border-gray-200 bg-white p-5 md:p-6">
                    <h3 className="mb-2 text-base font-semibold text-gray-800">Movimientos de stock</h3>
                    <ul className="divide-y divide-gray-100 text-sm">
                        {venta.movimientos_stock.map((m) => (
                            <li key={m.id} className="flex justify-between py-1.5">
                                <span>
                                    {m.tipo}
                                    <span className="block text-xs text-gray-500">{m.fecha}</span>
                                </span>
                                <span className={m.cantidad < 0 ? 'text-red-600' : 'text-green-700'}>
                                    {m.cantidad > 0 ? '+' : ''}
                                    {m.cantidad} · stock {m.stock_anterior} → {m.stock_posterior}
                                </span>
                            </li>
                        ))}
                    </ul>
                    {venta.movimientos_cuenta.length > 0 && (
                        <>
                            <h3 className="mt-4 mb-2 text-base font-semibold text-gray-800">Cuenta corriente</h3>
                            <ul className="divide-y divide-gray-100 text-sm">
                                {venta.movimientos_cuenta.map((m) => (
                                    <li key={m.id} className="flex justify-between py-1.5">
                                        <span>
                                            {m.concepto} <span className="text-xs text-gray-500">({m.tipo})</span>
                                        </span>
                                        <span className={m.signo > 0 ? 'text-green-700' : 'text-red-600'}>
                                            {m.signo > 0 ? '+' : '−'} {moneda(m.importe)}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        </>
                    )}
                </section>
            </div>

            {modal === 'pago' && <ModalPago venta={venta} medios={medios} cuentas={cuentas_cobro} porCategoria={medios_por_categoria} pideLlegada={pide_llegada} onClose={() => setModal(null)} />}
            {modal === 'devolucion' &&
                (devolucion_guiada ? (
                    <AsistenteDevolucion
                        venta={venta}
                        medios={medios}
                        modalidades={modalidades}
                        destinos={destinos}
                        saldoCliente={saldo_cliente}
                        puedeCambio={puede_cambio}
                        cuentas={cuentas_cobro}
                        onClose={() => setModal(null)}
                    />
                ) : (
                    <ModalDevolucion venta={venta} medios={medios} onClose={() => setModal(null)} />
                ))}
            {resolviendo && <ModalResolverItem ventaId={venta.id} item={resolviendo} onClose={() => setResolviendo(null)} />}
            {modal === 'anular' && <ModalAnular venta={venta} onClose={() => setModal(null)} />}
        </AdminLayout>
    );
}

function ModalPago({
    venta,
    medios,
    cuentas,
    porCategoria,
    pideLlegada,
    onClose,
}: {
    venta: VentaDetalle;
    medios: Record<string, string>;
    cuentas: CuentaCobro[];
    porCategoria: string[];
    pideLlegada: boolean;
    onClose: () => void;
}) {
    const { data, setData, post, processing, errors } = useForm({
        importe: venta.totales?.pendiente.replace('.', ',').replace(/,00$/, '') ?? '',
        medio: 'efectivo',
        cuenta_financiera_id: '',
        llegada: '' as Llegada,
    });
    const cuenta = cuentaElegida(cuentas, data.medio, data.cuenta_financiera_id);
    const falta = faltaLlegada([data], pideLlegada);
    const enviar = (e: FormEvent) => {
        e.preventDefault();
        post(route('panel.ventas.pagos', venta.id), { preserveScroll: true, onSuccess: onClose });
    };
    return (
        <Modal abierto titulo="Cobrar saldo" onClose={onClose}>
            <form onSubmit={enviar} className="space-y-4">
                <div className="grid grid-cols-2 gap-3">
                    <Campo label="Importe $" error={errors.importe}>
                        <input
                            value={data.importe}
                            onChange={(e) => setData('importe', soloImporte(e.target.value))}
                            inputMode="decimal"
                            className={inputClase}
                        />
                    </Campo>
                    <Campo label="Medio" error={errors.medio}>
                        <select
                            value={data.medio}
                            onChange={(e) => setData((d) => ({ ...d, medio: e.target.value, cuenta_financiera_id: '', llegada: '' as Llegada }))}
                            className={inputClase}
                        >
                            {Object.entries(medios).map(([v, t]) => (
                                <option key={v} value={v}>
                                    {t}
                                </option>
                            ))}
                        </select>
                    </Campo>
                </div>
                {opcionesCuenta(cuentas, data.medio, porCategoria.includes(data.medio)).length > 0 && (
                    <Campo label="Cuenta" error={(errors as Record<string, string | undefined>).cuenta_financiera_id}>
                        <select value={data.cuenta_financiera_id} onChange={(e) => setData('cuenta_financiera_id', e.target.value)} className={inputClase}>
                            {opcionesCuenta(cuentas, data.medio, porCategoria.includes(data.medio)).map((o) => (
                                <option key={o.valor} value={o.valor}>
                                    {o.texto}
                                </option>
                            ))}
                        </select>
                    </Campo>
                )}
                <DatosTransferencia cuenta={cuenta} />
                {pideLlegada && data.medio === MEDIO_TRANSFERENCIA && (
                    <LlegadaTransferencia valor={data.llegada} onChange={(v) => setData('llegada', v)} error={(errors as Record<string, string | undefined>).llegada} indice={0} importe={data.importe} />
                )}
                <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="submit" disabled={processing || falta} className={botonPrimario}>
                        {processing ? 'Guardando…' : 'Registrar pago'}
                    </button>
                </div>
            </form>
        </Modal>
    );
}

function ModalDevolucion({ venta, medios, onClose }: { venta: VentaDetalle; medios: Record<string, string>; onClose: () => void }) {
    const { data, setData, post, processing, errors } = useForm({
        motivo: '',
        // Etapa 17A: sin cliente, el valor devuelto se reintegra en dinero por este medio (queda en la caja).
        medio: venta.cliente ? '' : (Object.keys(medios)[0] ?? 'efectivo'),
        items: venta.detalles.filter((d) => d.cantidad > d.cantidad_devuelta).map((d) => ({ detalle_id: d.id, cantidad: 0, destino: 'stock' })),
    });
    const err = errors as Record<string, string | undefined>;
    const enviar = (e: FormEvent) => {
        e.preventDefault();
        post(route('panel.ventas.devoluciones', venta.id), { preserveScroll: true, onSuccess: onClose });
    };
    const cambiar = (i: number, campo: 'cantidad' | 'destino', v: string | number) =>
        setData(
            'items',
            data.items.map((x, j) => (j === i ? { ...x, [campo]: v } : x)),
        );

    return (
        <Modal abierto titulo="Devolución parcial" onClose={onClose}>
            <form onSubmit={enviar} className="space-y-4">
                <ul className="space-y-3">
                    {data.items.map((it, i) => {
                        const d = venta.detalles.find((x) => x.id === it.detalle_id)!;
                        const max = d.cantidad - d.cantidad_devuelta;
                        return (
                            <li key={it.detalle_id} className="rounded-lg border border-gray-200 p-3 text-sm">
                                <p className="font-medium text-gray-800">{d.descripcion}</p>
                                <p className="text-xs text-gray-500">Se pueden devolver hasta {max}.</p>
                                <div className="mt-2 grid grid-cols-2 gap-2">
                                    <input
                                        type="number"
                                        min={0}
                                        max={max}
                                        value={it.cantidad}
                                        onChange={(e) => cambiar(i, 'cantidad', Math.max(0, Math.min(Number(e.target.value) || 0, max)))}
                                        aria-label="Cantidad a devolver"
                                        className={inputClase}
                                    />
                                    <select
                                        value={it.destino}
                                        onChange={(e) => cambiar(i, 'destino', e.target.value)}
                                        aria-label="Destino"
                                        className={inputClase}
                                    >
                                        <option value="stock">Vuelve al stock</option>
                                        <option value="revision">Separar para revisión</option>
                                    </select>
                                </div>
                                {err[`items.${i}.cantidad`] && <p className="text-xs text-red-500">{err[`items.${i}.cantidad`]}</p>}
                            </li>
                        );
                    })}
                </ul>
                <Campo label="Motivo" error={err.motivo}>
                    <input value={data.motivo} onChange={(e) => setData('motivo', e.target.value)} className={inputClase} />
                </Campo>
                {err.items && <p className="text-sm text-red-600">{err.items}</p>}
                {err.importe && <p className="text-sm text-red-600">{err.importe}</p>}
                {!venta.cliente && (
                    <Campo label="Se reintegra por" error={err.medio}>
                        <select value={data.medio} onChange={(e) => setData('medio', e.target.value)} className={inputClase}>
                            {Object.entries(medios).map(([v, t]) => (
                                <option key={v} value={v}>
                                    {t}
                                </option>
                            ))}
                        </select>
                    </Campo>
                )}
                <p className="text-xs text-gray-600">
                    {venta.cliente
                        ? 'El valor devuelto queda a favor del cliente en su cuenta corriente.'
                        : 'Sin cliente: el valor devuelto se reintegra en dinero y queda registrado en la caja.'}
                </p>
                <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="submit" disabled={processing || data.items.every((x) => x.cantidad === 0)} className={botonPrimario}>
                        {processing ? 'Guardando…' : 'Registrar devolución'}
                    </button>
                </div>
            </form>
        </Modal>
    );
}

/** Etapa 22: resolver un producto devuelto que quedó en revisión. */
function ModalResolverItem({ ventaId, item, onClose }: { ventaId: number; item: { id: number; descripcion: string | null }; onClose: () => void }) {
    const { data, setData, put, processing, errors } = useForm({ resultado: 'stock', resolucion: '' });
    const enviar = (e: FormEvent) => {
        e.preventDefault();
        put(route('panel.ventas.devoluciones.resolver', [ventaId, item.id]), { preserveScroll: true, onSuccess: onClose });
    };
    return (
        <Modal abierto titulo={`Resolver: ${item.descripcion ?? 'producto devuelto'}`} onClose={onClose}>
            <form onSubmit={enviar} className="space-y-4 text-sm">
                <div role="radiogroup" aria-label="Resultado" className="grid grid-cols-1 gap-1.5 sm:grid-cols-2">
                    {[
                        ['stock', 'Vuelve al stock'],
                        ['descartado', 'Se descarta (no vuelve al stock)'],
                        ['proveedor', 'Va al proveedor por garantía'],
                    ].map(([v, t]) => (
                        <label
                            key={v}
                            className={`flex cursor-pointer items-center gap-2 rounded-lg border px-3 py-2 ${data.resultado === v ? 'border-brand-500 bg-brand-50 text-brand-800' : 'border-gray-200 text-gray-700'}`}
                        >
                            <input type="radio" checked={data.resultado === v} onChange={() => setData('resultado', v)} />
                            {t}
                        </label>
                    ))}
                </div>
                <Campo label="Qué se revisó" error={errors.resolucion ?? (errors as Record<string, string | undefined>).resultado}>
                    <input value={data.resolucion} onChange={(e) => setData('resolucion', e.target.value)} maxLength={255} className={inputClase} />
                </Campo>
                <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="submit" disabled={processing || data.resolucion.trim().length < 3} className={botonPrimario}>
                        Guardar
                    </button>
                </div>
            </form>
        </Modal>
    );
}

function ModalAnular({ venta, onClose }: { venta: VentaDetalle; onClose: () => void }) {
    const { data, setData, post, processing, errors } = useForm({ motivo: '', vuelve_al_stock: true });
    const enviar = (e: FormEvent) => {
        e.preventDefault();
        post(route('panel.ventas.anular', venta.id), { preserveScroll: true, onSuccess: onClose });
    };
    return (
        <Modal abierto titulo={`Anular venta ${venta.numero}`} onClose={onClose}>
            <form onSubmit={enviar} className="space-y-4">
                <p className="text-sm text-gray-700">
                    La venta queda registrada como anulada (no se borra).{' '}
                    {venta.cliente && 'Se revierten el cargo y los pagos en la cuenta corriente.'}
                </p>
                <Campo label="Motivo" error={errors.motivo}>
                    <input value={data.motivo} onChange={(e) => setData('motivo', e.target.value)} className={inputClase} />
                </Campo>
                <fieldset className="space-y-1 text-sm">
                    <legend className="font-medium text-gray-700">Productos</legend>
                    <label className="flex items-center gap-2">
                        <input type="radio" checked={data.vuelve_al_stock} onChange={() => setData('vuelve_al_stock', true)} />
                        Vuelven al stock
                    </label>
                    <label className="flex items-center gap-2">
                        <input type="radio" checked={!data.vuelve_al_stock} onChange={() => setData('vuelve_al_stock', false)} />
                        Quedan separados para revisión (no vuelven al stock)
                    </label>
                </fieldset>
                <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="submit" disabled={processing} className={botonPeligro}>
                        {processing ? 'Anulando…' : 'Anular venta'}
                    </button>
                </div>
            </form>
        </Modal>
    );
}
