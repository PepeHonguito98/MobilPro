/**
 * P01 — Trabajo del técnico en la ficha de la orden: cabecera con lo esencial (cliente, equipo,
 * falla, técnico, estado, fecha prometida) y las acciones del día a día: tomar, «ORDEN LISTA»
 * (lleva al formulario de la pestaña Trabajo, P01c), pausar, retomar, pasar a otro técnico y liberar (Seguimiento.tsx). Más el checklist técnico opcional, que no
 * bloquea el cierre. Las reglas (autorización del cliente, responsable, transiciones) las valida
 * el servidor (App\Support\Ordenes\TrabajoTecnico); acá solo se muestran los formularios.
 */
import { Link, router, useForm, usePage } from '@inertiajs/react';
import { CheckCircle2, MessageCircle, PackageCheck, PackageX, Wrench } from 'lucide-react';
import type { ReactNode } from 'react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { Campo, Modal, botonPrimario, botonSecundario, inputClase } from '@/components/clientes/ui';
import { Tarjeta } from '@/components/ordenes/comun';
import { BotonTomar } from '@/components/ordenes/Correcciones';
import { AccesoCabecera } from '@/components/ordenes/CredencialOrden';
import { BotonEntrega } from '@/components/ordenes/PagosEntrega';
import { AvisoReingreso, BotonReingreso, HistorialReingresos } from '@/components/ordenes/Reingresos';
import {
    AvisoPausa,
    BotonLiberar,
    BotonPausar,
    BotonRetomar,
    BotonTraspasar,
    ClienteInformadoControl,
    RiesgoApagado,
} from '@/components/ordenes/Seguimiento';
import { Urgencia } from '@/components/ordenes/TarjetaOrden';
import { irAAncla } from '@/components/Requisitos';
import { enlaceChat } from '@/components/ordenes/recepcion/ImagenWhatsApp';
import { moneda } from '@/types/clientes';
import { CLASE_ESTADO, centavos } from '@/types/operaciones';
import type { OpcionesOrden, OrdenDetalle, TrabajoTecnicoOrden } from '@/types/operaciones';

/** Muestra todos los errores de validación (el servidor puede devolverlos con distintas claves). */
function Errores({ errores }: { errores: Record<string, string | undefined> }) {
    // P01c: la lista de requisitos la muestra components/Requisitos.tsx, no cada formulario.
    const lista = Object.values(errores).filter((e): e is string => Boolean(e) && !String(e).startsWith('{"accion"'));
    if (lista.length === 0) return null;
    return (
        <ul role="alert" className="space-y-1 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800">
            {lista.map((e) => (
                <li key={e}>{e}</li>
            ))}
        </ul>
    );
}

