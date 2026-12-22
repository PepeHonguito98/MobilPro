/**
 * Etapa 22 (D): devolución guiada de una venta, en tres pasos y un resumen.
 *
 * 1. Productos, cantidades y motivo.
 * 2. Estado de cada producto: aceptado para stock, pendiente de revisión, revisión técnica o
 *    rechazado (el rechazado no suma importe).
 * 3. Compensación: saldo a favor (solo con cliente), reintegro de dinero o cambio por otros
 *    productos (devolución y venta nueva en una sola operación).
 * Resumen: lo que va a pasar, con importes estimados; el servidor calcula los definitivos.
 *
 * El formulario lleva un token: si se envía dos veces (doble clic, red lenta), se registra una sola.
 */
import { useForm } from '@inertiajs/react';
import { Trash2 } from 'lucide-react';
import { useMemo, useState } from 'react';
import { route } from 'ziggy-js';
import { Campo, Modal, botonPrimario, botonSecundario, inputClase } from '@/components/clientes/ui';
import { ErroresForm } from '@/components/ordenes/comun';
import BuscadorProducto from '@/components/operaciones/BuscadorProducto';
import { soloImporte } from '@/lib/importe';
import { opcionesCuenta } from '@/components/finanzas/LineasPago';
import type { CuentaCobro } from '@/types/finanzas';
import { moneda } from '@/types/clientes';
import { centavos, desdeCentavos, importeDesdeEntrada } from '@/types/operaciones';
import type { ProductoOpcion, VentaDetalle } from '@/types/operaciones';

type Props = {
    venta: VentaDetalle;
    medios: Record<string, string>;
    modalidades: Record<string, string>;
    destinos: Record<string, string>;
    saldoCliente: string | null;
    puedeCambio: boolean;
    /** D1: cuentas para elegir de cuál sale el reintegro (sin ellas, la por defecto del medio). */
    cuentas?: CuentaCobro[];
    onClose: () => void;
};

type ItemCambio = { producto: ProductoOpcion; cantidad: number; precio: string };

const PASOS = ['Productos', 'Estado', 'Compensación', 'Resumen'];

const nuevoToken = () =>
    typeof crypto !== 'undefined' && 'randomUUID' in crypto ? crypto.randomUUID().replace(/-/g, '').slice(0, 32) : `dev${Date.now()}${Math.random().toString(36).slice(2, 12)}`;

