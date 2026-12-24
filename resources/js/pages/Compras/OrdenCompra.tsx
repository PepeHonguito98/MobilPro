/**
 * Orden de compra (la listita que alguien se llevó para salir a comprar). En curso: se cierra al volver, renglón por
 * renglón (comprado, con artículo, unidades, proveedor, costo, precio de venta y destino; o no comprado, que vuelve a
 * la lista) y diciendo cómo se pagó: con el efectivo que se llevó (el vuelto vuelve a la caja) o desde cuentas.
 * Cerrada o anulada: queda el detalle de lo que pasó.
 */
import { Link, router, useForm } from '@inertiajs/react';
import { ArrowLeft, Check, Copy, MessageCircle, Package, Star } from 'lucide-react';
import { useEffect, useState } from 'react';
import { route } from 'ziggy-js';
import { botonPrimario, botonSecundario, Campo, inputClase, Modal } from '@/components/clientes/ui';
import CajitasCuentas from '@/components/finanzas/CajitasCuentas';
import type { PagoCuenta } from '@/components/finanzas/CajitasCuentas';
import { AltaRapida } from '@/components/finanzas/CompraRetiro';
import type { CuentaPagoOpcion } from '@/components/finanzas/CuentaPago';
import type { DivisaOpcion } from '@/components/finanzas/Divisa';
import BuscadorProducto from '@/components/operaciones/BuscadorProducto';
import SelectorProveedor from '@/components/ordenes/SelectorProveedor';
import type { ProveedorElegido } from '@/components/ordenes/SelectorProveedor';
import AdminLayout from '@/layouts/AdminLayout';
import { soloImporte } from '@/lib/importe';
import { usePuede } from '@/lib/permisos';
import { moneda } from '@/types/clientes';
import type { MarcaOpcion } from '@/types/inventario';
import { centavos, desdeCentavos, importeDesdeEntrada } from '@/types/operaciones';

type Item = {
    id: number;
    descripcion: string;
    cantidad_pedida: number;
    nota: string | null;
    orden: { id: number; numero: string } | null;
    /** Pedido de cliente para el que se compra: al comprarlo queda apartado para él. */
    pedido?: { id: number; numero: string } | null;
    resultado: string;
    resultado_texto: string;
    articulo: { id: number; nombre: string; precio: string | null; categoria?: string | null; buscar?: string } | null;
    proveedor: ProveedorElegido | null;
    /** Si el proveedor del renglón ya es el favorito del artículo (null sin artículo o sin proveedor). */
    favorito?: boolean | null;
    cantidad: number | null;
    costo_unitario: string | null;
    precio_venta: string | null;
    destino: string | null;
};

type Props = {
    orden_compra: {
        id: number;
        numero: string;
        estado: string;
        estado_texto: string;
        tiene: string | null;
        desde: string;
        cerrada: string | null;
        pago: string | null;
        motivo_anulacion: string | null;
        /** Cómo se paga, elegido al tomarla: efectivo (lo que se llevó) o transferencia (se anota al cerrar). */
        medio?: 'efectivo' | 'transferencia' | null;
        retiro: { importe: string; sin_rendir: string; pendiente: boolean; puede_cargar: boolean } | null;
    };
    items: Item[];
    texto: string;
    /** La lista escrita para pasarle a quien sale a comprar (copiar y pegar), mientras está en curso. */
    texto_para_pasar?: string | null;
    destinatarios: { id: number; nombre: string; whatsapp: string | null }[];
    cuentas: CuentaPagoOpcion[];
    /** C2: de dónde más pudo salir el efectivo (cuentas de efectivo y socios); null sin permiso para retirar plata. */
    efectivo_extra?: { cuentas: { valor: string; texto: string }[]; socios: { valor: string; texto: string }[] } | null;
    divisas: DivisaOpcion[];
    marcas: MarcaOpcion[];
    categorias: Record<string, string> | null;
};

/** C2: plata en efectivo que se puso de otro lado. origen: «caja», «cuenta:ID» o «socio:ID». */
type Extra = { origen: string; importe: string; modo: '' | 'aporte' | 'devolver' };

/** Lo que se carga de cada renglón al cerrar. */
type Renglon = {
    resultado: '' | 'comprado' | 'no_comprado';
    articulo: { id: number; nombre: string } | null;
    cantidad: string;
    costo_unitario: string;
    precio_venta: string;
    proveedor: ProveedorElegido | null;
    destino: 'orden' | 'inventario' | 'pedido';
};

