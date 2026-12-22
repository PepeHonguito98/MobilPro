/**
 * Ficha de un pedido (/panel/pedidos/{id}): lo que encargó el cliente, la seña, lo apartado del stock y las acciones.
 *
 * - «Agregar a la lista de compras» suma lo que falta a la lista de compras: al comprarlo queda reservado para el cliente.
 * - «Entregar y cobrar» crea la venta VT con el precio pactado, usa la seña y cobra el resto.
 * - «Cancelar» libera lo reservado; la seña queda a favor del cliente o se le devuelve.
 */
import { Link, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import {
    AvisoExito,
    Campo,
    Modal,
    botonPeligro,
    botonPrimario,
    botonSecundario,
    inputClase,
} from '@/components/clientes/ui';
import { Opciones } from '@/components/finanzas/Comun';
import LineasPago from '@/components/finanzas/LineasPago';
import type { LineaPago } from '@/components/finanzas/LineasPago';
import { faltaLlegada } from '@/components/finanzas/LlegadaTransferencia';
import EnviarComprobante from '@/components/ventas/EnviarComprobante';
import type { ComprobanteParaEnviar } from '@/components/ventas/EnviarComprobante';
import AdminLayout from '@/layouts/AdminLayout';
import { soloImporte } from '@/lib/importe';
import { moneda } from '@/types/clientes';
import type { CuentaCobro } from '@/types/finanzas';
import {
    centavos,
    desdeCentavos,
    importeDesdeEntrada,
} from '@/types/operaciones';

type Item = {
    id: number;
    articulo_id: number;
    descripcion: string;
    cantidad: number;
    reservado: number;
    precio: string | null;
    stock: number | null;
    /** Proveedor elegido al hacer el pedido (null = el preferido). */
    proveedor?: string | null;
    compra: {
        id: number;
        proveedor: string | null;
        proveedor_id: number;
        fecha: string;
    } | null;
};

type Pedido = {
    id: number;
    numero: string;
    fecha: string;
    estado: 'abierto' | 'entregado' | 'cancelado';
    estado_texto: string;
    situacion: string;
    cliente: { id: number; nombre: string | null };
    observaciones: string | null;
    usuario: string | null;
    items: Item[];
    total: string | null;
    senia: string;
    falta: string | null;
    venta: { id: number; numero: string } | null;
    cerrado_at: string | null;
    motivo_cancelacion: string | null;
};

type Props = {
    pedido: Pedido;
    saldo_disponible: string;
    medios: Record<string, string>;
    cuentas_cobro?: CuentaCobro[];
    pide_llegada?: boolean;
    permite: {
        cobrar: boolean;
        entregar: boolean;
        cancelar: boolean;
        comprar: boolean;
        /** Mandar lo que falta a la lista de compras (quien registra compras o quien crea pedidos). */
        a_la_lista?: boolean;
    };
    /** Órdenes de compra en curso, para sumarles lo que falta. */
    compras_en_curso?: { id: number; numero: string; tiene: string | null }[];
    /** V2: comprobante para mandarle al cliente (texto con emojis e imagen). */
    para_enviar?: ComprobanteParaEnviar;
};

const SITUACION: Record<string, string> = {
    'Esperando mercadería': 'bg-amber-100 text-amber-800',
    'Listo para retirar': 'bg-green-100 text-green-800',
    Entregado: 'bg-gray-100 text-gray-700',
    Cancelado: 'bg-red-100 text-red-700',
};

export default function PedidoShow({
    pedido,
    saldo_disponible,
    medios,
    cuentas_cobro = [],
    pide_llegada = false,
    permite,
    compras_en_curso = [],
    para_enviar,
}: Props) {
    const [enviando, setEnviando] = useState(false);
    const { errors } = usePage().props as { errors: Record<string, string> };
    // A qué lista va lo que falta: '' = la lista abierta; si no, una orden de compra en curso.
    const [listaDestino, setListaDestino] = useState('');
    const [modal, setModal] = useState<
        'senia' | 'entregar' | 'cancelar' | null
    >(null);
    const abierto = pedido.estado === 'abierto';
    const listo = pedido.situacion === 'Listo para retirar';
    const opcionesMedio = Object.entries(medios).map(([valor, texto]) => ({
        valor,
        texto,
    }));

    return (
        <AdminLayout title={`Pedido ${pedido.numero}`}>
            <AvisoExito />
            {errors.pedido && (
                <p className="mb-4 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                    {errors.pedido}
                </p>
            )}
            <div className="mx-auto max-w-5xl space-y-4">
                <section className="rounded-2xl border border-gray-200 bg-white p-5">
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <h1 className="flex flex-wrap items-center gap-2 text-xl font-semibold text-gray-800">
                                Pedido {pedido.numero}
                                <span
                                    className={`rounded-full px-2.5 py-0.5 text-xs font-semibold ${SITUACION[pedido.situacion] ?? 'bg-gray-100 text-gray-700'}`}
                                >
                                    {pedido.situacion}
                                </span>
                            </h1>
                            <p className="mt-1 text-sm text-gray-600">
                                <Link
                                    href={route(
                                        'panel.clientes.show',
                                        pedido.cliente.id,
                                    )}
                                    className="font-medium text-brand-700 hover:underline"
                                >
                                    {pedido.cliente.nombre}
                                </Link>{' '}
                                · {pedido.fecha}
                                {pedido.usuario &&
                                    ` · lo tomó ${pedido.usuario}`}
                            </p>
                            {pedido.observaciones && (
                                <p className="mt-1 text-sm whitespace-pre-line text-gray-700">
                                    {pedido.observaciones}
                                </p>
                            )}
                        </div>
                        <div className="flex flex-wrap gap-2">
                            {para_enviar && (
                                <>
                                    <button type="button" onClick={() => setEnviando(true)} className={botonSecundario}>
                                        Enviar comprobante
                                    </button>
                                    <EnviarComprobante abierto={enviando} onClose={() => setEnviando(false)} comprobante={para_enviar} />
                                </>
                            )}
                            <Link
                                href={route('panel.pedidos.index')}
                                className={botonSecundario}
                            >
                                Volver
                            </Link>
                        </div>
                    </div>
                    {pedido.venta && (
                        <p className="mt-3 rounded-lg bg-green-50 px-3 py-2 text-sm text-green-800">
                            Entregado el {pedido.cerrado_at}: se creó la venta{' '}
                            <Link
                                href={route(
                                    'panel.ventas.show',
                                    pedido.venta.id,
                                )}
                                className="font-semibold underline"
                            >
                                {pedido.venta.numero}
                            </Link>
                            .
                        </p>
                    )}
                    {pedido.estado === 'cancelado' && (
                        <p className="mt-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800">
                            Cancelado el {pedido.cerrado_at}:{' '}
                            {pedido.motivo_cancelacion}
                        </p>
                    )}
                </section>

                <section className="rounded-2xl border border-gray-200 bg-white">
                    <h2 className="border-b border-gray-200 px-5 py-3 text-base font-semibold text-gray-800">
                        Lo que encargó
                    </h2>
                    <Articulos
                        pedido={pedido}
                        editable={abierto && permite.entregar}
                        error={errors}
                    />
                </section>

                <section className="grid gap-4 md:grid-cols-[1fr_20rem]">
                    <div className="space-y-2 rounded-2xl border border-gray-200 bg-white p-5">
                        <h2 className="text-base font-semibold text-gray-800">
                            Qué falta
                        </h2>
                        {!abierto ? (
                            <p className="text-sm text-gray-600">
                                El pedido está{' '}
                                {pedido.estado_texto.toLowerCase()}.
                            </p>
                        ) : listo ? (
                            <p className="text-sm text-gray-700">
                                Ya está todo apartado para el cliente: se puede
                                entregar.
                            </p>
                        ) : (
                            <p className="text-sm text-gray-700">
                                Falta que llegue la mercadería. Con «Agregar a
                                la lista de compras» lo que falta va a la lista:
                                al comprarlo queda apartado para este pedido. Si
                                ya entró al stock por otro lado, usá «Apartar
                                del stock».
                            </p>
                        )}
                        {abierto && (
                            <div className="flex flex-wrap gap-2 pt-2">
                                {permite.a_la_lista && !listo && (
                                    <>
                                        {compras_en_curso.length > 0 && (
                                            <select
                                                value={listaDestino}
                                                onChange={(e) =>
                                                    setListaDestino(
                                                        e.target.value,
                                                    )
                                                }
                                                className={`${inputClase} w-auto`}
                                                aria-label="¿A qué lista?"
                                            >
                                                <option value="">
                                                    A la lista abierta
                                                </option>
                                                {compras_en_curso.map((oc) => (
                                                    <option
                                                        key={oc.id}
                                                        value={oc.id}
                                                    >
                                                        A la {oc.numero} en
                                                        curso
                                                        {oc.tiene
                                                            ? ` (la tiene ${oc.tiene})`
                                                            : ''}
                                                    </option>
                                                ))}
                                            </select>
                                        )}
                                        <button
                                            type="button"
                                            className={botonPrimario}
                                            onClick={() =>
                                                router.post(
                                                    route(
                                                        'panel.pedidos.a_la_lista',
                                                        pedido.id,
                                                    ),
                                                    listaDestino
                                                        ? {
                                                              orden_compra_id:
                                                                  Number(
                                                                      listaDestino,
                                                                  ),
                                                          }
                                                        : {},
                                                    { preserveScroll: true },
                                                )
                                            }
                                        >
                                            Agregar a la lista de compras
                                        </button>
                                    </>
                                )}
                                {permite.entregar && !listo && (
                                    <button
                                        type="button"
                                        className={botonSecundario}
                                        onClick={() =>
                                            router.post(
                                                route(
                                                    'panel.pedidos.reservar',
                                                    pedido.id,
                                                ),
                                                {},
                                                { preserveScroll: true },
                                            )
                                        }
                                    >
                                        Apartar del stock
                                    </button>
                                )}
                                {permite.cobrar && (
                                    <button
                                        type="button"
                                        className={botonSecundario}
                                        onClick={() => setModal('senia')}
                                    >
                                        Agregar seña
                                    </button>
                                )}
                                {permite.entregar && (
                                    <button
                                        type="button"
                                        className={botonPrimario}
                                        disabled={
                                            !listo || pedido.total === null
                                        }
                                        title={
                                            !listo
                                                ? 'Falta que llegue la mercadería'
                                                : pedido.total === null
                                                  ? 'Falta el precio pactado'
                                                  : undefined
                                        }
                                        onClick={() => setModal('entregar')}
                                    >
                                        Entregar y cobrar
                                    </button>
                                )}
                                {permite.cancelar && (
                                    <button
                                        type="button"
                                        className={botonPeligro}
                                        onClick={() => setModal('cancelar')}
                                    >
                                        Cancelar pedido
                                    </button>
                                )}
                            </div>
                        )}
                    </div>
                    <dl className="space-y-1 rounded-2xl border border-gray-200 bg-white p-5 text-sm">
                        <Fila
                            etiqueta="Total pactado"
                            valor={
                                pedido.total === null
                                    ? 'A definir'
                                    : moneda(pedido.total)
                            }
                        />
                        <Fila etiqueta="Seña" valor={moneda(pedido.senia)} />
                        {abierto && (
                            <Fila
                                etiqueta="Resta al retirar"
                                valor={
                                    pedido.falta === null
                                        ? '—'
                                        : moneda(pedido.falta)
                                }
                                fuerte
                            />
                        )}
                    </dl>
                </section>
            </div>

            {modal === 'senia' && (
                <ModalSenia
                    pedido={pedido}
                    medios={opcionesMedio}
                    cuentas={cuentas_cobro}
                    pideLlegada={pide_llegada}
                    onClose={() => setModal(null)}
                />
            )}
            {modal === 'entregar' && (
                <ModalEntregar
                    pedido={pedido}
                    saldoDisponible={saldo_disponible}
                    medios={opcionesMedio}
                    cuentas={cuentas_cobro}
                    pideLlegada={pide_llegada}
                    puedeCobrar={permite.cobrar}
                    onClose={() => setModal(null)}
                />
            )}
            {modal === 'cancelar' && (
                <ModalCancelar
                    pedido={pedido}
                    medios={opcionesMedio}
                    onClose={() => setModal(null)}
                />
            )}
        </AdminLayout>
    );
}

function Fila({
    etiqueta,
    valor,
    fuerte = false,
}: {
    etiqueta: string;
    valor: string;
    fuerte?: boolean;
}) {
    return (
        <div
            className={`flex justify-between gap-2 ${fuerte ? 'border-t border-gray-200 pt-2 text-base font-semibold text-gray-800' : 'text-gray-700'}`}
        >
            <dt>{etiqueta}</dt>
            <dd className="tabular-nums">{valor}</dd>
        </div>
    );
}

/** Artículos del pedido; con permiso y el pedido abierto, el precio pactado se puede cambiar. */
function Articulos({
    pedido,
    editable,
    error,
}: {
    pedido: Pedido;
    editable: boolean;
    error: Record<string, string>;
}) {
    const inicial = Object.fromEntries(
        pedido.items.map((i) => [
            i.id,
            i.precio ? i.precio.replace('.', ',') : '',
        ]),
    );
    const [precios, setPrecios] = useState<Record<number, string>>(inicial);
    const cambiado = pedido.items.some(
        (i) => (precios[i.id] ?? '') !== (inicial[i.id] ?? ''),
    );
    const guardar = () =>
        router.put(
            route('panel.pedidos.precios', pedido.id),
            {
                precios: Object.fromEntries(
                    Object.entries(precios).map(([id, v]) => [
                        id,
                        importeDesdeEntrada(v),
                    ]),
                ),
            },
            { preserveScroll: true },
        );

    return (
        <>
            <ul className="divide-y divide-gray-100">
                {pedido.items.map((i) => (
                    <li
                        key={i.id}
                        className="grid gap-2 px-5 py-3 text-sm sm:grid-cols-[1fr_12rem_10rem] sm:items-center"
                    >
                        <div className="min-w-0">
                            <p className="font-medium text-gray-800">
                                {i.cantidad} × {i.descripcion}
                            </p>
                            {i.proveedor && !i.compra && (
                                <p className="text-xs text-gray-500">
                                    Proveedor: {i.proveedor}
                                </p>
                            )}
                            {i.compra && (
                                <p className="text-xs text-gray-500">
                                    Comprado a {i.compra.proveedor} el{' '}
                                    {i.compra.fecha}
                                </p>
                            )}
                        </div>
                        <p
                            className={`text-xs font-medium ${i.reservado >= i.cantidad ? 'text-green-700' : 'text-amber-700'}`}
                        >
                            {pedido.estado !== 'abierto'
                                ? ''
                                : i.reservado >= i.cantidad
                                  ? `✓ Apartado (${i.reservado})`
                                  : `Apartado ${i.reservado} de ${i.cantidad} · falta que llegue`}
                        </p>
                        {editable ? (
                            <label className="text-xs text-gray-500">
                                Precio pactado $ c/u
                                <input
                                    value={precios[i.id] ?? ''}
                                    onChange={(e) =>
                                        setPrecios({
                                            ...precios,
                                            [i.id]: soloImporte(e.target.value),
                                        })
                                    }
                                    inputMode="decimal"
                                    placeholder="A definir"
                                    className={inputClase}
                                />
                                {error[`precios.${i.id}`] && (
                                    <span className="mt-1 block text-red-600">
                                        {error[`precios.${i.id}`]}
                                    </span>
                                )}
                            </label>
                        ) : (
                            <p className="text-right tabular-nums">
                                {i.precio === null
                                    ? 'A definir'
                                    : moneda(i.precio)}
                            </p>
                        )}
                    </li>
                ))}
            </ul>
            {editable && cambiado && (
                <div className="flex justify-end border-t border-gray-100 px-5 py-3">
                    <button
                        type="button"
                        onClick={guardar}
                        className={botonPrimario}
                    >
                        Guardar precios
                    </button>
                </div>
            )}
        </>
    );
}

type PropsPago = {
    pedido: Pedido;
    medios: { valor: string; texto: string }[];
    cuentas: CuentaCobro[];
    pideLlegada: boolean;
    onClose: () => void;
};

function ModalSenia({
    pedido,
    medios,
    cuentas,
    pideLlegada,
    onClose,
}: PropsPago) {
    const form = useForm<{ pagos: LineaPago[] }>({
        pagos: [{ medio: medios[0]?.valor ?? 'efectivo', importe: '' }],
    });
    const enviar = () =>
        form.post(route('panel.pedidos.senia', pedido.id), {
            preserveScroll: true,
            onSuccess: onClose,
        });

    return (
        <Modal
            abierto
            titulo={`Seña del pedido ${pedido.numero}`}
            onClose={onClose}
        >
            <div className="space-y-3">
                <p className="text-sm text-gray-600">
                    Entra a la caja y queda a favor del cliente hasta que retire
                    el pedido.
                </p>
                <LineasPago
                    lineas={form.data.pagos}
                    onChange={(l) => form.setData('pagos', l)}
                    medios={medios}
                    cuentas={cuentas}
                    pideLlegada={pideLlegada}
                    errores={form.errors as Record<string, string>}
                />
                {(form.errors as Record<string, string>).pagos && (
                    <p className="text-sm text-red-600">
                        {(form.errors as Record<string, string>).pagos}
                    </p>
                )}
                {(form.errors as Record<string, string>).pedido && (
                    <p className="text-sm text-red-600">
                        {(form.errors as Record<string, string>).pedido}
                    </p>
                )}
                <div className="flex justify-end gap-2">
                    <button
                        type="button"
                        onClick={onClose}
                        className={botonSecundario}
                    >
                        Volver
                    </button>
                    <button
                        type="button"
                        onClick={enviar}
                        disabled={
                            form.processing ||
                            faltaLlegada(form.data.pagos, pideLlegada)
                        }
                        className={botonPrimario}
                    >
                        {form.processing ? 'Guardando…' : 'Registrar seña'}
                    </button>
                </div>
            </div>
        </Modal>
    );
}

function ModalEntregar({
    pedido,
    saldoDisponible,
    medios,
    cuentas,
    pideLlegada,
    puedeCobrar,
    onClose,
}: PropsPago & { saldoDisponible: string; puedeCobrar: boolean }) {
    const total = centavos(pedido.total ?? '0');
    // La seña se usa hasta lo que el cliente tenga a favor (si debe otra cosa, es menos).
    const usa = Math.min(
        centavos(pedido.senia),
        centavos(saldoDisponible),
        total,
    );
    const resta = total - usa;
    const form = useForm<{ pagos: LineaPago[] }>({
        pagos: [
            {
                medio: medios[0]?.valor ?? 'efectivo',
                importe:
                    resta > 0 ? desdeCentavos(resta).replace('.', ',') : '',
            },
        ],
    });
    const cobrado = form.data.pagos.reduce(
        (s, p) => s + centavos(importeDesdeEntrada(p.importe) ?? '0'),
        0,
    );
    form.transform((d) => ({
        pagos: puedeCobrar
            ? d.pagos.filter((p) => p.importe.trim() !== '')
            : [],
    }));
    const enviar = () =>
        form.post(route('panel.pedidos.entregar', pedido.id), {
            preserveScroll: true,
        });
    const errores = form.errors as Record<string, string>;

    return (
        <Modal
            abierto
            titulo={`Entregar el pedido ${pedido.numero}`}
            onClose={onClose}
        >
            <div className="space-y-3 text-sm">
                <dl className="space-y-1">
                    <Fila
                        etiqueta="Total pactado"
                        valor={moneda(desdeCentavos(total))}
                    />
                    <Fila
                        etiqueta="Seña que se aplica"
                        valor={`− ${moneda(desdeCentavos(usa))}`}
                    />
                    <Fila
                        etiqueta="A cobrar ahora"
                        valor={moneda(desdeCentavos(resta))}
                        fuerte
                    />
                </dl>
                {centavos(pedido.senia) > usa && usa < total && (
                    <p className="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">
                        El cliente tiene menos dinero a favor que la seña (debe
                        otra cosa): se aplica {moneda(desdeCentavos(usa))}.
                    </p>
                )}
                {resta > 0 && puedeCobrar && (
                    <LineasPago
                        lineas={form.data.pagos}
                        onChange={(l) => form.setData('pagos', l)}
                        medios={medios}
                        cuentas={cuentas}
                        pideLlegada={pideLlegada}
                        errores={errores}
                    />
                )}
                {resta > 0 && (!puedeCobrar || cobrado < resta) && (
                    <p className="text-xs text-gray-600">
                        Lo que no se cobre ahora queda como deuda en la cuenta
                        corriente del cliente.
                    </p>
                )}
                {puedeCobrar && cobrado > resta && (
                    <p className="text-xs text-red-600">
                        Lo cobrado supera lo que resta.
                    </p>
                )}
                <p className="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">
                    Se crea la venta con el precio pactado y se descuenta el
                    stock apartado. La venta no se borra: se anula o se
                    devuelve.
                </p>
                {Object.entries(errores).map(([k, v]) => (
                    <p key={k} className="text-sm text-red-600">
                        {v}
                    </p>
                ))}
                <div className="flex justify-end gap-2">
                    <button
                        type="button"
                        onClick={onClose}
                        className={botonSecundario}
                    >
                        Volver
                    </button>
                    <button
                        type="button"
                        onClick={enviar}
                        disabled={
                            form.processing ||
                            (puedeCobrar &&
                                (cobrado > resta ||
                                    faltaLlegada(form.data.pagos, pideLlegada)))
                        }
                        className={botonPrimario}
                    >
                        {form.processing
                            ? 'Entregando…'
                            : 'Entregar y crear la venta'}
                    </button>
                </div>
            </div>
        </Modal>
    );
}

function ModalCancelar({
    pedido,
    medios,
    onClose,
}: {
    pedido: Pedido;
    medios: { valor: string; texto: string }[];
    onClose: () => void;
}) {
    const conSenia = centavos(pedido.senia) > 0;
    const form = useForm({
        motivo: '',
        senia: 'a_favor',
        medio: medios[0]?.valor ?? 'efectivo',
    });
    const enviar = () =>
        form.post(route('panel.pedidos.cancelar', pedido.id), {
            preserveScroll: true,
            onSuccess: onClose,
        });

    return (
        <Modal
            abierto
            titulo={`Cancelar el pedido ${pedido.numero}`}
            onClose={onClose}
        >
            <div className="space-y-3 text-sm">
                <p className="text-gray-600">
                    Lo apartado vuelve a quedar libre para vender.
                </p>
                <Campo label="Motivo (obligatorio)" error={form.errors.motivo}>
                    <textarea
                        value={form.data.motivo}
                        onChange={(e) => form.setData('motivo', e.target.value)}
                        rows={2}
                        className={`${inputClase} h-auto py-2`}
                    />
                </Campo>
                {conSenia && (
                    <fieldset className="space-y-2">
                        <legend className="font-medium text-gray-700">
                            Seña de {moneda(pedido.senia)}
                        </legend>
                        <label className="flex items-center gap-2">
                            <input
                                type="radio"
                                checked={form.data.senia === 'a_favor'}
                                onChange={() =>
                                    form.setData('senia', 'a_favor')
                                }
                            />
                            Queda a favor del cliente (la usa en otra compra)
                        </label>
                        <label className="flex items-center gap-2">
                            <input
                                type="radio"
                                checked={form.data.senia === 'devolver'}
                                onChange={() =>
                                    form.setData('senia', 'devolver')
                                }
                            />
                            Se le devuelve ahora (sale de la caja)
                        </label>
                        {form.data.senia === 'devolver' && (
                            <Campo
                                label="Se devuelve en"
                                error={form.errors.medio}
                            >
                                <select
                                    value={form.data.medio}
                                    onChange={(e) =>
                                        form.setData('medio', e.target.value)
                                    }
                                    className={inputClase}
                                >
                                    <Opciones opciones={medios} />
                                </select>
                            </Campo>
                        )}
                    </fieldset>
                )}
                {(form.errors as Record<string, string>).pedido && (
                    <p className="text-red-600">
                        {(form.errors as Record<string, string>).pedido}
                    </p>
                )}
                <div className="flex justify-end gap-2">
                    <button
                        type="button"
                        onClick={onClose}
                        className={botonSecundario}
                    >
                        Volver
                    </button>
                    <button
                        type="button"
                        onClick={enviar}
                        disabled={
                            form.processing ||
                            form.data.motivo.trim().length < 5
                        }
                        className={botonPeligro}
                    >
                        {form.processing ? 'Cancelando…' : 'Cancelar pedido'}
                    </button>
                </div>
            </div>
        </Modal>
    );
}
