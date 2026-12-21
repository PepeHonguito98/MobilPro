/**
 * Cuenta de un proveedor (/panel/finanzas/proveedores/{id}) — etapa 19D.
 *
 * Movimientos (compras con vencimiento y líneas de costo, pagos con medio, devoluciones y
 * notas de crédito), deuda y vencido calculados. Un error se corrige revirtiendo el
 * movimiento (si era un pago, el dinero vuelve a la caja).
 */
import { Link, router, useForm } from '@inertiajs/react';
import { ArrowLeft, Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { AvisoExito, botonPrimario, botonSecundario, Campo, inputClase, Modal } from '@/components/clientes/ui';
import { AvisoGestion, ModalMotivo, Opciones, Paginacion, PestanasFinanzas } from '@/components/finanzas/Comun';
import DesgloseImpuesto, { eleccionIncompleta } from '@/components/finanzas/DesgloseImpuesto';
import type { AlicuotaOpcion, ModoImporte } from '@/components/finanzas/DesgloseImpuesto';
import { Cifra } from '@/components/graficos/Graficos';
import BuscadorProducto from '@/components/operaciones/BuscadorProducto';
import AdminLayout from '@/layouts/AdminLayout';
import { usePuede } from '@/lib/permisos';
import { moneda } from '@/types/clientes';
import type { CompraPendiente, MovimientoProveedor, Opcion, SaldoProveedor } from '@/types/finanzas';
import type { Paginado } from '@/types/inventario';
import { centavos, importeDesdeEntrada } from '@/types/operaciones';
import { soloImporte } from '@/lib/importe';

type Props = {
    proveedor: SaldoProveedor & { id: number; nombre: string };
    movimientos: Paginado<MovimientoProveedor>;
    opciones: { tipos: Opcion[]; comprobantes: Opcion[]; medios: Opcion[]; tipos_item: Opcion[] };
    ahora: string;
    /** Etapa 3A: alícuotas activas (vacío = sin la función). */
    alicuotas?: AlicuotaOpcion[];
    /** Caja, etapa C: compras con saldo y si la base tiene las imputaciones. */
    compras_pendientes?: CompraPendiente[];
    imputa?: boolean;
};

const ESTADO_COMPRA = {
    pendiente: ['Impaga', 'bg-red-50 text-red-700'],
    parcial: ['Pago parcial', 'bg-amber-50 text-amber-800'],
    pagada: ['Pagada', 'bg-emerald-50 text-emerald-700'],
} as const;

export default function ProveedorCuenta({ proveedor, movimientos, opciones, ahora, alicuotas = [], compras_pendientes = [], imputa = false }: Props) {
    const puede = usePuede();
    const [alta, setAlta] = useState<string | null>(null);
    const [revertir, setRevertir] = useState<MovimientoProveedor | null>(null);

    return (
        <AdminLayout title={`Cuenta de ${proveedor.nombre}`}>
            <PestanasFinanzas />
            <Link href={route('panel.finanzas.proveedores')} className="mb-3 inline-flex items-center gap-1 text-sm text-brand-600 hover:underline">
                <ArrowLeft className="size-4" aria-hidden /> Todos los proveedores
            </Link>
            {puede('proveedores.ver') && (
                <Link href={route('panel.proveedores.show', proveedor.id)} className="mb-3 ml-4 inline-flex items-center gap-1 text-sm text-brand-600 hover:underline">
                    Ficha de {proveedor.nombre} (contactos y dirección)
                </Link>
            )}
            <AvisoGestion />
            <AvisoExito />
            <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
                <Cifra
                    titulo={Number(proveedor.deuda) < 0 ? 'Saldo a favor' : 'Deuda'}
                    valor={moneda(Math.abs(Number(proveedor.deuda)).toFixed(2))}
                />
                <Cifra titulo="Vencido" valor={moneda(proveedor.vencido)} tono={Number(proveedor.vencido) > 0 ? 'mal' : undefined} />
                <Cifra titulo="Compras" valor={moneda(proveedor.compras)} />
                <Cifra titulo="Pagos y créditos" valor={moneda(proveedor.pagos)} />
            </div>

            <div className="rounded-2xl border border-gray-200 bg-white">
                <div className="flex flex-wrap items-center justify-between gap-2 border-b border-gray-200 px-4 py-3">
                    <h2 className="text-sm font-semibold text-gray-800">Movimientos</h2>
                    {puede('finanzas.registrar') && (
                        <div className="flex flex-wrap gap-2">
                            <button type="button" className={botonPrimario} onClick={() => setAlta('compra')}>
                                <Plus className="size-4" aria-hidden /> Compra o factura
                            </button>
                            <button type="button" className={botonSecundario} onClick={() => setAlta('pago')}>
                                Pago
                            </button>
                            <button type="button" className={botonSecundario} onClick={() => setAlta('nota_credito')}>
                                Devolución o crédito
                            </button>
                        </div>
                    )}
                </div>
                {movimientos.data.length === 0 ? (
                    <p className="p-6 text-center text-sm text-gray-500">Sin movimientos todavía.</p>
                ) : (
                    <ul className="divide-y divide-gray-100">
                        {movimientos.data.map((m) => (
                            <li key={m.id} className={`px-4 py-3 ${m.revertido ? 'opacity-70' : ''}`}>
                                <div className="flex flex-col gap-1 sm:flex-row sm:items-start sm:justify-between">
                                    <div className="min-w-0">
                                        <p className="text-sm font-medium text-gray-800">
                                            {m.tipo_texto}
                                            {m.revertido && (
                                                <span className="ml-2 rounded bg-gray-100 px-1.5 py-0.5 text-[11px] text-gray-600">Revertido</span>
                                            )}
                                            {m.compra && (
                                                <span className={`ml-2 rounded px-1.5 py-0.5 text-[11px] font-medium ${ESTADO_COMPRA[m.compra.estado][1]}`}>
                                                    {ESTADO_COMPRA[m.compra.estado][0]}
                                                    {m.compra.estado === 'parcial' && ` · faltan ${moneda(m.compra.pendiente)}`}
                                                </span>
                                            )}
                                            {m.stock_ingresado && (
                                                <span className="ml-2 rounded bg-sky-50 px-1.5 py-0.5 text-[11px] font-medium text-sky-800">Ingresó al stock</span>
                                            )}
                                            {m.vencido && !m.revertido && m.compra?.estado !== 'pagada' && (
                                                <span className="ml-2 rounded bg-red-50 px-1.5 py-0.5 text-[11px] font-medium text-red-700">
                                                    Vencida
                                                </span>
                                            )}
                                        </p>
                                        <p className="text-xs text-gray-500">
                                            {m.fecha}
                                            {m.comprobante && ` · ${m.comprobante}`}
                                            {m.vencimiento && ` · Vence ${m.vencimiento}`}
                                            {m.medio && ` · ${m.medio}`}
                                            {m.usuario && ` · ${m.usuario}`}
                                        </p>
                                        <p className="text-xs text-gray-700">{m.descripcion}</p>
                                        {(m.vinculos ?? []).length > 0 && (
                                            <p className="mt-1 text-xs text-gray-600">
                                                {m.tipo === 'compra' ? 'Cancelada con: ' : 'Aplicado a: '}
                                                {(m.vinculos ?? []).map((v) => `${v.tipo.toLowerCase()} del ${v.fecha} (${moneda(v.importe)})`).join(' · ')}
                                            </p>
                                        )}
                                        {m.sin_aplicar && Number(m.sin_aplicar) > 0 && (
                                            <p className="mt-1 text-xs text-amber-800">A cuenta, sin aplicar a compras: {moneda(m.sin_aplicar)}</p>
                                        )}
                                        {m.lineas.length > 0 && (
                                            <ul className="mt-1 text-xs text-gray-600">
                                                {m.lineas.map((l, i) => (
                                                    <li key={i}>
                                                        {l.cantidad} × {l.descripcion || `${l.tipo} #${l.id}`} a {moneda(l.costo_unitario)}
                                                    </li>
                                                ))}
                                            </ul>
                                        )}
                                    </div>
                                    <div className="flex shrink-0 items-center gap-3">
                                        <span className={`text-sm font-semibold tabular-nums ${m.efecto > 0 ? 'text-gray-800' : 'text-emerald-700'}`}>
                                            {m.efecto > 0 ? '+' : '−'}
                                            {moneda(m.importe)}
                                        </span>
                                        {m.revertible && puede('finanzas.anular') && (
                                            <button
                                                type="button"
                                                onClick={() => setRevertir(m)}
                                                className="text-xs font-medium text-red-700 hover:underline"
                                            >
                                                Revertir
                                            </button>
                                        )}
                                    </div>
                                </div>
                            </li>
                        ))}
                    </ul>
                )}
                <Paginacion
                    datos={movimientos}
                    onPagina={(page) => router.get(route('panel.finanzas.proveedores.show', proveedor.id), { page }, { preserveScroll: true })}
                />
            </div>
            <p className="mt-2 text-xs text-gray-500">«+» aumenta la deuda con el proveedor; «−» la reduce.</p>

            {alta && (
                <ModalMovimiento
                    proveedorId={proveedor.id}
                    tipoInicial={alta}
                    opciones={opciones}
                    ahora={ahora}
                    alicuotas={alicuotas}
                    pendientes={imputa ? compras_pendientes : null}
                    onClose={() => setAlta(null)}
                />
            )}
            {revertir && (
                <ModalMotivo
                    abierto
                    titulo="Revertir movimiento"
                    url={route('panel.finanzas.proveedores.revertir', revertir.id)}
                    boton="Revertir"
                    onClose={() => setRevertir(null)}
                    texto={
                        <p>
                            {revertir.tipo_texto} por {moneda(revertir.importe)}. Se registra un movimiento inverso
                            {revertir.tipo === 'pago' ? ' y el dinero vuelve a la caja' : ''}. Los costos que haya cargado una compra quedan en el
                            historial.
                            {revertir.stock_ingresado && ' Lo que la compra ingresó al stock se descuenta (si ya se usó, no se puede revertir).'}
                            {revertir.tipo === 'compra' && (revertir.vinculos ?? []).length > 0 && ' Los pagos aplicados a esta compra quedan a cuenta del proveedor.'}
                        </p>
                    }
                />
            )}
        </AdminLayout>
    );
}

type Linea = { tipo: string; id: number; descripcion: string; cantidad: number; costo_unitario: string };

function ModalMovimiento({
    proveedorId,
    tipoInicial,
    opciones,
    ahora,
    alicuotas,
    pendientes,
    onClose,
}: {
    alicuotas: AlicuotaOpcion[];
    pendientes: CompraPendiente[] | null;
    proveedorId: number;
    tipoInicial: string;
    opciones: Props['opciones'];
    ahora: string;
    onClose: () => void;
}) {
    const form = useForm<{
        tipo: string;
        fecha: string;
        vencimiento: string;
        comprobante_tipo: string;
        comprobante_numero: string;
        descripcion: string;
        importe: string;
        medio: string;
        lineas: Linea[];
        alicuota_id: string;
        importe_modo: ModoImporte;
        ingresar_stock: boolean;
        pagar_ahora: string;
        imputaciones: { compra_id: number; importe: string }[];
    }>({
        tipo: tipoInicial,
        fecha: ahora,
        vencimiento: '',
        comprobante_tipo: tipoInicial === 'compra' ? 'factura' : '',
        comprobante_numero: '',
        descripcion: '',
        importe: '',
        medio: opciones.medios[0]?.valor ?? '',
        lineas: [],
        alicuota_id: '',
        importe_modo: '',
        ingresar_stock: true,
        pagar_ahora: '',
        imputaciones: [],
    });
    const [elegir, setElegir] = useState(false);
    const imputado = form.data.imputaciones.reduce((a, l) => a + Number(l.importe.replace(',', '.') || 0), 0);
    const importeDe = (id: number) => form.data.imputaciones.find((l) => l.compra_id === id)?.importe ?? '';
    const cambiarImputacion = (id: number, importe: string) =>
        form.setData('imputaciones', [...form.data.imputaciones.filter((l) => l.compra_id !== id), ...(importe === '' ? [] : [{ compra_id: id, importe }])]);
    // El desglose se carga solo en las compras.
    // Etapa C: el stock y el pago al contado son de la compra; las imputaciones, de lo que reduce la deuda.
    form.transform((d) =>
        d.tipo === 'compra'
            ? { ...d, ingresar_stock: d.ingresar_stock && d.lineas.length > 0, imputaciones: [] }
            : { ...d, alicuota_id: '', importe_modo: '' as ModoImporte, ingresar_stock: false, pagar_ahora: '', imputaciones: elegir ? d.imputaciones : [] },
    );
    const tipos = tipoInicial === 'compra' ? opciones.tipos.filter((t) => t.valor === 'compra') : opciones.tipos.filter((t) => t.valor !== 'compra');
    const totalLineas = form.data.lineas.reduce((a, l) => a + l.cantidad * Number(l.costo_unitario.replace(',', '.') || 0), 0);
    const enviar = () => form.post(route('panel.finanzas.proveedores.store', proveedorId), { preserveScroll: true, onSuccess: onClose });
    const cambiarLinea = (i: number, c: Partial<Linea>) =>
        form.setData(
            'lineas',
            form.data.lineas.map((l, j) => (j === i ? { ...l, ...c } : l)),
        );

    return (
        <Modal abierto titulo={tipoInicial === 'compra' ? 'Compra o factura' : 'Pago, devolución o crédito'} onClose={onClose}>
            <div className="space-y-3">
                <div className="grid gap-3 sm:grid-cols-2">
                    <Campo label="Tipo" error={form.errors.tipo}>
                        <select value={form.data.tipo} onChange={(e) => form.setData('tipo', e.target.value)} className={inputClase}>
                            <Opciones opciones={tipos} />
                        </select>
                    </Campo>
                    <Campo label="Importe total" error={form.errors.importe}>
                        <input
                            inputMode="decimal"
                            value={form.data.importe}
                            onChange={(e) => form.setData('importe', soloImporte(e.target.value))}
                            className={inputClase}
                            placeholder="0,00"
                        />
                    </Campo>
                    {form.data.tipo === 'compra' && (
                        <div className="sm:col-span-2">
                            <DesgloseImpuesto
                                alicuotas={alicuotas}
                                valor={{ alicuota_id: form.data.alicuota_id, importe_modo: form.data.importe_modo }}
                                onChange={(v) => form.setData((d) => ({ ...d, ...v }))}
                                base={centavos(importeDesdeEntrada(form.data.importe) ?? '0')}
                                errores={{ alicuota_id: form.errors.alicuota_id, importe_modo: form.errors.importe_modo }}
                                nombreImporte="el importe de la compra"
                            />
                        </div>
                    )}
                    <Campo label="Fecha" error={form.errors.fecha}>
                        <input
                            type="datetime-local"
                            value={form.data.fecha}
                            max={ahora}
                            onChange={(e) => form.setData('fecha', e.target.value)}
                            className={inputClase}
                        />
                    </Campo>
                    {form.data.tipo === 'compra' && (
                        <Campo label="Vencimiento (opcional)" error={form.errors.vencimiento}>
                            <input
                                type="date"
                                value={form.data.vencimiento}
                                onChange={(e) => form.setData('vencimiento', e.target.value)}
                                className={inputClase}
                            />
                        </Campo>
                    )}
                    {form.data.tipo === 'pago' && (
                        <Campo label="Pagado con" error={form.errors.medio}>
                            <select value={form.data.medio} onChange={(e) => form.setData('medio', e.target.value)} className={inputClase}>
                                <Opciones opciones={opciones.medios} />
                            </select>
                        </Campo>
                    )}
                    <Campo label="Comprobante" error={form.errors.comprobante_tipo}>
                        <select
                            value={form.data.comprobante_tipo}
                            onChange={(e) => form.setData('comprobante_tipo', e.target.value)}
                            className={inputClase}
                        >
                            <Opciones opciones={opciones.comprobantes} vacia="Sin comprobante" />
                        </select>
                    </Campo>
                    <Campo label="N.º de comprobante" error={form.errors.comprobante_numero}>
                        <input
                            value={form.data.comprobante_numero}
                            onChange={(e) => form.setData('comprobante_numero', e.target.value)}
                            className={inputClase}
                            maxLength={60}
                        />
                    </Campo>
                </div>
                <Campo label="Descripción (opcional)" error={form.errors.descripcion}>
                    <input
                        value={form.data.descripcion}
                        onChange={(e) => form.setData('descripcion', e.target.value)}
                        className={inputClase}
                        maxLength={255}
                    />
                </Campo>

                {form.data.tipo === 'compra' && (
                    <fieldset className="rounded-lg border border-gray-200 p-3">
                        <legend className="px-1 text-sm font-medium text-gray-700">Ítems comprados (opcional)</legend>
                        <p className="mb-2 text-xs text-gray-600">Cada ítem registra su costo unitario. No cambia el precio de venta.</p>
                        <label className="mb-2 flex items-center gap-2 text-sm text-gray-700">
                            <input
                                type="checkbox"
                                checked={form.data.ingresar_stock}
                                onChange={(e) => form.setData('ingresar_stock', e.target.checked)}
                                className="rounded border-gray-300"
                            />
                            Ingresar los ítems al stock (desmarcalo si ya los cargaste en Inventario)
                        </label>
                        {(form.errors as Record<string, string>).lineas && <p className="mb-2 text-xs text-red-600">{(form.errors as Record<string, string>).lineas}</p>}
                        <BuscadorProducto
                            permitirSinStock
                            placeholder="Agregar módulo o equipo…"
                            onElegir={(p) =>
                                form.setData('lineas', [
                                    ...form.data.lineas,
                                    { tipo: p.tipo, id: p.id, descripcion: p.nombre, cantidad: 1, costo_unitario: '' },
                                ])
                            }
                        />
                        {form.data.lineas.length > 0 && (
                            <ul className="mt-2 space-y-2">
                                {form.data.lineas.map((l, i) => (
                                    <li key={`${l.tipo}-${l.id}-${i}`} className="flex flex-wrap items-end gap-2 text-sm">
                                        <span className="min-w-0 flex-1 basis-full truncate font-medium text-gray-800 sm:basis-auto">
                                            {l.descripcion}
                                        </span>
                                        <input
                                            type="number"
                                            min={1}
                                            value={l.cantidad}
                                            onChange={(e) => cambiarLinea(i, { cantidad: Math.max(1, Number(e.target.value) || 1) })}
                                            className={`${inputClase} h-9 w-20`}
                                            aria-label="Cantidad"
                                        />
                                        <input
                                            inputMode="decimal"
                                            value={l.costo_unitario}
                                            onChange={(e) => cambiarLinea(i, { costo_unitario: soloImporte(e.target.value) })}
                                            className={`${inputClase} h-9 w-28`}
                                            placeholder="Costo unit."
                                            aria-label="Costo unitario"
                                        />
                                        <button
                                            type="button"
                                            onClick={() =>
                                                form.setData(
                                                    'lineas',
                                                    form.data.lineas.filter((_, j) => j !== i),
                                                )
                                            }
                                            className="flex size-9 items-center justify-center rounded-lg text-gray-500 hover:bg-gray-100"
                                            aria-label="Quitar ítem"
                                        >
                                            <Trash2 className="size-4" aria-hidden />
                                        </button>
                                        {form.errors[`lineas.${i}.costo_unitario` as keyof typeof form.errors] && (
                                            <span className="w-full text-xs text-red-600">
                                                {form.errors[`lineas.${i}.costo_unitario` as keyof typeof form.errors]}
                                            </span>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        )}
                        {totalLineas > 0 && (
                            <p className="mt-2 text-xs text-gray-600">
                                Suma de los ítems: <strong className="tabular-nums">{moneda(totalLineas.toFixed(2))}</strong>
                                {form.data.importe === '' && (
                                    <button
                                        type="button"
                                        className="ml-2 text-brand-600 hover:underline"
                                        onClick={() => form.setData('importe', totalLineas.toFixed(2))}
                                    >
                                        Usar como importe
                                    </button>
                                )}
                            </p>
                        )}
                    </fieldset>
                )}

                {form.data.tipo === 'compra' && (
                    <Campo label="¿Se pagó en el momento?" error={(form.errors as Record<string, string>).pagar_ahora}>
                        <select value={form.data.pagar_ahora} onChange={(e) => form.setData('pagar_ahora', e.target.value)} className={inputClase}>
                            <Opciones opciones={opciones.medios} vacia="No: queda a pagar (cuenta corriente)" />
                        </select>
                    </Campo>
                )}

                {form.data.tipo !== 'compra' && pendientes !== null && (
                    <fieldset className="rounded-lg border border-gray-200 p-3">
                        <legend className="px-1 text-sm font-medium text-gray-700">Compras que cancela</legend>
                        {pendientes.length === 0 ? (
                            <p className="text-xs text-gray-600">No hay compras pendientes: el importe queda a cuenta del proveedor.</p>
                        ) : (
                            <>
                                <div className="flex flex-wrap gap-4 text-sm text-gray-700">
                                    <label className="inline-flex items-center gap-2">
                                        <input type="radio" checked={!elegir} onChange={() => setElegir(false)} /> Las más antiguas primero
                                    </label>
                                    <label className="inline-flex items-center gap-2">
                                        <input type="radio" checked={elegir} onChange={() => setElegir(true)} /> Elegir compras
                                    </label>
                                </div>
                                {elegir && (
                                    <ul className="mt-2 space-y-2">
                                        {pendientes.map((c) => (
                                            <li key={c.id} className="flex flex-wrap items-center gap-2 text-sm">
                                                <span className="min-w-0 flex-1">
                                                    {c.fecha} · {c.descripcion} · <span className="text-gray-600">falta {moneda(c.pendiente)}</span>
                                                </span>
                                                <input
                                                    inputMode="decimal"
                                                    value={importeDe(c.id)}
                                                    onChange={(e) => cambiarImputacion(c.id, soloImporte(e.target.value))}
                                                    className={`${inputClase} h-9 w-28`}
                                                    placeholder="0,00"
                                                    aria-label={`Importe aplicado a la compra del ${c.fecha}`}
                                                />
                                                <button
                                                    type="button"
                                                    className="text-xs text-brand-600 hover:underline"
                                                    onClick={() => cambiarImputacion(c.id, c.pendiente)}
                                                >
                                                    Todo
                                                </button>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                                {elegir && <p className="mt-2 text-xs text-gray-600">Aplicado: {moneda(imputado.toFixed(2))}. Lo que no se aplique queda a cuenta.</p>}
                                {Object.entries(form.errors as Record<string, string>)
                                    .filter(([k]) => k.startsWith('imputaciones'))
                                    .map(([k, v]) => (
                                        <p key={k} className="mt-1 text-xs text-red-600" role="alert">
                                            {v}
                                        </p>
                                    ))}
                            </>
                        )}
                    </fieldset>
                )}

                <div className="flex flex-col-reverse gap-2 pt-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button
                        type="button"
                        onClick={enviar}
                        disabled={form.processing || (form.data.tipo === 'compra' && eleccionIncompleta({ alicuota_id: form.data.alicuota_id, importe_modo: form.data.importe_modo }))}
                        className={botonPrimario}
                    >
                        {form.processing ? 'Guardando…' : 'Registrar'}
                    </button>
                </div>
            </div>
        </Modal>
    );
}