export function CabeceraTrabajo({
    orden,
    opciones,
    p01,
    trabaja,
    onCambiarEstado,
    onConfirmarModelo,
    acciones,
    cambiarDatos,
    onIr,
    onEditarDatos = null,
}: {
    orden: OrdenDetalle;
    opciones: OpcionesOrden;
    p01: TrabajoTecnicoOrden;
    trabaja: boolean;
    onCambiarEstado: (() => void) | null;
    onConfirmarModelo: () => void;
    /** O1: cada dato del recuadro lleva a la sección de la ficha donde se ve o se corrige. */
    onIr: (seccion: string) => void;
    /** O1: técnico y fecha estimada abren su editor (null = sin permiso o con la orden cerrada). */
    onEditarDatos?: (() => void) | null;
    /** P01 v2: comprobante y envío por WhatsApp (arriba a la derecha). */
    acciones?: ReactNode;
    /** P01 v2: «Cambiar técnico o fecha». */
    cambiarDatos?: ReactNode;
}) {
    const [falta, setFalta] = useState(false);
    const errores = usePage().props.errors as Record<string, string | undefined>;
    // P01d: con «Otro», el detalle escrito ES el trabajo (no «Otro (…)»).
    // P01 v2: la descripción de la falla es lo principal (en la recepción la completan los tipos de trabajo).
    const falla =
        orden.recepcion.falla_declarada ||
        orden.tipos_trabajo_asignados.map((t) => (t.detalle ? (t.clave === 'otro' ? t.detalle : `${t.texto} (${t.detalle})`) : t.texto)).join(', ') ||
        'Sin detallar';
    // P01d: preguntas de la recepción, a la vista (Sí / No / sin dato).
    const u = orden.unidad;
    const respuestas = [
        ...u.elementos.map((e) => ({ texto: `¿Con ${e.texto.toLowerCase()}?`, valor: e.recibido })),
        {
            texto: '¿Enciende?',
            valor: u.encendido === 'Sí' || u.encendido === 'Enciende' ? true : u.encendido === 'No' || u.encendido === 'No enciende' ? false : null,
        },
    ];
    // Sin repetir: la etiqueta del sector solo si dice algo más que el estado.
    const etiquetaExtra = p01.etiqueta && p01.etiqueta.toLowerCase() !== orden.estado_texto.toLowerCase() ? p01.etiqueta : null;
    // P01 v3: lista para retirar → verde claro; entregada → gris (con los datos clave en color).
    const lista = orden.estado === 'listo_para_retirar';
    const entregada = orden.estado === 'entregado';
    const fondo = lista ? 'border-emerald-400 bg-emerald-100' : entregada ? 'border-gray-400 bg-gray-200' : 'border-brand-200 bg-white';

    return (
        <section aria-labelledby="trabajo-titulo" className={`mb-4 rounded-2xl border p-5 md:p-6 ${fondo}`}>
            <div className="flex flex-wrap items-start justify-between gap-3">
                <Link href={route('panel.ordenes.index')} className="text-sm text-gray-500 hover:text-gray-700">
                    ← Órdenes
                </Link>
                {acciones && <div className="flex flex-wrap gap-2">{acciones}</div>}
            </div>
            {/* P01 v2: el tipo de orden, en grande; el estado operativo, al lado (son cosas distintas). */}
            <div className="mt-3 flex flex-wrap items-center gap-2">
                {lista ? (
                    <span
                        role="status"
                        className="inline-flex items-center gap-2 rounded-xl bg-emerald-600 px-4 py-2 text-xl font-extrabold tracking-wide text-white sm:text-2xl"
                    >
                        <PackageCheck className="size-6 sm:size-7" aria-hidden /> LISTA PARA RETIRAR
                    </span>
                ) : (
                    <>
                        <TipoOrden orden={orden} p01={p01} />
                        <span className={`rounded-full px-2.5 py-0.5 text-sm font-medium ${CLASE_ESTADO[orden.estado] ?? ''}`}>
                            {orden.estado_texto}
                        </span>
                    </>
                )}
                {/* El tipo de orden ya dice si está autorizada: la etiqueta del sector solo si agrega algo. */}
                {orden.estado !== 'entregado' && etiquetaExtra && !/autoriz|aprob|cotiz/i.test(etiquetaExtra) && (
                    <span
                        className={`rounded px-2 py-0.5 text-sm font-semibold ${p01.autorizada ? 'bg-emerald-100 text-emerald-900' : 'bg-gray-100 text-gray-800'}`}
                    >
                        {etiquetaExtra}
                    </span>
                )}
                {orden.estado !== 'entregado' && <Urgencia urgencia={p01.urgencia} />}
            </div>
            {orden.pausa && (
                <div className="mt-3">
                    <AvisoPausa pausa={orden.pausa} />
                </div>
            )}
            <h2 id="trabajo-titulo" className="mt-3 font-mono text-2xl font-bold tracking-tight text-gray-900">
                {orden.numero}
                {orden.categoria && (
                    <span className="ml-2 align-middle font-sans text-xs font-normal text-gray-500">Cliente {orden.categoria.toLowerCase()}</span>
                )}
            </h2>
            <div className="mt-1 flex flex-wrap items-center gap-x-3 gap-y-2">
                <Link
                    href={route('panel.clientes.show', orden.cliente_id)}
                    className="text-lg font-semibold text-gray-900 decoration-gray-400 decoration-dashed underline-offset-4 hover:text-brand-700 hover:underline"
                    title="Ver la ficha del cliente"
                >
                    {orden.cliente}
                </Link>
                <a
                    href={enlaceChat(orden.para_cliente.whatsapp)}
                    target="_blank"
                    rel="noopener noreferrer"
                    className="inline-flex h-9 items-center gap-1.5 rounded-lg bg-emerald-600 px-3 text-sm font-semibold text-white hover:bg-emerald-700"
                    title={
                        orden.para_cliente.whatsapp ? 'Abrir el chat de WhatsApp del cliente' : 'El cliente no tiene un WhatsApp con código de país'
                    }
                >
                    <MessageCircle className="size-4" aria-hidden /> WhatsApp del cliente
                </a>
            </div>
            <p className="mt-1 flex flex-wrap items-center gap-2 text-base font-medium text-gray-800">
                {!p01.modelo_a_confirmar && (
                    <IrA onClick={() => onIr('equipo')} titulo="Verificar o cambiar el modelo">
                        {orden.equipo}
                    </IrA>
                )}
                {p01.modelo_a_confirmar && (
                    <>
                        <span className="rounded bg-amber-100 px-1.5 py-0.5 text-xs font-semibold text-amber-900">Modelo a confirmar</span>
                        {trabaja && (
                            <button type="button" onClick={onConfirmarModelo} className="text-xs font-semibold text-brand-600 underline">
                                Confirmar modelo
                            </button>
                        )}
                    </>
                )}
            </p>
            <dl className="mt-3 grid grid-cols-1 gap-x-6 gap-y-3 text-sm sm:grid-cols-2 lg:grid-cols-3">
                <div className="sm:col-span-2 lg:col-span-1">
                    <dt className="text-xs font-medium text-gray-500">Falla</dt>
                    <dd className="font-medium text-gray-900">
                        <IrA onClick={() => onIr('recepcion')} titulo="Ver o corregir la falla">
                            {falla}
                        </IrA>
                    </dd>
                </div>
                <PrecioOrden orden={orden} p01={p01} onIr={onIr} />
            </dl>
            {/* P01 v2: entrega, cobro y saldo, juntos. Y una vez entregada, imposible de confundir. */}
            {orden.estado === 'entregado' && orden.entrega ? (
                <Entregada orden={orden} />
            ) : (
                <>
                    <AvisoReingreso orden={orden} />
                    <BotonEntrega orden={orden} opciones={opciones} className="mt-4" />
                </>
            )}
            <dl className="mt-4 grid grid-cols-1 gap-x-6 gap-y-3 border-t border-gray-100 pt-4 text-sm sm:grid-cols-2 lg:grid-cols-3">
                <div>
                    <dt className="text-xs font-medium text-gray-500">Técnico responsable</dt>
                    <dd className={orden.tecnico ? 'font-medium text-gray-800' : 'text-gray-500 italic'}>
                        <IrA onClick={onEditarDatos} titulo="Cambiar el técnico">
                            {orden.tecnico ?? 'Sin técnico'}
                        </IrA>
                    </dd>
                </div>
                <div>
                    <dt className="text-xs font-medium text-gray-500">Prometida al cliente</dt>
                    <dd className="text-gray-800">
                        {/* Pactada con el cliente → su pacto; estimada o sin fecha → el editor de la fecha. */}
                        <IrA
                            onClick={p01.compromiso && p01.compromiso_origen !== 'estimada' ? () => onIr('pacto') : onEditarDatos}
                            titulo="Cambiar la fecha prometida"
                        >
                            {p01.compromiso
                                ? `${p01.compromiso_origen === 'estimada' ? 'Entrega estimada' : 'Pactada'}: ${p01.compromiso}`
                                : 'Sin fecha prometida'}
                        </IrA>
                    </dd>
                </div>
                <div>
                    <dt className="text-xs font-medium text-gray-500">Ingreso</dt>
                    <dd className="text-gray-800">
                        <IrA onClick={() => onIr('recepcion')} titulo="Ver la recepción">
                            {orden.recepcion.fecha}
                        </IrA>
                    </dd>
                    {cambiarDatos}
                </div>
                <div className="sm:col-span-2 lg:col-span-3">
                    <dt className="text-xs font-medium text-gray-500">Al recibirlo</dt>
                    <dd className="mt-1 flex flex-wrap gap-1.5">
                        {respuestas.map((r) => (
                            <span
                                key={r.texto}
                                className={`rounded-full px-2.5 py-1 text-xs font-semibold ${r.valor === true ? 'bg-emerald-50 text-emerald-800' : r.valor === false ? 'bg-red-50 text-red-800' : 'bg-gray-100 text-gray-600'}`}
                            >
                                {r.texto} {r.valor === true ? 'Sí' : r.valor === false ? 'No' : 'Sin dato'}
                            </span>
                        ))}
                        <RiesgoApagado orden={orden} />
                    </dd>
                </div>
                <div className="sm:col-span-2 lg:col-span-3">
                    <AccesoCabecera orden={orden} />
                    <button type="button" onClick={() => onIr('acceso')} className="mt-1 text-xs font-medium text-brand-600 underline">
                        Cambiar el desbloqueo
                    </button>
                </div>
                {p01.material_faltante && (
                    <div>
                        <dt className="text-xs font-medium text-gray-500">Falta</dt>
                        <dd className="font-medium text-amber-900">
                            <IrA onClick={() => onIr('repuestos')} titulo="Ver los repuestos">
                                {p01.material_faltante}
                            </IrA>
                        </dd>
                    </div>
                )}
                {p01.cierre && (
                    <div className="sm:col-span-2 lg:col-span-3">
                        <dt className="text-xs font-medium text-gray-500">Reparación realizada</dt>
                        <dd className="text-gray-800">
                            <IrA onClick={() => onIr('reparacion')} titulo="Ver la reparación">
                                {p01.cierre.trabajo ?? 'Sin detalle'}
                            </IrA>
                            <span className="block text-xs text-gray-500">
                                Cerró {p01.cierre.tecnico ?? 'Sistema'} el {p01.cierre.fecha}
                            </span>
                        </dd>
                    </div>
                )}
            </dl>
            <div className="mt-4 flex flex-wrap gap-2 border-t border-gray-100 pt-4">
                <BotonTomar orden={orden} />
                {/* P01c: terminar es el formulario «ORDEN LISTA» de la pestaña Trabajo. */}
                {trabaja && (p01.puede_cerrar_ok || p01.puede_cerrar_no) && (
                    <button type="button" onClick={() => irAAncla('orden-lista')} className={botonPrimario}>
                        <CheckCircle2 className="size-4" aria-hidden /> ORDEN LISTA
                    </button>
                )}
                {(p01.puede_retomar || orden.seguimiento?.puede_retomar) && <BotonRetomar orden={orden} enPausa={Boolean(orden.pausa)} />}
                <BotonPausar orden={orden} />
                {!orden.seguimiento && p01.puede_falta_repuesto && (
                    <button type="button" onClick={() => setFalta(true)} className={botonSecundario}>
                        <PackageX className="size-4" aria-hidden /> Falta repuesto
                    </button>
                )}
                <BotonTraspasar orden={orden} tecnicos={opciones.tecnicos} />
                {orden.puede_liberar && <BotonLiberar orden={orden} />}
                <ClienteInformadoControl orden={orden} dato={orden.cliente_informado} />
                {onCambiarEstado && (
                    <button type="button" onClick={onCambiarEstado} className={botonSecundario}>
                        <Wrench className="size-4" aria-hidden /> {orden.estado === 'abandonada' ? 'Recuperar orden' : 'Cambiar estado'}
                    </button>
                )}
            </div>
            {!p01.autorizada && !['listo_para_retirar', 'sin_reparacion', 'entregado', 'cancelado', 'abandonada'].includes(orden.estado) && (
                <p className="mt-3 text-xs text-gray-600">
                    Sin precio todavía: cargá el diagnóstico y el precio, y registrá la respuesta del cliente.
                </p>
            )}
            {/* P01b: si «Tomar orden» u otra acción falla (por ejemplo, otro la tomó antes), se dice acá. */}
            {(errores.orden || errores.estado) && (
                <p role="alert" className="mt-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">
                    {errores.orden ?? errores.estado}
                </p>
            )}
            {p01.responsable_otro && (
                <p className="mt-3 text-xs text-gray-600">
                    La orden está a cargo de otro técnico: tomala o pedí que te la reasignen para trabajarla.
                </p>
            )}
            {falta && <ModalFaltaRepuesto orden={orden} onClose={() => setFalta(false)} />}
        </section>
    );
}