function RenglonCierre({
    item,
    valor,
    onChange,
    errores,
    verPrecios,
    marcas,
    categorias,
}: {
    item: Item;
    valor: Renglon;
    onChange: (cambio: Partial<Renglon>) => void;
    errores: Record<string, string | undefined>;
    verPrecios: boolean;
    marcas: MarcaOpcion[];
    categorias: Record<string, string> | null;
}) {
    const [alta, setAlta] = useState(false);
    const e = (campo: string) => errores[`items.${item.id}.${campo}`];
    return (
        <li className="space-y-3 py-4 first:pt-0 last:pb-0">
            <div className="flex flex-wrap items-start justify-between gap-2">
                <div className="min-w-0">
                    <p className="font-medium break-words text-gray-800">
                        {item.cantidad_pedida} × {item.descripcion}
                    </p>
                    <p className="text-xs text-gray-500">
                        {[
                            item.orden && `Para la orden ${item.orden.numero}`,
                            item.pedido && `Para el pedido ${item.pedido.numero} (queda apartado)`,
                            item.nota !== `Pedido ${item.pedido?.numero}` && item.nota,
                        ]
                            .filter(Boolean)
                            .join(' · ') || 'Para el stock'}
                    </p>
                </div>
                <div className="flex gap-1.5" role="group" aria-label={`¿Se compró ${item.descripcion}?`}>
                    {(['comprado', 'no_comprado'] as const).map((r) => (
                        <button
                            key={r}
                            type="button"
                            aria-pressed={valor.resultado === r}
                            onClick={() => onChange({ resultado: r })}
                            className={`rounded-lg border px-3 py-1.5 text-xs font-medium ${
                                valor.resultado === r
                                    ? r === 'comprado'
                                        ? 'border-green-600 bg-green-600 text-white'
                                        : 'border-gray-700 bg-gray-700 text-white'
                                    : 'border-gray-200 text-gray-700 hover:bg-gray-50'
                            }`}
                        >
                            {r === 'comprado' ? 'Comprado' : 'No comprado'}
                        </button>
                    ))}
                </div>
            </div>
            {e('resultado') && <p className="text-xs text-red-600">{e('resultado')}</p>}
            {valor.resultado === 'comprado' && (
                <div className="grid gap-3 sm:grid-cols-2">
                    <div className="sm:col-span-2">
                        <Campo label="Artículo" error={e('articulo_inventario_id')}>
                            {valor.articulo ? (
                                <div className="flex flex-wrap items-center gap-2">
                                    <span className="min-w-0 font-medium break-words text-gray-800">{valor.articulo.nombre}</span>
                                    <button
                                        type="button"
                                        onClick={() => onChange({ articulo: null })}
                                        className="text-xs text-brand-600 hover:underline"
                                    >
                                        Cambiar
                                    </button>
                                </div>
                            ) : alta ? (
                                <AltaRapida
                                    url={route('panel.compras.articulo_nuevo')}
                                    marcas={marcas}
                                    categorias={categorias}
                                    inicial={{ nombre: item.descripcion }}
                                    onCancelar={() => setAlta(false)}
                                    onCreado={(a) => {
                                        setAlta(false);
                                        onChange({ articulo: a });
                                    }}
                                />
                            ) : (
                                <>
                                    <BuscadorProducto
                                        tipo="articulo"
                                        permitirSinStock
                                        placeholder="Buscar el artículo comprado…"
                                        onElegir={(p) => onChange({ articulo: { id: p.id, nombre: p.nombre } })}
                                    />
                                    <button type="button" onClick={() => setAlta(true)} className="mt-1 text-xs text-brand-600 hover:underline">
                                        + No está en el inventario: crear el artículo
                                    </button>
                                </>
                            )}
                        </Campo>
                    </div>
                    <Campo label="Unidades" error={e('cantidad')}>
                        <input
                            inputMode="numeric"
                            value={valor.cantidad}
                            onChange={(ev) => onChange({ cantidad: ev.target.value.replace(/\D/g, '') })}
                            className={inputClase}
                        />
                    </Campo>
                    <Campo label="Costo de cada una $" error={e('costo_unitario')}>
                        <input
                            inputMode="decimal"
                            value={valor.costo_unitario}
                            onChange={(ev) => onChange({ costo_unitario: soloImporte(ev.target.value) })}
                            className={inputClase}
                            placeholder="0,00"
                        />
                    </Campo>
                    {verPrecios && (
                        <Campo label="Precio de venta $ (opcional)" error={e('precio_venta')}>
                            <input
                                inputMode="decimal"
                                value={valor.precio_venta}
                                onChange={(ev) => onChange({ precio_venta: soloImporte(ev.target.value) })}
                                className={inputClase}
                                placeholder="0,00"
                            />
                        </Campo>
                    )}
                    <div className={verPrecios ? '' : 'sm:col-span-2'}>
                        <Campo label="Proveedor" error={e('proveedor_id')}>
                            <SelectorProveedor
                                valor={valor.proveedor}
                                onChange={(p) => onChange({ proveedor: p })}
                                urlBuscar="panel.compras.proveedores"
                                urlCrear="panel.compras.proveedor_nuevo"
                                soloLocales
                            />
                        </Campo>
                    </div>
                    {item.orden && (
                        <fieldset className="sm:col-span-2">
                            <legend className="mb-1 text-sm font-medium text-gray-700">¿Adónde va?</legend>
                            <div className="flex flex-col gap-1.5 sm:flex-row sm:gap-4">
                                <label className="flex items-center gap-2 text-sm">
                                    <input type="radio" checked={valor.destino === 'orden'} onChange={() => onChange({ destino: 'orden' })} />
                                    Asignar a la orden {item.orden.numero}
                                </label>
                                <label className="flex items-center gap-2 text-sm">
                                    <input
                                        type="radio"
                                        checked={valor.destino === 'inventario'}
                                        onChange={() => onChange({ destino: 'inventario' })}
                                    />
                                    Cargar al inventario
                                </label>
                            </div>
                            {e('destino') && <p className="mt-1 text-xs text-red-600">{e('destino')}</p>}
                        </fieldset>
                    )}
                </div>
            )}
        </li>
    );
}

