/**
 * Ficha de la orden (etapa 13): acceso al dispositivo y tipos de trabajo.
 *
 * PanelCredencial
 * - La página nunca recibe el PIN, patrón o contraseña: solo si hay uno y quién lo cargó. El dato se ve en la cabecera
 *   (AccesoCabecera), que lo pide aparte (POST JSON sin caché); cada consulta queda registrada.
 * - "Eliminar ahora" lo borra antes de tiempo; al entregar o cerrar la orden se borra solo.
 *
 * EditorTipos: cambia los tipos de trabajo de la orden.
 */
import { router, useForm } from '@inertiajs/react';
import { ShieldCheck, Trash2 } from 'lucide-react';
import type { FormEvent } from 'react';
import { useEffect, useState } from 'react';
import { route } from 'ziggy-js';
import { Modal, ModalConfirmar, botonPrimario, botonSecundario, inputClase } from '@/components/clientes/ui';
import AccesoDispositivo from '@/components/ordenes/AccesoDispositivo';
import PatronDesbloqueo from '@/components/ordenes/PatronDesbloqueo';
import TiposTrabajo from '@/components/ordenes/TiposTrabajo';
import { Tarjeta } from '@/components/ordenes/comun';
import { enviarJson } from '@/lib/http';
import { usePuede } from '@/lib/permisos';
import type { OpcionesOrden, OrdenDetalle } from '@/types/operaciones';

const CERRADAS = ['entregado', 'cancelado', 'sin_reparacion'];

export function PanelCredencial({ orden, opciones }: { orden: OrdenDetalle; opciones: OpcionesOrden }) {
    const c = orden.credencial;
    const cerrada = CERRADAS.includes(orden.estado);
    const puede = usePuede();
    const elimina = puede('credenciales.registrar');
    const registra = elimina || puede('ordenes.trabajar');
    const [eliminando, setEliminando] = useState(false);
    const [cargando, setCargando] = useState(false);

    return (
        <Tarjeta
            id="acceso"
            titulo="Acceso al dispositivo"
            acciones={
                c?.disponible ? (
                    elimina && (
                        <button type="button" onClick={() => setEliminando(true)} className={botonSecundario}>
                            <Trash2 className="size-4" /> Eliminar ahora
                        </button>
                    )
                ) : (
                    !cerrada &&
                    registra &&
                    !cargando && (
                        <button type="button" onClick={() => setCargando(true)} className={botonSecundario}>
                            Registrar desbloqueo
                        </button>
                    )
                )
            }
        >
            <dl className="grid grid-cols-1 gap-3 text-sm sm:grid-cols-3">
                <div>
                    <dt className="text-xs font-medium text-gray-500">Método declarado</dt>
                    <dd className="text-gray-800">{orden.unidad.desbloqueo}</dd>
                </div>
                {c && (
                    <>
                        <div>
                            <dt className="text-xs font-medium text-gray-500">Dato guardado</dt>
                            <dd className="text-gray-800">
                                {c.disponible ? (
                                    <span className="inline-flex items-center gap-1 text-green-700">
                                        <ShieldCheck className="size-4" /> {c.metodo_texto} cifrado
                                    </span>
                                ) : (
                                    <span className="text-gray-500">
                                        Eliminado {c.eliminada_el}
                                        {c.motivo_eliminacion && ` · ${c.motivo_eliminacion}`}
                                    </span>
                                )}
                            </dd>
                        </div>
                        <div>
                            <dt className="text-xs font-medium text-gray-500">Registrado</dt>
                            <dd className="text-gray-800">
                                {c.registrada_el} {c.registrada_por && `· ${c.registrada_por}`}
                            </dd>
                        </div>
                    </>
                )}
            </dl>
            {c?.disponible && (
                <p className="mt-3 text-xs text-gray-500">
                    Está a la vista arriba, en la cabecera de la orden. Se borra sola al entregar, cancelar o cerrar la orden sin reparación. No sale en comprobantes.
                </p>
            )}

            {cargando && <RegistrarCredencial orden={orden} opciones={opciones} onListo={() => setCargando(false)} />}

            {c && c.accesos.length > 0 && (
                <details className="mt-3">
                    <summary className="cursor-pointer text-sm font-medium text-gray-700">Registro de accesos ({c.accesos.length})</summary>
                    <ul className="mt-2 divide-y divide-gray-100 text-sm">
                        {c.accesos.map((a, i) => (
                            <li key={i} className="flex flex-wrap justify-between gap-2 py-1.5">
                                <span>
                                    {a.accion} · <span className="text-gray-600">{a.usuario}</span>
                                </span>
                                <span className="text-xs text-gray-500">{a.fecha}</span>
                            </li>
                        ))}
                    </ul>
                </details>
            )}

            <ModalConfirmar
                abierto={eliminando}
                titulo="Eliminar credencial"
                textoBoton="Eliminar"
                peligro
                onClose={() => setEliminando(false)}
                onConfirmar={() =>
                    router.delete(route('panel.ordenes.credencial.destroy', orden.id), { preserveScroll: true, onFinish: () => setEliminando(false) })
                }
            >
                <p>Se borra el dato de desbloqueo de la orden {orden.numero}. No se puede recuperar; queda registrado quién lo eliminó.</p>
            </ModalConfirmar>
        </Tarjeta>
    );
}

