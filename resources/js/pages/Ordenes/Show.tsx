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
import { useEffect, useState } from 'react';
import { route } from 'ziggy-js';
import { BotonAvatar } from '@/components/avatar/Avatar';
import AccionesContacto from '@/components/clientes/AccionesContacto';
import { AvisoExito, Modal, botonPrimario, botonSecundario, inputClase } from '@/components/clientes/ui';
import CambioEstado from '@/components/ordenes/CambioEstado';
import type { Negocio } from '@/components/ordenes/recepcion/ImagenWhatsApp';
import ImagenWhatsApp from '@/components/ordenes/recepcion/ImagenWhatsApp';
import Cotizaciones from '@/components/ordenes/Cotizaciones';
import { EditorTipos, PanelCredencial } from '@/components/ordenes/CredencialOrden';
import { Dato, Tarjeta } from '@/components/ordenes/comun';
import { Entrega, Pagos } from '@/components/ordenes/PagosEntrega';
import { PrestamoEquipo } from '@/components/ordenes/PrestamoEquipo';
import { ControlCalidad, Diagnostico, ESTADOS_REPUESTOS, Fotos, Reparacion, Repuestos } from '@/components/ordenes/Taller';
import CostosOrden from '@/components/ordenes/CostosOrden';
import { Autorizacion, DiagnosticoPrecio, OrdenLista, seVeOrdenLista } from '@/components/ordenes/FlujoSimple';
import { AccionesFinales, BotonTomar, ChecklistCalidad, VerificacionEquipoPanel } from '@/components/ordenes/Correcciones';
import RelojOrden from '@/components/ordenes/RelojOrden';
import { DatosProtegidosPanel, FallasOrden, NotasYCambios, Responsables } from '@/components/ordenes/Responsabilidad';
import { BotonEstrella, ListaEstrellas } from '@/components/ordenes/Estrellas';
import type { EstrellaOrden } from '@/components/ordenes/Estrellas';
import PactoOrden from '@/components/ordenes/PactoOrden';
import Tiempos from '@/components/ordenes/Tiempos';
import { CabeceraTrabajo, ChecklistTecnico } from '@/components/ordenes/TrabajoTecnico';
import SelectorDispositivo from '@/components/operaciones/SelectorDispositivo';
import AdminLayout from '@/layouts/AdminLayout';
import { useAvanzado } from '@/lib/modo';
import { usePuede } from '@/lib/permisos';
import { moneda } from '@/types/clientes';
import type { DispositivoOpcion } from '@/types/inventario';
import { CLASE_ESTADO, centavos } from '@/types/operaciones';
import type { OpcionesOrden, OrdenDetalle } from '@/types/operaciones';
import { nombreEquipo } from '@/lib/nombreEquipo';

type Props = { orden: OrdenDetalle; opciones: OpcionesOrden; ahora: string; hoy: string; negocio: Negocio; estrellas?: EstrellaOrden[] | null };

/**
 * P01: la ficha se ordena en pestañas. «Trabajo» primero (lo que el técnico usa todos los días);
 * el resto queda a un toque. Cada pestaña agrupa secciones que ya existían, sin cambiarlas.
 */
type Pestaña = 'trabajo' | 'notas' | 'checklist' | 'datos' | 'pagos';
const PESTAÑAS: { clave: Pestaña; texto: string; secciones: string[] }[] = [
    { clave: 'trabajo', texto: 'Trabajo', secciones: ['diagnostico', 'cotizaciones', 'reparacion', 'repuestos', 'calidad', 'tiempos'] },
    // P01d: las fotos se agregan y consultan en «Notas e historial».
    { clave: 'notas', texto: 'Notas e historial', secciones: ['notas', 'historial', 'fotos'] },
    { clave: 'checklist', texto: 'Checklist', secciones: ['checklist'] },
    {
        clave: 'datos',
        texto: 'Datos completos',
        secciones: ['cliente', 'responsables', 'equipo', 'datos-protegidos', 'acceso', 'recepcion', 'pacto'],
    },
    { clave: 'pagos', texto: 'Pagos y entrega', secciones: ['pagos', 'costos', 'entrega'] },
];