/** Última versión del presupuesto (con el estado como clave: aprobada, rechazada…). */
function ultimaCotizacion(orden: OrdenDetalle) {
    return [...orden.cotizaciones].sort((a, b) => b.version - a.version)[0] ?? null;
}

/**
 * P01 v2: tipo de orden, distinto del estado operativo. Sale de lo ya registrado (precio fijo,
 * autorización previa, presupuesto): no se guarda aparte.
 */
export function tipoDeOrden(orden: OrdenDetalle, p01: TrabajoTecnicoOrden): { texto: string; detalle: string; clase: string } {
    const cot = ultimaCotizacion(orden)?.estado ?? null;
    if (orden.estado === 'abandonada') {
        return { texto: 'ORDEN ABANDONADA', detalle: 'Registrada, sin trabajo pendiente', clase: 'bg-orange-700 text-white' };
    }
    if (p01.autorizada) {
        return { texto: 'REPARACIÓN AUTORIZADA', detalle: 'El cliente aceptó el precio', clase: 'bg-emerald-600 text-white' };
    }
    if (cot === 'rechazada') {
        return { texto: 'NO AUTORIZADA', detalle: 'El cliente no aceptó el presupuesto', clase: 'bg-red-600 text-white' };
    }
    if (cot && ['enviada', 'pendiente', 'borrador'].includes(cot)) {
        return {
            texto: 'ESPERANDO APROBACIÓN',
            detalle: 'Presupuesto enviado: falta la respuesta del cliente',
            clase: 'bg-amber-400 text-amber-950',
        };
    }
    return { texto: 'DIAGNÓSTICO Y COTIZACIÓN', detalle: 'Sin precio todavía', clase: 'bg-sky-600 text-white' };
}

