/**
 * Punto de venta: /panel/ventas/nueva.
 *
 * Buscar productos (módulos y equipos), armar el carrito, cliente opcional, descuento
 * (con motivo y quién lo autoriza) y uno o varios medios de pago. Antes de guardar se
 * muestra un resumen para confirmar. Precio y stock los vuelve a controlar Laravel al
 * confirmar: el stock se descuenta en ese momento, en una sola transacción.
 */
import { Link, useForm } from '@inertiajs/react';
import { Trash2 } from 'lucide-react';
import { useEffect, useState } from 'react';
import { route } from 'ziggy-js';
import { Campo, Modal, botonPrimario, botonSecundario, inputClase } from '@/components/clientes/ui';
import AvisoMargen from '@/components/finanzas/AvisoMargen';
import DesgloseImpuesto, { SIN_IMPUESTO, calcularDesglose, eleccionIncompleta } from '@/components/finanzas/DesgloseImpuesto';
import type { AlicuotaOpcion, EleccionImpuesto } from '@/components/finanzas/DesgloseImpuesto';
import BuscadorCliente from '@/components/operaciones/BuscadorCliente';
import BuscadorProducto from '@/components/operaciones/BuscadorProducto';
import ExcedentePago, { excedenteValido, textoExcedente } from '@/components/operaciones/ExcedentePago';
import type { DestinoExcedente } from '@/components/operaciones/ExcedentePago';
import Seccion from '@/components/ui/Seccion';
import AdminLayout from '@/layouts/AdminLayout';
import { moneda } from '@/types/clientes';
import { centavos, desdeCentavos, importeDesdeEntrada } from '@/types/operaciones';
import type { AvisoDeMargen, ClienteElegido, ProductoOpcion } from '@/types/operaciones';
import { enviarJson } from '@/lib/http';
import { soloImporte } from '@/lib/importe';
import { cuentaElegida, DatosTransferencia, opcionesCuenta, textoCuenta } from '@/components/finanzas/LineasPago';
import { faltaLlegada, LlegadaTransferencia, MEDIO_TRANSFERENCIA, textoLlegada } from '@/components/finanzas/LlegadaTransferencia';
import type { Llegada } from '@/components/finanzas/LlegadaTransferencia';
import type { CuentaCobro } from '@/types/finanzas';

type Props = {
    medios: Record<string, string>;
    /** Cuentas financieras activas para elegir dónde entra cada pago. */
    cuentas_cobro?: CuentaCobro[];
    /** Con transferencia hay que elegir «Ya llegó» o «Llega más tarde». */
    pide_llegada?: boolean;
    cliente: ClienteElegido | null;
    saldo_habilitado?: boolean;
    /** Complemento P01: categorías del inventario; null = base sin la migración (sin selector ni «Otro»). */
    categorias?: Record<string, string> | null;
    /** Etapa 3A: alícuotas activas para discriminar neto, impuesto y total (vacío = sin la función). */
    alicuotas?: AlicuotaOpcion[];
};

/** Complemento P01: además de artículos y equipos, la línea «Otro» (escrita a mano, sin inventario). */
type LineaProducto = Omit<ProductoOpcion, 'tipo'> & { tipo: ProductoOpcion['tipo'] | 'otro' };

/** existentes: unidades que hay antes de vender (solo si el producto está pendiente de recuento). */
type Item = { producto: LineaProducto; cantidad: number; precio: string; existentes?: string };

const OTRO = 'otro';
const EQUIPOS = 'equipos';