/** Cierre de una orden de compra en curso. */
function Cierre({ orden_compra, items, cuentas, efectivo_extra = null, divisas, marcas, categorias }: Props) {
    const puede = usePuede();
    const verPrecios = puede('inventario.precios');
    const conRetiro = orden_compra.retiro?.puede_cargar ?? false;
    // Con el medio elegido al tomarla, el pago ya está decidido.
    const fijo = orden_compra.medio === 'efectivo' ? 'retiro' : orden_compra.medio === 'transferencia' ? 'cuentas' : null;
    const renglonInicial = (i: Item): Renglon => ({
        resultado: '',
        articulo: i.articulo ? { id: i.articulo.id, nombre: i.articulo.nombre } : null,
        cantidad: String(i.cantidad_pedida),
        costo_unitario: '',
        precio_venta: i.articulo?.precio ? i.articulo.precio.replace('.', ',') : '',
        proveedor: i.proveedor,
        destino: i.orden ? 'orden' : i.pedido ? 'pedido' : 'inventario',
    });
    const [renglones, setRenglones] = useState<Record<number, Renglon>>(() => Object.fromEntries(items.map((i) => [i.id, renglonInicial(i)])));
    // C1: un renglón sumado a esta compra llega con la página; lo ya cargado en los demás se conserva.
    useEffect(() => {
        setRenglones((rs) => (items.every((i) => rs[i.id]) ? rs : { ...Object.fromEntries(items.map((i) => [i.id, renglonInicial(i)])), ...rs }));
    }, [items]);
    const form = useForm<{ pago: 'retiro' | 'cuentas'; vuelto: string; sobrante: boolean; pagos: PagoCuenta[]; extras: Extra[] }>({
        pago: fijo ?? (conRetiro ? 'retiro' : 'cuentas'),
        vuelto: '',
        sobrante: false,
        pagos: [],
        extras: [],
    });
    const errores = form.errors as Record<string, string | undefined>;
    const total = items.reduce((s, i) => {
        const r = renglones[i.id];
        if (!r || r.resultado !== 'comprado') return s;
        return s + centavos(importeDesdeEntrada(r.costo_unitario) ?? '0') * (Number(r.cantidad) || 0);
    }, 0);
    const cambiar = (id: number, cambio: Partial<Renglon>) => setRenglones((rs) => ({ ...rs, [id]: { ...rs[id], ...cambio } }));
    // Vuelto esperado = lo que queda sin rendir del retiro − lo comprado. Se completa solo hasta que se lo edite.
    // C2: lo que se puso de otro lado se suma a lo que se llevó.
    const extrasTotal = form.data.extras.reduce((s, e) => s + centavos(importeDesdeEntrada(e.importe) ?? '0'), 0);
    const sinRendir = centavos(orden_compra.retiro?.sin_rendir ?? '0') + extrasTotal;
    const esperado = sinRendir - total;
    const [vueltoTocado, setVueltoTocado] = useState(false);
    const vueltoEsperado = esperado > 0 ? desdeCentavos(esperado).replace('.', ',') : '';
    useEffect(() => {
        if (!vueltoTocado && form.data.pago === 'retiro' && form.data.vuelto !== vueltoEsperado) {
            form.setData('vuelto', vueltoEsperado);
        }
    }, [vueltoEsperado, vueltoTocado, form.data.pago]);
    const vueltoEscrito = centavos(importeDesdeEntrada(form.data.vuelto) ?? '0');
    // Volvió más vuelto del esperado: la diferencia entra a la caja como sobrante (hay que confirmarlo).
    const sobrante = form.data.pago === 'retiro' && esperado >= 0 && vueltoEscrito > esperado ? vueltoEscrito - esperado : 0;
    const cerrar = () => {
        form.transform((d) => ({
            ...d,
            items: Object.fromEntries(
                items.map((i) => {
                    const r = renglones[i.id];
                    return [
                        i.id,
                        r.resultado === 'comprado'
                            ? {
                                  resultado: 'comprado',
                                  articulo_inventario_id: r.articulo?.id ?? null,
                                  cantidad: Number(r.cantidad) || null,
                                  costo_unitario: r.costo_unitario,
                                  precio_venta: r.precio_venta,
                                  proveedor_id: r.proveedor?.id ?? null,
                                  destino: r.destino,
                              }
                            : { resultado: r.resultado || null },
                    ];
                }),
            ),
            pagos: d.pago === 'cuentas' ? d.pagos : [],
            vuelto: d.pago === 'retiro' ? d.vuelto : '',
            sobrante: sobrante > 0 && d.sobrante,
            extras:
                d.pago === 'retiro'
                    ? d.extras.map((e) =>
                          e.origen.startsWith('socio:')
                              ? { tipo: 'socio', socio_id: Number(e.origen.slice(6)), modo: e.modo || null, importe: e.importe }
                              : { tipo: 'cuenta', cuenta_financiera_id: e.origen.startsWith('cuenta:') ? Number(e.origen.slice(7)) : null, importe: e.importe },
                      )
                    : [],
        }));
        form.post(route('panel.compras.ordenes.cerrar', orden_compra.id), { preserveScroll: true });
    };
    const primerError = Object.values(errores).find(Boolean);

    return (
        <div className="space-y-4">
            <section className="rounded-2xl border border-gray-200 bg-white p-5">
                <h2 className="mb-1 text-base font-semibold text-gray-800">¿Qué se compró?</h2>
                <p className="mb-4 text-sm text-gray-600">Marcá cada renglón. Lo no comprado vuelve a la lista de compras.</p>
                <ul className="divide-y divide-gray-100">
                    {items
                        .filter((i) => renglones[i.id])
                        .map((i) => (
                            <RenglonCierre
                                key={i.id}
                                item={i}
                                valor={renglones[i.id]}
                                onChange={(c) => cambiar(i.id, c)}
                                errores={errores}
                                verPrecios={verPrecios}
                                marcas={marcas}
                                categorias={categorias}
                            />
                        ))}
                </ul>
                <AgregarACompra ordenCompraId={orden_compra.id} />
            </section>

            <section className="space-y-3 rounded-2xl border border-gray-200 bg-white p-5">
                <h2 className="text-base font-semibold text-gray-800">¿Cómo se pagó?</h2>
                <p className="text-sm text-gray-700">
                    Total comprado: <strong className="tabular-nums">{moneda(desdeCentavos(total))}</strong>
                </p>
                {fijo !== null ? (
                    <p className="text-sm text-gray-700">
                        {fijo === 'retiro'
                            ? `En efectivo: se llevó ${moneda(orden_compra.retiro?.importe ?? '0')} (${moneda(orden_compra.retiro?.sin_rendir ?? '0')} sin rendir).`
                            : 'Por transferencia: tocá las cuentas de las que salió cada pago. Lo que no se pague queda en Por pagar.'}
                    </p>
                ) : (
                    <div className="flex flex-col gap-1.5 sm:flex-row sm:gap-4">
                        {orden_compra.retiro && (
                            <label className="flex items-center gap-2 text-sm">
                                <input
                                    type="radio"
                                    checked={form.data.pago === 'retiro'}
                                    disabled={!conRetiro}
                                    onChange={() => form.setData('pago', 'retiro')}
                                />
                                Con el efectivo que se llevó ({moneda(orden_compra.retiro.sin_rendir)} sin rendir)
                            </label>
                        )}
                        <label className="flex items-center gap-2 text-sm">
                            <input type="radio" checked={form.data.pago === 'cuentas'} onChange={() => form.setData('pago', 'cuentas')} />
                            Desde cuentas (lo que no se pague queda en Por pagar)
                        </label>
                    </div>
                )}
                {orden_compra.retiro && !conRetiro && (
                    <p className="text-xs text-gray-500">Lo comprado con el efectivo lo carga quien se lo llevó o un socio.</p>
                )}
                {form.data.pago === 'retiro' ? (
                    <div className="space-y-1.5">
                        <p className="text-sm text-gray-700">
                            Vuelto esperado: <strong className="tabular-nums">{moneda(desdeCentavos(Math.max(esperado, 0)))}</strong>
                            <span className="text-xs text-gray-500">
                                {' '}
                                (sin rendir {moneda(desdeCentavos(sinRendir - extrasTotal))}
                                {extrasTotal > 0 && ` + puesto de otro lado ${moneda(desdeCentavos(extrasTotal))}`} − comprado {moneda(desdeCentavos(total))})
                            </span>
                        </p>
                        {efectivo_extra && (
                            <ExtrasEfectivo
                                extras={form.data.extras}
                                onChange={(e) => form.setData('extras', e)}
                                opciones={efectivo_extra}
                                errores={errores}
                            />
                        )}
                        <Campo label="Vuelto que devuelve a la caja $" error={errores.vuelto}>
                            <input
                                inputMode="decimal"
                                value={form.data.vuelto}
                                onChange={(ev) => {
                                    setVueltoTocado(true);
                                    form.setData('vuelto', soloImporte(ev.target.value));
                                }}
                                className={inputClase}
                                placeholder="0,00"
                            />
                        </Campo>
                        {vueltoTocado && (
                            <button type="button" onClick={() => setVueltoTocado(false)} className="text-xs text-brand-700 underline">
                                Usar el esperado
                            </button>
                        )}
                        {esperado < 0 && (
                            <p className="text-sm text-red-600">
                                Lo comprado pasa lo que se llevó por {moneda(desdeCentavos(-esperado))}: revisá los costos
                                {efectivo_extra ? ' o indicá arriba, en «¿Se puso plata de otro lado?», de qué cuenta de efectivo o socio salió la diferencia' : ''} (no
                                se puede cerrar así).
                            </p>
                        )}
                        {esperado >= 0 && vueltoEscrito < esperado && (
                            <p className="text-sm text-amber-700">
                                Faltan {moneda(desdeCentavos(esperado - vueltoEscrito))}: quedan sin rendir en el retiro de{' '}
                                {orden_compra.tiene ?? 'quien fue'}.
                            </p>
                        )}
                        {sobrante > 0 && (
                            <div className="space-y-1.5 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900">
                                <p>
                                    Volvió {moneda(desdeCentavos(sobrante))} más de lo esperado. Si el vuelto está bien contado, esa diferencia entra a la
                                    caja como <strong>sobrante</strong> (si no, revisá los costos de lo comprado).
                                </p>
                                <label className="flex items-center gap-2 font-medium">
                                    <input type="checkbox" checked={form.data.sobrante} onChange={(e) => form.setData('sobrante', e.target.checked)} />
                                    Registrar {moneda(desdeCentavos(sobrante))} como sobrante de caja
                                </label>
                            </div>
                        )}
                    </div>
                ) : (
                    cuentas.length > 0 && (
                        <CajitasCuentas
                            cuentas={cuentas}
                            divisas={divisas}
                            total={desdeCentavos(total)}
                            pagos={form.data.pagos}
                            onChange={(p) => form.setData('pagos', p)}
                            errores={errores}
                        />
                    )
                )}
                {primerError && <p className="text-sm text-red-600">{primerError}</p>}
                <div className="flex justify-end">
                    <button type="button" onClick={cerrar} disabled={form.processing} className={`${botonPrimario} w-full sm:w-auto`}>
                        {form.processing ? 'Guardando…' : 'Cerrar la orden de compra'}
                    </button>
                </div>
            </section>
        </div>
    );
}