function TipoOrden({ orden, p01 }: { orden: OrdenDetalle; p01: TrabajoTecnicoOrden }) {
    const t = tipoDeOrden(orden, p01);
    return (
        <span className={`inline-flex flex-col rounded-xl px-3.5 py-1.5 leading-tight ${t.clase}`}>
            <span className="text-base font-extrabold tracking-wide sm:text-lg">{t.texto}</span>
            <span className="text-xs font-medium opacity-90">{t.detalle}</span>
        </span>
    );
}

/** P01 v2: precio de la orden (presupuesto aprobado o el informado al recibir) y lo que falta cobrar. */
/** O1: un dato del recuadro que lleva a donde se ve o se corrige (sin destino, queda como texto). */
function IrA({ onClick, titulo, children }: { onClick: (() => void) | null; titulo: string; children: ReactNode }) {
    if (!onClick) return <>{children}</>;
    return (
        <button
            type="button"
            onClick={onClick}
            title={titulo}
            className="text-left decoration-gray-400 decoration-dashed underline-offset-4 hover:text-brand-700 hover:underline"
        >
            {children}
        </button>
    );
}

function PrecioOrden({ orden, p01, onIr }: { orden: OrdenDetalle; p01: TrabajoTecnicoOrden; onIr: (seccion: string) => void }) {
    if (orden.totales === null) return null;
    const ultima = ultimaCotizacion(orden);
    const aprobado = ultima?.estado === 'aprobada' && ultima.total ? ultima.total : null;
    const cargado = centavos(orden.totales.cargado);
    const pagado = centavos(orden.totales.pagado);
    // Antes de terminar, el precio aceptado todavía no está cargado en la cuenta: lo que resta sale del precio.
    const referencia = aprobado ?? p01.precio_fijo ?? null;
    const resta = cargado > 0 ? centavos(orden.totales.pendiente) : referencia ? Math.max(0, centavos(referencia) - pagado) : null;
    return (
        <>
            <div>
                <dt className="text-xs font-medium text-gray-500">Precio</dt>
                <dd className="text-lg font-bold text-gray-900">
                    <IrA onClick={() => onIr('diagnostico-precio')} titulo="Ver o cambiar el precio">
                        {aprobado
                            ? moneda(aprobado)
                            : (orden.recepcion.precio ?? <span className="text-base font-medium text-gray-500">Sin precio</span>)}
                        {aprobado && <span className="ml-1 text-xs font-normal text-gray-500">aprobado</span>}
                    </IrA>
                </dd>
            </div>
            {orden.estado !== 'entregado' && (
                <div>
                    <dt className="text-xs font-medium text-gray-500">
                        {pagado > 0 ? `Pagado ${moneda(orden.totales.pagado)} · resta` : 'Pendiente de pago'}
                    </dt>
                    <dd className={`text-lg font-bold ${resta && resta > 0 ? 'text-red-600' : 'text-gray-700'}`}>
                        <IrA onClick={() => onIr('pagos')} titulo="Ver los pagos">
                            {resta === null ? 'Sin precio todavía' : resta > 0 ? moneda((resta / 100).toFixed(2)) : 'Nada'}
                        </IrA>
                    </dd>
                </div>
            )}
        </>
    );
}

