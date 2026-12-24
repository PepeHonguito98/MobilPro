/**
 * Lista de compras (/panel/compras/nueva): lo que hay que salir a comprar ahora, para el stock, para una orden (lo pide
 * el técnico desde la orden) o para un pedido de cliente (lo suma el pedido).
 *
 * - Cada renglón: unidades, qué (artículo del inventario o texto), para quién y el proveedor (se elige por artículo).
 * - «Tomar la lista»: recién ahí se elige quién va y cómo se paga. Efectivo (por defecto): cuánto se le da y de dónde
 *   (la caja y/o una o varias cuentas); queda a rendir por quien va. Transferencia: se anota al volver.
 * - Al tomarla nace la orden de compra en curso (OC-…): se cierra al volver con lo comprado y lo no comprado.
 * - Una compra ya hecha, con su comprobante, se anota aparte («Anotar una compra ya hecha»).
 */
import { Link, router, useForm } from '@inertiajs/react';
import { Check, History, MessageCircle, ShoppingCart, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { AvisoExito, botonPrimario, botonSecundario, Campo, inputClase } from '@/components/clientes/ui';
import OrdenesEnCurso from '@/components/compras/OrdenesEnCurso';
import type { ResumenOrdenesCompra } from '@/components/compras/OrdenesEnCurso';
import type { CuentaPagoOpcion } from '@/components/finanzas/CuentaPago';
import BuscadorProducto from '@/components/operaciones/BuscadorProducto';
import SelectorProveedor from '@/components/ordenes/SelectorProveedor';
import type { ProveedorElegido } from '@/components/ordenes/SelectorProveedor';
import AdminLayout from '@/layouts/AdminLayout';
import { soloImporte } from '@/lib/importe';
import { usePuede } from '@/lib/permisos';
import { moneda } from '@/types/clientes';
import { centavos, desdeCentavos, importeDesdeEntrada } from '@/types/operaciones';

type Props = {
    lista: ResumenOrdenesCompra;
    /** Cuentas en pesos de las que puede salir la plata (además de la caja), con su saldo. */
    cuentas: CuentaPagoOpcion[];
};

type Renglon = ResumenOrdenesCompra['abierta'][number];

/** Origen del efectivo: '' = la caja. */
type Origen = { cuenta_financiera_id: string; importe: string };

const CAJA = '';

/** Asigna el renglón a una orden abierta (por su número) o lo deja para el stock. */
function ParaOrden({ r }: { r: Renglon }) {
    const [abierto, setAbierto] = useState(false);
    const [numero, setNumero] = useState(r.orden ?? '');
    const [error, setError] = useState<string | null>(null);
    const guardar = (orden: string) =>
        router.put(
            route('panel.compras.lista.editar', r.id),
            { orden },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setAbierto(false);
                    setError(null);
                },
                onError: (e) => setError(e.orden ?? Object.values(e)[0] ?? 'No se pudo.'),
            },
        );
    if (!abierto) {
        return (
            <button type="button" onClick={() => setAbierto(true)} className="text-xs font-medium text-brand-600 hover:underline">
                {r.orden ? 'Cambiar orden' : 'Asignar a una orden'}
            </button>
        );
    }
    return (
        <span className="mt-1 flex flex-wrap items-center gap-2">
            <input
                value={numero}
                onChange={(e) => setNumero(e.target.value)}
                onKeyDown={(e) => {
                    if (e.key === 'Enter') {
                        e.preventDefault();
                        guardar(numero);
                    }
                }}
                placeholder="N.º de orden, ej. 123"
                aria-label={`Orden para ${r.descripcion}`}
                className={`${inputClase} w-44`}
                maxLength={30}
                autoFocus
            />
            <button type="button" onClick={() => guardar(numero)} className={botonSecundario}>
                Guardar
            </button>
            {r.orden && (
                <button type="button" onClick={() => guardar('')} className="text-xs text-gray-600 hover:underline">
                    Para el stock
                </button>
            )}
            <button type="button" onClick={() => setAbierto(false)} className="text-xs text-gray-500 hover:underline">
                Cancelar
            </button>
            {error && <span className="w-full text-xs text-red-600">{error}</span>}
        </span>
    );
}