function RegistrarCredencial({
    orden,
    opciones,
    onListo,
}: {
    orden: OrdenDetalle;
    opciones: OpcionesOrden;
    onListo: () => void;
}) {
    const conDato = opciones.desbloqueo.filter((o) => ['pin', 'patron', 'contrasena'].includes(o.valor));
    const inicial = conDato.some((o) => o.valor === orden.desbloqueo_metodo) ? orden.desbloqueo_metodo : 'pin';
    const { data, setData, post, processing, errors, reset } = useForm({ metodo: inicial, credencial_valor: '', credencial_consentimiento: false });

    const enviar = (e: FormEvent) => {
        e.preventDefault();
        post(route('panel.ordenes.credencial.store', orden.id), {
            preserveScroll: true,
            onSuccess: () => {
                reset();
                onListo();
            },
        });
    };

    return (
        <form onSubmit={enviar} className="mt-4 space-y-3 rounded-xl border border-gray-200 p-4">
            <AccesoDispositivo
                opciones={conDato}
                metodo={data.metodo}
                valor={data.credencial_valor}
                consentimiento={data.credencial_consentimiento}
                onMetodo={(m) => setData('metodo', m)}
                onValor={(v) => setData('credencial_valor', v)}
                onConsentimiento={(v) => setData('credencial_consentimiento', v)}
                errores={{ metodo: errors.metodo, valor: errors.credencial_valor, consentimiento: errors.credencial_consentimiento }}
                compacto
            />
            <div className="flex justify-end gap-2">
                <button type="button" onClick={onListo} className={botonSecundario}>
                    Cancelar
                </button>
                <button type="submit" disabled={processing || data.credencial_valor === ''} className={botonPrimario}>
                    Guardar cifrado
                </button>
            </div>
        </form>
    );
}

export function EditorTipos({ orden, opciones }: { orden: OrdenDetalle; opciones: OpcionesOrden }) {
    const [editando, setEditando] = useState(false);
    const edita = usePuede()('ordenes.editar');
    // P01d: «Otro» lleva el trabajo concreto (Detallar trabajo a realizar).
    const otros = opciones.tipos_trabajo.filter((t) => t.detalle === 'otro').map((t) => t.valor);
    const { data, setData, put, processing, errors } = useForm({
        tipos_trabajo: orden.tipos_trabajo_ids,
        tipos_detalle: Object.fromEntries(
            orden.tipos_trabajo_asignados.filter((t) => t.clave === 'otro').map((t) => [t.valor, t.detalle ?? '']),
        ) as Record<string, string>,
    });
    // Activos + los que ya tenía la orden (aunque se hayan desactivado después).
    const todas = [
        ...opciones.tipos_trabajo,
        ...orden.tipos_trabajo_asignados.filter((a) => !opciones.tipos_trabajo.some((o) => o.valor === a.valor)),
    ];

    if (!editando) {
        return (
            <div className="flex flex-wrap items-center gap-2">
                {orden.tipos_trabajo_asignados.length === 0 ? (
                    <span className="text-sm text-gray-500">Sin clasificar</span>
                ) : (
                    orden.tipos_trabajo_asignados.map((t) => (
                        <span key={t.valor} className="rounded-full bg-brand-50 px-2.5 py-0.5 text-xs font-medium text-brand-700">
                            {t.clave === 'otro' && t.detalle ? t.detalle : `${t.texto}${t.detalle ? ` (${t.detalle})` : ''}`}
                        </span>
                    ))
                )}
                {edita && (
                    <button type="button" onClick={() => setEditando(true)} className="text-xs font-medium text-brand-600 underline">
                        Cambiar
                    </button>
                )}
            </div>
        );
    }

    const err = errors as Record<string, string | undefined>;
    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                put(route('panel.ordenes.tipos', orden.id), { preserveScroll: true, onSuccess: () => setEditando(false) });
            }}
            className="space-y-2"
        >
            <TiposTrabajo
                opciones={todas}
                valor={data.tipos_trabajo}
                onChange={(v) => setData('tipos_trabajo', v)}
                error={err.tipos_trabajo ?? Object.entries(err).find(([k]) => k.startsWith('tipos_trabajo.'))?.[1]}
            />
            {data.tipos_trabajo
                .filter((id) => otros.includes(id))
                .map((id) => (
                    <label key={id} className="block">
                        <span className="mb-1 block text-sm font-medium text-gray-700">Detallar trabajo a realizar</span>
                        <input
                            value={data.tipos_detalle[id] ?? ''}
                            onChange={(e) => setData('tipos_detalle', { ...data.tipos_detalle, [id]: e.target.value })}
                            maxLength={255}
                            placeholder="Ej.: Cambio de FPC"
                            className={inputClase}
                        />
                    </label>
                ))}
            <div className="flex gap-2">
                <button type="submit" disabled={processing} className={botonPrimario}>
                    Guardar
                </button>
                <button type="button" onClick={() => setEditando(false)} className={botonSecundario}>
                    Cancelar
                </button>
            </div>
        </form>
    );
}