/** Detalle de una orden de compra cerrada o anulada. */
function Detalle({ items }: { items: Item[] }) {
    const puede = usePuede();
    // Quien edita el inventario abre la ficha del artículo; los demás, el listado buscándolo.
    const editaInventario = puede('inventario.editar');
    const veInventario = puede('inventario.ver');
    const [enviando, setEnviando] = useState<number | null>(null);
    const hacerFavorito = (i: Item) =>
        router.post(route('panel.compras.ordenes.favorito', i.id), {}, { preserveScroll: true, onStart: () => setEnviando(i.id), onFinish: () => setEnviando(null) });
    const enlaceInventario = (a: NonNullable<Item['articulo']>) =>
        editaInventario
            ? route('panel.inventario.edit', a.id)
            : route('panel.inventario', { buscar: a.buscar ?? '', ...(a.categoria ? { categoria: a.categoria } : {}) });

    return (
        <section className="rounded-2xl border border-gray-200 bg-white p-5">
            <ul className="divide-y divide-gray-100">
                {items.map((i) => (
                    <li key={i.id} className="flex flex-wrap items-start justify-between gap-2 py-3 text-sm first:pt-0 last:pb-0">
                        <div className="min-w-0">
                            <p className="font-medium break-words text-gray-800">
                                {i.cantidad ?? i.cantidad_pedida} × {i.articulo?.nombre ?? i.descripcion}
                            </p>
                            <p className="text-xs text-gray-500">
                                {[
                                    i.orden &&
                                        (i.destino === 'orden' ? `Asignado a la orden ${i.orden.numero}` : `Pedido para la orden ${i.orden.numero}`),
                                    i.destino === 'pedido' && i.pedido && `Apartado para el pedido ${i.pedido.numero}`,
                                    i.destino === 'inventario' && 'Al inventario',
                                    i.proveedor?.nombre,
                                    i.costo_unitario && `costo ${moneda(i.costo_unitario)} c/u`,
                                    i.precio_venta && `venta ${moneda(i.precio_venta)}`,
                                ]
                                    .filter(Boolean)
                                    .join(' · ')}
                            </p>
                            {i.resultado === 'comprado' && i.articulo && (
                                <div className="mt-1.5 flex flex-wrap items-center gap-2">
                                    {(editaInventario || veInventario) && (
                                        <Link
                                            href={enlaceInventario(i.articulo)}
                                            className="inline-flex items-center gap-1 rounded-lg border border-gray-200 px-2 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50"
                                        >
                                            <Package className="size-3.5" aria-hidden="true" />
                                            Ver en el inventario
                                        </Link>
                                    )}
                                    {i.proveedor &&
                                        (i.favorito ? (
                                            <span className="inline-flex items-center gap-1 text-xs text-amber-700">
                                                <Star className="size-3.5 fill-amber-400 text-amber-500" aria-hidden="true" />
                                                {i.proveedor.nombre} es su favorito
                                            </span>
                                        ) : (
                                            <button
                                                type="button"
                                                disabled={enviando !== null}
                                                onClick={() => hacerFavorito(i)}
                                                className="inline-flex items-center gap-1 rounded-lg border border-amber-200 px-2 py-1 text-xs font-medium text-amber-700 hover:bg-amber-50 disabled:opacity-50"
                                            >
                                                <Star className="size-3.5" aria-hidden="true" />
                                                {enviando === i.id ? 'Guardando…' : `Hacer favorito a ${i.proveedor.nombre}`}
                                            </button>
                                        ))}
                                </div>
                            )}
                        </div>
                        <span
                            className={`rounded-full px-2 py-0.5 text-xs font-medium ${
                                i.resultado === 'comprado'
                                    ? 'bg-green-50 text-green-700'
                                    : i.resultado === 'no_comprado'
                                      ? 'bg-gray-100 text-gray-600'
                                      : 'bg-amber-50 text-amber-700'
                            }`}
                        >
                            {i.resultado_texto}
                        </span>
                    </li>
                ))}
            </ul>
        </section>
    );
}

