/**
 * Cotizaciones de una orden (versionadas). Borrador → enviada → pendiente → aprobada o
 * rechazada. Solo un borrador se edita; para cambiar una aprobada se crea una versión
 * nueva que, al aprobarse, la reemplaza (y su cargo se revierte en la cuenta corriente).
 * Los totales que se ven al editar son orientativos: los calcula y guarda Laravel.
 */
import { router, useForm, usePage } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { usePuede } from '@/lib/permisos';
import { Campo, Modal, botonPrimario, botonSecundario, inputClase } from '@/components/clientes/ui';
import AvisoMargen, { margenAlEscribir } from '@/components/finanzas/AvisoMargen';
import { pedirleAClini } from '@/components/clini/ChatFlotante';
import BuscadorProducto from '@/components/operaciones/BuscadorProducto';
import { ErroresForm, Select, Tarjeta, areaClase } from '@/components/ordenes/comun';
import { moneda } from '@/types/clientes';
import { centavos, desdeCentavos, importeDesdeEntrada } from '@/types/operaciones';
import type { Cotizacion, OpcionesOrden, OrdenDetalle, ProductoOpcion } from '@/types/operaciones';
import { soloImporte } from '@/lib/importe';

const CLASE: Record<string, string> = {
    borrador: 'bg-gray-100 text-gray-700',
    enviada: 'bg-blue-50 text-blue-700',
    pendiente: 'bg-amber-50 text-amber-800',
    aprobada: 'bg-green-50 text-green-700',
    rechazada: 'bg-red-50 text-red-700',
    reemplazada: 'bg-gray-50 text-gray-400 line-through',
};

type Props = { orden: OrdenDetalle; opciones: OpcionesOrden; ahora: string; hoy: string; cerrada: boolean };