/**
 * P01d — Acceso al equipo en la cabecera de la ficha: patrón, PIN o contraseña, siempre a la vista de quien ve la orden
 * (decisión del propietario, diciembre de 2026). No viaja en la página: se pide aparte y el servidor registra la consulta.
 * Sin dato guardado: el método informado al recibir (sin bloqueo, no informado…).
 */
export function AccesoCabecera({ orden }: { orden: OrdenDetalle }) {
    const c = orden.credencial;
    const visible = Boolean(c?.disponible && c.puede_ver);
    const [dato, setDato] = useState<{ metodo: string; valor: string } | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [grande, setGrande] = useState(false);

    useEffect(() => {
        if (!visible) return;
        let vigente = true;
        void enviarJson<{ metodo: string; credencial_valor: string }>(route('panel.ordenes.credencial.ver', orden.id), 'POST', {})
            .then((r) => {
                if (!vigente) return;
                if (r.ok) setDato({ metodo: r.datos.metodo, valor: r.datos.credencial_valor });
                else setError(r.datos.message ?? 'No se pudo mostrar el desbloqueo.');
            })
            .catch(() => vigente && setError('No se pudo mostrar el desbloqueo.'));
        return () => {
            vigente = false;
        };
        // Una consulta por orden abierta, y otra si se carga un dato nuevo (quedan registradas en el servidor).
    }, [visible, orden.id, c?.registrada_el, c?.metodo]);

    let contenido;
    if (!visible) {
        contenido = <p className="text-sm font-medium text-gray-800">{orden.unidad.desbloqueo ?? 'No informado'}</p>;
    } else if (!dato) {
        contenido = <p className={`text-sm ${error ? 'text-red-600' : 'text-gray-500'}`}>{error ?? 'Cargando…'}</p>;
    } else if (dato.metodo === 'patron') {
        contenido = (
            <div className="flex items-center gap-3">
                <button type="button" onClick={() => setGrande(true)} aria-label="Ver el patrón más grande" className="rounded-lg bg-gray-50 p-1">
                    <PatronDesbloqueo valor={dato.valor} soloLectura tamaño={120} />
                </button>
                <p className="text-xs text-gray-500">Tocalo para agrandarlo.</p>
            </div>
        );
    } else {
        contenido = (
            <p className="inline-block rounded-lg bg-gray-100 px-3 py-1.5 font-mono text-lg font-bold tracking-wider break-all whitespace-pre-wrap text-gray-900">
                {dato.valor}
            </p>
        );
    }

    return (
        <div>
            <dt className="text-xs font-medium text-gray-500">{visible ? `Desbloqueo: ${c?.metodo_texto}` : 'Desbloqueo'}</dt>
            <dd className="mt-1">{contenido}</dd>
            {grande && dato && (
                <Modal abierto titulo={`Patrón · ${orden.numero}`} onClose={() => setGrande(false)}>
                    <div className="flex justify-center">
                        <PatronDesbloqueo valor={dato.valor} soloLectura tamaño={260} />
                    </div>
                </Modal>
            )}
        </div>
    );
}