function Anular({ id, onClose }: { id: number; onClose: () => void }) {
    const form = useForm({ motivo: '' });
    return (
        <Modal abierto titulo="Anular la orden de compra" onClose={onClose}>
            <div className="space-y-3 text-sm">
                <p className="text-gray-600">Sus renglones vuelven a la lista de compras. Si se llevó efectivo y no se usó, el retiro se anula.</p>
                <Campo label="Motivo" error={form.errors.motivo}>
                    <input value={form.data.motivo} onChange={(e) => form.setData('motivo', e.target.value)} className={inputClase} maxLength={500} />
                </Campo>
                <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button
                        type="button"
                        disabled={form.processing || form.data.motivo.trim().length < 5}
                        onClick={() => form.post(route('panel.compras.ordenes.anular', id))}
                        className={botonPrimario}
                    >
                        Anular
                    </button>
                </div>
            </div>
        </Modal>
    );
}

/** La lista escrita para pasarle a quien sale a comprar: se copia y se pega donde se quiera. */
function ListaParaPasar({ texto }: { texto: string }) {
    const [copiado, setCopiado] = useState(false);
    const copiar = async () => {
        try {
            await navigator.clipboard.writeText(texto);
            setCopiado(true);
            setTimeout(() => setCopiado(false), 2500);
        } catch {
            setCopiado(false);
        }
    };

    return (
        <section className="space-y-2 rounded-2xl border border-brand-200 bg-white p-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 className="text-base font-semibold text-gray-800">Lista para pasar</h2>
                <button type="button" onClick={copiar} className={botonPrimario}>
                    {copiado ? <Check className="size-4" aria-hidden="true" /> : <Copy className="size-4" aria-hidden="true" />}
                    {copiado ? 'Copiado' : 'Copiar'}
                </button>
            </div>
            <p className="text-xs text-gray-500">Copiala y pegala en un mensaje para quien sale a comprar.</p>
            <textarea
                readOnly
                value={texto}
                rows={Math.min(14, texto.split('\n').length + 1)}
                onFocus={(e) => e.currentTarget.select()}
                aria-label="Lista escrita"
                className={`${inputClase} h-auto py-2 font-mono text-xs`}
            />
        </section>
    );
}