/** P01 v2: orden entregada — imposible de confundir con «Lista para retirar». */
function Entregada({ orden }: { orden: OrdenDetalle }) {
    const e = orden.entrega!;
    const medios = orden.pagos_resumen?.por_medio ?? [];
    const debe = orden.totales ? centavos(orden.totales.pendiente) : 0;
    const pagado = orden.totales ? centavos(orden.totales.pagado) : 0;
    const situacion = orden.totales === null ? null : debe <= 0 ? 'Pagada' : pagado > 0 ? 'Pago parcial' : 'Con deuda';
    // P01 v3: el cartel va en gris (la orden ya salió); pago y «Sin reparación», en color.
    return (
        <div className="mt-4 rounded-xl border-2 border-gray-300 bg-white p-4" role="status">
            <p className="flex flex-wrap items-center gap-2">
                <span className="inline-flex items-center gap-2 rounded-lg bg-gray-700 px-3 py-1 text-2xl font-extrabold tracking-wide text-white">
                    <PackageCheck className="size-7" aria-hidden /> ENTREGADA
                </span>
                {e.sin_reparacion && <span className="rounded-full bg-violet-600 px-3 py-1 text-sm font-bold text-white">Sin reparación</span>}
                {situacion && (
                    <span
                        className={`rounded-full px-3 py-1 text-sm font-bold ${debe <= 0 ? 'bg-emerald-600 text-white' : pagado > 0 ? 'bg-amber-400 text-amber-950' : 'bg-red-600 text-white'}`}
                    >
                        {situacion}
                    </span>
                )}
            </p>
            <p className="mt-2 text-sm text-gray-700">
                El {e.fecha} · retiró <strong>{e.retirado_por}</strong>
                {e.entregado_por && ` · entregó ${e.entregado_por}`}
            </p>
            {orden.reingreso?.puede && (
                <div className="mt-3 flex flex-wrap items-center gap-2">
                    <BotonReingreso orden={orden} />
                    <span className="text-xs text-gray-500">Si el cliente vuelve con el mismo equipo, se reabre esta orden.</span>
                </div>
            )}
            {orden.totales !== null && (
                <dl className="mt-3 grid grid-cols-2 gap-3 text-sm sm:grid-cols-3">
                    <div>
                        <dt className="text-xs font-medium text-gray-600">Cobrado</dt>
                        <dd className="text-lg font-bold text-gray-900">{moneda(orden.totales.pagado)}</dd>
                    </div>
                    <div>
                        <dt className="text-xs font-medium text-gray-600">Medio</dt>
                        <dd className="font-semibold text-gray-900">
                            {medios.length > 0 ? medios.map((m) => `${m.texto} ${moneda(m.total)}`).join(' · ') : 'Sin cobros'}
                        </dd>
                    </div>
                    <div>
                        <dt className="text-xs font-medium text-gray-600">Saldo</dt>
                        <dd className={`text-lg font-bold ${debe > 0 ? 'text-red-600' : 'text-gray-900'}`}>
                            {debe > 0 ? `Debe ${moneda(orden.totales.pendiente)}` : 'Sin deuda'}
                        </dd>
                    </div>
                </dl>
            )}
            <HistorialReingresos reingresos={orden.reingresos ?? []} />
        </div>
    );
}