function FilaLista({ r }: { r: Renglon }) {
    const [cantidad, setCantidad] = useState(String(r.cantidad));
    const verOrdenes = usePuede()('ordenes.ver');
    const guardar = (datos: Record<string, string | number | null>) =>
        router.put(route('panel.compras.lista.editar', r.id), datos, {
            preserveScroll: true,
        });
    const para = r.orden ? `Orden ${r.orden}` : r.pedido ? `Pedido ${r.pedido.numero}` : 'Stock';
    const detalle = [
        !r.inventario && 'no está en el inventario',
        r.pidio && `pidió ${r.pidio}`,
        r.nota && r.nota !== `Pedido ${r.pedido?.numero}` && r.nota,
    ]
        .filter(Boolean)
        .join(' · ');
    return (
        <li className="grid gap-2 py-3 sm:grid-cols-[5rem_1fr_14rem_auto] sm:items-start">
            <label className="flex items-center gap-2 text-sm sm:block">
                <span className="text-gray-500 sm:sr-only">Unidades</span>
                <input
                    inputMode="numeric"
                    value={cantidad}
                    onChange={(e) => setCantidad(e.target.value.replace(/\D/g, ''))}
                    onBlur={() => {
                        if (Number(cantidad) >= 1 && Number(cantidad) !== r.cantidad) guardar({ cantidad: Number(cantidad) });
                    }}
                    className={`${inputClase} w-20`}
                    aria-label={`Unidades de ${r.descripcion}`}
                />
            </label>
            <div className="min-w-0">
                <p className="font-medium break-words text-gray-800">{r.descripcion}</p>
                <p className="text-xs text-gray-500">
                    <span
                        className={`mr-1 inline-flex rounded-full px-2 py-0.5 font-medium ${r.orden ? 'bg-violet-50 text-violet-700' : r.pedido ? 'bg-sky-50 text-sky-700' : 'bg-gray-100 text-gray-600'}`}
                    >
                        Para: {r.orden && r.orden_id && verOrdenes ? (
                            <Link href={route('panel.ordenes.show', r.orden_id)} className="hover:underline">
                                {para}
                            </Link>
                        ) : (
                            para
                        )}
                    </span>
                    {detalle}
                </p>
                {verOrdenes && !r.pedido && <ParaOrden r={r} />}
            </div>
            <SelectorProveedor
                valor={r.proveedor_elegido}
                onChange={(p: ProveedorElegido | null) => guardar({ proveedor_id: p?.id ?? null })}
                urlBuscar="panel.compras.proveedores"
                urlCrear="panel.compras.proveedor_nuevo"
                soloLocales
            />
            <button
                type="button"
                onClick={() =>
                    router.delete(route('panel.compras.lista.quitar', r.id), {
                        preserveScroll: true,
                    })
                }
                className="justify-self-end rounded-lg p-2 text-gray-400 hover:bg-red-50 hover:text-red-600"
                aria-label={`Quitar ${r.descripcion} de la lista`}
                title="Quitar de la lista"
            >
                <Trash2 className="size-4" aria-hidden="true" />
            </button>
        </li>
    );
}

/** Agregar a la lista: un artículo del inventario (aunque no tenga stock) o un texto, con sus unidades y proveedor. */
function Agregar() {
    const form = useForm<{
        articulo_inventario_id: number | null;
        descripcion: string;
        cantidad: string;
        proveedor: ProveedorElegido | null;
        orden: string;
    }>({
        articulo_inventario_id: null,
        descripcion: '',
        cantidad: '1',
        proveedor: null,
        orden: '',
    });
    const verOrdenes = usePuede()('ordenes.ver');
    const [elegido, setElegido] = useState<string | null>(null);
    const limpiar = () => {
        form.reset();
        setElegido(null);
    };
    const enviar = () => {
        form.transform((d) => ({
            articulo_inventario_id: d.articulo_inventario_id,
            descripcion: d.descripcion,
            cantidad: Number(d.cantidad) || 1,
            proveedor_id: d.proveedor?.id ?? null,
            orden: d.orden.trim() || null,
        }));
        form.post(route('panel.compras.lista.agregar'), {
            preserveScroll: true,
            onSuccess: limpiar,
        });
    };
    const listo = form.data.articulo_inventario_id !== null || form.data.descripcion.trim().length >= 2;

    return (
        <div className="space-y-3 rounded-xl border border-dashed border-gray-300 p-3">
            <p className="text-sm font-medium text-gray-700">Agregar a la lista</p>
            {elegido ? (
                <p className="flex flex-wrap items-center gap-2 text-sm">
                    <span className="font-medium text-gray-800">{elegido}</span>
                    <button type="button" onClick={limpiar} className="text-xs text-brand-600 hover:underline">
                        Cambiar
                    </button>
                </p>
            ) : (
                <div className="grid gap-2 sm:grid-cols-2">
                    <BuscadorProducto
                        tipo="articulo"
                        permitirSinStock
                        placeholder="Buscar en el inventario…"
                        onElegir={(p) => {
                            setElegido(p.nombre);
                            form.setData('articulo_inventario_id', p.id);
                        }}
                    />
                    <input
                        value={form.data.descripcion}
                        onChange={(e) => form.setData('descripcion', e.target.value)}
                        className={inputClase}
                        placeholder="…o escribí qué hay que comprar"
                        maxLength={200}
                        aria-label="Qué hay que comprar"
                    />
                </div>
            )}
            {form.errors.descripcion && <p className="text-xs text-red-600">{form.errors.descripcion}</p>}
            {verOrdenes && (
                <Campo label="Para la orden (opcional)" ayuda="Vacío = para el stock. Alcanza con los últimos números." error={form.errors.orden}>
                    <input
                        value={form.data.orden}
                        onChange={(e) => form.setData('orden', e.target.value)}
                        className={`${inputClase} sm:w-56`}
                        placeholder="Ej.: 123 u OR-F-000123"
                        maxLength={30}
                    />
                </Campo>
            )}
            <div className="grid gap-2 sm:grid-cols-[6rem_1fr_auto] sm:items-end">
                <Campo label="Unidades" error={form.errors.cantidad}>
                    <input
                        inputMode="numeric"
                        value={form.data.cantidad}
                        onChange={(e) => form.setData('cantidad', e.target.value.replace(/\D/g, ''))}
                        className={inputClase}
                    />
                </Campo>
                <div>
                    <SelectorProveedor
                        valor={form.data.proveedor}
                        onChange={(p) => form.setData('proveedor', p)}
                        urlBuscar="panel.compras.proveedores"
                        urlCrear="panel.compras.proveedor_nuevo"
                        soloLocales
                    />
                </div>
                <button type="button" onClick={enviar} disabled={form.processing || !listo} className={botonPrimario}>
                    Agregar
                </button>
            </div>
        </div>
    );
}

