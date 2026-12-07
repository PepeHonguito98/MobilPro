/**
 * Ficha de una orden de reparación: /panel/ordenes/{id}.
 *
 * Secciones: resumen (estado y acciones), cliente, equipo, recepción, diagnóstico,
 * cotizaciones, reparación, repuestos, control de calidad, fotos, pagos, historial y
 * entrega. Cada acción la valida y la registra Laravel (App\Support\Ordenes); acá
 * solo se muestran los datos y los formularios.
 */
import { Link, useForm } from '@inertiajs/react';
import { AlertTriangle, Printer } from 'lucide-react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import AccionesContacto from '@/components/clientes/AccionesContacto';
import { AvisoExito, Modal, botonPrimario, botonSecundario, inputClase } from '@/components/clientes/ui';
import CambioEstado from '@/components/ordenes/CambioEstado';
import type { Negocio } from '@/components/ordenes/recepcion/ImagenWhatsApp';
import ImagenWhatsApp from '@/components/ordenes/recepcion/ImagenWhatsApp';
import Cotizaciones from '@/components/ordenes/Cotizaciones';
import { EditorTipos, PanelCredencial } from '@/components/ordenes/CredencialOrden';
import { Dato, Tarjeta } from '@/components/ordenes/comun';
import { Entrega, Pagos } from '@/components/ordenes/PagosEntrega';
import { ControlCalidad, Diagnostico, Fotos, Reparacion, Repuestos } from '@/components/ordenes/Taller';
import CostosOrden from '@/components/ordenes/CostosOrden';
import { AccionesFinales, BotonTomar, ChecklistCalidad, VerificacionEquipoPanel } from '@/components/ordenes/Correcciones';
import RelojOrden from '@/components/ordenes/RelojOrden';
import { DatosProtegidosPanel, FallasOrden, NotasYCambios, Responsables } from '@/components/ordenes/Responsabilidad';
import PactoOrden from '@/components/ordenes/PactoOrden';
import Tiempos from '@/components/ordenes/Tiempos';
import SelectorDispositivo from '@/components/operaciones/SelectorDispositivo';
import AdminLayout from '@/layouts/AdminLayout';
import { useAvanzado } from '@/lib/modo';
import { usePuede } from '@/lib/permisos';
import { moneda } from '@/types/clientes';
import type { DispositivoOpcion } from '@/types/inventario';
import { CLASE_ESTADO, centavos } from '@/types/operaciones';
import type { OpcionesOrden, OrdenDetalle } from '@/types/operaciones';
import { nombreEquipo } from '@/lib/nombreEquipo';

type Props = { orden: OrdenDetalle; opciones: OpcionesOrden; ahora: string; hoy: string; negocio: Negocio };

const SECCIONES: [string, string][] = [
    ['cliente', 'Cliente'],
    ['responsables', 'Responsables'],
    ['equipo', 'Equipo'],
    ['datos-protegidos', 'Datos protegidos'],
    ['acceso', 'Acceso'],
    ['recepcion', 'Recepción'],
    ['diagnostico', 'Diagnóstico'],
    ['cotizaciones', 'Cotizaciones'],
    ['reparacion', 'Reparación'],
    ['repuestos', 'Repuestos'],
    ['calidad', 'Calidad'],
    ['fotos', 'Fotos'],
    ['pagos', 'Pagos'],
    ['notas', 'Observaciones'],
    ['historial', 'Historial'],
    ['entrega', 'Entrega'],
];