/**
 * P01c/P01d: con el flujo simple, «Trabajo» muestra diagnóstico y precio, la aprobación (solo
 * cuando hay que decidir), los repuestos utilizados y ORDEN LISTA (trabajo realizado y resultado).
 * El control de calidad opcional va en «Checklist». Las tarjetas completas (diagnóstico
 * detallado, cotizaciones, reparación) quedan en «Datos completos», con su historial.
 */
const PESTAÑAS_P01: typeof PESTAÑAS = PESTAÑAS.map((p) =>
    p.clave === 'trabajo'
        ? { ...p, secciones: ['diagnostico-precio', 'autorizacion', 'repuestos', 'tiempos'] }
        : p.clave === 'checklist'
          ? { ...p, secciones: ['checklist', 'calidad'] }
          : p.clave === 'datos'
            ? { ...p, secciones: [...p.secciones, 'diagnostico', 'cotizaciones', 'reparacion'] }
            : p,
);

function pestañaDe(seccion: string, simple = false): Pestaña | null {
    const lista = simple ? PESTAÑAS_P01 : PESTAÑAS;
    // Un campo dentro de una sección («orden-lista-trabajo») cuenta como su sección.
    return lista.find((p) => p.secciones.some((s) => seccion === s || seccion.startsWith(`${s}-`)))?.clave ?? null;
}