/** De dónde sale el efectivo: la caja y/o cuentas, cada una con su importe. */
function Origenes({
    cuentas,
    origenes,
    onChange,
    errores,
}: {
    cuentas: CuentaPagoOpcion[];
    origenes: Origen[];
    onChange: (o: Origen[]) => void;
    errores: Record<string, string | undefined>;
}) {
    const opciones: {
        valor: string;
        texto: string;
        color?: string;
        saldo: string | null;
    }[] = [
        {
            valor: CAJA,
            texto: 'Caja (efectivo)',
            color: '#16a34a',
            saldo: null,
        },
        ...cuentas.map((c) => ({
            valor: c.valor,
            texto: c.texto,
            color: c.color,
            saldo: c.saldo,
        })),
    ];
    const alternar = (id: string) =>
        onChange(
            origenes.some((o) => o.cuenta_financiera_id === id)
                ? origenes.filter((o) => o.cuenta_financiera_id !== id)
                : [...origenes, { cuenta_financiera_id: id, importe: '' }],
        );
    const total = origenes.reduce((s, o) => s + centavos(importeDesdeEntrada(o.importe) ?? '0'), 0);

    return (
        <div className="space-y-3">
            <p className="text-xs font-medium text-gray-600">¿De dónde sale la plata? Tocá una o varias.</p>
            <div className="grid grid-cols-2 gap-2 sm:grid-cols-3" role="group" aria-label="De dónde sale la plata">
                {opciones.map((c) => {
                    const marcada = origenes.some((o) => o.cuenta_financiera_id === c.valor);
                    return (
                        <button
                            key={c.valor || 'caja'}
                            type="button"
                            onClick={() => alternar(c.valor)}
                            aria-pressed={marcada}
                            className={`relative rounded-xl px-3 py-2 text-left text-white shadow-sm transition ${marcada ? 'ring-2 ring-gray-900 ring-offset-2' : 'opacity-60'}`}
                            style={{ backgroundColor: c.color ?? '#64748b' }}
                        >
                            <span className="block truncate pr-5 text-sm font-medium [text-shadow:0_1px_2px_rgb(0_0_0/0.35)]">{c.texto}</span>
                            {c.saldo !== null && (
                                <span className="block text-sm font-semibold tabular-nums [text-shadow:0_1px_2px_rgb(0_0_0/0.35)]">
                                    {moneda(c.saldo)}
                                </span>
                            )}
                            {marcada && <Check className="absolute top-2 right-2 size-4" aria-hidden="true" />}
                        </button>
                    );
                })}
            </div>
            {origenes.map((o, i) => {
                const c = opciones.find((x) => x.valor === o.cuenta_financiera_id);
                return (
                    <Campo
                        key={o.cuenta_financiera_id || 'caja'}
                        label={`Sale de ${c?.texto ?? 'la cuenta'} $`}
                        error={errores[`origenes.${i}.importe`] ?? errores[`origenes.${i}.cuenta_financiera_id`]}
                    >
                        <input
                            inputMode="decimal"
                            value={o.importe}
                            onChange={(e) =>
                                onChange(
                                    origenes.map((x) =>
                                        x.cuenta_financiera_id === o.cuenta_financiera_id
                                            ? {
                                                  ...x,
                                                  importe: soloImporte(e.target.value),
                                              }
                                            : x,
                                    ),
                                )
                            }
                            className={inputClase}
                            placeholder="0,00"
                        />
                    </Campo>
                );
            })}
            {origenes.length > 0 && (
                <p className="text-sm text-gray-700">
                    Se lleva: <strong className="tabular-nums">{moneda(desdeCentavos(total))}</strong>
                </p>
            )}
        </div>
    );
}