export default function AsistenteDevolucion({ venta, medios, modalidades, destinos, saldoCliente, puedeCambio, cuentas = [], onClose }: Props) {
    const conCliente = venta.cliente !== null;
    const primerMedio = Object.keys(medios)[0] ?? 'efectivo';
    const [paso, setPaso] = useState(0);
    const [token] = useState(nuevoToken);
    const [cambio, setCambio] = useState<ItemCambio[]>([]);
    const [pagoCambio, setPagoCambio] = useState({ medio: primerMedio, importe: '' });
    const { data, setData, post, transform, processing, errors } = useForm({
        motivo: '',
        modalidad: conCliente ? 'saldo' : 'reintegro',
        medio: primerMedio,
        cuenta_financiera_id: '',
        excedente: 'saldo',
        medio_excedente: primerMedio,
        cuenta_excedente_id: '',
        items: venta.detalles.filter((d) => d.cantidad > d.cantidad_devuelta).map((d) => ({ detalle_id: d.id, cantidad: 0, destino: 'stock' })),
    });
    const err = errors as Record<string, string | undefined>;
    const elegidos = data.items.filter((i) => i.cantidad > 0);

    // Valor estimado (prorrateado si la venta tuvo descuento), igual que el servidor.
    const factor = centavos(venta.subtotal) > 0 ? centavos(venta.total) / centavos(venta.subtotal) : 1;
    const valorDe = (it: (typeof data.items)[number]) => {
        if (it.destino === 'rechazado') return 0;
        const d = venta.detalles.find((x) => x.id === it.detalle_id);
        return d ? Math.round(it.cantidad * centavos(d.precio_unitario) * factor) : 0;
    };
    const valor = elegidos.reduce((s, it) => s + valorDe(it), 0);

    // Crédito: sin cliente, todo lo devuelto; con cliente, lo que la venta queda pagando de más.
    const t = venta.totales;
    const aFavorVenta = t ? Math.max(0, centavos(t.pagado) + valor - centavos(t.cargado)) : valor;
    const credito = conCliente ? Math.min(valor, aFavorVenta) : valor;
    const totalCambio = cambio.reduce((s, i) => s + centavos(i.producto.precio ?? importeDesdeEntrada(i.precio) ?? '0') * i.cantidad, 0);
    const aplicado = Math.min(credito, totalCambio);
    const diferencia = totalCambio - aplicado;
    const excedente = credito - aplicado;
    const pagoDif = centavos(importeDesdeEntrada(pagoCambio.importe) ?? '0');

    const resumenCompensacion = useMemo(() => {
        if (valor === 0) return 'Todo queda rechazado: no hay importe para compensar.';
        if (data.modalidad === 'saldo') {
            return conCliente && t && centavos(t.pendiente) > 0
                ? `${moneda(desdeCentavos(valor))}: primero cancela lo que la venta debe y el resto queda a favor del cliente.`
                : `${moneda(desdeCentavos(valor))} quedan a favor del cliente para usar en compras futuras.`;
        }
        if (data.modalidad === 'reintegro') {
            return conCliente
                ? `Se reintegran hasta ${moneda(desdeCentavos(Math.min(valor, aFavorVenta)))} por ${medios[data.medio] ?? data.medio}; si la venta debía algo, esa parte cancela la deuda.`
                : `Se reintegran ${moneda(desdeCentavos(valor))} por ${medios[data.medio] ?? data.medio}. Queda en la caja.`;
        }
        const partes = [`El crédito de ${moneda(desdeCentavos(credito))} paga ${moneda(desdeCentavos(aplicado))} de la venta nueva (${moneda(desdeCentavos(totalCambio))}).`];
        if (diferencia > 0) partes.push(`Diferencia a cobrar: ${moneda(desdeCentavos(diferencia))}.`);
        if (excedente > 0) {
            partes.push(
                !conCliente || data.excedente === 'reintegro'
                    ? `Se reintegran ${moneda(desdeCentavos(excedente))} por ${medios[data.medio_excedente] ?? data.medio_excedente}.`
                    : `${moneda(desdeCentavos(excedente))} quedan a favor del cliente.`,
            );
        }
        return partes.join(' ');
    }, [valor, data.modalidad, data.medio, data.excedente, data.medio_excedente, conCliente, t, aFavorVenta, credito, aplicado, totalCambio, diferencia, excedente, medios]);

    const cambiarItem = (i: number, campo: 'cantidad' | 'destino', v: string | number) =>
        setData(
            'items',
            data.items.map((x, j) => (j === i ? { ...x, [campo]: v } : x)),
        );

    const agregarCambio = (p: ProductoOpcion) =>
        setCambio((actual) =>
            actual.some((i) => i.producto.clave === p.clave)
                ? actual.map((i) => (i.producto.clave === p.clave ? { ...i, cantidad: Math.min(i.cantidad + 1, p.stock ?? 1) } : i))
                : [...actual, { producto: p, cantidad: 1, precio: '' }],
        );

    const puedeSeguir = [
        elegidos.length > 0 && data.motivo.trim().length >= 3,
        true,
        data.modalidad !== 'cambio' || (cambio.length > 0 && (conCliente || pagoDif === diferencia)),
        true,
    ][paso];

    const enviar = () => {
        transform((d) => ({
            token,
            motivo: d.motivo,
            modalidad: d.modalidad,
            medio: d.modalidad === 'reintegro' ? d.medio : null,
            cuenta_financiera_id: d.modalidad === 'reintegro' ? d.cuenta_financiera_id || null : null,
            items: d.items.filter((i) => i.cantidad > 0),
            cambio:
                d.modalidad === 'cambio'
                    ? {
                          lineas: cambio.map((i) => ({ tipo: i.producto.tipo, id: i.producto.id, cantidad: i.cantidad, precio: i.producto.precio === null ? i.precio : null })),
                          pagos: pagoDif > 0 ? [{ medio: pagoCambio.medio, importe: pagoCambio.importe }] : [],
                          excedente: conCliente ? d.excedente : 'reintegro',
                          medio_excedente: d.medio_excedente,
                          cuenta_excedente_id: d.cuenta_excedente_id || null,
                      }
                    : null,
        }));
        post(route('panel.ventas.devoluciones', venta.id), { preserveScroll: true, onSuccess: onClose });
    };

    return (
        <Modal abierto titulo="Devolución" onClose={onClose}>
            <ol className="mb-4 flex gap-1 text-xs" aria-label="Pasos">
                {PASOS.map((p, i) => (
                    <li
                        key={p}
                        aria-current={i === paso ? 'step' : undefined}
                        className={`flex-1 rounded-full px-2 py-1 text-center font-medium ${i === paso ? 'bg-brand-500 text-white' : i < paso ? 'bg-brand-50 text-brand-700' : 'bg-gray-100 text-gray-500'}`}
                    >
                        {i + 1}. {p}
                    </li>
                ))}
            </ol>

            {paso === 0 && (
                <div className="space-y-3">
                    <ul className="space-y-2">
                        {data.items.map((it, i) => {
                            const d = venta.detalles.find((x) => x.id === it.detalle_id)!;
                            const max = d.cantidad - d.cantidad_devuelta;
                            return (
                                <li key={it.detalle_id} className="flex items-center justify-between gap-3 rounded-lg border border-gray-200 p-3 text-sm">
                                    <span className="min-w-0">
                                        <span className="block font-medium text-gray-800">{d.descripcion}</span>
                                        <span className="text-xs text-gray-500">
                                            {moneda(d.precio_unitario)} c/u · se pueden devolver hasta {max}
                                        </span>
                                    </span>
                                    <input
                                        type="number"
                                        min={0}
                                        max={max}
                                        value={it.cantidad}
                                        onChange={(e) => cambiarItem(i, 'cantidad', Math.max(0, Math.min(Number(e.target.value) || 0, max)))}
                                        aria-label={`Cantidad de ${d.descripcion}`}
                                        className={`${inputClase} w-20`}
                                    />
                                </li>
                            );
                        })}
                    </ul>
                    <Campo label="Motivo" error={err.motivo}>
                        <input value={data.motivo} onChange={(e) => setData('motivo', e.target.value)} maxLength={255} className={inputClase} />
                    </Campo>
                </div>
            )}

            {paso === 1 && (
                <ul className="space-y-2">
                    {data.items.map((it, i) =>
                        it.cantidad === 0 ? null : (
                            <li key={it.detalle_id} className="rounded-lg border border-gray-200 p-3 text-sm">
                                <p className="mb-2 font-medium text-gray-800">
                                    {it.cantidad} × {venta.detalles.find((x) => x.id === it.detalle_id)?.descripcion}
                                </p>
                                <div role="radiogroup" aria-label="Estado del producto" className="grid grid-cols-1 gap-1.5 sm:grid-cols-2">
                                    {Object.entries(destinos).map(([v, texto]) => (
                                        <label
                                            key={v}
                                            className={`flex cursor-pointer items-center gap-2 rounded-lg border px-3 py-2 text-xs ${it.destino === v ? 'border-brand-500 bg-brand-50 text-brand-800' : 'border-gray-200 text-gray-700'}`}
                                        >
                                            <input type="radio" name={`destino-${it.detalle_id}`} checked={it.destino === v} onChange={() => cambiarItem(i, 'destino', v)} />
                                            {texto}
                                        </label>
                                    ))}
                                </div>
                                {err[`items.${i}.cantidad`] && <p className="mt-1 text-xs text-red-500">{err[`items.${i}.cantidad`]}</p>}
                            </li>
                        ),
                    )}
                    <p className="text-xs text-gray-500">Solo lo aceptado vuelve al stock. Lo que queda en revisión se resuelve después desde esta venta.</p>
                </ul>
            )}

            {paso === 2 && (
                <div className="space-y-3 text-sm">
                    <p className="text-gray-700">
                        Valor a compensar: <span className="font-semibold text-gray-900">{moneda(desdeCentavos(valor))}</span>
                        {conCliente && saldoCliente !== null && <span className="text-xs text-gray-500"> · saldo a favor actual {moneda(saldoCliente)}</span>}
                    </p>
                    <div role="radiogroup" aria-label="Compensación" className="grid grid-cols-1 gap-1.5 sm:grid-cols-3">
                        {Object.entries(modalidades)
                            .filter(([v]) => (v !== 'saldo' || conCliente) && (v !== 'cambio' || puedeCambio))
                            .map(([v, texto]) => (
                                <label
                                    key={v}
                                    className={`flex cursor-pointer items-center gap-2 rounded-lg border px-3 py-2 ${data.modalidad === v ? 'border-brand-500 bg-brand-50 text-brand-800' : 'border-gray-200 text-gray-700'}`}
                                >
                                    <input type="radio" name="modalidad" checked={data.modalidad === v} onChange={() => setData('modalidad', v)} />
                                    {texto}
                                </label>
                            ))}
                    </div>
                    {!conCliente && <p className="text-xs text-gray-500">Venta sin cliente: no hay cuenta donde dejar saldo a favor.</p>}

                    {data.modalidad === 'reintegro' && (
                        <SelectMedio
                            etiqueta="Se reintegra por"
                            valor={data.medio}
                            medios={medios}
                            onChange={(v) => setData((d) => ({ ...d, medio: v, cuenta_financiera_id: '' }))}
                            error={err.medio}
                            cuentas={cuentas}
                            cuenta={data.cuenta_financiera_id}
                            onCuenta={(v) => setData('cuenta_financiera_id', v)}
                            errorCuenta={err.cuenta_financiera_id}
                        />
                    )}

                    {data.modalidad === 'cambio' && (
                        <div className="space-y-3 rounded-lg border border-gray-200 p-3">
                            <p className="text-xs font-medium text-gray-600">Productos que se lleva</p>
                            <BuscadorProducto onElegir={agregarCambio} />
                            {cambio.length > 0 && (
                                <ul className="divide-y divide-gray-100">
                                    {cambio.map((i, n) => (
                                        <li key={i.producto.clave} className="flex items-center justify-between gap-2 py-2">
                                            <span className="min-w-0">
                                                <span className="block text-gray-800">{i.producto.nombre}</span>
                                                <span className="text-xs text-gray-500">{i.producto.precio ? moneda(i.producto.precio) : 'Precio a definir'}</span>
                                            </span>
                                            <span className="flex items-center gap-2">
                                                {i.producto.precio === null && (
                                                    <input
                                                        value={i.precio}
                                                        onChange={(e) => setCambio(cambio.map((x, j) => (j === n ? { ...x, precio: soloImporte(e.target.value) } : x)))}
                                                        inputMode="decimal"
                                                        placeholder="Precio"
                                                        aria-label="Precio"
                                                        className={`${inputClase} w-24`}
                                                    />
                                                )}
                                                <input
                                                    type="number"
                                                    min={1}
                                                    max={i.producto.stock ?? 1}
                                                    value={i.cantidad}
                                                    onChange={(e) =>
                                                        setCambio(cambio.map((x, j) => (j === n ? { ...x, cantidad: Math.max(1, Math.min(Number(e.target.value) || 1, i.producto.stock ?? 1)) } : x)))
                                                    }
                                                    aria-label={`Cantidad de ${i.producto.nombre}`}
                                                    className={`${inputClase} w-16`}
                                                />
                                                <button type="button" onClick={() => setCambio(cambio.filter((_, j) => j !== n))} aria-label={`Quitar ${i.producto.nombre}`} className="text-gray-400 hover:text-red-600">
                                                    <Trash2 className="size-4" aria-hidden />
                                                </button>
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            )}
                            {cambio.length > 0 && (
                                <dl className="grid grid-cols-3 gap-2 rounded-lg bg-gray-50 p-2 text-xs">
                                    <div>
                                        <dt className="text-gray-500">Venta nueva</dt>
                                        <dd className="font-semibold text-gray-800">{moneda(desdeCentavos(totalCambio))}</dd>
                                    </div>
                                    <div>
                                        <dt className="text-gray-500">Crédito aplicado</dt>
                                        <dd className="font-semibold text-gray-800">{moneda(desdeCentavos(aplicado))}</dd>
                                    </div>
                                    <div>
                                        <dt className="text-gray-500">{diferencia > 0 ? 'Diferencia a cobrar' : 'Excedente'}</dt>
                                        <dd className="font-semibold text-gray-800">{moneda(desdeCentavos(diferencia > 0 ? diferencia : excedente))}</dd>
                                    </div>
                                </dl>
                            )}
                            {diferencia > 0 && (
                                <div className="grid grid-cols-2 gap-2">
                                    <Campo label={conCliente ? 'Cobra ahora (opcional)' : 'Cobra la diferencia'}>
                                        <input
                                            value={pagoCambio.importe}
                                            onChange={(e) => setPagoCambio({ ...pagoCambio, importe: soloImporte(e.target.value) })}
                                            inputMode="decimal"
                                            placeholder={desdeCentavos(diferencia).replace('.', ',')}
                                            className={inputClase}
                                        />
                                    </Campo>
                                    <SelectMedio etiqueta="Medio" valor={pagoCambio.medio} medios={medios} onChange={(v) => setPagoCambio({ ...pagoCambio, medio: v })} />
                                    {!conCliente && pagoDif !== diferencia && (
                                        <p className="col-span-2 text-xs text-amber-700">Sin cliente se cobra la diferencia completa: {moneda(desdeCentavos(diferencia))}.</p>
                                    )}
                                </div>
                            )}
                            {excedente > 0 && cambio.length > 0 && (
                                <div className="space-y-2">
                                    {conCliente && (
                                        <div role="radiogroup" aria-label="Excedente" className="flex flex-wrap gap-3 text-xs">
                                            <label className="flex items-center gap-1.5">
                                                <input type="radio" checked={data.excedente === 'saldo'} onChange={() => setData('excedente', 'saldo')} />
                                                Queda a favor del cliente
                                            </label>
                                            <label className="flex items-center gap-1.5">
                                                <input type="radio" checked={data.excedente === 'reintegro'} onChange={() => setData('excedente', 'reintegro')} />
                                                Se reintegra
                                            </label>
                                        </div>
                                    )}
                                    {(!conCliente || data.excedente === 'reintegro') && (
                                        <SelectMedio
                                            etiqueta="El excedente se reintegra por"
                                            valor={data.medio_excedente}
                                            medios={medios}
                                            onChange={(v) => setData((d) => ({ ...d, medio_excedente: v, cuenta_excedente_id: '' }))}
                                            error={err.medio_excedente}
                                            cuentas={cuentas}
                                            cuenta={data.cuenta_excedente_id}
                                            onCuenta={(v) => setData('cuenta_excedente_id', v)}
                                            errorCuenta={err['cambio.cuenta_excedente_id']}
                                        />
                                    )}
                                </div>
                            )}
                        </div>
                    )}
                </div>
            )}

            {paso === 3 && (
                <div className="space-y-3 text-sm">
                    <ul className="divide-y divide-gray-100 rounded-lg border border-gray-200">
                        {elegidos.map((it) => (
                            <li key={it.detalle_id} className="flex justify-between gap-2 px-3 py-2">
                                <span>
                                    {it.cantidad} × {venta.detalles.find((x) => x.id === it.detalle_id)?.descripcion}
                                    <span className="block text-xs text-gray-500">{destinos[it.destino]}</span>
                                </span>
                                <span className="font-medium text-gray-800">{moneda(desdeCentavos(valorDe(it)))}</span>
                            </li>
                        ))}
                    </ul>
                    <p className="text-gray-700">
                        <span className="font-medium">Motivo:</span> {data.motivo}
                    </p>
                    <p className="rounded-lg bg-brand-50 px-3 py-2 text-brand-800">
                        <span className="font-medium">{modalidades[data.modalidad]}.</span> {resumenCompensacion}
                    </p>
                    <p className="text-xs text-gray-500">Los importes son estimados: el sistema los calcula al registrar, con la cuenta del cliente bloqueada.</p>
                    <ErroresForm errores={err} />
                </div>
            )}

            <div className="mt-4 flex flex-col-reverse gap-2 sm:flex-row sm:justify-between">
                <button type="button" onClick={paso === 0 ? onClose : () => setPaso(paso - 1)} className={botonSecundario}>
                    {paso === 0 ? 'Cancelar' : 'Atrás'}
                </button>
                {paso < 3 ? (
                    <button type="button" disabled={!puedeSeguir} onClick={() => setPaso(paso + 1)} className={botonPrimario}>
                        Siguiente
                    </button>
                ) : (
                    <button type="button" disabled={processing} onClick={enviar} className={botonPrimario}>
                        {processing ? 'Registrando…' : data.modalidad === 'cambio' ? 'Registrar cambio' : 'Registrar devolución'}
                    </button>
                )}
            </div>
        </Modal>
    );
}

function SelectMedio({
    etiqueta,
    valor,
    medios,
    onChange,
    error,
    cuentas,
    cuenta = '',
    onCuenta,
    errorCuenta,
}: {
    etiqueta: string;
    valor: string;
    medios: Record<string, string>;
    onChange: (v: string) => void;
    error?: string;
    /** D1: con cuentas del medio, se elige también de cuál sale el dinero. */
    cuentas?: CuentaCobro[];
    cuenta?: string;
    onCuenta?: (v: string) => void;
    errorCuenta?: string;
}) {
    const delMedio = onCuenta ? opcionesCuenta(cuentas, valor) : [];
    return (
        <div className="grid gap-3 sm:grid-cols-2">
            <Campo label={etiqueta} error={error}>
                <select value={valor} onChange={(e) => onChange(e.target.value)} className={inputClase}>
                    {Object.entries(medios).map(([v, t]) => (
                        <option key={v} value={v}>
                            {t}
                        </option>
                    ))}
                </select>
            </Campo>
            {delMedio.length > 0 && onCuenta && (
                <Campo label="Sale de la cuenta" error={errorCuenta}>
                    <select value={cuenta} onChange={(e) => onCuenta(e.target.value)} className={inputClase}>
                        {delMedio.map((o) => (
                            <option key={o.valor} value={o.valor}>
                                {o.texto}
                            </option>
                        ))}
                    </select>
                </Campo>
            )}
        </div>
    );
}