export default function OrdenCompra(props: Props) {
    const { orden_compra: oc, items, texto, destinatarios } = props;
    const [anulando, setAnulando] = useState(false);
    const [destinatario, setDestinatario] = useState('');
    const conWhatsapp = destinatarios.filter((d) => d.whatsapp);
    const numero = conWhatsapp.find((d) => String(d.id) === destinatario)?.whatsapp;
    const enCurso = oc.estado === 'en_curso';
    const textoEnviar = props.texto_para_pasar ?? texto;

    return (
        <AdminLayout title={`Orden de compra ${oc.numero}`}>
            <div className="mx-auto max-w-4xl space-y-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="flex min-w-0 items-center gap-3">
                        <Link href={route('panel.compras.create')} className={`${botonSecundario} px-2.5`} aria-label="Volver a la lista de compras">
                            <ArrowLeft className="size-4" aria-hidden="true" />
                        </Link>
                        <div className="min-w-0">
                            <h1 className="text-xl font-semibold text-gray-800">
                                {oc.numero} · {oc.estado_texto}
                            </h1>
                            <p className="text-xs text-gray-500">
                                La tiene {oc.tiene ?? '—'} desde {oc.desde}
                                {oc.retiro && ` · se llevó ${moneda(oc.retiro.importe)} de la caja`}
                                {oc.cerrada && ` · ${enCurso ? '' : oc.estado === 'anulada' ? 'anulada' : 'cerrada'} el ${oc.cerrada}`}
                            </p>
                            {oc.motivo_anulacion && <p className="text-xs text-red-600">Motivo: {oc.motivo_anulacion}</p>}
                        </div>
                    </div>
                    {enCurso && (
                        <button type="button" onClick={() => setAnulando(true)} className={`${botonSecundario} text-red-600`}>
                            Anular
                        </button>
                    )}
                </div>

                {enCurso && props.texto_para_pasar && <ListaParaPasar texto={props.texto_para_pasar} />}

                {enCurso && conWhatsapp.length > 0 && (
                    <section className="flex flex-col gap-2 rounded-2xl border border-gray-200 bg-white p-4 sm:flex-row sm:items-end">
                        <div className="min-w-0 flex-1">
                            <Campo label="Mandar la lista por WhatsApp a">
                                <select value={destinatario} onChange={(e) => setDestinatario(e.target.value)} className={inputClase}>
                                    <option value="">Elegí a quién</option>
                                    {conWhatsapp.map((d) => (
                                        <option key={d.id} value={d.id}>
                                            {d.nombre}
                                        </option>
                                    ))}
                                </select>
                            </Campo>
                        </div>
                        <a
                            href={numero ? `https://wa.me/${numero.replace(/\D/g, '')}?text=${encodeURIComponent(textoEnviar)}` : undefined}
                            target="_blank"
                            rel="noopener noreferrer"
                            aria-disabled={!numero}
                            className={`${botonSecundario} ${numero ? '' : 'pointer-events-none opacity-50'}`}
                        >
                            <MessageCircle className="size-4" aria-hidden="true" />
                            Enviar
                        </a>
                    </section>
                )}

                {enCurso ? <Cierre {...props} /> : <Detalle items={items} />}
            </div>
            {anulando && <Anular id={oc.id} onClose={() => setAnulando(false)} />}
        </AdminLayout>
    );
}