/** Solo mientras la base no tiene pausas (migración mejoras_ordenes): después lo reemplaza «Pausar orden». */
function ModalFaltaRepuesto({ orden, onClose }: { orden: OrdenDetalle; onClose: () => void }) {
    const { data, setData, post, processing, errors } = useForm({ material: '', nota: '' });
    return (
        <Modal abierto titulo="Falta un repuesto" onClose={onClose}>
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    post(route('panel.ordenes.falta-repuesto', orden.id), { preserveScroll: true, onSuccess: onClose });
                }}
                className="space-y-4"
            >
                <p className="text-sm text-gray-600">
                    La orden pasa a «En espera» y sigue a tu cargo. Cuando llegue el repuesto, la retomás desde acá.
                </p>
                <Campo label="Qué repuesto o material falta">
                    <input
                        value={data.material}
                        onChange={(e) => setData('material', e.target.value)}
                        maxLength={160}
                        className={inputClase}
                        autoFocus
                    />
                </Campo>
                <Campo label="Nota (opcional)">
                    <textarea value={data.nota} onChange={(e) => setData('nota', e.target.value)} rows={2} maxLength={2000} className={inputClase} />
                </Campo>
                <Errores errores={errors as Record<string, string | undefined>} />
                <div className="flex justify-end gap-2">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="submit" disabled={processing || data.material.trim().length < 2} className={botonPrimario}>
                        Registrar faltante
                    </button>
                </div>
            </form>
        </Modal>
    );
}

