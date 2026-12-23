/**
 * Punto de venta: /panel/ventas/nueva.
 *
 * Buscar productos (módulos y equipos), armar el carrito, cliente opcional, descuento
 * (con motivo y quién lo autoriza) y uno o varios medios de pago. Antes de guardar se
 * muestra un resumen para confirmar. Precio y stock los vuelve a controlar Laravel al
 * confirmar: el stock se descuenta en ese momento, en una sola transacción.
 *
 * Pedido (selector arriba): el cliente encarga algo que no hay. Cliente obligatorio, artículos aunque no tengan stock
 * (o uno nuevo), precio pactado editable y solo se cobra la seña. No descuenta stock: la venta se crea al entregarlo.
 */
import { Link, useForm } from '@inertiajs/react';
import { Trash2 } from 'lucide-react';
import { useEffect, useState } from 'react';
import { route } from 'ziggy-js';
import { Campo, Modal, botonPrimario, botonSecundario, inputClase } from '@/components/clientes/ui';
import AvisoMargen from '@/components/finanzas/AvisoMargen';
import DesgloseImpuesto, { SIN_IMPUESTO, calcularDesglose, eleccionIncompleta } from '@/components/finanzas/DesgloseImpuesto';
import type { AlicuotaOpcion, EleccionImpuesto } from '@/components/finanzas/DesgloseImpuesto';
import BilleteraCliente, { armarConBilletera, useBilletera } from '@/components/clientes/BilleteraCliente';
import BuscadorCliente from '@/components/operaciones/BuscadorCliente';
import BuscadorProducto from '@/components/operaciones/BuscadorProducto';
import SelectorProveedor from '@/components/ordenes/SelectorProveedor';
import type { ProveedorElegido } from '@/components/ordenes/SelectorProveedor';
import ExcedentePago, { excedenteValido, textoExcedente } from '@/components/operaciones/ExcedentePago';
import type { DestinoExcedente } from '@/components/operaciones/ExcedentePago';
import Seccion from '@/components/ui/Seccion';
import HistorialVentas from '@/components/ventas/HistorialVentas';
import AdminLayout from '@/layouts/AdminLayout';
import { moneda } from '@/types/clientes';
import { centavos, desdeCentavos, importeDesdeEntrada } from '@/types/operaciones';
import type { AvisoDeMargen, ClienteElegido, ProductoOpcion } from '@/types/operaciones';
import { enviarJson } from '@/lib/http';
import { usePuede } from '@/lib/permisos';
import { soloImporte } from '@/lib/importe';
import { cuentaElegida, DatosTransferencia, opcionesCuenta, textoCuenta } from '@/components/finanzas/LineasPago';
import { AltaRapida } from '@/components/finanzas/CompraRetiro';
import type { MarcaOpcion } from '@/types/inventario';
import { faltaLlegada, LlegadaTransferencia, MEDIO_TRANSFERENCIA, textoLlegada } from '@/components/finanzas/LlegadaTransferencia';
import type { Llegada } from '@/components/finanzas/LlegadaTransferencia';
import type { CuentaCobro } from '@/types/finanzas';

type Props = {
    medios: Record<string, string>;
    /** Cuentas financieras activas para elegir dónde entra cada pago. */
    cuentas_cobro?: CuentaCobro[];
    /** Medios cuya cuenta sin elegir sale de la categoría de lo vendido (cuenta preferida por categoría). */
    medios_por_categoria?: string[];
    /** Con transferencia hay que elegir «Ya llegó» o «Llega más tarde». */
    pide_llegada?: boolean;
    cliente: ClienteElegido | null;
    saldo_habilitado?: boolean;
    /** Complemento P01: categorías del inventario; null = base sin la migración (sin selector ni «Otro»). */
    categorias?: Record<string, string> | null;
    /** Etapa 3A: alícuotas activas para discriminar neto, impuesto y total (vacío = sin la función). */
    alicuotas?: AlicuotaOpcion[];
    /** Pedidos: muestra el selector «Venta | Pedido» (false en una base sin la migración). */
    pedidos?: boolean;
    /** Marcas para el alta rápida de un artículo en un pedido. */
    marcas?: MarcaOpcion[];
    /** «pedido» si se entró desde «Nuevo pedido». */
    modo_inicial?: 'venta' | 'pedido';
    /** Lista de compras: lo que falta del pedido puede ir a la lista abierta o a una orden de compra en curso (null sin la migración). */
    lista_compras?: { en_curso: { id: number; numero: string; tiene: string | null }[] } | null;
};