/** Tomar la lista: quién va y cómo se paga. */
function Tomar({ lista, cuentas, onCancelar }: { lista: ResumenOrdenesCompra; cuentas: CuentaPagoOpcion[]; onCancelar: () => void }) {
    const puedeRetirar = usePuede()('caja.retirar');
    const form = useForm<{
        tomada_por: string;
        medio: 'efectivo' | 'transferencia';
        origenes: Origen[];
    }>({
        tomada_por: '',
        medio: puedeRetirar ? 'efectivo' : 'transferencia',
        origenes: [],
    });
    const errores = form.errors as Record<string, string | undefined>;
    const destinatario = lista.destinatarios.find((d) => String(d.id) === form.data.tomada_por);
    // Si quien va tiene WhatsApp, se le puede mandar también por ahí (la lista escrita se copia en la orden de compra).
    const [porWhatsapp, setPorWhatsapp] = useState(true);
    const tomar = () => {
        const enviar = Boolean(destinatario?.whatsapp) && porWhatsapp;
        // La pestaña se abre en el mismo toque (si no, el navegador la bloquea), pero en blanco: el WhatsApp se carga
        // recién cuando la orden de compra quedó en curso. Si el servidor rechaza algo, se cierra y se ven los errores.
        const pestana = enviar ? window.open('', '_blank') : null;
        if (pestana) {
            pestana.opener = null;
        }
        const enlace = destinatario?.whatsapp
            ? `https://wa.me/${destinatario.whatsapp.replace(/\D/g, '')}?text=${encodeURIComponent(lista.texto)}`
            : null;
        form.transform((d) => ({
            tomada_por: d.tomada_por,
            enviada: enviar,
            medio: d.medio,
            origenes:
                d.medio === 'efectivo'
                    ? d.origenes.map((o) => ({
                          cuenta_financiera_id: o.cuenta_financiera_id || null,
                          importe: o.importe,
                      }))
                    : [],
        }));
        form.post(route('panel.compras.ordenes.store'), {
            onSuccess: () => {
                if (pestana && enlace) {
                    pestana.location.href = enlace;
                }
            },
            onError: () => pestana?.close(),
        });
    };
    // Todos los errores juntos, arriba del botón (cualquier dato que el servidor haya rechazado).
    const listaErrores = [...new Set(Object.values(errores).filter((e): e is string => Boolean(e)))];

    return (
        <section className="space-y-4 rounded-2xl border border-brand-200 bg-white p-5">
            <h2 className="text-base font-semibold text-gray-800">Tomar la lista</h2>
            {lista.destinatarios.length > 0 && (
                <Campo label="¿Quién va a comprar?" error={errores.tomada_por}>
                    <select value={form.data.tomada_por} onChange={(e) => form.setData('tomada_por', e.target.value)} className={inputClase}>
                        <option value="">Yo</option>
                        {lista.destinatarios.map((d) => (
                            <option key={d.id} value={d.id}>
                                {d.nombre}
                            </option>
                        ))}
                    </select>
                </Campo>
            )}
            {destinatario?.whatsapp && (
                <label className="flex items-center gap-2 text-sm text-gray-700">
                    <input type="checkbox" checked={porWhatsapp} onChange={(e) => setPorWhatsapp(e.target.checked)} />
                    Mandársela también por WhatsApp a {destinatario.nombre}
                </label>
            )}
            <p className="text-xs text-gray-500">
                Al tomarla se abre la orden de compra con la lista escrita para copiar y pegar, y a todos les llega el aviso de quién la tomó.
            </p>
            <fieldset>
                <legend className="mb-1 text-sm font-medium text-gray-700">¿Cómo se paga?</legend>
                <div className="flex flex-col gap-1.5 sm:flex-row sm:gap-4">
                    <label className="flex items-center gap-2 text-sm">
                        <input
                            type="radio"
                            checked={form.data.medio === 'efectivo'}
                            disabled={!puedeRetirar}
                            onChange={() => form.setData('medio', 'efectivo')}
                        />
                        Efectivo
                    </label>
                    <label className="flex items-center gap-2 text-sm">
                        <input type="radio" checked={form.data.medio === 'transferencia'} onChange={() => form.setData('medio', 'transferencia')} />
                        Transferencia
                    </label>
                </div>
                {!puedeRetirar && <p className="mt-1 text-xs text-gray-500">Para darle efectivo hace falta poder retirar de la caja.</p>}
            </fieldset>
            {form.data.medio === 'efectivo' ? (
                <>
                    <Origenes cuentas={cuentas} origenes={form.data.origenes} onChange={(o) => form.setData('origenes', o)} errores={errores} />
                    <p className="text-xs text-gray-500">Queda a rendir por quien va: al volver se carga lo comprado y el vuelto vuelve a la caja.</p>
                </>
            ) : (
                <p className="rounded-lg bg-gray-50 px-3 py-2 text-sm text-gray-600">
                    Se paga por transferencia: al volver se anota de qué cuenta salió cada pago. Lo que no se pague queda en Por pagar.
                </p>
            )}
            {listaErrores.length > 0 && (
                <div role="alert" className="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700">
                    <p className="font-medium">No se tomó la lista:</p>
                    <ul className="list-disc pl-5">
                        {listaErrores.map((e) => (
                            <li key={e}>{e}</li>
                        ))}
                    </ul>
                </div>
            )}
            <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                <button type="button" onClick={onCancelar} className={botonSecundario}>
                    Cancelar
                </button>
                <button type="button" onClick={tomar} disabled={form.processing} className={botonPrimario}>
                    {destinatario?.whatsapp && porWhatsapp && <MessageCircle className="size-4" aria-hidden="true" />}
                    {destinatario ? `Dársela a ${destinatario.nombre}` : 'La tomo yo'}
                </button>
            </div>
        </section>
    );
}