/** Checklist técnico opcional: comprobaciones que el técnico se anota; no bloquea el cierre. */
export function ChecklistTecnico({
    orden,
    p01,
    puede,
    cerrada,
}: {
    orden: OrdenDetalle;
    p01: TrabajoTecnicoOrden;
    puede: boolean;
    cerrada: boolean;
}) {
    const { data, setData, post, processing, errors, reset } = useForm({ texto: '' });
    const errorGeneral = (usePage().props.errors as Record<string, string | undefined>).orden;
    if (!p01.checklist_disponible) {
        return (
            <Tarjeta id="checklist" titulo="Checklist técnico">
                <p className="text-sm text-gray-500">El checklist técnico estará disponible cuando se actualice la base de datos.</p>
            </Tarjeta>
        );
    }
    const hechos = p01.checklist.filter((c) => c.hecho).length;
    return (
        <Tarjeta id="checklist" titulo="Checklist técnico">
            <p className="mb-3 text-xs text-gray-500">
                Opcional: anotá lo que querés comprobar. No es obligatorio para cerrar la orden.
                {p01.checklist.length > 0 && ` Hechas ${hechos} de ${p01.checklist.length}.`}
            </p>
            {p01.checklist.length === 0 ? (
                <p className="text-sm text-gray-500">Todavía no hay comprobaciones.</p>
            ) : (
                <ul className="divide-y divide-gray-100">
                    {p01.checklist.map((c) => (
                        <li key={c.id} className="flex items-start gap-3 py-2">
                            <input
                                type="checkbox"
                                id={`comprobacion-${c.id}`}
                                checked={c.hecho}
                                disabled={!puede || cerrada}
                                onChange={(e) =>
                                    router.patch(
                                        route('panel.ordenes.checklist-tecnico.marcar', [orden.id, c.id]),
                                        { hecho: e.target.checked },
                                        { preserveScroll: true },
                                    )
                                }
                                className="mt-1 size-4"
                            />
                            <label htmlFor={`comprobacion-${c.id}`} className="text-sm">
                                <span className={c.hecho ? 'text-gray-500 line-through' : 'text-gray-800'}>{c.texto}</span>
                                <span className="block text-xs text-gray-500">
                                    {c.agregado_por ?? 'Sistema'} · {c.agregado_el}
                                    {c.hecho && c.marcado_por && ` · hecho por ${c.marcado_por} el ${c.marcado_el}`}
                                </span>
                            </label>
                        </li>
                    ))}
                </ul>
            )}
            {puede && !cerrada && (
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        post(route('panel.ordenes.checklist-tecnico.store', orden.id), { preserveScroll: true, onSuccess: () => reset() });
                    }}
                    className="mt-3 flex gap-2"
                >
                    <label htmlFor="nueva-comprobacion" className="sr-only">
                        Nueva comprobación
                    </label>
                    <input
                        id="nueva-comprobacion"
                        value={data.texto}
                        onChange={(e) => setData('texto', e.target.value)}
                        maxLength={160}
                        placeholder="Por ejemplo: probar carga y micrófono"
                        className={inputClase}
                    />
                    <button type="submit" disabled={processing || data.texto.trim().length < 2} className={`${botonSecundario} shrink-0`}>
                        Agregar
                    </button>
                </form>
            )}
            {(errors.texto || errorGeneral) && (
                <p role="alert" className="mt-2 text-sm text-red-700">
                    {errors.texto ?? errorGeneral}
                </p>
            )}
        </Tarjeta>
    );
}