export default function Show({ orden, opciones, ahora, hoy, negocio, estrellas = null }: Props) {
    const [cambiandoEstado, setCambiandoEstado] = useState(false);
    const [whatsapp, setWhatsapp] = useState(false);
    const [editandoDatos, setEditandoDatos] = useState(false);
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
    const p01 = orden.p01 ?? null;
    // P01: la pestaña inicial sigue al ancla de la dirección (#entrega, #pagos…), si la hay.
    const simple = Boolean(p01);
    const [pestaña, setPestaña] = useState<Pestaña>(
        () => (typeof window !== 'undefined' && pestañaDe(window.location.hash.slice(1), simple)) || 'trabajo',
    );
    useEffect(() => {
        const alCambiar = () => {
            const p = pestañaDe(window.location.hash.slice(1), simple);
            if (p) setPestaña(p);
        };
        window.addEventListener('hashchange', alCambiar);
        return () => window.removeEventListener('hashchange', alCambiar);
    }, [simple]);
    const irA = (seccion: string) => {
        const p = pestañaDe(seccion, simple);
        if (p) setPestaña(p);
        window.setTimeout(() => document.getElementById(seccion)?.scrollIntoView({ behavior: 'smooth', block: 'start' }), 50);
    };
    const ver = (p: Pestaña) => pestaña === p;
    const abandonada = orden.estado === 'abandonada';
    // Una abandonada solo se recupera, y lo decide el servidor (sin permiso no ofrece estados).
    const puedeCambiarEstado = !cerrada && trabaja && (!abandonada || orden.transiciones.length > 0);

    return (
        <AdminLayout title={`Orden ${orden.numero}`}>
            <AvisoExito />
            {abandonada && (
                <p role="status" className="mb-4 rounded-xl border border-orange-200 bg-orange-50 px-4 py-3 text-sm text-orange-900">
                    <strong>Orden abandonada.</strong> Conserva toda su información, pero no cuenta como trabajo pendiente ni como lista para retirar.{' '}
                    {puedeCambiarEstado ? 'Para volver a trabajarla, recuperala.' : 'Para volver a trabajarla, la recupera un socio o el administrador.'}
                </p>
            )}

            <BotonAvatar modulo="orden" id={orden.id} />
            {/* Resumen (sin el flujo simple; con P01 todo va en la cabecera unificada de abajo). */}
            {!p01 && (
                <div className="mb-4 rounded-2xl border border-gray-200 bg-white p-5 md:p-6">
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <Link href={route('panel.ordenes.index')} className="text-sm text-gray-500 hover:text-gray-700">
                                ← Órdenes
                            </Link>
                            <h2 className="mt-1 flex items-center gap-2 font-mono text-xl font-semibold text-gray-800">
                                {orden.numero}
                                {estrellas && <BotonEstrella ordenId={orden.id} numero={orden.numero} estrellas={estrellas} />}
                            </h2>
                            {estrellas && estrellas.length > 0 && <ListaEstrellas estrellas={estrellas} />}
                            {/* Etapa 16B: tipo de cliente guardado en la orden; sin él, es una orden con la numeración anterior al cambio. */}
                            <p className="text-xs text-gray-500">
                                {orden.categoria
                                    ? `Cliente ${orden.categoria.toLowerCase()}`
                                    : 'Numeración anterior al cambio de formato · sin tipo de cliente registrado'}
                                {orden.numero_anterior && ` · número anterior ${orden.numero_anterior}`}
                            </p>
                            {/* P01: equipo, cliente y estado se ven en la cabecera de trabajo. */}
                            {!p01 && (
                                <p className="text-sm text-gray-700">
                                    {orden.equipo} · {orden.cliente}
                                </p>
                            )}
                            <p className="mt-2 flex flex-wrap items-center gap-2">
                                {!p01 && (
                                    <span className={`rounded-full px-2.5 py-0.5 text-sm font-medium ${CLASE_ESTADO[orden.estado] ?? ''}`}>
                                        {orden.estado_texto}
                                    </span>
                                )}
                                {orden.atrasada && (
                                    <span className="inline-flex items-center gap-1 text-sm font-semibold text-red-700">
                                        <AlertTriangle className="size-4" aria-hidden="true" />
                                        Atrasada (estimada {orden.fecha_estimada})
                                    </span>
                                )}
                            </p>
                        </div>
                        <div className="flex flex-wrap gap-2">
                            {/* P01: con la cabecera de trabajo, tomar y cambiar estado viven allá. */}
                            {!p01 && <BotonTomar orden={orden} />}
                            {!p01 && puedeCambiarEstado && (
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
                                {orden.para_cliente.mensaje_retiro ? 'Avisar por WhatsApp: lista para retirar' : 'Enviar por WhatsApp'}
                            </button>
                        </div>
                    </div>
                    <dl className="mt-4 grid grid-cols-2 gap-3 border-t border-gray-100 pt-4 sm:grid-cols-4">
                        <Dato label="Ingreso">{r.fecha}</Dato>
                        <DatosEditables orden={orden} opciones={opciones} cerrada={cerrada || !puede('ordenes.editar')} compacto={Boolean(p01)} />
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
            )}
            <ImagenWhatsApp abierto={whatsapp} onClose={() => setWhatsapp(false)} orden={orden.para_cliente} negocio={negocio} />

            {p01 && (
                <CabeceraTrabajo
                    orden={orden}
                    opciones={opciones}
                    p01={p01}
                    trabaja={trabaja}
                    onCambiarEstado={puedeCambiarEstado ? () => setCambiandoEstado(true) : null}
                    onConfirmarModelo={() => irA('equipo')}
                    onIr={irA}
                    onEditarDatos={cerrada || !puede('ordenes.editar') ? null : () => setEditandoDatos(true)}
                    acciones={
                        <>
                            <a
                                href={route('panel.ordenes.comprobante', [orden.id, 'recepcion'])}
                                target="_blank"
                                rel="noreferrer"
                                className={botonSecundario}
                            >
                                <Printer className="size-4" aria-hidden="true" />
                                Comprobante
                            </a>
                            <button type="button" onClick={() => setWhatsapp(true)} className={botonSecundario}>
                                {orden.para_cliente.mensaje_retiro ? 'Avisar por WhatsApp: lista para retirar' : 'Enviar comprobante por WhatsApp'}
                            </button>
                        </>
                    }
                    cambiarDatos={
                        <DatosEditables
                            orden={orden}
                            opciones={opciones}
                            cerrada={cerrada || !puede('ordenes.editar')}
                            compacto
                            abierto={editandoDatos}
                            onAbierto={setEditandoDatos}
                        />
                    }
                />
            )}
            {p01 && negocio.terminos_url && (
                <p className="-mt-2 mb-4 px-1 text-xs text-gray-500">
                    Términos y condiciones:{' '}
                    <a href={negocio.terminos_url} target="_blank" rel="noreferrer" className="break-all text-brand-600 underline">
                        {negocio.terminos_url}
                    </a>
                </p>
            )}
            {/* Correcciones funcionales: tiempo de la orden (automático) y las tres acciones de cierre. */}
            {corregida && (
                <div className="mb-4">
                    <RelojOrden reloj={orden.reloj} />
                </div>
            )}
            {/* P01c: con el flujo simple, terminar es «ORDEN LISTA» (pestaña Trabajo). */}
            {!p01 && <AccionesFinales orden={orden} trabaja={trabaja} />}

            {/* P01 v2: pestañas como las del navegador, pegadas a su contenido; todas con la misma forma. */}
            <nav aria-label="Secciones de la orden" className="sticky top-16 z-10 -mx-1 overflow-x-auto bg-gray-50/95 px-1 pt-2 backdrop-blur">
                <ul className="flex items-end gap-1 border-b border-gray-200" role="tablist">
                    {(simple ? PESTAÑAS_P01 : PESTAÑAS).map((p) => (
                        <li key={p.clave} role="presentation">
                            <button
                                type="button"
                                role="tab"
                                aria-selected={ver(p.clave)}
                                onClick={() => setPestaña(p.clave)}
                                className={`-mb-px block rounded-t-xl border px-4 text-sm font-medium whitespace-nowrap ${ver(p.clave) ? 'border-gray-200 border-b-white bg-white py-2.5 font-semibold text-brand-700 shadow-[inset_0_3px_0_0] shadow-brand-500' : 'border-transparent bg-gray-200/70 py-2 text-gray-600 hover:bg-gray-200 hover:text-gray-800'}`}
                            >
                                {p.texto}
                                {p.clave === 'checklist' && p01 && p01.checklist.length > 0 && (
                                    <span className="ml-1 opacity-80">
                                        ({p01.checklist.filter((c) => c.hecho).length}/{p01.checklist.length})
                                    </span>
                                )}
                            </button>
                        </li>
                    ))}
                </ul>
            </nav>

            <div className="space-y-4 rounded-b-2xl border border-t-0 border-gray-200 bg-white p-3 sm:p-4">
                {ver('datos') && (
                    <>
                        <Tarjeta id="cliente" titulo="Cliente">
                            <div className="flex flex-wrap items-start justify-between gap-3">
                                <div className="text-sm">
                                    <Link
                                        href={route('panel.clientes.show', orden.cliente_id)}
                                        className="font-semibold text-brand-700 hover:underline"
                                    >
                                        {orden.cliente}
                                    </Link>
                                    {orden.cliente_dado_de_baja && <span className="ml-2 text-xs font-medium text-red-700">(dado de baja)</span>}
                                    {orden.cliente_snapshot?.identificacion && (
                                        <p className="text-gray-600">{orden.cliente_snapshot.identificacion}</p>
                                    )}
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
                            {orden.unidad.observaciones && (
                                <p className="mt-2 text-sm whitespace-pre-line text-gray-700">{orden.unidad.observaciones}</p>
                            )}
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

                        {p01 && (
                            <>
                                <Diagnostico orden={orden} opciones={opciones} cerrada={cerrada || !trabaja} />
                                <Cotizaciones
                                    orden={orden}
                                    opciones={opciones}
                                    ahora={ahora}
                                    hoy={hoy}
                                    cerrada={cerrada || !puede('cotizaciones.crear')}
                                />
                                <Reparacion orden={orden} opciones={opciones} cerrada={cerrada || !trabaja} />
                            </>
                        )}
                        <PactoOrden ordenId={orden.id} pacto={orden.pacto} cerrada={orden.estado === 'entregado'} />
                    </>
                )}
                {ver('trabajo') && p01 && (
                    <>
                        <DiagnosticoPrecio orden={orden} p01={p01} />
                        <Autorizacion orden={orden} p01={p01} />
                        {/* Los repuestos se agregan en ORDEN LISTA; esta lista aparece cuando ya hay alguno (y permite devolverlo) o
                            cuando ORDEN LISTA todavía no se ve (orden recién recibida). */}
                        {(orden.repuestos.length > 0 || (trabaja && ESTADOS_REPUESTOS.includes(orden.estado) && !seVeOrdenLista(orden, p01))) && (
                            <Repuestos orden={orden} />
                        )}
                        {/* Con el reloj automático (arriba), el cronómetro manual no se repite acá. */}
                        {!corregida && <Tiempos orden={orden} puedeCronometrar={trabaja && !cerrada} />}
                    </>
                )}
                {ver('trabajo') && !p01 && (
                    <>
                        <Diagnostico orden={orden} opciones={opciones} cerrada={cerrada || !trabaja} />
                        <Cotizaciones orden={orden} opciones={opciones} ahora={ahora} hoy={hoy} cerrada={cerrada || !puede('cotizaciones.crear')} />
                        <Reparacion orden={orden} opciones={opciones} cerrada={cerrada || !trabaja} />
                        <Repuestos orden={orden} />
                        {corregida ? (
                            <ChecklistCalidad orden={orden} puede={puede('ordenes.control_calidad')} />
                        ) : (
                            <ControlCalidad orden={orden} opciones={opciones} />
                        )}
                        {/* El cronómetro manual queda solo para bases sin actualizar; con el reloj automático se ven las etapas. */}
                        <Tiempos orden={orden} puedeCronometrar={trabaja && !cerrada && !corregida} />
                    </>
                )}
                {ver('checklist') && p01 && (
                    <>
                        <ChecklistTecnico
                            orden={orden}
                            p01={p01}
                            puede={trabaja}
                            cerrada={cerrada || orden.estado === 'listo_para_retirar' || orden.estado === 'sin_reparacion'}
                        />
                        {/* P01d: control de calidad opcional (nunca obligatorio para terminar la orden). */}
                        {corregida ? (
                            <ChecklistCalidad orden={orden} puede={puede('ordenes.control_calidad')} />
                        ) : (
                            <ControlCalidad orden={orden} opciones={opciones} />
                        )}
                    </>
                )}
                {ver('pagos') && (
                    <>
                        <Pagos orden={orden} opciones={opciones} />
                        {orden.costos && avanzado && <CostosOrden ordenId={orden.id} costos={orden.costos} />}
                        <PrestamoEquipo orden={orden} />
                        <Entrega orden={orden} opciones={opciones} />
                    </>
                )}
                {ver('notas') && (
                    <>
                        {e22 && <NotasYCambios ordenId={orden.id} datos={e22} cerrada={cerrada} />}
                        <Fotos orden={orden} cerrada={cerrada || !puede('ordenes.editar')} />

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
                            {/* P01d: el historial de responsables se ve siempre acá (antes, solo en modo avanzado). */}
                            {orden.asignaciones.length > 0 && (
                                <div className="mt-4 border-t border-gray-100 pt-3">
                                    <p className="mb-2 text-xs font-semibold text-gray-600">Historial de responsables</p>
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
                    </>
                )}
            </div>

            {/* P01 v2: cerrar la orden queda fijo debajo de cualquier pestaña (no es un desplegable). */}
            {p01 && (
                <div className="mt-4">
                    <OrdenLista orden={orden} p01={p01} />
                </div>
            )}

            <CambioEstado orden={orden} estados={opciones.estados} abierto={cambiandoEstado} onClose={() => setCambiandoEstado(false)} />
        </AdminLayout>
    );
}

/** Técnico asignado y fecha estimada (editables mientras la orden está abierta). */
function DatosEditables({
    orden,
    opciones,
    cerrada,
    compacto = false,
    abierto: abiertoExterno,
    onAbierto,
}: {
    orden: OrdenDetalle;
    opciones: OpcionesOrden;
    cerrada: boolean;
    /** P01d: técnico y fecha ya se ven en la cabecera de trabajo; acá solo queda el botón para cambiarlos. */
    compacto?: boolean;
    /** O1: abierto desde el técnico o la fecha de la cabecera. */
    abierto?: boolean;
    onAbierto?: (abierto: boolean) => void;
}) {
    const [abiertoPropio, setAbiertoPropio] = useState(false);
    const abierto = abiertoExterno ?? abiertoPropio;
    const setAbierto = onAbierto ?? setAbiertoPropio;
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
            {compacto ? (
                !cerrada && (
                    <div className="col-span-2 sm:col-span-1">
                        <button type="button" onClick={() => setAbierto(true)} className="text-sm font-medium text-brand-600 underline">
                            Cambiar técnico o fecha
                        </button>
                    </div>
                )
            ) : (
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
                </>
            )}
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