export default function Create({ medios, cuentas_cobro = [], pide_llegada = false, cliente: clienteInicial, saldo_habilitado = false, categorias = null, alicuotas = [] }: Props) {
    const [cliente, setCliente] = useState<ClienteElegido | null>(clienteInicial);
    const [items, setItems] = useState<Item[]>([]);
    const [descuento, setDescuento] = useState('');
    const [impuesto, setImpuesto] = useState<EleccionImpuesto>(SIN_IMPUESTO);
    // Cuenta vacía = la cuenta por defecto del medio (o «sin asignar»), igual que en el servidor.
    const [pagos, setPagos] = useState<{ medio: string; importe: string; cuenta_financiera_id?: string; llegada?: Llegada }[]>([{ medio: 'efectivo', importe: '' }]);
    const [confirmando, setConfirmando] = useState(false);
    // Pago mayor que el total: vuelto o a cuenta del cliente (nunca se decide solo).
    const [destinoExcedente, setDestinoExcedente] = useState<DestinoExcedente | null>(null);
    // Complemento P01: qué se agrega ('' = buscar en todo, una categoría del inventario, equipos u «Otro»).
    const [categoria, setCategoria] = useState('');
    const [otro, setOtro] = useState({ descripcion: '', cantidad: 1, precio: '' });
    const [errorOtro, setErrorOtro] = useState<string | null>(null);

    const { data, setData, post, processing, errors, transform } = useForm({
        descuento_motivo: '',
        descuento_autorizado_por: '',
        observaciones: '',
    });
    const err = errors as Record<string, string | undefined>;

    const precioItem = (i: Item) => i.producto.precio ?? importeDesdeEntrada(i.precio) ?? '0.00';
    const subtotal = items.reduce((s, i) => s + centavos(precioItem(i)) * i.cantidad, 0);
    const desc = centavos(importeDesdeEntrada(descuento) ?? '0');
    const totalBase = Math.max(subtotal - desc, 0);
    // Etapa 3A: con importe neto, el total de la venta suma el impuesto (la vista previa; el servidor vuelve a calcular).
    const desglose = calcularDesglose(totalBase, alicuotas.find((a) => String(a.id) === impuesto.alicuota_id), impuesto.importe_modo);
    const total = desglose?.total ?? totalBase;
    const pagado = pagos.reduce((s, p) => s + centavos(importeDesdeEntrada(p.importe) ?? '0'), 0);
    const falta = total - pagado;
    // Etapa 22: saldo a favor del cliente como medio de pago (el servidor vuelve a verificar el disponible).
    const aFavor = saldo_habilitado && cliente?.cuenta ? centavos(cliente.cuenta.a_favor) : 0;
    const usadoSaldo = pagos.filter((p) => p.medio === 'saldo').reduce((s, p) => s + centavos(importeDesdeEntrada(p.importe) ?? '0'), 0);
    const sobra = falta < 0 && usadoSaldo === 0 ? -falta : 0;
    const efectivo = pagos.filter((p) => p.medio === 'efectivo').reduce((s, p) => s + centavos(importeDesdeEntrada(p.importe) ?? '0'), 0);
    const excedenteOk = sobra === 0 || excedenteValido(destinoExcedente, sobra, efectivo, !!cliente);
    const opcionesMedio: [string, string][] = [
        ...Object.entries(medios),
        ...(aFavor > 0 ? ([['saldo', `Saldo a favor (disponible ${moneda(desdeCentavos(aFavor))})`]] as [string, string][]) : []),
    ];
    const elegirCliente = (c: ClienteElegido | null) => {
        setCliente(c);
        if (!c) setDestinoExcedente((d) => (d === 'a_cuenta' ? null : d));
        const disponible = saldo_habilitado && c?.cuenta ? centavos(c.cuenta.a_favor) : 0;
        if (disponible <= 0) setPagos((actual) => actual.map((p) => (p.medio === 'saldo' ? { ...p, medio: 'efectivo' } : p)));
    };

    const agregar = (p: ProductoOpcion) => {
        setItems((actual) => {
            const existe = actual.find((i) => i.producto.clave === p.clave);
            if (existe) {
                return actual.map((i) => (i.producto.clave === p.clave ? { ...i, cantidad: Math.min(i.cantidad + 1, maximo(i)) } : i));
            }
            return [...actual, { producto: p, cantidad: 1, precio: '' }];
        });
    };

    const agregarOtro = () => {
        const descripcion = otro.descripcion.trim().replace(/\s+/g, ' ');
        if (descripcion === '') return setErrorOtro('Escribí qué se vende.');
        if (!importeDesdeEntrada(otro.precio) || centavos(importeDesdeEntrada(otro.precio)!) <= 0) return setErrorOtro('Indicá el precio.');
        setErrorOtro(null);
        setItems((actual) => [
            ...actual,
            {
                producto: {
                    clave: `otro:${Date.now()}`,
                    tipo: 'otro',
                    id: 0,
                    nombre: descripcion,
                    categoria: 'Otro',
                    detalle: '',
                    precio: null,
                    ver_precio: true,
                    stock: null,
                    disponible: true,
                    aviso: null,
                },
                cantidad: Math.max(1, Math.min(999, otro.cantidad)),
                precio: otro.precio,
            },
        ]);
        setOtro({ descripcion: '', cantidad: 1, precio: '' });
    };
    // Pendiente de recuento: el tope es lo que se contó (el stock del sistema puede estar mal).
    const maximo = (i: Item) =>
        i.producto.tipo === OTRO ? 999 : i.producto.recuento_pendiente ? Math.max(1, Number(i.existentes) || 999) : (i.producto.stock ?? 1);
    const faltaConteo = items.some((i) => i.producto.recuento_pendiente && (i.existentes ?? '') === '');

    transform(() => ({
        ...data,
        cliente_id: cliente?.id ?? null,
        lineas: items.map((i) =>
            i.producto.tipo === OTRO
                ? { tipo: OTRO, descripcion: i.producto.nombre, cantidad: i.cantidad, precio: importeDesdeEntrada(i.precio) ?? i.precio }
                : {
                      tipo: i.producto.tipo,
                      id: i.producto.id,
                      cantidad: i.cantidad,
                      precio: i.producto.precio === null ? i.precio : null,
                      ...(i.producto.recuento_pendiente ? { existentes: i.existentes === '' || i.existentes === undefined ? null : Number(i.existentes) } : {}),
                  },
        ),
        descuento: descuento || '0',
        alicuota_id: impuesto.alicuota_id === '' ? null : Number(impuesto.alicuota_id),
        importe_modo: impuesto.alicuota_id === '' ? null : impuesto.importe_modo,
        pagos: pagos.filter((p) => p.importe.trim() !== ''),
        excedente: sobra > 0 ? destinoExcedente : null,
    }));

    const confirmar = () =>
        post(route('panel.ventas.store'), {
            onError: () => setConfirmando(false),
        });

    const completarPago = () => {
        if (pagos.length === 1) {
            setPagos([{ ...pagos[0], importe: desdeCentavos(total).replace('.', ',') }]);
        }
    };

    const erroresLineas = Object.entries(err).filter(([k]) => k.startsWith('lineas'));
    const sinPrecio = items.some((i) => i.producto.precio === null && !importeDesdeEntrada(i.precio));

    // Aviso de costo: lo calcula el servidor, así el costo no llega a quien no lo puede ver. Si falla, la venta sigue igual.
    const [margen, setMargen] = useState<AvisoDeMargen | null>(null);
    const consultaMargen =
        items.length === 0 || sinPrecio || desc > subtotal || eleccionIncompleta(impuesto)
            ? null
            : JSON.stringify({
                  lineas: items.map((i) => ({
                      tipo: i.producto.tipo,
                      id: i.producto.id,
                      descripcion: i.producto.nombre,
                      cantidad: i.cantidad,
                      precio: i.producto.precio === null ? importeDesdeEntrada(i.precio) : null,
                  })),
                  descuento: desdeCentavos(desc),
                  alicuota_id: impuesto.alicuota_id === '' ? null : Number(impuesto.alicuota_id),
                  importe_modo: impuesto.alicuota_id === '' ? null : impuesto.importe_modo,
              });
    useEffect(() => {
        setMargen(null);
        if (consultaMargen === null) return;
        let vigente = true;
        const t = setTimeout(() => {
            enviarJson<{ margen: AvisoDeMargen | null }>(route('panel.ventas.margen'), 'POST', JSON.parse(consultaMargen))
                .then((r) => vigente && setMargen(r.ok ? r.datos.margen : null))
                .catch(() => undefined);
        }, 300);
        return () => {
            vigente = false;
            clearTimeout(t);
        };
    }, [consultaMargen]);

    return (
        <AdminLayout title="Nueva venta">
            <div className="mx-auto grid max-w-6xl grid-cols-1 gap-4 lg:grid-cols-[1fr_22rem]">
                <div className="space-y-4">
                    <section className="rounded-2xl border border-gray-200 bg-white p-5">
                        <div className="mb-3 flex items-center justify-between">
                            <h2 className="text-lg font-semibold text-gray-800">Nueva venta</h2>
                            <Link href={route('panel.ventas.index')} className={botonSecundario}>
                                Volver
                            </Link>
                        </div>
                        {categorias && (
                            <label className="mb-3 block max-w-xs text-sm font-medium text-gray-700">
                                Categoría
                                <select value={categoria} onChange={(e) => setCategoria(e.target.value)} className={`${inputClase} mt-1`}>
                                    <option value="">Todas (módulos, repuestos y equipos)</option>
                                    {Object.entries(categorias).map(([clave, nombre]) => (
                                        <option key={clave} value={clave}>
                                            {nombre}
                                        </option>
                                    ))}
                                    <option value={EQUIPOS}>Equipos a la venta</option>
                                    <option value={OTRO}>Otro (escribir descripción)</option>
                                </select>
                            </label>
                        )}
                        {categoria === OTRO ? (
                            <div className="space-y-2 rounded-lg border border-gray-200 bg-gray-50 p-3">
                                <p className="text-xs text-gray-600">
                                    Para lo que no está en el inventario: queda escrito en la venta y no descuenta stock.
                                </p>
                                <div className="grid grid-cols-2 gap-2 sm:grid-cols-[1fr_6rem_9rem_auto] sm:items-end">
                                    <label className="col-span-2 block text-xs font-medium text-gray-700 sm:col-span-1">
                                        Descripción
                                        <input
                                            value={otro.descripcion}
                                            onChange={(e) => setOtro({ ...otro, descripcion: e.target.value })}
                                            maxLength={255}
                                            placeholder="Ej.: funda de silicona"
                                            className={`${inputClase} mt-1`}
                                        />
                                    </label>
                                    <label className="block text-xs font-medium text-gray-700">
                                        Cantidad
                                        <input
                                            type="number"
                                            min={1}
                                            max={999}
                                            value={otro.cantidad}
                                            onChange={(e) => setOtro({ ...otro, cantidad: Math.max(1, Math.min(999, Number(e.target.value) || 1)) })}
                                            className={`${inputClase} mt-1`}
                                        />
                                    </label>
                                    <label className="block text-xs font-medium text-gray-700">
                                        Precio $
                                        <input
                                            value={otro.precio}
                                            onChange={(e) => setOtro({ ...otro, precio: soloImporte(e.target.value) })}
                                            inputMode="decimal"
                                            placeholder="0"
                                            className={`${inputClase} mt-1`}
                                        />
                                    </label>
                                    <button type="button" onClick={agregarOtro} className={`${botonPrimario} col-span-2 sm:col-span-1`}>
                                        Agregar
                                    </button>
                                </div>
                                {errorOtro && <p className="text-xs text-red-600">{errorOtro}</p>}
                            </div>
                        ) : (
                            <BuscadorProducto
                                onElegir={agregar}
                                tipo={categoria === EQUIPOS ? 'equipo' : categoria ? 'articulo' : undefined}
                                categoria={categoria && categoria !== EQUIPOS ? categoria : undefined}
                            />
                        )}
                    </section>

                    <section className="rounded-2xl border border-gray-200 bg-white">
                        <h3 className="border-b border-gray-200 px-5 py-3 text-base font-semibold text-gray-800">Carrito</h3>
                        {items.length === 0 ? (
                            <p className="p-5 text-sm text-gray-500">Buscá un producto para agregarlo.</p>
                        ) : (
                            <ul className="divide-y divide-gray-100">
                                {items.map((i, n) => (
                                    <li
                                        key={i.producto.clave}
                                        className="grid grid-cols-1 gap-2 px-5 py-3 sm:grid-cols-[1fr_7rem_9rem_auto] sm:items-center"
                                    >
                                        <div className="min-w-0 text-sm">
                                            <p className="font-medium text-gray-800">{i.producto.nombre}</p>
                                            <p className="text-xs text-gray-500">
                                                {i.producto.tipo === OTRO
                                                    ? 'Otro · fuera del inventario (no descuenta stock)'
                                                    : `${i.producto.categoria ?? (i.producto.tipo === 'equipo' ? 'Equipo' : 'Módulo')} · stock ${i.producto.stock}`}
                                                {i.producto.detalle && ` · ${i.producto.detalle}`}
                                            </p>
                                        </div>
                                        <label className="text-xs text-gray-500">
                                            Cantidad
                                            <input
                                                type="number"
                                                min={1}
                                                max={maximo(i)}
                                                value={i.cantidad}
                                                onChange={(e) =>
                                                    setItems(
                                                        items.map((x, j) =>
                                                            j === n
                                                                ? {
                                                                      ...x,
                                                                      cantidad: Math.max(1, Math.min(Number(e.target.value) || 1, maximo(i))),
                                                                  }
                                                                : x,
                                                        ),
                                                    )
                                                }
                                                className={inputClase}
                                            />
                                        </label>
                                        <div className="text-sm">
                                            {i.producto.precio !== null ? (
                                                <>
                                                    <p className="text-xs text-gray-500">{moneda(i.producto.precio)} c/u</p>
                                                    <p className="font-semibold text-gray-800">
                                                        {moneda(desdeCentavos(centavos(i.producto.precio) * i.cantidad))}
                                                    </p>
                                                </>
                                            ) : (
                                                <label className="text-xs text-gray-500">
                                                    {i.producto.tipo === OTRO ? 'Precio $' : 'Precio a definir $'}
                                                    <input
                                                        value={i.precio}
                                                        onChange={(e) =>
                                                            setItems(
                                                                items.map((x, j) => (j === n ? { ...x, precio: soloImporte(e.target.value) } : x)),
                                                            )
                                                        }
                                                        inputMode="decimal"
                                                        className={inputClase}
                                                    />
                                                </label>
                                            )}
                                        </div>
                                        <button
                                            type="button"
                                            onClick={() => setItems(items.filter((_, j) => j !== n))}
                                            className={botonSecundario}
                                            aria-label={`Quitar ${i.producto.nombre}`}
                                        >
                                            <Trash2 className="size-4" aria-hidden="true" />
                                        </button>
                                        {i.producto.recuento_pendiente && (
                                            <label className="rounded-lg border-2 border-red-300 bg-red-50 p-2 text-xs text-red-800 sm:col-span-4">
                                                Recuento en curso: ¿cuántas unidades hay antes de vender? (obligatorio)
                                                <input
                                                    value={i.existentes ?? ''}
                                                    inputMode="numeric"
                                                    onChange={(e) =>
                                                        setItems(items.map((x, j) => (j === n ? { ...x, existentes: e.target.value.replace(/\D/g, '').slice(0, 6) } : x)))
                                                    }
                                                    className={`${inputClase} mt-1 sm:max-w-40`}
                                                />
                                                {err[`lineas.${n}.existentes`] && <span className="mt-1 block text-red-600">{err[`lineas.${n}.existentes`]}</span>}
                                            </label>
                                        )}
                                        {err[`lineas.${n}`] && <p className="text-xs text-red-500 sm:col-span-4">{err[`lineas.${n}`]}</p>}
                                    </li>
                                ))}
                            </ul>
                        )}
                        {erroresLineas.length > 0 && !erroresLineas.some(([k]) => /^lineas\.\d+(\.existentes)?$/.test(k)) && (
                            <p className="px-5 pb-3 text-sm text-red-600">{erroresLineas[0][1]}</p>
                        )}
                    </section>

                    {/* Etapa 13: opcional y plegable; se abre sola si hay un cliente elegido o un error. */}
                    <Seccion
                        titulo="Cliente"
                        ayuda="Opcional. Hace falta para vender en cuenta corriente."
                        abierta={cliente !== null}
                        conError={Boolean(err.cliente_id)}
                        resumen={cliente?.nombre ?? 'Consumidor final'}
                    >
                        <BuscadorCliente valor={cliente} onChange={elegirCliente} error={err.cliente_id} opcional />
                    </Seccion>
                </div>

                <aside className="space-y-4">
                    <section className="space-y-3 rounded-2xl border border-gray-200 bg-white p-5 lg:sticky lg:top-20">
                        <dl className="space-y-1 text-sm">
                            <div className="flex justify-between">
                                <dt className="text-gray-600">Subtotal</dt>
                                <dd>{moneda(desdeCentavos(subtotal))}</dd>
                            </div>
                        </dl>
                        <Campo label="Descuento $" error={err.descuento}>
                            <input
                                value={descuento}
                                onChange={(e) => setDescuento(soloImporte(e.target.value))}
                                inputMode="decimal"
                                placeholder="0"
                                className={inputClase}
                            />
                        </Campo>
                        {desc > 0 && (
                            <>
                                <Campo label="Motivo del descuento" error={err.descuento_motivo}>
                                    <input
                                        value={data.descuento_motivo}
                                        onChange={(e) => setData('descuento_motivo', e.target.value)}
                                        className={inputClase}
                                    />
                                </Campo>
                                <Campo label="Autorizado por" error={err.descuento_autorizado_por}>
                                    <input
                                        value={data.descuento_autorizado_por}
                                        onChange={(e) => setData('descuento_autorizado_por', e.target.value)}
                                        className={inputClase}
                                    />
                                </Campo>
                            </>
                        )}
                        <DesgloseImpuesto
                            alicuotas={alicuotas}
                            valor={impuesto}
                            onChange={setImpuesto}
                            base={totalBase}
                            errores={{ alicuota_id: err.alicuota_id, importe_modo: err.importe_modo }}
                            nombreImporte="el total de la venta"
                        />
                        <p className="flex justify-between border-t border-gray-200 pt-2 text-lg font-semibold text-gray-800">
                            <span>Total</span>
                            <span>{moneda(desdeCentavos(total))}</span>
                        </p>

                        <AvisoMargen margen={margen} />

                        <fieldset className="space-y-2">
                            <legend className="text-sm font-medium text-gray-700">Pago</legend>
                            {pagos.map((p, n) => (
                                <div key={n} className="grid grid-cols-[1fr_1fr_auto] gap-2">
                                    <select
                                        value={p.medio}
                                        onChange={(e) =>
                                            setPagos(pagos.map((x, j) => (j === n ? { ...x, medio: e.target.value, cuenta_financiera_id: '', llegada: '' as Llegada } : x)))
                                        }
                                        aria-label="Medio de pago"
                                        className={inputClase}
                                    >
                                        {opcionesMedio.map(([v, t]) => (
                                            <option key={v} value={v}>
                                                {t}
                                            </option>
                                        ))}
                                    </select>
                                    <input
                                        value={p.importe}
                                        onChange={(e) =>
                                            setPagos(pagos.map((x, j) => (j === n ? { ...x, importe: soloImporte(e.target.value) } : x)))
                                        }
                                        inputMode="decimal"
                                        placeholder="$"
                                        aria-label="Importe"
                                        className={inputClase}
                                    />
                                    <button
                                        type="button"
                                        onClick={() => setPagos(pagos.filter((_, j) => j !== n))}
                                        disabled={pagos.length === 1}
                                        className={botonSecundario}
                                        aria-label="Quitar pago"
                                    >
                                        ✕
                                    </button>
                                    {opcionesCuenta(cuentas_cobro, p.medio).length > 0 && (
                                        <select
                                            value={p.cuenta_financiera_id ?? ''}
                                            onChange={(e) => setPagos(pagos.map((x, j) => (j === n ? { ...x, cuenta_financiera_id: e.target.value } : x)))}
                                            aria-label="Cuenta donde entra el pago"
                                            className={`${inputClase} col-span-2`}
                                        >
                                            {opcionesCuenta(cuentas_cobro, p.medio).map((o) => (
                                                <option key={o.valor} value={o.valor}>
                                                    Cuenta: {o.texto}
                                                </option>
                                            ))}
                                        </select>
                                    )}
                                    {cuentaElegida(cuentas_cobro, p.medio, p.cuenta_financiera_id) && (
                                        <div className="col-span-3">
                                            <DatosTransferencia cuenta={cuentaElegida(cuentas_cobro, p.medio, p.cuenta_financiera_id)} />
                                        </div>
                                    )}
                                    {err[`pagos.${n}.cuenta_financiera_id`] && (
                                        <p className="col-span-3 text-xs text-red-500">{err[`pagos.${n}.cuenta_financiera_id`]}</p>
                                    )}
                                    {pide_llegada && p.medio === MEDIO_TRANSFERENCIA && (
                                        <div className="col-span-3">
                                            <LlegadaTransferencia
                                                valor={p.llegada}
                                                onChange={(v) => setPagos(pagos.map((x, j) => (j === n ? { ...x, llegada: v } : x)))}
                                                error={err[`pagos.${n}.llegada`]}
                                                indice={n}
                                                importe={p.importe}
                                            />
                                        </div>
                                    )}
                                </div>
                            ))}
                            <div className="flex flex-wrap gap-2">
                                <button
                                    type="button"
                                    onClick={() => setPagos([...pagos, { medio: 'transferencia', importe: '' }])}
                                    className="text-xs font-medium text-brand-600 underline"
                                >
                                    + Otro medio (pago combinado)
                                </button>
                                {pagos.length === 1 && total > 0 && (
                                    <button type="button" onClick={completarPago} className="text-xs font-medium text-brand-600 underline">
                                        Cobrar el total
                                    </button>
                                )}
                            </div>
                            {usadoSaldo > aFavor && <p className="text-xs text-red-500">El saldo a favor usado supera el disponible.</p>}
                            {sobra > 0 && (
                                <ExcedentePago
                                    excedente={sobra}
                                    efectivo={efectivo}
                                    conCliente={!!cliente}
                                    valor={destinoExcedente}
                                    onChange={setDestinoExcedente}
                                    error={err.excedente}
                                />
                            )}
                            {err.pagos && <p className="text-xs text-red-500">{err.pagos}</p>}
                            <p
                                className={`text-sm ${falta === 0 || (sobra > 0 && excedenteOk) ? 'text-green-700' : falta > 0 ? 'text-amber-700' : 'text-red-600'}`}
                            >
                                {falta === 0
                                    ? '✓ Pago completo'
                                    : falta > 0
                                      ? `Falta cobrar ${moneda(desdeCentavos(falta))}${cliente ? ' (queda en la cuenta corriente)' : ''}`
                                      : sobra > 0 && excedenteOk
                                        ? `✓ Pago completo · ${textoExcedente(destinoExcedente, sobra)}`
                                        : `Sobran ${moneda(desdeCentavos(-falta))}`}
                            </p>
                        </fieldset>

                        <Campo label="Observaciones" error={err.observaciones}>
                            <textarea
                                value={data.observaciones}
                                onChange={(e) => setData('observaciones', e.target.value)}
                                rows={2}
                                className={`${inputClase} h-auto py-2`}
                            />
                        </Campo>

                        <button
                            type="button"
                            onClick={() => setConfirmando(true)}
                            disabled={
                                items.length === 0 ||
                                sinPrecio ||
                                faltaConteo ||
                                (falta < 0 && (sobra === 0 || !excedenteOk)) ||
                                (!cliente && falta > 0) ||
                                usadoSaldo > aFavor ||
                                eleccionIncompleta(impuesto) ||
                                faltaLlegada(pagos, pide_llegada)
                            }
                            className={`${botonPrimario} w-full`}
                        >
                            Revisar y confirmar
                        </button>
                        {!cliente && falta > 0 && items.length > 0 && (
                            <p className="text-xs text-gray-500">Sin cliente, la venta se cobra completa.</p>
                        )}
                    </section>
                </aside>
            </div>

            <Modal abierto={confirmando} titulo="Confirmar venta" onClose={() => setConfirmando(false)}>
                <div className="space-y-3 text-sm">
                    <ul className="divide-y divide-gray-100">
                        {items.map((i) => (
                            <li key={i.producto.clave} className="flex justify-between gap-2 py-1">
                                <span>
                                    {i.cantidad} × {i.producto.nombre}
                                </span>
                                <span>{moneda(desdeCentavos(centavos(precioItem(i)) * i.cantidad))}</span>
                            </li>
                        ))}
                    </ul>
                    {desc > 0 && (
                        <p className="flex justify-between text-gray-600">
                            <span>Descuento ({data.descuento_motivo || 'sin motivo'})</span>
                            <span>− {moneda(desdeCentavos(desc))}</span>
                        </p>
                    )}
                    {desglose && (
                        <p className="flex justify-between text-gray-600">
                            <span>Neto {moneda(desdeCentavos(desglose.neto))} + impuesto</span>
                            <span>{moneda(desdeCentavos(desglose.impuesto))}</span>
                        </p>
                    )}
                    <p className="flex justify-between text-base font-semibold">
                        <span>Total</span>
                        <span>{moneda(desdeCentavos(total))}</span>
                    </p>
                    <AvisoMargen margen={margen} />
                    <p>Cliente: {cliente?.nombre ?? 'Sin cliente'}</p>
                    <p>
                        Pago:{' '}
                        {pagos
                            .filter((p) => p.importe.trim() !== '')
                            .map(
                                (p) =>
                                    `${p.medio === 'saldo' ? 'Saldo a favor' : medios[p.medio]} ${moneda(importeDesdeEntrada(p.importe) ?? '0')}${textoCuenta(cuentas_cobro, p.medio, p.cuenta_financiera_id)}${p.medio === MEDIO_TRANSFERENCIA ? textoLlegada(p.llegada) : ''}`,
                            )
                            .join(' + ') || 'sin pago ahora'}
                        {falta > 0 && ` · queda debiendo ${moneda(desdeCentavos(falta))}`}
                    </p>
                    {sobra > 0 && (
                        <p className="rounded-lg bg-gray-50 px-3 py-2 font-medium text-gray-800">{textoExcedente(destinoExcedente, sobra)}</p>
                    )}
                    <p className="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">
                        Al confirmar se descuenta el stock. Una venta confirmada no se borra: se anula o se devuelve.
                    </p>
                    {Object.keys(err).length > 0 && <p className="text-sm text-red-600">{Object.values(err)[0]}</p>}
                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <button type="button" onClick={() => setConfirmando(false)} className={botonSecundario}>
                            Volver
                        </button>
                        <button type="button" onClick={confirmar} disabled={processing} className={botonPrimario}>
                            {processing ? 'Confirmando…' : 'Confirmar venta'}
                        </button>
                    </div>
                </div>
            </Modal>
        </AdminLayout>
    );
}