/**
 * C2: si se gastó más de lo que se llevó, de dónde salió la diferencia: otra plata en efectivo (la caja o una cuenta de
 * efectivo) o el bolsillo de un socio (aporte o plata a devolverle). Cada fila es una parte.
 */
function ExtrasEfectivo({
    extras,
    onChange,
    opciones,
    errores,
}: {
    extras: Extra[];
    onChange: (e: Extra[]) => void;
    opciones: { cuentas: { valor: string; texto: string }[]; socios: { valor: string; texto: string }[] };
    errores: Record<string, string | undefined>;
}) {
    const cambiar = (i: number, cambio: Partial<Extra>) => onChange(extras.map((e, n) => (n === i ? { ...e, ...cambio } : e)));
    return (
        <div className="space-y-2 rounded-lg border border-gray-200 p-3">
            <p className="text-sm font-medium text-gray-800">¿Se puso plata de otro lado?</p>
            <p className="text-xs text-gray-500">Si lo comprado pasó lo que se llevó, indicá de qué cuenta de efectivo salió la diferencia o qué socio la puso.</p>
            {extras.map((e, i) => (
                <div key={i} className="grid grid-cols-1 gap-2 sm:grid-cols-[1fr_9rem_10rem_auto] sm:items-end">
                    <Campo label="De dónde" error={errores[`extras.${i}.cuenta_financiera_id`] ?? errores[`extras.${i}.socio_id`] ?? errores[`extras.${i}.tipo`]}>
                        <select value={e.origen} onChange={(ev) => cambiar(i, { origen: ev.target.value, modo: '' })} className={inputClase}>
                            <option value="caja">La caja (efectivo)</option>
                            {opciones.cuentas.map((c) => (
                                <option key={c.valor} value={`cuenta:${c.valor}`}>
                                    {c.texto}
                                </option>
                            ))}
                            {opciones.socios.map((s) => (
                                <option key={s.valor} value={`socio:${s.valor}`}>
                                    Del bolsillo de {s.texto}
                                </option>
                            ))}
                        </select>
                    </Campo>
                    <Campo label="Importe $" error={errores[`extras.${i}.importe`]}>
                        <input inputMode="decimal" value={e.importe} onChange={(ev) => cambiar(i, { importe: soloImporte(ev.target.value) })} className={inputClase} placeholder="0,00" />
                    </Campo>
                    {e.origen.startsWith('socio:') ? (
                        <Campo label="Queda como" error={errores[`extras.${i}.modo`]}>
                            <select value={e.modo} onChange={(ev) => cambiar(i, { modo: ev.target.value as Extra['modo'] })} className={inputClase}>
                                <option value="">Elegí…</option>
                                <option value="aporte">Aporte al negocio</option>
                                <option value="devolver">Plata a devolverle</option>
                            </select>
                        </Campo>
                    ) : (
                        <span className="hidden sm:block" />
                    )}
                    <button type="button" onClick={() => onChange(extras.filter((_, n) => n !== i))} className="text-xs text-red-600 hover:underline sm:mb-2">
                        Quitar
                    </button>
                </div>
            ))}
            {errores.extras && <p className="text-xs text-red-600">{errores.extras}</p>}
            {extras.length < 10 && (
                <button
                    type="button"
                    onClick={() => onChange([...extras, { origen: 'caja', importe: '', modo: '' }])}
                    className="text-xs font-medium text-brand-700 underline"
                >
                    + Agregar de dónde salió
                </button>
            )}
        </div>
    );
}

