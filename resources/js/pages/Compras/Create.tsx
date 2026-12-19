/**
 * Nueva compra (/panel/compras/nueva): compra de mercadería a un proveedor, en un solo lugar.
 *
 * Proveedor (o uno nuevo), ítems con su costo (o un artículo nuevo), «Ingresar al stock», y si se pagó en el momento o
 * queda en Por pagar. Con un pedido elegido, lo que entra queda reservado para ese cliente. Es la misma compra que se
 * carga en la cuenta del proveedor (allí se revierte).
 */
import { Link, router, useForm } from '@inertiajs/react';
import { Trash2 } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { route } from 'ziggy-js';
import {
    AvisoExito,
    Campo,
    botonPrimario,
    botonSecundario,
    inputClase,
} from '@/components/clientes/ui';
import { AltaRapida } from '@/components/finanzas/CompraRetiro';
import { Opciones } from '@/components/finanzas/Comun';
import DesgloseImpuesto, {
    eleccionIncompleta,
} from '@/components/finanzas/DesgloseImpuesto';
import type {
    AlicuotaOpcion,
    ModoImporte,
} from '@/components/finanzas/DesgloseImpuesto';
import BuscadorProducto from '@/components/operaciones/BuscadorProducto';
import SelectorProveedor from '@/components/ordenes/SelectorProveedor';
import type { ProveedorElegido } from '@/components/ordenes/SelectorProveedor';
import AdminLayout from '@/layouts/AdminLayout';
import { soloImporte } from '@/lib/importe';
import { usePuede } from '@/lib/permisos';
import { moneda } from '@/types/clientes';
import type { MarcaOpcion } from '@/types/inventario';
import { centavos, importeDesdeEntrada } from '@/types/operaciones';

type Opcion = { valor: string; texto: string };
type Linea = {
    tipo: string;
    id: number;
    descripcion: string;
    cantidad: number;
    costo_unitario: string;
    /** Precio de venta con este proveedor (solo artículos; vacío = no se cambia). */
    precio_venta: string;
};
type PedidoAbierto = {
    id: number;
    numero: string;
    cliente: string;
    items: string;
};

type Props = {
    opciones: { comprobantes: Opcion[]; medios: Opcion[] };
    ahora: string;
    alicuotas: AlicuotaOpcion[];
    /** Pedidos abiertos (null = base sin pedidos). */
    pedidos: PedidoAbierto[] | null;
    /** Pedido elegido (desde la ficha del pedido): sus artículos pendientes ya vienen cargados. */
    pedido: {
        id: number;
        numero: string;
        cliente: string;
        lineas: Omit<Linea, 'costo_unitario' | 'precio_venta'>[];
        /** Proveedor elegido en el pedido (si todo lo que falta es de uno solo). */
        proveedor: ProveedorElegido | null;
    } | null;
    categorias: Record<string, string> | null;
    marcas: MarcaOpcion[];
};