export default function Create({ lista, cuentas }: Props) {
    const [tomando, setTomando] = useState(false);

    return (
        <AdminLayout title="Lista de compras">
            <AvisoExito />
            <div className="mx-auto max-w-4xl space-y-4">
                <section className="space-y-3 rounded-2xl border border-gray-200 bg-white p-5">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <h1 className="text-lg font-semibold text-gray-800">Lista de compras</h1>
                        <div className="flex flex-wrap justify-end gap-2">
                            <OrdenesEnCurso resumen={lista} />
                            <Link href={route('panel.compras.ordenes.index')} className={botonSecundario}>
                                <History className="size-4" aria-hidden="true" />
                                Historial
                            </Link>
                            <Link href={route('panel.compras.anotar')} className={botonSecundario}>
                                Anotar una compra ya hecha
                            </Link>
                        </div>
                    </div>
                    <p className="text-sm text-gray-600">
                        Lo que hay que salir a comprar: para el stock, para una orden (lo piden los técnicos desde la orden) o para un pedido de un
                        cliente. El proveedor se elige en cada renglón.
                    </p>
                    {!lista.disponible ? (
                        <p className="text-sm text-amber-700">Esta base todavía no tiene la lista de compras: falta aplicar la migración.</p>
                    ) : (
                        <>
                            {lista.abierta.length === 0 ? (
                                <p className="rounded-lg bg-gray-50 px-3 py-4 text-center text-sm text-gray-500">
                                    La lista está vacía: no falta comprar nada.
                                </p>
                            ) : (
                                <ul className="divide-y divide-gray-100">
                                    {lista.abierta.map((r) => (
                                        <FilaLista key={`${r.id}-${r.cantidad}`} r={r} />
                                    ))}
                                </ul>
                            )}
                            <Agregar />
                        </>
                    )}
                </section>
                {lista.disponible &&
                    lista.abierta.length > 0 &&
                    (tomando ? (
                        <Tomar lista={lista} cuentas={cuentas} onCancelar={() => setTomando(false)} />
                    ) : (
                        <div className="flex justify-end">
                            <button type="button" onClick={() => setTomando(true)} className={`${botonPrimario} w-full sm:w-auto`}>
                                <ShoppingCart className="size-4" aria-hidden="true" />
                                Tomar la lista ({lista.abierta.length})
                            </button>
                        </div>
                    ))}
            </div>
        </AdminLayout>
    );
}