/** C1: sumar a esta compra algo que no estaba en la lista (se compró de más). Después se marca como los demás. */
function AgregarACompra({ ordenCompraId }: { ordenCompraId: number }) {
    const [abierto, setAbierto] = useState(false);
    const form = useForm<{ articulo_inventario_id: number | null; descripcion: string; cantidad: string }>({
        articulo_inventario_id: null,
        descripcion: '',
        cantidad: '1',
    });
    const [elegido, setElegido] = useState<string | null>(null);
    const sumar = () =>
        form.post(route('panel.compras.ordenes.items.store', ordenCompraId), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                form.reset();
                setElegido(null);
                setAbierto(false);
            },
        });
    if (!abierto) {
        return (
            <button type="button" onClick={() => setAbierto(true)} className="mt-3 text-sm font-medium text-brand-700 underline">
                + Sumar algo que no estaba en la lista
            </button>
        );
    }
    return (
        <div className="mt-3 space-y-2 rounded-lg border border-gray-200 bg-gray-50 p-3">
            <p className="text-sm font-medium text-gray-800">Algo que no estaba en la lista</p>
            {elegido ? (
                <p className="text-sm text-gray-800">
                    {elegido}{' '}
                    <button
                        type="button"
                        className="ml-1 text-xs text-brand-700 hover:underline"
                        onClick={() => {
                            setElegido(null);
                            form.setData('articulo_inventario_id', null);
                        }}
                    >
                        cambiar
                    </button>
                </p>
            ) : (
                <>
                    <BuscadorProducto
                        tipo="articulo"
                        permitirSinStock
                        placeholder="Buscar el artículo del inventario…"
                        onElegir={(p) => {
                            setElegido(p.nombre);
                            form.setData((d) => ({ ...d, articulo_inventario_id: p.id, descripcion: '' }));
                        }}
                    />
                    <Campo label="O escribí qué se compró" error={form.errors.descripcion}>
                        <input value={form.data.descripcion} onChange={(e) => form.setData('descripcion', e.target.value)} className={inputClase} maxLength={200} />
                    </Campo>
                </>
            )}
            <div className="flex flex-wrap items-end gap-2">
                <Campo label="Unidades" error={form.errors.cantidad}>
                    <input type="number" min={1} value={form.data.cantidad} onChange={(e) => form.setData('cantidad', e.target.value)} className={`${inputClase} w-24`} />
                </Campo>
                <button type="button" onClick={() => setAbierto(false)} className={botonSecundario}>
                    Cancelar
                </button>
                <button type="button" onClick={sumar} disabled={form.processing} className={botonPrimario}>
                    {form.processing ? 'Sumando…' : 'Sumar a esta compra'}
                </button>
            </div>
            {(form.errors as Record<string, string | undefined>).orden_compra_id && (
                <p className="text-xs text-red-600">{(form.errors as Record<string, string | undefined>).orden_compra_id}</p>
            )}
        </div>
    );
}