export default function Cotizaciones({ orden, opciones, ahora, hoy, cerrada }: Props) {
    const [editando, setEditando] = useState<Cotizacion | 'nueva' | null>(null);
    const [decidiendo, setDecidiendo] = useState<Cotizacion | null>(null);
    const [error, setError] = useState<string | null>(null);
    // Etapa 16B: sin "ordenes.importes" Laravel no envía precios ni totales; se muestran conceptos y cantidades.
    const puede = usePuede();
    const verImportes = puede('ordenes.importes');
    // Clini ayuda a diagnosticar y cotizar: abre el chat con el pedido escrito (la persona lo manda y confirma la propuesta).
    const conClini = puede('clini.usar') && !!(usePage().props as { clini_chat?: boolean }).clini_chat;

    const accion = (url: string, datos: Record<string, string> = {}, metodo: 'post' | 'patch' = 'post') =>
        router[metodo](url, datos, {
            preserveScroll: true,
            onError: (e) => setError(Object.values(e)[0] ?? 'No se pudo completar.'),
            onSuccess: () => setError(null),
        });

    const hayBorrador = orden.cotizaciones.some((c) => ['borrador', 'enviada', 'pendiente'].includes(c.estado));
    const hayAprobada = orden.cotizaciones.some((c) => c.estado === 'aprobada');

    return (
        <Tarjeta
            id="cotizaciones"
            titulo="Cotizaciones"
            acciones={
                !cerrada &&
                !hayBorrador && (
                    <div className="flex flex-wrap gap-2">
                        {conClini && puede('cotizaciones.crear') && (
                            <button
                                type="button"
                                onClick={() => pedirleAClini(`Ayudame a diagnosticar y cotizar la orden ${orden.numero}.`)}
                                className={botonSecundario}
                            >
                                Pedirle a Clini
                            </button>
                        )}
                        <button type="button" onClick={() => setEditando('nueva')} className={botonPrimario}>
                            {hayAprobada ? '+ Cotización adicional' : '+ Nueva cotización'}
                        </button>
                    </div>
                )
            }
        >
            {error && (
                <p role="alert" className="mb-3 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700">
                    {error}
                </p>
            )}
            {orden.recepcion.autorizacion_previa && (
                <p className="mb-3 rounded-lg border border-green-200 bg-green-50 px-3 py-2 text-sm text-green-800">
                    Autorización previa al recibir: hasta {moneda(orden.recepcion.autorizacion_previa.importe)}
                    {orden.recepcion.autorizacion_previa.detalle && ` · ${orden.recepcion.autorizacion_previa.detalle}`}
                </p>
            )}
            {orden.cotizaciones.length === 0 ? (
                <p className="text-sm text-gray-500">Todavía no hay cotizaciones.</p>
            ) : (
                <div className="space-y-4">
                    {orden.cotizaciones.map((c) => (
                        <article key={c.id} className="rounded-xl border border-gray-200">
                            <header className="flex flex-wrap items-center justify-between gap-2 border-b border-gray-100 px-4 py-2">
                                <p className="text-sm">
                                    <span className="font-semibold text-gray-800">Versión {c.version}</span>
                                    <span className={`ml-2 rounded-full px-2 py-0.5 text-xs font-medium ${CLASE[c.estado] ?? ''}`}>
                                        {c.estado_texto}
                                    </span>
                                    <span className="ml-2 text-xs text-gray-500">
                                        {c.fecha}
                                        {c.vencimiento && ` · vence ${c.vencimiento}`}
                                        {c.cotizo && ` · ${c.cotizo}`}
                                    </span>
                                </p>
                                {!cerrada && (
                                    <div className="flex flex-wrap gap-2">
                                        {c.estado === 'borrador' && (
                                            <>
                                                <button type="button" onClick={() => setEditando(c)} className={botonSecundario}>
                                                    Editar
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        accion(
                                                            route('panel.ordenes.cotizaciones.marcar', [orden.id, c.id]),
                                                            { estado: 'enviada' },
                                                            'patch',
                                                        )
                                                    }
                                                    className={botonSecundario}
                                                >
                                                    Marcar enviada
                                                </button>
                                            </>
                                        )}
                                        {['borrador', 'enviada'].includes(c.estado) && (
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    accion(
                                                        route('panel.ordenes.cotizaciones.marcar', [orden.id, c.id]),
                                                        { estado: 'pendiente' },
                                                        'patch',
                                                    )
                                                }
                                                className={botonSecundario}
                                            >
                                                Pendiente de aprobación
                                            </button>
                                        )}
                                        {['borrador', 'enviada', 'pendiente'].includes(c.estado) && (
                                            <button type="button" onClick={() => setDecidiendo(c)} className={botonPrimario}>
                                                Registrar respuesta
                                            </button>
                                        )}
                                        {c.estado === 'aprobada' && !hayBorrador && (
                                            <button
                                                type="button"
                                                onClick={() => accion(route('panel.ordenes.cotizaciones.version', [orden.id, c.id]))}
                                                className={botonSecundario}
                                            >
                                                Nueva versión
                                            </button>
                                        )}
                                    </div>
                                )}
                            </header>
                            <div className="overflow-x-auto px-4 py-2">
                                <table className="w-full text-sm">
                                    <thead>
                                        <tr className="text-left text-xs text-gray-500">
                                            <th className="py-1 font-medium">Concepto</th>
                                            <th className="py-1 text-right font-medium">Cant.</th>
                                            {verImportes && (
                                                <>
                                                    <th className="py-1 text-right font-medium">Precio</th>
                                                    <th className="py-1 text-right font-medium">Subtotal</th>
                                                </>
                                            )}
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {c.lineas.map((l, i) => (
                                            <tr key={i} className="border-t border-gray-100">
                                                <td className="py-1.5">
                                                    <span className="text-xs text-gray-500">
                                                        {opciones.tipos_linea.find((t) => t.valor === l.tipo)?.texto}
                                                    </span>{' '}
                                                    {l.descripcion}
                                                </td>
                                                <td className="py-1.5 text-right">{Number(l.cantidad).toLocaleString('es-AR')}</td>
                                                {verImportes && (
                                                    <>
                                                        <td className="py-1.5 text-right">{moneda(l.precio_unitario ?? '0')}</td>
                                                        <td className="py-1.5 text-right">{moneda(l.subtotal ?? '0')}</td>
                                                    </>
                                                )}
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                                {verImportes && c.total !== null && (
                                    <dl className="mt-2 ml-auto max-w-xs space-y-0.5 text-sm">
                                        {centavos(c.descuento) > 0 && (
                                            <div className="flex justify-between text-gray-600">
                                                <dt>Descuento</dt>
                                                <dd>− {moneda(c.descuento ?? '0')}</dd>
                                            </div>
                                        )}
                                        <div className="flex justify-between font-semibold text-gray-800">
                                            <dt>Total</dt>
                                            <dd>{moneda(c.total)}</dd>
                                        </div>
                                        {centavos(c.sena) > 0 && (
                                            <div className="flex justify-between text-gray-600">
                                                <dt>Seña pedida</dt>
                                                <dd>{moneda(c.sena ?? '0')}</dd>
                                            </div>
                                        )}
                                    </dl>
                                )}
                                {c.observaciones && <p className="mt-2 text-sm whitespace-pre-line text-gray-600">{c.observaciones}</p>}
                                {c.autorizacion && (
                                    <p
                                        className={`mt-2 rounded-lg px-3 py-2 text-sm ${c.autorizacion.decision === 'aprobada' ? 'bg-green-50 text-green-800' : 'bg-red-50 text-red-800'}`}
                                    >
                                        {c.autorizacion.decision === 'aprobada' ? '✓ Aprobada' : '✕ Rechazada'} el {c.autorizacion.fecha} por{' '}
                                        {c.autorizacion.medio}
                                        {c.autorizacion.importe && ` · importe autorizado ${moneda(c.autorizacion.importe)}`}
                                        {c.autorizacion.usuario && ` · registró ${c.autorizacion.usuario}`}
                                        {c.autorizacion.observaciones && <span className="block text-xs">{c.autorizacion.observaciones}</span>}
                                    </p>
                                )}
                            </div>
                        </article>
                    ))}
                </div>
            )}

            {editando && (
                <EditorCotizacion
                    orden={orden}
                    opciones={opciones}
                    cotizacion={editando === 'nueva' ? null : editando}
                    hoy={hoy}
                    onClose={() => setEditando(null)}
                />
            )}
            {decidiendo && <Decision orden={orden} cotizacion={decidiendo} opciones={opciones} ahora={ahora} onClose={() => setDecidiendo(null)} />}
        </Tarjeta>
    );
}

type Linea = { tipo: string; descripcion: string; cantidad: string; precio_unitario: string };

function EditorCotizacion({
    orden,
    opciones,
    cotizacion,
    hoy,
    onClose,
}: {
    orden: OrdenDetalle;
    opciones: OpcionesOrden;
    cotizacion: Cotizacion | null;
    hoy: string;
    onClose: () => void;
}) {
    const aTexto = (v: string) => (centavos(v) === 0 ? '' : v.replace(/\.00$/, '').replace('.', ','));
    const { data, setData, post, put, processing, errors, transform } = useForm({
        lineas: (cotizacion?.lineas.map((l) => ({
            tipo: l.tipo,
            descripcion: l.descripcion,
            cantidad: l.cantidad.replace(/\.00$/, '').replace('.', ','),
            precio_unitario: aTexto(l.precio_unitario ?? '0'),
        })) ?? [{ tipo: 'servicio', descripcion: '', cantidad: '1', precio_unitario: '' }]) as Linea[],
        descuento: aTexto(cotizacion?.descuento ?? '0'),
        sena: aTexto(cotizacion?.sena ?? '0'),
        fecha: cotizacion?.fecha ?? hoy,
        vencimiento: cotizacion?.vencimiento ?? '',
        observaciones: cotizacion?.observaciones ?? '',
    });
    const err = errors as Record<string, string | undefined>;
    // P01b: cotización simple (descripción + precio). Lo demás (varios conceptos, cantidades,
    // descuento, seña, vencimiento, observaciones) queda en «Opciones avanzadas». Una cotización
    // existente que ya usa algo de eso se abre directamente en el modo completo.
    const [completa, setCompleta] = useState(
        () =>
            !!cotizacion &&
            (cotizacion.lineas.length > 1 ||
                centavos(cotizacion.lineas[0]?.cantidad ?? '1') !== 100 ||
                centavos(cotizacion.descuento ?? '0') !== 0 ||
                centavos(cotizacion.sena ?? '0') !== 0 ||
                !!cotizacion.vencimiento ||
                !!cotizacion.observaciones),
    );
    const linea0 = data.lineas[0];
    // Repuesto del inventario: completa el concepto con su nombre y su precio de venta. No mueve stock: la cotización sigue
    // siendo texto e importe; el repuesto sale del stock recién cuando se usa en la orden.
    const puedeBuscar = usePuede()('inventario.ver');
    const [buscandoEn, setBuscandoEn] = useState<number | null>(null);
    const [stockDe, setStockDe] = useState<Record<number, string>>({});
    const elegirRepuesto = (i: number, p: ProductoOpcion) => {
        setData(
            'lineas',
            data.lineas.map((l, j) =>
                j === i ? { ...l, tipo: 'repuesto', descripcion: p.nombre.slice(0, 200), precio_unitario: p.precio ? aTexto(p.precio) : l.precio_unitario } : l,
            ),
        );
        setStockDe({ ...stockDe, [i]: p.stock === null ? 'sin cargar' : String(p.stock) });
        setBuscandoEn(null);
    };
    const sumarRepuesto = () => {
        setCompleta(true);
        setData('lineas', [...data.lineas, { tipo: 'repuesto', descripcion: '', cantidad: '1', precio_unitario: '' }]);
        setBuscandoEn(data.lineas.length);
    };

    const cambiar = (i: number, campo: keyof Linea, valor: string) =>
        setData(
            'lineas',
            data.lineas.map((l, j) => (j === i ? { ...l, [campo]: valor } : l)),
        );

    // Total orientativo (centavos; cantidad con hasta 2 decimales).
    const subtotal = data.lineas.reduce((s, l) => {
        const cant = centavos(importeDesdeEntrada(l.cantidad) ?? '0');
        const precio = centavos(importeDesdeEntrada(l.precio_unitario) ?? '0');
        return s + Math.round((cant * precio) / 100);
    }, 0);
    const total = subtotal - centavos(importeDesdeEntrada(data.descuento) ?? '0');

    const enviar = (e: FormEvent) => {
        e.preventDefault();
        const opts = { preserveScroll: true, onSuccess: onClose };
        if (!completa) {
            transform((d) => ({
                ...d,
                lineas: [{ ...d.lineas[0], cantidad: '1' }],
                descuento: '0',
                sena: '0',
                vencimiento: '',
                observaciones: '',
            }));
        } else {
            transform((d) => d);
        }
        if (cotizacion) {
            put(route('panel.ordenes.cotizaciones.update', [orden.id, cotizacion.id]), opts);
        } else {
            post(route('panel.ordenes.cotizaciones.store', orden.id), opts);
        }
    };

    return (
        <Modal abierto titulo={cotizacion ? `Editar cotización v${cotizacion.version}` : 'Nueva cotización'} onClose={onClose}>
            <form onSubmit={enviar} className="space-y-4">
                {!completa && (
                    <div className="space-y-3">
                        <Campo
                            label="Descripción"
                            ayuda={`Todo lo que se va a hacer, en una línea. ${linea0.descripcion.length}/200`}
                            error={err['lineas.0.descripcion'] ?? err.lineas}
                        >
                            <textarea
                                value={linea0.descripcion}
                                onChange={(e) => cambiar(0, 'descripcion', e.target.value.replace(/\s*\n\s*/g, ' '))}
                                maxLength={200}
                                rows={3}
                                placeholder="Ej.: cambio de módulo, limpieza interna y revisión del sistema de carga"
                                className={areaClase}
                            />
                        </Campo>
                        <Campo label="Precio $" error={err['lineas.0.precio_unitario']}>
                            <input
                                value={linea0.precio_unitario}
                                onChange={(e) => cambiar(0, 'precio_unitario', soloImporte(e.target.value))}
                                inputMode="decimal"
                                placeholder="0"
                                className={inputClase}
                            />
                        </Campo>
                        <div className="flex flex-wrap gap-x-4 gap-y-1">
                            <button type="button" onClick={() => setCompleta(true)} className="text-sm font-medium text-brand-600 hover:underline">
                                Opciones avanzadas (varios conceptos, descuento, seña, vencimiento)
                            </button>
                            {puedeBuscar && (
                                <button type="button" onClick={sumarRepuesto} className="text-sm font-medium text-brand-600 hover:underline">
                                    Sumar un repuesto del inventario
                                </button>
                            )}
                        </div>
                    </div>
                )}
                {completa && (
                    <>
                        <div className="space-y-3">
                            {data.lineas.map((l, i) => (
                                <div key={i} className="space-y-2 rounded-lg border border-gray-200 p-3">
                                    <div className="grid grid-cols-[1fr_auto] gap-2">
                                        <Select
                                            valor={l.tipo}
                                            onChange={(v) => cambiar(i, 'tipo', v)}
                                            opciones={opciones.tipos_linea}
                                            etiqueta="Tipo de concepto"
                                        />
                                        <button
                                            type="button"
                                            onClick={() => {
                                                setData(
                                                    'lineas',
                                                    data.lineas.filter((_, j) => j !== i),
                                                );
                                                setStockDe({});
                                                setBuscandoEn(null);
                                            }}
                                            disabled={data.lineas.length === 1}
                                            className={botonSecundario}
                                            aria-label="Quitar concepto"
                                        >
                                            ✕
                                        </button>
                                    </div>
                                    <input
                                        value={l.descripcion}
                                        onChange={(e) => cambiar(i, 'descripcion', e.target.value)}
                                        placeholder="Descripción"
                                        aria-label="Descripción"
                                        list={`servicios-${orden.id}`}
                                        className={inputClase}
                                    />
                                    <div className="grid grid-cols-2 gap-2">
                                        <input
                                            value={l.cantidad}
                                            onChange={(e) => cambiar(i, 'cantidad', soloImporte(e.target.value))}
                                            inputMode="decimal"
                                            placeholder="Cantidad"
                                            aria-label="Cantidad"
                                            className={inputClase}
                                        />
                                        <input
                                            value={l.precio_unitario}
                                            onChange={(e) => cambiar(i, 'precio_unitario', soloImporte(e.target.value))}
                                            inputMode="decimal"
                                            placeholder="Precio unitario $"
                                            aria-label="Precio unitario"
                                            className={inputClase}
                                        />
                                    </div>
                                    {puedeBuscar && l.tipo === 'repuesto' && (
                                        <div className="space-y-1">
                                            {buscandoEn === i ? (
                                                <BuscadorProducto
                                                    tipo="articulo"
                                                    permitirSinStock
                                                    placeholder="Buscar el repuesto en el inventario…"
                                                    onElegir={(p) => elegirRepuesto(i, p)}
                                                />
                                            ) : (
                                                <button type="button" onClick={() => setBuscandoEn(i)} className="text-xs font-medium text-brand-600 hover:underline">
                                                    Buscar en el inventario
                                                </button>
                                            )}
                                            {stockDe[i] !== undefined && (
                                                <p className="text-xs text-gray-500">
                                                    Stock: {stockDe[i]}. Cotizarlo no lo saca del stock: sale recién cuando se usa en la orden.
                                                </p>
                                            )}
                                        </div>
                                    )}
                                    {['descripcion', 'cantidad', 'precio_unitario', 'tipo'].map(
                                        (c) =>
                                            err[`lineas.${i}.${c}`] && (
                                                <p key={c} className="text-xs text-red-500">
                                                    {err[`lineas.${i}.${c}`]}
                                                </p>
                                            ),
                                    )}
                                </div>
                            ))}
                            {/* Correcciones funcionales: servicios del taller (incluye «Cambio de glass») y los de la orden como sugerencias. */}
                            <datalist id={`servicios-${orden.id}`}>
                                {[
                                    ...new Set([...orden.tipos_trabajo_asignados.map((t) => t.texto), ...opciones.tipos_trabajo.map((t) => t.texto)]),
                                ].map((t) => (
                                    <option key={t} value={t} />
                                ))}
                            </datalist>
                            <button
                                type="button"
                                onClick={() =>
                                    setData('lineas', [...data.lineas, { tipo: 'repuesto', descripcion: '', cantidad: '1', precio_unitario: '' }])
                                }
                                className={botonSecundario}
                            >
                                + Agregar concepto
                            </button>
                        </div>
                        <div className="grid grid-cols-2 gap-3">
                            <Campo label="Descuento $" error={err.descuento}>
                                <input
                                    value={data.descuento}
                                    onChange={(e) => setData('descuento', soloImporte(e.target.value))}
                                    inputMode="decimal"
                                    placeholder="0"
                                    className={inputClase}
                                />
                            </Campo>
                            <Campo label="Seña pedida $" error={err.sena}>
                                <input
                                    value={data.sena}
                                    onChange={(e) => setData('sena', soloImporte(e.target.value))}
                                    inputMode="decimal"
                                    placeholder="0"
                                    className={inputClase}
                                />
                            </Campo>
                            <Campo label="Fecha" error={err.fecha}>
                                <input type="date" value={data.fecha} onChange={(e) => setData('fecha', e.target.value)} className={inputClase} />
                            </Campo>
                            <Campo label="Válida hasta" error={err.vencimiento}>
                                <input
                                    type="date"
                                    value={data.vencimiento}
                                    onChange={(e) => setData('vencimiento', e.target.value)}
                                    className={inputClase}
                                />
                            </Campo>
                        </div>
                        <Campo label="Observaciones" error={err.observaciones}>
                            <textarea
                                value={data.observaciones}
                                onChange={(e) => setData('observaciones', e.target.value)}
                                rows={2}
                                className={areaClase}
                            />
                        </Campo>
                        <p className="text-right text-sm text-gray-700">
                            Total estimado: <span className="font-semibold">{moneda(desdeCentavos(total))}</span>
                        </p>
                    </>
                )}
                <AvisoMargen margen={margenAlEscribir(completa ? total : centavos(importeDesdeEntrada(linea0.precio_unitario) ?? '0'), orden.margen)} />
                <ErroresForm errores={{ lineas: err.lineas }} />
                <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="submit" disabled={processing} className={botonPrimario}>
                        {processing ? 'Guardando…' : 'Guardar borrador'}
                    </button>
                </div>
            </form>
        </Modal>
    );
}

function Decision({
    orden,
    cotizacion,
    opciones,
    ahora,
    onClose,
}: {
    orden: OrdenDetalle;
    cotizacion: Cotizacion;
    opciones: OpcionesOrden;
    ahora: string;
    onClose: () => void;
}) {
    const { data, setData, post, processing, errors } = useForm({
        decision: 'aprobada',
        fecha: ahora,
        medio: opciones.medios_autorizacion[0]?.valor ?? '',
        importe_autorizado: '',
        observaciones: '',
    });

    const enviar = (e: FormEvent) => {
        e.preventDefault();
        post(route('panel.ordenes.cotizaciones.decidir', [orden.id, cotizacion.id]), { preserveScroll: true, onSuccess: onClose });
    };

    return (
        <Modal abierto titulo={`Respuesta del cliente · v${cotizacion.version} (${moneda(cotizacion.total ?? '0')})`} onClose={onClose}>
            <form onSubmit={enviar} className="space-y-4">
                <fieldset className="grid grid-cols-2 gap-2">
                    <legend className="sr-only">Decisión</legend>
                    {(['aprobada', 'rechazada'] as const).map((d) => (
                        <label
                            key={d}
                            className={`flex items-center gap-2 rounded-lg border px-3 py-2 text-sm ${data.decision === d ? 'border-brand-300 bg-brand-50' : 'border-gray-200'}`}
                        >
                            <input type="radio" checked={data.decision === d} onChange={() => setData('decision', d)} />
                            {d === 'aprobada' ? 'Aprobó' : 'Rechazó'}
                        </label>
                    ))}
                </fieldset>
                <div className="grid grid-cols-2 gap-3">
                    <Campo label="Fecha y hora" error={errors.fecha}>
                        <input type="datetime-local" value={data.fecha} onChange={(e) => setData('fecha', e.target.value)} className={inputClase} />
                    </Campo>
                    <Campo label="Medio" error={errors.medio}>
                        <Select valor={data.medio} onChange={(v) => setData('medio', v)} opciones={opciones.medios_autorizacion} />
                    </Campo>
                </div>
                {data.decision === 'aprobada' && (
                    <Campo
                        label="Importe autorizado $"
                        ayuda={`Vacío = el total (${moneda(cotizacion.total ?? '0')}). Se registra como cargo en la cuenta corriente.`}
                        error={errors.importe_autorizado}
                    >
                        <input
                            value={data.importe_autorizado}
                            onChange={(e) => setData('importe_autorizado', soloImporte(e.target.value))}
                            inputMode="decimal"
                            className={inputClase}
                        />
                    </Campo>
                )}
                <Campo label="Observaciones" error={errors.observaciones}>
                    <textarea value={data.observaciones} onChange={(e) => setData('observaciones', e.target.value)} rows={2} className={areaClase} />
                </Campo>
                <ErroresForm errores={{ decision: errors.decision }} />
                <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="submit" disabled={processing} className={botonPrimario}>
                        {processing ? 'Guardando…' : 'Registrar respuesta'}
                    </button>
                </div>
            </form>
        </Modal>
    );
}