export default function Show({ orden, opciones, ahora, hoy, negocio }: Props) {
    const [cambiandoEstado, setCambiandoEstado] = useState(false);
    const [whatsapp, setWhatsapp] = useState(false);
    const cerrada = ['entregado', 'cancelado'].includes(orden.estado);
    const r = orden.recepcion;
    // Etapa 16A: cada bloque queda de solo lectura sin la capacidad que lo modifica.
    const puede = usePuede();
    const avanzado = useAvanzado(); // etapa 20: asignaciones y costos, en modo avanzado
    const trabaja = puede('ordenes.trabajar');
    // Correcciones funcionales: con la base actualizada, checklist real y reloj automático.
    const corregida = Boolean(orden.control_calidad?.disponible);
    // Etapa 22: responsables, datos protegidos, fallas y observaciones (solo con la base actualizada).
    const e22 = orden.etapa22 ?? null;
    const soloEtapa22 = ['responsables', 'datos-protegidos', 'notas'];

    return (
        <AdminLayout title={`Orden ${orden.numero}`}>
            <AvisoExito />

            {/* Resumen */}
            <div className="mb-4 rounded-2xl border border-gray-200 bg-white p-5 md:p-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <Link href={route('panel.ordenes.index')} className="text-sm text-gray-500 hover:text-gray-700">
                            ← Órdenes
                        </Link>
                        <h2 className="mt-1 font-mono text-xl font-semibold text-gray-800">{orden.numero}</h2>
                        {/* Etapa 16B: tipo de cliente guardado en la orden; sin él, es una orden con la numeración anterior al cambio. */}
                        <p className="text-xs text-gray-500">
                            {orden.categoria
                                ? `Cliente ${orden.categoria.toLowerCase()}`
                                : 'Numeración anterior al cambio de formato · sin tipo de cliente registrado'}
                            {orden.numero_anterior && ` · número anterior ${orden.numero_anterior}`}
                        </p>
                        <p className="text-sm text-gray-700">
                            {orden.equipo} · {orden.cliente}
                        </p>
                        <p className="mt-2 flex flex-wrap items-center gap-2">
                            <span className={`rounded-full px-2.5 py-0.5 text-sm font-medium ${CLASE_ESTADO[orden.estado] ?? ''}`}>
                                {orden.estado_texto}
                            </span>
                            {orden.atrasada && (
                                <span className="inline-flex items-center gap-1 text-sm font-semibold text-red-700">
                                    <AlertTriangle className="size-4" aria-hidden="true" />
                                    Atrasada (estimada {orden.fecha_estimada})
                                </span>
                            )}
                        </p>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <BotonTomar orden={orden} />
                        {!cerrada && trabaja && orden.estado !== 'entregado' && (
                            <button type="button" onClick={() => setCambiandoEstado(true)} className={botonPrimario}>
                                Cambiar estado
                            </button>
                        )}
                        <a
                            href={route('panel.ordenes.comprobante', [orden.id, 'recepcion'])}
                            target="_blank"
                            rel="noreferrer"
                            className={botonSecundario}
                        >
                            <Printer className="size-4" aria-hidden="true" />
                            Comprobante de recepción
                        </a>
                        <button type="button" onClick={() => setWhatsapp(true)} className={botonSecundario}>
                            Enviar por WhatsApp
                        </button>
                    </div>
                </div>
                <dl className="mt-4 grid grid-cols-2 gap-3 border-t border-gray-100 pt-4 sm:grid-cols-4">
                    <Dato label="Ingreso">{r.fecha}</Dato>
                    <DatosEditables orden={orden} opciones={opciones} cerrada={cerrada || !puede('ordenes.editar')} />
                    {/* Etapa 16B: sin "ordenes.importes" no llegan totales ni precio informado. */}
                    {orden.totales !== null && (
                        <Dato label="Pendiente de pago">{centavos(orden.totales.pendiente) > 0 ? moneda(orden.totales.pendiente) : 'Nada'}</Dato>
                    )}
                    {r.precio && (
                        <div>
                            <dt className="text-xs font-medium text-gray-500">Precio informado</dt>
                            <dd className="text-sm font-semibold text-brand-700">{r.precio}</dd>
                        </div>
                    )}
                </dl>
                {/* Etapa 21.7: enlace configurable en Ajustes avanzados; MobilPro no redacta el contenido. */}
                {negocio.terminos_url && (
                    <p className="mt-3 border-t border-gray-100 pt-3 text-xs text-gray-500">
                        Términos y condiciones:{' '}
                        <a href={negocio.terminos_url} target="_blank" rel="noreferrer" className="break-all text-brand-600 underline">
                            {negocio.terminos_url}
                        </a>
                    </p>
                )}
            </div>
            <ImagenWhatsApp abierto={whatsapp} onClose={() => setWhatsapp(false)} orden={orden.para_cliente} negocio={negocio} />

            {/* Correcciones funcionales: tiempo de la orden (automático) y las tres acciones de cierre. */}
            {corregida && (
                <div className="mb-4">
                    <RelojOrden reloj={orden.reloj} />
                </div>
            )}
            <AccionesFinales orden={orden} trabaja={trabaja} />

            <nav aria-label="Secciones de la orden" className="sticky top-16 z-10 -mx-1 mb-4 overflow-x-auto bg-gray-50/95 px-1 py-2 backdrop-blur">
                <ul className="flex gap-1.5">
                    {SECCIONES.filter(([id]) => (id !== 'pagos' || orden.totales !== null) && (e22 !== null || !soloEtapa22.includes(id))).map(([id, texto]) => (
                        <li key={id}>
                            <a
                                href={`#${id}`}
                                className="block rounded-full border border-gray-200 bg-white px-3 py-1 text-xs font-medium whitespace-nowrap text-gray-700 hover:bg-gray-100"
                            >
                                {texto}
                            </a>
                        </li>
                    ))}
                </ul>
            </nav>

            <div className="space-y-4">
                <Tarjeta id="cliente" titulo="Cliente">
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <div className="text-sm">
                            <Link href={route('panel.clientes.show', orden.cliente_id)} className="font-semibold text-brand-700 hover:underline">
                                {orden.cliente}
                            </Link>
                            {orden.cliente_dado_de_baja && <span className="ml-2 text-xs font-medium text-red-700">(dado de baja)</span>}
                            {orden.cliente_snapshot?.identificacion && <p className="text-gray-600">{orden.cliente_snapshot.identificacion}</p>}
                        </div>
                    </div>
                    {orden.contactos.length > 0 && (
                        <ul className="mt-3 space-y-2">
                            {orden.contactos.map((c) => (
                                <li key={c.id} className="flex flex-wrap items-center justify-between gap-2 text-sm">
                                    <span>
                                        <span className="text-gray-500">{c.tipo_texto}:</span> {c.valor}
                                        {c.principal && <span className="ml-1 text-xs text-brand-600">(principal)</span>}
                                    </span>
                                    <AccionesContacto acciones={c.acciones} valor={c.valor} />
                                </li>
                            ))}
                        </ul>
                    )}
                </Tarjeta>

                {e22 && <Responsables datos={e22} tecnico={orden.tecnico} responsable={orden.responsable ?? null} />}

                <Tarjeta id="equipo" titulo="Equipo">
                    {orden.dispositivo ? (
                        <p className="text-sm font-semibold text-gray-800">
                            {nombreEquipo(orden.dispositivo.marca, orden.dispositivo.modelo)}
                            {orden.dispositivo.codigo ? (
                                <span className="ml-2 text-xs font-normal text-gray-500">Código técnico: {orden.dispositivo.codigo}</span>
                            ) : (
                                orden.dispositivo.codigos.length > 0 && (
                                    <span className="ml-2 text-xs font-normal text-gray-500">({orden.dispositivo.codigos.join(', ')})</span>
                                )
                            )}
                        </p>
                    ) : puede('ordenes.editar') || trabaja ? (
                        <VincularModelo orden={orden} />
                    ) : (
                        <p className="text-sm font-semibold text-gray-800">{orden.equipo_no_catalogado}</p>
                    )}
                    <dl className="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-4">
                        <Dato label="Tipo">{orden.unidad.tipo}</Dato>
                        <Dato label="Color">{orden.unidad.color}</Dato>
                        <Dato label="IMEI 1">{orden.unidad.imei1}</Dato>
                        <Dato label="IMEI 2">{orden.unidad.imei2}</Dato>
                        <Dato label="Serie">{orden.unidad.serie}</Dato>
                        <Dato label="Otra identificación">{orden.unidad.identificacion_adicional}</Dato>
                        <Dato label="Al recibirlo">{orden.unidad.encendido}</Dato>
                        <Dato label="Acceso">{orden.unidad.desbloqueo}</Dato>
                        {orden.unidad.elementos.some((e) => e.recibido !== null) && (
                            <Dato label="Elementos recibidos">
                                {orden.unidad.elementos.map((e) => `${e.texto}: ${e.recibido ? 'Sí' : 'No'}`).join(' · ')}
                            </Dato>
                        )}
                    </dl>
                    {orden.unidad.observaciones && <p className="mt-2 text-sm whitespace-pre-line text-gray-700">{orden.unidad.observaciones}</p>}
                    <VerificacionEquipoPanel orden={orden} puede={trabaja} />
                </Tarjeta>

                {e22 && <DatosProtegidosPanel ordenId={orden.id} datos={e22} cerrada={cerrada} />}

                <PanelCredencial orden={orden} opciones={opciones} />

                <Tarjeta id="recepcion" titulo="Recepción">
                    {e22 && <FallasOrden ordenId={orden.id} datos={e22} cerrada={cerrada} puede={puede('ordenes.editar') || trabaja} />}
                    <div className="mb-4">
                        <p className="mb-1.5 text-xs font-medium text-gray-500">Tipo de trabajo / falla principal</p>
                        {cerrada ? (
                            <p className="text-sm text-gray-800">
                                {orden.tipos_trabajo_asignados.map((t) => (t.detalle ? `${t.texto} (${t.detalle})` : t.texto)).join(', ') ||
                                    'Sin clasificar'}
                            </p>
                        ) : (
                            <EditorTipos orden={orden} opciones={opciones} />
                        )}
                    </div>
                    <dl className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <Dato label="Falla declarada por el cliente">{r.falla_declarada}</Dato>
                        <Dato label="¿Cómo se dañó?">{r.como_se_dano ?? null}</Dato>
                        <Dato label="Desde">{r.falla_desde}</Dato>
                        <Dato label="Antecedentes">{r.antecedentes}</Dato>
                        <Dato label="Estado general">{r.estado_general}</Dato>
                        <Dato label="Recibió">{r.recibido_por}</Dato>
                        <Dato label="Avisarle por">{r.medio_comunicacion}</Dato>
                        <Dato label="Daños visibles">{r.danos.length ? r.danos.join(', ') : null}</Dato>
                        <Dato label="Detalle de daños">{r.danos_observaciones}</Dato>
                        <Dato label="Accesorios">
                            {r.accesorios.length
                                ? r.accesorios
                                      .map(
                                          (a) =>
                                              `${a.cantidad > 1 ? `${a.cantidad} × ` : ''}${a.nombre}${a.observacion ? ` (${a.observacion})` : ''}`,
                                      )
                                      .join(', ')
                                : 'Sin accesorios'}
                        </Dato>
                        <Dato label="Observaciones">{r.observaciones}</Dato>
                    </dl>
                    <details className="mt-3">
                        <summary className="cursor-pointer text-sm font-medium text-gray-700">Checklist de ingreso</summary>
                        <ul className="mt-2 grid grid-cols-1 gap-x-6 text-sm sm:grid-cols-2">
                            {r.checklist.map((c) => (
                                <li key={c.item} className="flex justify-between gap-2 border-b border-gray-100 py-1">
                                    <span>{c.texto}</span>
                                    <span
                                        className={`text-xs font-medium ${c.resultado === 'funciona' ? 'text-green-700' : c.resultado === 'falla' ? 'text-red-700' : 'text-gray-500'}`}
                                    >
                                        {opciones.resultados_checklist.find((o) => o.valor === c.resultado)?.texto}
                                        {c.observacion && ` · ${c.observacion}`}
                                    </span>
                                </li>
                            ))}
                        </ul>
                        {r.checklist_observaciones && <p className="mt-2 text-sm text-gray-700">{r.checklist_observaciones}</p>}
                    </details>
                </Tarjeta>

                <PactoOrden ordenId={orden.id} pacto={orden.pacto} cerrada={orden.estado === 'entregado'} />
                {/* El cronómetro manual queda solo para bases sin actualizar; con el reloj automático se ven las etapas. */}
                <Tiempos orden={orden} puedeCronometrar={trabaja && !cerrada && !corregida} />
                <Diagnostico orden={orden} opciones={opciones} cerrada={cerrada || !trabaja} />
                <Cotizaciones orden={orden} opciones={opciones} ahora={ahora} hoy={hoy} cerrada={cerrada || !puede('cotizaciones.crear')} />
                <Reparacion orden={orden} opciones={opciones} cerrada={cerrada || !trabaja} />
                <Repuestos orden={orden} />
                {corregida ? <ChecklistCalidad orden={orden} puede={puede('ordenes.control_calidad')} /> : <ControlCalidad orden={orden} opciones={opciones} />}
                <Fotos orden={orden} cerrada={cerrada || !puede('ordenes.editar')} />
                <Pagos orden={orden} opciones={opciones} />
                {orden.costos && avanzado && <CostosOrden ordenId={orden.id} costos={orden.costos} />}

                {e22 && <NotasYCambios ordenId={orden.id} datos={e22} cerrada={cerrada} />}

                <Tarjeta id="historial" titulo="Historial">
                    <ol className="relative space-y-3 border-l border-gray-200 pl-4">
                        {orden.historial.map((h) => (
                            <li key={h.id} className="text-sm">
                                <span
                                    className="absolute -left-1.5 mt-1.5 size-3 rounded-full border-2 border-white bg-brand-400"
                                    aria-hidden="true"
                                />
                                <p className="text-gray-800">
                                    {h.anterior ? (
                                        <>
                                            {h.anterior} → <span className="font-semibold">{h.nuevo}</span>
                                        </>
                                    ) : (
                                        <span className="font-semibold">{h.nuevo}</span>
                                    )}
                                    {h.excepcion && (
                                        <span className="ml-2 rounded bg-amber-100 px-1.5 py-0.5 text-xs font-semibold text-amber-800">
                                            Excepción administrativa
                                        </span>
                                    )}
                                </p>
                                <p className="text-xs text-gray-500">
                                    {h.fecha} · {h.usuario ?? 'Sistema'}
                                </p>
                                {h.observacion && <p className="text-xs whitespace-pre-line text-gray-600">{h.observacion}</p>}
                            </li>
                        ))}
                    </ol>
                    {/* Etapa 17A: quién asignó, tomó o liberó la orden, y por qué. */}
                    {orden.asignaciones.length > 0 && avanzado && (
                        <div className="mt-4 border-t border-gray-100 pt-3">
                            <p className="mb-2 text-xs font-semibold text-gray-600">Asignación de técnicos</p>
                            <ul className="space-y-1.5 text-sm">
                                {orden.asignaciones.map((a) => (
                                    <li key={a.id}>
                                        <span className="text-gray-800">
                                            {a.usuario ?? 'Sistema'} {a.accion.toLowerCase()}
                                            {a.tecnico && a.accion !== 'Tomó' && ` → ${a.tecnico}`}
                                            {a.anterior && a.accion !== 'Liberó' && ` (antes: ${a.anterior})`}
                                        </span>
                                        <span className="block text-xs text-gray-500">
                                            {a.fecha}
                                            {a.motivo && ` · ${a.motivo}`}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}
                </Tarjeta>

                <Entrega orden={orden} opciones={opciones} />
            </div>

            <CambioEstado orden={orden} estados={opciones.estados} abierto={cambiandoEstado} onClose={() => setCambiandoEstado(false)} />
        </AdminLayout>
    );
}

/** Técnico asignado y fecha estimada (editables mientras la orden está abierta). */
function DatosEditables({ orden, opciones, cerrada }: { orden: OrdenDetalle; opciones: OpcionesOrden; cerrada: boolean }) {
    const [abierto, setAbierto] = useState(false);
    // Etapa 17A: el técnico lo cambia quien tiene «ordenes.asignar», y solo entre técnicos activos.
    const puedeAsignar = usePuede()('ordenes.asignar');
    const { data, setData, patch, transform, processing, errors } = useForm({
        tecnico_id: orden.tecnico_id ? String(orden.tecnico_id) : '',
        fecha_estimada: orden.fecha_estimada_valor ?? '',
    });
    // La asignación actual se conserva en la lista aunque ya no sea un técnico activo (no se cambia sola).
    const tecnicos =
        orden.tecnico_id && !opciones.tecnicos.some((t) => t.valor === String(orden.tecnico_id))
            ? [{ valor: String(orden.tecnico_id), texto: `${orden.tecnico ?? 'Usuario'} (asignación anterior)` }, ...opciones.tecnicos]
            : opciones.tecnicos;
    const enviar = (e: FormEvent) => {
        e.preventDefault();
        transform((d) => (puedeAsignar ? d : { fecha_estimada: d.fecha_estimada }));
        patch(route('panel.ordenes.datos', orden.id), { preserveScroll: true, onSuccess: () => setAbierto(false) });
    };

    return (
        <>
            <Dato label="Técnico">
                {orden.tecnico ?? 'Sin asignar'}
                {orden.tecnico_valido === false && (
                    <span className="mt-0.5 block text-xs text-amber-700">No es un técnico activo: conviene reasignar la orden.</span>
                )}
            </Dato>
            <div>
                <dt className="text-xs font-medium text-gray-500">Entrega estimada</dt>
                <dd className="text-sm text-gray-800">
                    {orden.fecha_estimada ?? 'Sin fecha'}
                    {!cerrada && (
                        <button type="button" onClick={() => setAbierto(true)} className="ml-2 text-xs font-medium text-brand-600 underline">
                            Editar
                        </button>
                    )}
                </dd>
            </div>
            <Modal abierto={abierto} titulo="Técnico y fecha estimada" onClose={() => setAbierto(false)}>
                <form onSubmit={enviar} className="space-y-3">
                    {puedeAsignar && (
                        <label className="block text-sm">
                            <span className="mb-1 block font-medium text-gray-700">Técnico</span>
                            <select value={data.tecnico_id} onChange={(e) => setData('tecnico_id', e.target.value)} className={inputClase}>
                                <option value="">Sin asignar</option>
                                {tecnicos.map((t) => (
                                    <option key={t.valor} value={t.valor}>
                                        {t.texto}
                                    </option>
                                ))}
                            </select>
                            {(errors as Record<string, string | undefined>).tecnico_id && (
                                <span className="text-xs text-red-500">{(errors as Record<string, string | undefined>).tecnico_id}</span>
                            )}
                        </label>
                    )}
                    <label className="block text-sm">
                        <span className="mb-1 block font-medium text-gray-700">Entrega estimada</span>
                        <input
                            type="datetime-local"
                            value={data.fecha_estimada}
                            onChange={(e) => setData('fecha_estimada', e.target.value)}
                            className={inputClase}
                        />
                        {errors.fecha_estimada && <span className="text-xs text-red-500">{errors.fecha_estimada}</span>}
                    </label>
                    <div className="flex justify-end gap-2">
                        <button type="button" onClick={() => setAbierto(false)} className={botonSecundario}>
                            Cancelar
                        </button>
                        <button type="submit" disabled={processing} className={botonPrimario}>
                            Guardar
                        </button>
                    </div>
                </form>
            </Modal>
        </>
    );
}

/** Equipo recibido fuera del catálogo: se vincula cuando el modelo esté cargado. */
function VincularModelo({ orden }: { orden: OrdenDetalle }) {
    const [elegido, setElegido] = useState<DispositivoOpcion | null>(null);
    const { setData, patch, processing, errors } = useForm({ dispositivo_id: '' });

    return (
        <div className="space-y-2">
            <p className="text-sm font-semibold text-gray-800">{orden.equipo_no_catalogado}</p>
            {orden.solicitud_catalogo === 'pendiente' && (
                <p className="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">
                    Modelo fuera del catálogo: pendiente de alta. Cuando esté cargado en Dispositivos, vinculalo acá (no se crea automáticamente).
                </p>
            )}
            <SelectorDispositivo
                valor={elegido}
                onChange={(d) => {
                    setElegido(d);
                    setData('dispositivo_id', d ? String(d.id) : '');
                }}
                error={errors.dispositivo_id}
            />
            {elegido && (
                <button
                    type="button"
                    disabled={processing}
                    onClick={() => patch(route('panel.ordenes.dispositivo', orden.id), { preserveScroll: true })}
                    className={botonPrimario}
                >
                    Vincular {nombreEquipo(elegido.marca, elegido.modelo)}
                </button>
            )}
        </div>
    );
}