export default function Create({
    opciones,
    ahora,
    alicuotas,
    pedidos,
    pedido,
    categorias,
    marcas,
}: Props) {
    const [proveedor, setProveedor] = useState<ProveedorElegido | null>(
        pedido?.proveedor ?? null,
    );
    const [altaRapida, setAltaRapida] = useState(false);
    // Precio de venta por línea: solo quien puede cambiar precios (el servidor lo controla igual).
    const cambiaPrecios = usePuede()('inventario.valores');
    const form = useForm<{
        pedido_id: number | null;
        fecha: string;
        vencimiento: string;
        comprobante_tipo: string;
        comprobante_numero: string;
        descripcion: string;
        importe: string;
        lineas: Linea[];
        alicuota_id: string;
        importe_modo: ModoImporte;
        ingresar_stock: boolean;
        pagar_ahora: string;
    }>({
        pedido_id: pedido?.id ?? null,
        fecha: ahora,
        vencimiento: '',
        comprobante_tipo: 'factura',
        comprobante_numero: '',
        descripcion: pedido
            ? `Para el pedido ${pedido.numero} (${pedido.cliente})`
            : '',
        importe: '',
        lineas: (pedido?.lineas ?? []).map((l) => ({
            ...l,
            costo_unitario: '',
            precio_venta: '',
        })),
        alicuota_id: '',
        importe_modo: '',
        ingresar_stock: true,
        pagar_ahora: '',
    });
    const errores = form.errors as Record<string, string>;
    form.transform((d) => ({
        ...d,
        proveedor_id: proveedor?.id ?? null,
        ingresar_stock: d.ingresar_stock && d.lineas.length > 0,
    }));
    const totalLineas = form.data.lineas.reduce(
        (a, l) =>
            a +
            l.cantidad * centavos(importeDesdeEntrada(l.costo_unitario) ?? '0'),
        0,
    );
    const cambiarLinea = (i: number, c: Partial<Linea>) =>
        form.setData(
            'lineas',
            form.data.lineas.map((l, j) => (j === i ? { ...l, ...c } : l)),
        );
    const agregar = (l: Omit<Linea, 'costo_unitario' | 'precio_venta'>) =>
        form.setData('lineas', [
            ...form.data.lineas,
            { ...l, costo_unitario: '', precio_venta: '' },
        ]);
    // Precio de venta y costo que ya tiene cada artículo con este proveedor: completan lo que está vacío.
    const consultados = useRef(new Set<string>());
    const articulosIds = form.data.lineas
        .filter((l) => l.tipo === 'articulo')
        .map((l) => l.id)
        .join(',');
    useEffect(() => {
        if (!proveedor || articulosIds === '') {
            return;
        }
        const faltan = articulosIds
            .split(',')
            .filter((id) => !consultados.current.has(`${proveedor.id}-${id}`));
        if (faltan.length === 0) {
            return;
        }
        faltan.forEach((id) =>
            consultados.current.add(`${proveedor.id}-${id}`),
        );
        fetch(
            route('panel.compras.precios_proveedor', {
                proveedor_id: proveedor.id,
                articulos: faltan,
            }),
            {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            },
        )
            .then((r) => (r.ok ? r.json() : {}))
            .then(
                (
                    datos: Record<
                        string,
                        { precio: string | null; costo: string | null }
                    >,
                ) =>
                    form.setData((d) => ({
                        ...d,
                        lineas: d.lineas.map((l) => {
                            const v =
                                l.tipo === 'articulo' ? datos[l.id] : undefined;
                            if (!v) {
                                return l;
                            }
                            return {
                                ...l,
                                precio_venta:
                                    l.precio_venta === '' && v.precio
                                        ? v.precio.replace('.', ',')
                                        : l.precio_venta,
                                costo_unitario:
                                    l.costo_unitario === '' && v.costo
                                        ? v.costo.replace('.', ',')
                                        : l.costo_unitario,
                            };
                        }),
                    })),
            )
            .catch(() => undefined);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [proveedor?.id, articulosIds]);
    const enviar = () => form.post(route('panel.compras.store'));

    return (
        <AdminLayout title="Nueva compra">
            <AvisoExito />
            <div className="mx-auto max-w-4xl space-y-4">
                <section className="space-y-3 rounded-2xl border border-gray-200 bg-white p-5">
                    <div className="flex items-center justify-between gap-2">
                        <h1 className="text-lg font-semibold text-gray-800">
                            Nueva compra
                        </h1>
                        <Link
                            href={route('panel.compras.index')}
                            className={botonSecundario}
                        >
                            Ver compras
                        </Link>
                    </div>
                    <p className="text-sm text-gray-600">
                        Mercadería que se le compró a un proveedor. Entra al
                        stock y queda en su cuenta: pagada ahora o en «Por
                        pagar».
                    </p>
                    {pedidos !== null && (
                        <Campo
                            label="¿Es para un pedido de un cliente? (opcional)"
                            error={errores.pedido_id}
                        >
                            <select
                                value={form.data.pedido_id ?? ''}
                                onChange={(e) =>
                                    router.get(
                                        route('panel.compras.create'),
                                        e.target.value
                                            ? { pedido: e.target.value }
                                            : {},
                                    )
                                }
                                className={inputClase}
                            >
                                <option value="">No, es para el stock</option>
                                {pedidos.map((p) => (
                                    <option key={p.id} value={p.id}>
                                        {p.numero} · {p.cliente} · {p.items}
                                    </option>
                                ))}
                            </select>
                        </Campo>
                    )}
                    {pedido && (
                        <p className="rounded-lg bg-sky-50 px-3 py-2 text-xs text-sky-800">
                            Lo que entre de estos artículos queda reservado para{' '}
                            {pedido.cliente} (pedido {pedido.numero}).
                        </p>
                    )}
                    <div>
                        <p className="mb-1 text-sm font-medium text-gray-700">
                            Proveedor
                        </p>
                        <SelectorProveedor
                            valor={proveedor}
                            onChange={setProveedor}
                            error={errores.proveedor_id}
                            urlBuscar="panel.compras.proveedores"
                            urlCrear="panel.compras.proveedor_nuevo"
                        />
                    </div>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Campo label="Fecha" error={errores.fecha}>
                            <input
                                type="datetime-local"
                                value={form.data.fecha}
                                max={ahora}
                                onChange={(e) =>
                                    form.setData('fecha', e.target.value)
                                }
                                className={inputClase}
                            />
                        </Campo>
                        <Campo
                            label="Vencimiento del pago (opcional)"
                            error={errores.vencimiento}
                        >
                            <input
                                type="date"
                                value={form.data.vencimiento}
                                onChange={(e) =>
                                    form.setData('vencimiento', e.target.value)
                                }
                                className={inputClase}
                            />
                        </Campo>
                        <Campo
                            label="Comprobante"
                            error={errores.comprobante_tipo}
                        >
                            <select
                                value={form.data.comprobante_tipo}
                                onChange={(e) =>
                                    form.setData(
                                        'comprobante_tipo',
                                        e.target.value,
                                    )
                                }
                                className={inputClase}
                            >
                                <Opciones
                                    opciones={opciones.comprobantes}
                                    vacia="Sin comprobante"
                                />
                            </select>
                        </Campo>
                        <Campo
                            label="N.º de comprobante"
                            error={errores.comprobante_numero}
                        >
                            <input
                                value={form.data.comprobante_numero}
                                onChange={(e) =>
                                    form.setData(
                                        'comprobante_numero',
                                        e.target.value,
                                    )
                                }
                                maxLength={60}
                                className={inputClase}
                            />
                        </Campo>
                    </div>
                    <Campo
                        label="Descripción (opcional)"
                        error={errores.descripcion}
                    >
                        <input
                            value={form.data.descripcion}
                            onChange={(e) =>
                                form.setData('descripcion', e.target.value)
                            }
                            maxLength={255}
                            className={inputClase}
                        />
                    </Campo>
                </section>

                <section className="space-y-3 rounded-2xl border border-gray-200 bg-white p-5">
                    <h2 className="text-base font-semibold text-gray-800">
                        Qué se compró
                    </h2>
                    <label className="flex items-center gap-2 text-sm text-gray-700">
                        <input
                            type="checkbox"
                            checked={form.data.ingresar_stock}
                            onChange={(e) =>
                                form.setData('ingresar_stock', e.target.checked)
                            }
                            className="rounded border-gray-300"
                        />
                        Ingresar los ítems al stock (desmarcalo si ya los
                        cargaste en Inventario)
                    </label>
                    {errores.lineas && (
                        <p className="text-xs text-red-600">{errores.lineas}</p>
                    )}
                    <BuscadorProducto
                        permitirSinStock
                        placeholder="Agregar módulo, repuesto o equipo…"
                        onElegir={(p) =>
                            agregar({
                                tipo: p.tipo,
                                id: p.id,
                                descripcion: p.nombre,
                                cantidad: 1,
                            })
                        }
                    />
                    {altaRapida ? (
                        <AltaRapida
                            url={route('panel.compras.articulo_nuevo')}
                            marcas={marcas}
                            categorias={categorias}
                            onCancelar={() => setAltaRapida(false)}
                            onCreado={(a) => {
                                setAltaRapida(false);
                                agregar({
                                    tipo: 'articulo',
                                    id: a.id,
                                    descripcion: a.nombre,
                                    cantidad: 1,
                                });
                            }}
                        />
                    ) : (
                        <button
                            type="button"
                            onClick={() => setAltaRapida(true)}
                            className="text-xs font-medium text-brand-600 underline"
                        >
                            + No está en el inventario: crear el artículo
                        </button>
                    )}
                    {form.data.lineas.length > 0 && (
                        <ul className="divide-y divide-gray-100 rounded-lg border border-gray-200">
                            {form.data.lineas.map((l, i) => (
                                <li
                                    key={`${l.tipo}-${l.id}-${i}`}
                                    className="flex flex-wrap items-end gap-2 px-3 py-2 text-sm"
                                >
                                    <span className="min-w-0 flex-1 basis-full font-medium text-gray-800 sm:basis-auto">
                                        {l.descripcion}
                                    </span>
                                    <label className="text-xs text-gray-500">
                                        Cantidad
                                        <input
                                            type="number"
                                            min={1}
                                            value={l.cantidad}
                                            onChange={(e) =>
                                                cambiarLinea(i, {
                                                    cantidad: Math.max(
                                                        1,
                                                        Number(
                                                            e.target.value,
                                                        ) || 1,
                                                    ),
                                                })
                                            }
                                            className={`${inputClase} h-9 w-20`}
                                        />
                                    </label>
                                    <label className="text-xs text-gray-500">
                                        Costo unitario $
                                        <input
                                            inputMode="decimal"
                                            value={l.costo_unitario}
                                            onChange={(e) =>
                                                cambiarLinea(i, {
                                                    costo_unitario: soloImporte(
                                                        e.target.value,
                                                    ),
                                                })
                                            }
                                            className={`${inputClase} h-9 w-32`}
                                        />
                                    </label>
                                    {l.tipo === 'articulo' && cambiaPrecios && (
                                        <label className="text-xs text-gray-500">
                                            Precio de venta $
                                            <input
                                                inputMode="decimal"
                                                value={l.precio_venta}
                                                placeholder="Sin cambiar"
                                                title="Precio de venta con este proveedor. Si es el preferido, también es el del artículo."
                                                onChange={(e) =>
                                                    cambiarLinea(i, {
                                                        precio_venta:
                                                            soloImporte(
                                                                e.target.value,
                                                            ),
                                                    })
                                                }
                                                className={`${inputClase} h-9 w-32`}
                                            />
                                        </label>
                                    )}
                                    <button
                                        type="button"
                                        onClick={() =>
                                            form.setData(
                                                'lineas',
                                                form.data.lineas.filter(
                                                    (_, j) => j !== i,
                                                ),
                                            )
                                        }
                                        className="flex size-9 items-center justify-center rounded-lg text-gray-500 hover:bg-gray-100"
                                        aria-label={`Quitar ${l.descripcion}`}
                                    >
                                        <Trash2
                                            className="size-4"
                                            aria-hidden
                                        />
                                    </button>
                                    {errores[`lineas.${i}.precio_venta`] && (
                                        <span className="w-full text-xs text-red-600">
                                            {
                                                errores[
                                                    `lineas.${i}.precio_venta`
                                                ]
                                            }
                                        </span>
                                    )}
                                    {errores[`lineas.${i}.costo_unitario`] && (
                                        <span className="w-full text-xs text-red-600">
                                            {
                                                errores[
                                                    `lineas.${i}.costo_unitario`
                                                ]
                                            }
                                        </span>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </section>

                <section className="space-y-3 rounded-2xl border border-gray-200 bg-white p-5">
                    <h2 className="text-base font-semibold text-gray-800">
                        Importe y pago
                    </h2>
                    <Campo
                        label="Importe total de la compra $"
                        error={errores.importe}
                    >
                        <input
                            inputMode="decimal"
                            value={form.data.importe}
                            onChange={(e) =>
                                form.setData(
                                    'importe',
                                    soloImporte(e.target.value),
                                )
                            }
                            placeholder="0,00"
                            className={inputClase}
                        />
                    </Campo>
                    {totalLineas > 0 && (
                        <p className="text-xs text-gray-600">
                            Suma de los ítems:{' '}
                            <strong className="tabular-nums">
                                {moneda((totalLineas / 100).toFixed(2))}
                            </strong>
                            <button
                                type="button"
                                className="ml-2 text-brand-600 hover:underline"
                                onClick={() =>
                                    form.setData(
                                        'importe',
                                        (totalLineas / 100)
                                            .toFixed(2)
                                            .replace('.', ','),
                                    )
                                }
                            >
                                Usar como importe
                            </button>
                        </p>
                    )}
                    <DesgloseImpuesto
                        alicuotas={alicuotas}
                        valor={{
                            alicuota_id: form.data.alicuota_id,
                            importe_modo: form.data.importe_modo,
                        }}
                        onChange={(v) => form.setData((d) => ({ ...d, ...v }))}
                        base={centavos(
                            importeDesdeEntrada(form.data.importe) ?? '0',
                        )}
                        errores={{
                            alicuota_id: errores.alicuota_id,
                            importe_modo: errores.importe_modo,
                        }}
                        nombreImporte="el importe de la compra"
                    />
                    <Campo
                        label="¿Se pagó en el momento?"
                        error={errores.pagar_ahora}
                    >
                        <select
                            value={form.data.pagar_ahora}
                            onChange={(e) =>
                                form.setData('pagar_ahora', e.target.value)
                            }
                            className={inputClase}
                        >
                            <Opciones
                                opciones={opciones.medios}
                                vacia="No: queda en Por pagar"
                            />
                        </select>
                    </Campo>
                    {Object.keys(errores).length > 0 && (
                        <p className="text-sm text-red-600">
                            {Object.values(errores)[0]}
                        </p>
                    )}
                    <div className="flex justify-end">
                        <button
                            type="button"
                            onClick={enviar}
                            disabled={
                                form.processing ||
                                !proveedor ||
                                eleccionIncompleta({
                                    alicuota_id: form.data.alicuota_id,
                                    importe_modo: form.data.importe_modo,
                                })
                            }
                            className={botonPrimario}
                        >
                            {form.processing
                                ? 'Guardando…'
                                : 'Registrar compra'}
                        </button>
                    </div>
                </section>
            </div>
        </AdminLayout>
    );
}