/** Complemento P01: además de artículos y equipos, la línea «Otro» (escrita a mano, sin inventario). */
type LineaProducto = Omit<ProductoOpcion, 'tipo'> & { tipo: ProductoOpcion['tipo'] | 'otro' };

/** existentes: unidades que hay antes de vender (solo si el producto está pendiente de recuento). */
/** proveedor_id: proveedor elegido (sin elegir, el stock sale del preferido); precio_lista: el precio sin elegir. */
type Item = {
    producto: LineaProducto;
    cantidad: number;
    precio: string;
    existentes?: string;
    proveedor_id?: number | null;
    precio_lista?: string | null;
    /** Pedido: proveedor elegido con el buscador (cualquiera o uno nuevo). */
    proveedor?: ProveedorElegido | null;
};

const OTRO = 'otro';
const EQUIPOS = 'equipos';

export default function Create({ medios, cuentas_cobro = [], medios_por_categoria = [], pide_llegada = false, cliente: clienteInicial, saldo_habilitado = false, categorias = null, alicuotas = [], pedidos = false, marcas = [], modo_inicial = 'venta', lista_compras = null }: Props) {
    // Pedido: el cliente encarga algo que no hay (cliente obligatorio, precio pactado y solo la seña).
    const [modo, setModo] = useState<'venta' | 'pedido'>(modo_inicial);
    const esPedido = modo === 'pedido';
    const [altaRapida, setAltaRapida] = useState(false);
    const [cliente, setCliente] = useState<ClienteElegido | null>(clienteInicial);
    const [items, setItems] = useState<Item[]>([]);
    const [descuento, setDescuento] = useState('');
    const [impuesto, setImpuesto] = useState<EleccionImpuesto>(SIN_IMPUESTO);
    // Cuenta vacía = la cuenta por defecto del medio (o «sin asignar»), igual que en el servidor.
    const [pagos, setPagos] = useState<{ medio: string; importe: string; cuenta_financiera_id?: string; llegada?: Llegada }[]>([{ medio: 'efectivo', importe: '' }]);
    const [confirmando, setConfirmando] = useState(false);
    // Pedido: lo que falta va a la lista de compras ('' = la lista abierta; si no, el id de una orden de compra en curso).
    const [aLaLista, setALaLista] = useState(true);
    const [listaDestino, setListaDestino] = useState('');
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

    const precioItem = (i: Item) => (esPedido ? (importeDesdeEntrada(i.precio) ?? '0.00') : (i.producto.precio ?? importeDesdeEntrada(i.precio) ?? '0.00'));
    const subtotal = items.reduce((s, i) => s + centavos(precioItem(i)) * i.cantidad, 0);
    const desc = esPedido ? 0 : centavos(importeDesdeEntrada(descuento) ?? '0');
    const totalBase = Math.max(subtotal - desc, 0);
    // Etapa 3A: con importe neto, el total de la venta suma el impuesto (la vista previa; el servidor vuelve a calcular).
    const desglose = esPedido ? null : calcularDesglose(totalBase, alicuotas.find((a) => String(a.id) === impuesto.alicuota_id), impuesto.importe_modo);
    const total = desglose?.total ?? totalBase;
    const pagado = pagos.reduce((s, p) => s + centavos(importeDesdeEntrada(p.importe) ?? '0'), 0);
    const falta = total - pagado;
    // Billetera del cliente como medio de pago: todo su dinero a favor, sin descontar lo que debe (el servidor vuelve a
    // verificar el disponible).
    const billetera = useBilletera(!esPedido && saldo_habilitado ? cliente?.id : null);
    const aFavor = billetera ? centavos(billetera.billetera) : 0;
    const usadoSaldo = pagos.filter((p) => p.medio === 'saldo').reduce((s, p) => s + centavos(importeDesdeEntrada(p.importe) ?? '0'), 0);
    // Pago de más (también con billetera: ahí se elige usar menos billetera o dar vuelto).
    const sobra = !esPedido && falta < 0 ? -falta : 0;
    const efectivo = pagos.filter((p) => p.medio === 'efectivo').reduce((s, p) => s + centavos(importeDesdeEntrada(p.importe) ?? '0'), 0);
    const excedenteOk = sobra === 0 || excedenteValido(destinoExcedente, sobra, efectivo, !!cliente, false, usadoSaldo);
    const opcionesMedio: [string, string][] = [
        ...Object.entries(medios),
        ...(aFavor > 0 ? ([['saldo', 'Billetera']] as [string, string][]) : []),
    ];
    const elegirCliente = (c: ClienteElegido | null) => {
        setCliente(c);
        if (!c) setDestinoExcedente((d) => (d === 'a_cuenta' ? null : d));
        // Otro cliente, otra billetera: lo que se iba a pagar con la anterior vuelve a efectivo.
        if (c?.id !== cliente?.id) setPagos((actual) => actual.map((p) => (p.medio === 'saldo' ? { ...p, medio: 'efectivo' } : p)));
    };

    const agregar = (p: ProductoOpcion) => {
        setItems((actual) => {
            const existe = actual.find((i) => i.producto.clave === p.clave);
            if (existe) {
                return actual.map((i) => (i.producto.clave === p.clave ? { ...i, cantidad: Math.min(i.cantidad + 1, maximo(i)) } : i));
            }
            return [...actual, { producto: p, cantidad: 1, precio: esPedido && p.precio ? p.precio.replace('.', ',') : '', proveedor_id: null, precio_lista: p.precio }];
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
        esPedido || i.producto.tipo === OTRO
            ? 999
            : i.producto.recuento_pendiente
              ? Math.max(1, Number(i.existentes) || 999)
              : (i.producto.stock ?? 1);
    // Elegir el proveedor de una línea (cualquiera del registro, o uno nuevo). Si el artículo ya tiene precio con él, la
    // línea pasa a tener ese precio (en un pedido, el precio pactado, que sigue editable). El stock sale primero de él.
    const elegirProveedorLinea = (n: number, p: ProveedorElegido | null) =>
        setItems((actual) =>
            actual.map((x, j) => {
                if (j !== n) return x;
                const suyo = p ? (x.producto.proveedores?.find((f) => f.id === p.id)?.precio ?? null) : null;
                if (esPedido) {
                    return { ...x, proveedor: p, proveedor_id: p?.id ?? null, precio: suyo ? suyo.replace('.', ',') : x.precio };
                }
                // Equipos y «Otro»: el proveedor solo queda anotado; el precio no cambia.
                const precio = x.producto.tipo === 'articulo' && x.precio_lista !== null ? (suyo ?? x.precio_lista ?? null) : x.producto.precio;
                return { ...x, proveedor: p, proveedor_id: p?.id ?? null, producto: { ...x.producto, precio } };
            }),
        );
    const puede = usePuede();
    const faltaConteo = !esPedido && items.some((i) => i.producto.recuento_pendiente && (i.existentes ?? '') === '');

    const cambiarModo = (nuevo: 'venta' | 'pedido') => {
        if (nuevo === modo) return;
        setModo(nuevo);
        setItems([]);
        setCategoria('');
        setAltaRapida(false);
        setDescuento('');
        setImpuesto(SIN_IMPUESTO);
        setDestinoExcedente(null);
        setPagos([{ medio: 'efectivo', importe: '' }]);
    };
    // Seña de un pedido: no puede superar el total pactado (si ya se sabe).
    const seniaDeMas = esPedido && total > 0 && pagado > total;
    const sinPrecioPactado = esPedido && items.some((i) => !importeDesdeEntrada(i.precio));

    transform(() => (esPedido ? datosPedido() : datosVenta()));
    const datosPedido = () => ({
        cliente_id: cliente?.id ?? null,
        observaciones: data.observaciones,
        lineas: items.map((i) => ({ id: i.producto.id, cantidad: i.cantidad, precio: importeDesdeEntrada(i.precio), ...(i.proveedor_id ? { proveedor_id: i.proveedor_id } : {}) })),
        pagos: pagos.filter((p) => p.importe.trim() !== ''),
        ...(lista_compras ? { a_la_lista: aLaLista, orden_compra_id: aLaLista && listaDestino !== '' ? Number(listaDestino) : null } : {}),
    });
    const datosVenta = () => ({
        ...data,
        cliente_id: cliente?.id ?? null,
        lineas: items.map((i) =>
            i.producto.tipo === OTRO
                ? {
                      tipo: OTRO,
                      descripcion: i.producto.nombre,
                      cantidad: i.cantidad,
                      precio: importeDesdeEntrada(i.precio) ?? i.precio,
                      ...(i.proveedor_id ? { proveedor_id: i.proveedor_id } : {}),
                  }
                : {
                      tipo: i.producto.tipo,
                      id: i.producto.id,
                      cantidad: i.cantidad,
                      precio: i.producto.precio === null ? i.precio : null,
                      ...(i.proveedor_id ? { proveedor_id: i.proveedor_id } : {}),
                      ...(i.producto.recuento_pendiente ? { existentes: i.existentes === '' || i.existentes === undefined ? null : Number(i.existentes) } : {}),
                  },
        ),
        descuento: descuento || '0',
        alicuota_id: impuesto.alicuota_id === '' ? null : Number(impuesto.alicuota_id),
        importe_modo: impuesto.alicuota_id === '' ? null : impuesto.importe_modo,
        pagos: pagos.filter((p) => p.importe.trim() !== ''),
        excedente: sobra > 0 ? destinoExcedente : null,
    });

    const confirmar = () =>
        post(route(esPedido ? 'panel.pedidos.store' : 'panel.ventas.store'), {
            onError: () => setConfirmando(false),
        });

    const completarPago = () => {
        if (pagos.length === 1) {
            setPagos([{ ...pagos[0], importe: desdeCentavos(total).replace('.', ',') }]);
        }
    };

    // Billetera: la línea n pasa a pagarse con la billetera por lo que alcance (lo que queda de la billetera, sin pasar
    // lo que falta cobrar). Si así no se llega al total y es la única línea, el resto va en efectivo.
    const aplicarBilletera = (lista: typeof pagos, n: number): typeof pagos =>
        armarConBilletera(lista, n, aFavor, total, (t) => centavos(importeDesdeEntrada(t) ?? '0'));
    // Botón del recuadro: el pago se arma de nuevo, primero con la billetera.
    const usarBilletera = () => setPagos(aplicarBilletera([{ medio: 'saldo', importe: '' }], 0));

    const erroresLineas = Object.entries(err).filter(([k]) => k.startsWith('lineas'));
    const sinPrecio = !esPedido && items.some((i) => i.producto.precio === null && !importeDesdeEntrada(i.precio));

    // Aviso de costo: lo calcula el servidor, así el costo no llega a quien no lo puede ver. Si falla, la venta sigue igual.
    const [margen, setMargen] = useState<AvisoDeMargen | null>(null);
    const consultaMargen =
        esPedido ||
        items.length === 0 || sinPrecio || desc > subtotal || eleccionIncompleta(impuesto)
            ? null
            : JSON.stringify({
                  lineas: items.map((i) => ({
                      tipo: i.producto.tipo,
                      id: i.producto.id,
                      descripcion: i.producto.nombre,
                      cantidad: i.cantidad,
                      precio: i.producto.precio === null ? importeDesdeEntrada(i.precio) : null,
                      ...(i.proveedor_id ? { proveedor_id: i.proveedor_id } : {}),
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
        <AdminLayout title={esPedido ? 'Nuevo pedido' : 'Nueva venta'}>
            {/* Billetera del cliente, arriba y a la vista: su dinero a favor y, aparte, lo que debe. */}
            {cliente && !esPedido && saldo_habilitado && (billetera === null || aFavor > 0 || billetera.pendientes.length > 0) && (
                <div className="mx-auto mb-4 max-w-6xl">
                    <BilleteraCliente
                        datos={billetera}
                        destacada
                        accion={
                            aFavor > 0 && (
                                <button type="button" onClick={usarBilletera} disabled={total <= 0} className={`${botonPrimario} disabled:opacity-50`}>
                                    {total > 0 ? 'Usar billetera para pagar' : 'Agregá productos para usarla'}
                                </button>
                            )
                        }
                    />
                </div>
            )}
            <div className="mx-auto grid max-w-6xl grid-cols-1 gap-4 lg:grid-cols-[1fr_22rem]">
                <div className="space-y-4">
                    <section className="rounded-2xl border border-gray-200 bg-white p-5">
                        <div className="mb-3 flex items-center justify-between">
                            <h2 className="text-lg font-semibold text-gray-800">{esPedido ? 'Nuevo pedido' : 'Nueva venta'}</h2>
                            <div className="flex flex-wrap items-center gap-2">
                                {!esPedido && puede('ventas.ver') && <HistorialVentas />}
                                <Link href={route(esPedido ? 'panel.pedidos.index' : 'panel.ventas.index')} className={botonSecundario}>
                                    Volver
                                </Link>
                            </div>
                        </div>
                        {pedidos && <SelectorModo modo={modo} onChange={cambiarModo} />}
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
                                    {!esPedido && <option value={EQUIPOS}>Equipos a la venta</option>}
                                    {!esPedido && <option value={OTRO}>Otro (escribir descripción)</option>}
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
                                tipo={esPedido ? 'articulo' : categoria === EQUIPOS ? 'equipo' : categoria ? 'articulo' : undefined}
                                categoria={categoria && categoria !== EQUIPOS ? categoria : undefined}
                                permitirSinStock={esPedido}
                                placeholder={esPedido ? 'Buscar el artículo que pide (aunque no haya stock)…' : undefined}
                            />
                        )}
                        {altaRapida && (
                            <div className="mt-2">
                                {/* V1: en una venta, el artículo está en el local pero nunca se cargó: nace con sus unidades. */}
                                <AltaRapida
                                    url={route(esPedido ? 'panel.pedidos.articulo_nuevo' : 'panel.ventas.articulo_nuevo')}
                                    marcas={marcas}
                                    categorias={categorias}
                                    conStock={!esPedido}
                                    onCancelar={() => setAltaRapida(false)}
                                    onCreado={(a) => {
                                        setAltaRapida(false);
                                        agregar({
                                            clave: `articulo:${a.id}`,
                                            tipo: 'articulo',
                                            id: a.id,
                                            nombre: a.nombre,
                                            detalle: '',
                                            precio: esPedido ? null : (a.precio ?? null),
                                            ver_precio: true,
                                            stock: esPedido ? 0 : (a.stock ?? 0),
                                            disponible: !esPedido && (a.stock ?? 0) > 0,
                                            aviso: null,
                                        });
                                    }}
                                />
                            </div>
                        )}
                        {!altaRapida && (
                            <button type="button" onClick={() => setAltaRapida(true)} className="mt-2 text-xs font-medium text-brand-600 underline">
                                + No está en el inventario: crear el artículo
                            </button>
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
                                                    : `${i.producto.categoria ?? (i.producto.tipo === 'equipo' ? 'Equipo' : 'Módulo')} · stock ${i.producto.stock ?? 0}`}
                                                {i.producto.detalle && ` · ${i.producto.detalle}`}
                                            </p>
                                            <div className="mt-1 max-w-xs text-xs">
                                                <SelectorProveedor
                                                    valor={i.proveedor ?? null}
                                                    onChange={(p) => elegirProveedorLinea(n, p)}
                                                    urlBuscar="panel.pedidos.proveedores"
                                                    urlCrear="panel.pedidos.proveedor_nuevo"
                                                />
                                            </div>
                                            {(i.producto.proveedores?.length ?? 0) > 0 && (
                                                <p className="mt-1 text-[11px] text-gray-500">
                                                    Stock por proveedor:{' '}
                                                    {i.producto.proveedores!.map((f) => `${f.preferido ? '★ ' : ''}${f.nombre} ${f.stock}`).join(' · ')}
                                                </p>
                                            )}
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
                                            {esPedido ? (
                                                <label className="text-xs text-gray-500">
                                                    Precio pactado $ (c/u)
                                                    <input
                                                        value={i.precio}
                                                        onChange={(e) => setItems(items.map((x, j) => (j === n ? { ...x, precio: soloImporte(e.target.value) } : x)))}
                                                        inputMode="decimal"
                                                        placeholder="A definir"
                                                        className={inputClase}
                                                    />
                                                </label>
                                            ) : i.producto.precio !== null ? (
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
                                        {!esPedido && i.producto.recuento_pendiente && (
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
                        key={modo}
                        titulo="Cliente"
                        ayuda={esPedido ? 'Obligatorio: el pedido y la seña quedan a su nombre.' : 'Opcional. Hace falta para vender en cuenta corriente.'}
                        abierta={esPedido || cliente !== null}
                        conError={Boolean(err.cliente_id)}
                        resumen={cliente?.nombre ?? 'Consumidor final'}
                    >
                        <BuscadorCliente valor={cliente} onChange={elegirCliente} error={err.cliente_id} opcional={!esPedido} />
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
                        {!esPedido && (
                            <Campo label="Descuento $" error={err.descuento}>
                                <input
                                    value={descuento}
                                    onChange={(e) => setDescuento(soloImporte(e.target.value))}
                                    inputMode="decimal"
                                    placeholder="0"
                                    className={inputClase}
                                />
                            </Campo>
                        )}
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
                        {!esPedido && (
                            <DesgloseImpuesto
                                alicuotas={alicuotas}
                                valor={impuesto}
                                onChange={setImpuesto}
                                base={totalBase}
                                errores={{ alicuota_id: err.alicuota_id, importe_modo: err.importe_modo }}
                                nombreImporte="el total de la venta"
                            />
                        )}
                        <p className="flex justify-between border-t border-gray-200 pt-2 text-lg font-semibold text-gray-800">
                            <span>{esPedido ? 'Total pactado' : 'Total'}</span>
                            <span>{sinPrecioPactado ? 'A definir' : moneda(desdeCentavos(total))}</span>
                        </p>

                        {!esPedido && <AvisoMargen margen={margen} />}

                        <fieldset className="space-y-2">
                            <legend className="text-sm font-medium text-gray-700">{esPedido ? 'Seña (opcional)' : 'Pago'}</legend>
                            {pagos.map((p, n) => (
                                <div key={n} className="grid grid-cols-[1fr_1fr_auto] gap-2">
                                    <select
                                        value={p.medio}
                                        onChange={(e) =>
                                            setPagos(
                                                e.target.value === 'saldo'
                                                    ? aplicarBilletera(pagos, n)
                                                    : pagos.map((x, j) => (j === n ? { ...x, medio: e.target.value, cuenta_financiera_id: '', llegada: '' as Llegada } : x)),
                                            )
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
                                    {opcionesCuenta(cuentas_cobro, p.medio, medios_por_categoria.includes(p.medio)).length > 0 && (
                                        <select
                                            value={p.cuenta_financiera_id ?? ''}
                                            onChange={(e) => setPagos(pagos.map((x, j) => (j === n ? { ...x, cuenta_financiera_id: e.target.value } : x)))}
                                            aria-label="Cuenta donde entra el pago"
                                            className={`${inputClase} col-span-2`}
                                        >
                                            {opcionesCuenta(cuentas_cobro, p.medio, medios_por_categoria.includes(p.medio)).map((o) => (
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
                                {!esPedido && pagos.length === 1 && total > 0 && (
                                    <button type="button" onClick={completarPago} className="text-xs font-medium text-brand-600 underline">
                                        Cobrar el total
                                    </button>
                                )}
                            </div>
                            {usadoSaldo > aFavor && <p className="text-xs text-red-500">Lo que se paga con la billetera supera lo disponible.</p>}
                            {sobra > 0 && (
                                <ExcedentePago
                                    excedente={sobra}
                                    efectivo={efectivo}
                                    conCliente={!!cliente}
                                    valor={destinoExcedente}
                                    onChange={setDestinoExcedente}
                                    billetera={usadoSaldo}
                                    error={err.excedente}
                                />
                            )}
                            {err.pagos && <p className="text-xs text-red-500">{err.pagos}</p>}
                            {esPedido && <TextoSenia pagado={pagado} total={sinPrecioPactado ? 0 : total} deMas={seniaDeMas} />}
                            <p
                                hidden={esPedido}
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

                        {esPedido && lista_compras && (
                            <div className="space-y-2 rounded-lg border border-gray-200 p-3">
                                <label className="flex items-start gap-2 text-sm text-gray-700">
                                    <input type="checkbox" checked={aLaLista} onChange={(e) => setALaLista(e.target.checked)} className="mt-0.5" />
                                    <span>Agregar lo que falta a la lista de compras</span>
                                </label>
                                {aLaLista && lista_compras.en_curso.length > 0 && (
                                    <Campo label="¿A qué lista?">
                                        <select value={listaDestino} onChange={(e) => setListaDestino(e.target.value)} className={inputClase}>
                                            <option value="">La lista abierta (la próxima que se tome)</option>
                                            {lista_compras.en_curso.map((oc) => (
                                                <option key={oc.id} value={oc.id}>
                                                    {oc.numero} en curso{oc.tiene ? ` (la tiene ${oc.tiene})` : ''}
                                                </option>
                                            ))}
                                        </select>
                                    </Campo>
                                )}
                            </div>
                        )}
                        <button
                            type="button"
                            onClick={() => setConfirmando(true)}
                            disabled={
                                (esPedido && (!cliente || seniaDeMas)) ||
                                items.length === 0 ||
                                sinPrecio ||
                                faltaConteo ||
                                (!esPedido && falta < 0 && (sobra === 0 || !excedenteOk)) ||
                                (!esPedido && !cliente && falta > 0) ||
                                usadoSaldo > aFavor ||
                                eleccionIncompleta(impuesto) ||
                                faltaLlegada(pagos, pide_llegada)
                            }
                            className={`${botonPrimario} w-full`}
                        >
                            Revisar y confirmar
                        </button>
                        {esPedido && !cliente && items.length > 0 && <p className="text-xs text-gray-500">Elegí el cliente del pedido.</p>}
                        {!esPedido && !cliente && falta > 0 && items.length > 0 && (
                            <p className="text-xs text-gray-500">Sin cliente, la venta se cobra completa.</p>
                        )}
                    </section>
                </aside>
            </div>

            <Modal abierto={confirmando} titulo={esPedido ? 'Confirmar pedido' : 'Confirmar venta'} onClose={() => setConfirmando(false)}>
                <div className="space-y-3 text-sm">
                    <ul className="divide-y divide-gray-100">
                        {items.map((i) => (
                            <li key={i.producto.clave} className="flex justify-between gap-2 py-1">
                                <span>
                                    {i.cantidad} × {i.producto.nombre}
                                </span>
                                <span>{esPedido && !importeDesdeEntrada(i.precio) ? 'A definir' : moneda(desdeCentavos(centavos(precioItem(i)) * i.cantidad))}</span>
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
                    {!esPedido && <AvisoMargen margen={margen} />}
                    <p>Cliente: {cliente?.nombre ?? 'Sin cliente'}</p>
                    <p>
                        {esPedido ? 'Seña' : 'Pago'}:{' '}
                        {pagos
                            .filter((p) => p.importe.trim() !== '')
                            .map(
                                (p) =>
                                    `${p.medio === 'saldo' ? 'Billetera del cliente' : medios[p.medio]} ${moneda(importeDesdeEntrada(p.importe) ?? '0')}${textoCuenta(cuentas_cobro, p.medio, p.cuenta_financiera_id, medios_por_categoria.includes(p.medio))}${p.medio === MEDIO_TRANSFERENCIA ? textoLlegada(p.llegada) : ''}`,
                            )
                            .join(' + ') || (esPedido ? 'sin seña' : 'sin pago ahora')}
                        {!esPedido && falta > 0 && ` · queda debiendo ${moneda(desdeCentavos(falta))}`}
                    </p>
                    {sobra > 0 && (
                        <p className="rounded-lg bg-gray-50 px-3 py-2 font-medium text-gray-800">{textoExcedente(destinoExcedente, sobra)}</p>
                    )}
                    <p className="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">
                        {esPedido
                            ? `No descuenta stock: lo que haya o llegue queda reservado para este cliente. La seña es opcional: entra a la caja y queda a su favor; la venta se crea al entregar.${
                                  lista_compras && aLaLista
                                      ? ` Lo que falta va a ${listaDestino ? `la ${lista_compras.en_curso.find((oc) => String(oc.id) === listaDestino)?.numero ?? 'orden de compra'} en curso` : 'la lista de compras'}.`
                                      : ''
                              }`
                            : 'Al confirmar se descuenta el stock. Una venta confirmada no se borra: se anula o se devuelve.'}
                    </p>
                    {Object.keys(err).length > 0 && <p className="text-sm text-red-600">{Object.values(err)[0]}</p>}
                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <button type="button" onClick={() => setConfirmando(false)} className={botonSecundario}>
                            Volver
                        </button>
                        <button type="button" onClick={confirmar} disabled={processing} className={botonPrimario}>
                            {processing ? 'Confirmando…' : esPedido ? 'Crear pedido' : 'Confirmar venta'}
                        </button>
                    </div>
                </div>
            </Modal>
        </AdminLayout>
    );
}

/** «Venta | Pedido»: qué se registra en esta pantalla. */
function SelectorModo({ modo, onChange }: { modo: 'venta' | 'pedido'; onChange: (m: 'venta' | 'pedido') => void }) {
    const opciones = [
        ['venta', 'Venta'],
        ['pedido', 'Pedido'],
    ] as const;

    return (
        <div className="mb-3">
            <div className="inline-flex rounded-lg border border-gray-200 bg-gray-50 p-1" role="radiogroup" aria-label="Qué se registra">
                {opciones.map(([valor, texto]) => (
                    <button
                        key={valor}
                        type="button"
                        role="radio"
                        aria-checked={modo === valor}
                        onClick={() => onChange(valor)}
                        className={`rounded-md px-4 py-1.5 text-sm font-medium ${modo === valor ? 'bg-white text-brand-700 shadow-sm' : 'text-gray-600 hover:text-gray-800'}`}
                    >
                        {texto}
                    </button>
                ))}
            </div>
            <p className="mt-1 text-xs text-gray-500">
                {modo === 'pedido'
                    ? 'Pedido: el cliente encarga algo que no hay y deja una seña. No descuenta stock; la venta se crea cuando se lo lleva.'
                    : 'Venta: se entrega ahora y descuenta el stock.'}
            </p>
        </div>
    );
}

/** Qué pasa con la seña de un pedido. Importes en centavos. */
function TextoSenia({ pagado, total, deMas }: { pagado: number; total: number; deMas: boolean }) {
    if (deMas) return <p className="text-sm text-red-600">La seña no puede superar el total pactado.</p>;
    if (pagado <= 0) return <p className="text-sm text-gray-700">Sin seña: se cobra todo al retirar.</p>;

    return (
        <p className="text-sm text-gray-700">
            Seña {moneda(desdeCentavos(pagado))}: entra a la caja y queda a favor del cliente.
            {total > 0 && ` Resta ${moneda(desdeCentavos(total - pagado))} al retirar.`}
        </p>
    );
}
