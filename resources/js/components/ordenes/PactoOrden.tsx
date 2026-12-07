/**
 * Pacto de la orden (etapa 18): fecha pactada, prioridad, posición, responsable,
 * observaciones y fecha estimada. Quien tiene «ordenes.pactar» lo cambia directo y resuelve
 * solicitudes; quien tiene «ordenes.solicitar_cambio» pide cambios y contesta aclaraciones.
 * Las reglas las aplica el servidor (Pactos).
 */
import { Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { Campo, Modal, botonPrimario, botonSecundario, inputClase } from '@/components/clientes/ui';
import { Dato, Tarjeta } from '@/components/ordenes/comun';
import { useAvanzado } from '@/lib/modo';
import { usePuede } from '@/lib/permisos';
import type { Pacto, Solicitud } from '@/types/pactos';
import { ESTADO_PACTO } from '@/types/pactos';

export default function PactoOrden({ ordenId, pacto, cerrada }: { ordenId: number; pacto: Pacto; cerrada: boolean }) {
    const puede = usePuede();
    const avanzado = useAvanzado(); // etapa 20: el historial del pacto, en modo avanzado
    const [editando, setEditando] = useState(false);
    const [pidiendo, setPidiendo] = useState(false);
    const e = ESTADO_PACTO[pacto.estado];

    return (
        <Tarjeta
            id="pacto"
            titulo="Pacto con el cliente"
            acciones={
                !cerrada && (
                    <>
                        {puede('ordenes.pactar') && (
                            <button type="button" onClick={() => setEditando(true)} className={botonSecundario}>
                                Cambiar
                            </button>
                        )}
                        {puede('ordenes.solicitar_cambio') && (
                            <button type="button" onClick={() => setPidiendo(true)} className={botonSecundario}>
                                Pedir un cambio
                            </button>
                        )}
                    </>
                )
            }
        >
            <dl className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                <Dato label="Fecha pactada">
                    {pacto.fecha_pactada_texto ?? 'Sin pactar'}{' '}
                    <span className={`ml-1 rounded-full px-2 py-0.5 text-[11px] font-medium ${e.clase}`}>{e.texto}</span>
                </Dato>
                <Dato label="Prioridad">{pacto.opciones.prioridades[pacto.prioridad] ?? pacto.prioridad}</Dato>
                <Dato label="Posición">{pacto.posicion ?? 'Sin posición'}</Dato>
                <Dato label="Responsable">{pacto.responsable ?? 'Sin responsable'}</Dato>
                <Dato label="Observaciones">{pacto.observaciones}</Dato>
            </dl>
            {pacto.solicitudes.length > 0 && (
                <div className="mt-4">
                    <p className="mb-2 text-xs font-semibold text-gray-600">Solicitudes de cambio</p>
                    <ListaSolicitudes solicitudes={pacto.solicitudes} />
                </div>
            )}
            {pacto.historial.length > 0 && avanzado && (
                <details className="mt-3">
                    <summary className="cursor-pointer text-sm font-medium text-gray-700">Historial del pacto ({pacto.historial.length})</summary>
                    <ul className="mt-2 space-y-1.5 text-xs text-gray-600">
                        {pacto.historial.map((h) => (
                            <li key={h.id}>
                                <span className="font-medium text-gray-800">{h.campo}:</span> {h.anterior ?? '—'} → {h.nuevo ?? '—'}
                                <span className="text-gray-500">
                                    {' '}
                                    · {h.fecha} · {h.usuario}
                                </span>
                                {h.motivo && <span className="block text-gray-500">{h.motivo}</span>}
                            </li>
                        ))}
                    </ul>
                </details>
            )}
            {editando && <ModalPacto ordenId={ordenId} pacto={pacto} onClose={() => setEditando(false)} />}
            {pidiendo && <ModalSolicitud ordenId={ordenId} pacto={pacto} onClose={() => setPidiendo(false)} />}
        </Tarjeta>
    );
}

export function ModalPacto({ ordenId, pacto, onClose }: { ordenId: number; pacto: Pacto; onClose: () => void }) {
    const { data, setData, put, processing, errors } = useForm({
        fecha_pactada: pacto.fecha_pactada ?? '',
        fecha_estimada: pacto.fecha_estimada ?? '',
        prioridad: pacto.prioridad,
        posicion: pacto.posicion === null ? '' : String(pacto.posicion),
        responsable_id: pacto.responsable_id === null ? '' : String(pacto.responsable_id),
        pacto_observaciones: pacto.observaciones ?? '',
        motivo: '',
    });
    const err = errors as Record<string, string | undefined>;
    return (
        <Modal abierto titulo="Pacto con el cliente" onClose={onClose}>
            <form
                onSubmit={(ev) => {
                    ev.preventDefault();
                    put(route('panel.ordenes.pacto', ordenId), { preserveScroll: true, onSuccess: onClose });
                }}
                className="space-y-3"
            >
                {err.pacto && <p className="text-sm text-red-600">{err.pacto}</p>}
                <div className="grid gap-3 sm:grid-cols-2">
                    <Campo label="Fecha pactada" error={err.fecha_pactada}>
                        <input
                            type="datetime-local"
                            value={data.fecha_pactada}
                            onChange={(e) => setData('fecha_pactada', e.target.value)}
                            className={inputClase}
                        />
                    </Campo>
                    <Campo label="Fecha estimada" error={err.fecha_estimada}>
                        <input
                            type="datetime-local"
                            value={data.fecha_estimada}
                            onChange={(e) => setData('fecha_estimada', e.target.value)}
                            className={inputClase}
                        />
                    </Campo>
                    <Campo label="Prioridad" error={err.prioridad}>
                        <select value={data.prioridad} onChange={(e) => setData('prioridad', e.target.value)} className={inputClase}>
                            {Object.entries(pacto.opciones.prioridades).map(([v, t]) => (
                                <option key={v} value={v}>
                                    {t}
                                </option>
                            ))}
                        </select>
                    </Campo>
                    <Campo label="Posición (1 = primero)" error={err.posicion}>
                        <input
                            type="number"
                            min={1}
                            max={9999}
                            value={data.posicion}
                            onChange={(e) => setData('posicion', e.target.value)}
                            className={inputClase}
                        />
                    </Campo>
                    <Campo label="Responsable" error={err.responsable_id} className="sm:col-span-2">
                        <select value={data.responsable_id} onChange={(e) => setData('responsable_id', e.target.value)} className={inputClase}>
                            <option value="">Sin responsable</option>
                            {pacto.opciones.responsables.map((r) => (
                                <option key={r.valor} value={r.valor}>
                                    {r.texto}
                                </option>
                            ))}
                        </select>
                    </Campo>
                </div>
                <Campo label="Observaciones" error={err.pacto_observaciones}>
                    <textarea
                        value={data.pacto_observaciones}
                        onChange={(e) => setData('pacto_observaciones', e.target.value)}
                        rows={2}
                        maxLength={1000}
                        className={`${inputClase} h-auto py-2`}
                    />
                </Campo>
                <Campo label="Motivo del cambio (opcional)" error={err.motivo}>
                    <input value={data.motivo} onChange={(e) => setData('motivo', e.target.value)} maxLength={255} className={inputClase} />
                </Campo>
                <div className="flex justify-end gap-2">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="submit" disabled={processing} className={botonPrimario}>
                        Guardar
                    </button>
                </div>
            </form>
        </Modal>
    );
}

export function ModalSolicitud({ ordenId, pacto, onClose }: { ordenId: number; pacto: Pacto; onClose: () => void }) {
    const { data, setData, post, processing, errors } = useForm({ tipo: 'prioridad', valor: '', motivo: '' });
    const err = errors as Record<string, string | undefined>;
    const esFecha = ['adelantar', 'retrasar', 'fecha'].includes(data.tipo);
    return (
        <Modal abierto titulo="Pedir un cambio" onClose={onClose}>
            <form
                onSubmit={(ev) => {
                    ev.preventDefault();
                    post(route('panel.ordenes.solicitudes.store', ordenId), { preserveScroll: true, onSuccess: onClose });
                }}
                className="space-y-3"
            >
                <p className="text-sm text-gray-600">
                    Quien administra el pacto aprueba, rechaza o te pide una aclaración. Todo queda en el historial.
                </p>
                <Campo label="Qué querés cambiar" error={err.tipo}>
                    <select value={data.tipo} onChange={(e) => setData({ ...data, tipo: e.target.value, valor: '' })} className={inputClase}>
                        {Object.entries(pacto.opciones.tipos).map(([v, t]) => (
                            <option key={v} value={v}>
                                {t}
                            </option>
                        ))}
                    </select>
                </Campo>
                <Campo
                    label={esFecha ? 'Fecha y hora propuestas' : data.tipo === 'posicion' ? 'Posición propuesta' : 'Prioridad propuesta'}
                    error={err.valor}
                >
                    {data.tipo === 'prioridad' ? (
                        <select value={data.valor} onChange={(e) => setData('valor', e.target.value)} className={inputClase}>
                            <option value="">Elegí…</option>
                            {Object.entries(pacto.opciones.prioridades).map(([v, t]) => (
                                <option key={v} value={v}>
                                    {t}
                                </option>
                            ))}
                        </select>
                    ) : (
                        <input
                            type={esFecha ? 'datetime-local' : 'number'}
                            min={esFecha ? undefined : 1}
                            value={data.valor}
                            onChange={(e) => setData('valor', e.target.value)}
                            className={inputClase}
                        />
                    )}
                </Campo>
                <Campo label="Motivo" error={err.motivo}>
                    <textarea
                        value={data.motivo}
                        onChange={(e) => setData('motivo', e.target.value)}
                        rows={2}
                        maxLength={500}
                        className={`${inputClase} h-auto py-2`}
                    />
                </Campo>
                <div className="flex justify-end gap-2">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="submit" disabled={processing || !data.valor || data.motivo.trim().length < 5} className={botonPrimario}>
                        Enviar solicitud
                    </button>
                </div>
            </form>
        </Modal>
    );
}

const CLASE_SOLICITUD: Record<Solicitud['estado'], string> = {
    pendiente: 'bg-amber-100 text-amber-900',
    aclaracion: 'bg-violet-100 text-violet-800',
    aprobada: 'bg-emerald-100 text-emerald-800',
    rechazada: 'bg-red-100 text-red-800',
};

export function ListaSolicitudes({ solicitudes, conOrden = false }: { solicitudes: Solicitud[]; conOrden?: boolean }) {
    const puede = usePuede();
    return (
        <ul className="space-y-2">
            {solicitudes.map((s) => (
                <li key={s.id} className="rounded-lg border border-gray-200 p-3 text-sm">
                    <div className="flex flex-wrap items-center gap-2">
                        <span className={`rounded-full px-2 py-0.5 text-[11px] font-medium ${CLASE_SOLICITUD[s.estado]}`}>{s.estado_texto}</span>
                        {conOrden && s.numero && (
                            <Link
                                href={route('panel.ordenes.show', s.orden_id) + (s.ambito === 'dato' ? '#datos-protegidos' : '#pacto')}
                                className="font-mono text-xs font-semibold text-brand-600 hover:underline"
                            >
                                {s.numero}
                            </Link>
                        )}
                        <span className="font-medium text-gray-800">
                            {s.tipo_texto}: {s.valor_texto}
                        </span>
                    </div>
                    {s.ambito === 'dato' && (
                        <dl className="mt-2 grid grid-cols-1 gap-x-4 gap-y-1 text-xs sm:grid-cols-2">
                            <div>
                                <dt className="inline text-gray-500">Dato original: </dt>
                                <dd className="inline text-gray-800">{s.valor_anterior ?? 'Vacío'}</dd>
                            </div>
                            <div>
                                <dt className="inline text-gray-500">Lo fijó: </dt>
                                <dd className="inline text-gray-800">
                                    {s.autor_original ?? 'Sin registro'}
                                    {s.autor_nivel != null && ` (nivel ${s.autor_nivel})`}
                                </dd>
                            </div>
                            <div>
                                <dt className="inline text-gray-500">Cambio pedido: </dt>
                                <dd className="inline font-medium text-gray-800">{s.valor_texto}</dd>
                            </div>
                            <div>
                                <dt className="inline text-gray-500">Clase: </dt>
                                <dd className="inline text-gray-800">{s.clase}</dd>
                            </div>
                        </dl>
                    )}
                    <p className="mt-1 text-gray-700">
                        <span className="text-xs text-gray-500">Motivo: </span>
                        {s.motivo}
                    </p>
                    <p className="text-xs text-gray-500">
                        Pidió {s.usuario}
                        {s.solicitante_nivel != null && ` (nivel ${s.solicitante_nivel})`}, {s.fecha}
                        {s.resolvio && `. Resolvió ${s.resolvio}${s.resuelto ? ` el ${s.resuelto}` : ''}`}
                    </p>
                    {s.respuesta && (
                        <p className="mt-1 text-xs text-gray-700">
                            <strong>{s.estado === 'rechazada' ? 'Motivo del rechazo' : s.estado === 'aprobada' ? 'Nota' : 'Pregunta'}:</strong>{' '}
                            {s.respuesta}
                        </p>
                    )}
                    {s.aclaracion_respuesta && (
                        <p className="text-xs text-gray-700">
                            <strong>Aclaración:</strong> {s.aclaracion_respuesta}
                        </p>
                    )}
                    {s.estado === 'pendiente' && (s.puede_resolver ?? puede('ordenes.pactar')) && <Resolver s={s} />}
                    {s.estado === 'aclaracion' && s.mia && <Aclarar s={s} />}
                </li>
            ))}
        </ul>
    );
}

function Resolver({ s }: { s: Solicitud }) {
    const [respuesta, setRespuesta] = useState('');
    const [error, setError] = useState<string | null>(null);
    const enviar = (decision: 'aprobar' | 'rechazar' | 'aclaracion') =>
        router.post(
            route('panel.solicitudes.resolver', s.id),
            { decision, respuesta },
            {
                preserveScroll: true,
                onError: (e) => setError(e.respuesta ?? e.decision ?? 'No se pudo resolver.'),
                onSuccess: () => setError(null),
            },
        );
    return (
        <div className="mt-2 space-y-2">
            <input
                value={respuesta}
                onChange={(e) => setRespuesta(e.target.value)}
                placeholder="Respuesta (obligatoria para rechazar o pedir aclaración)"
                maxLength={500}
                className={`${inputClase} h-9`}
            />
            {error && <p className="text-xs text-red-600">{error}</p>}
            <div className="flex flex-wrap gap-2">
                <button type="button" onClick={() => enviar('aprobar')} className={`${botonPrimario} px-3 py-1 text-xs`}>
                    Aprobar
                </button>
                <button type="button" onClick={() => enviar('aclaracion')} className={`${botonSecundario} px-3 py-1 text-xs`}>
                    Pedir aclaración
                </button>
                <button type="button" onClick={() => enviar('rechazar')} className={`${botonSecundario} px-3 py-1 text-xs text-red-700`}>
                    Rechazar
                </button>
            </div>
        </div>
    );
}

function Aclarar({ s }: { s: Solicitud }) {
    const { data, setData, post, processing, errors } = useForm({ aclaracion: '' });
    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                post(route('panel.solicitudes.aclarar', s.id), { preserveScroll: true });
            }}
            className="mt-2 flex flex-col gap-2 sm:flex-row"
        >
            <input
                value={data.aclaracion}
                onChange={(e) => setData('aclaracion', e.target.value)}
                placeholder="Tu aclaración"
                maxLength={500}
                className={`${inputClase} h-9`}
            />
            <button type="submit" disabled={processing || data.aclaracion.trim().length < 3} className={`${botonPrimario} px-3 py-1 text-xs`}>
                Responder
            </button>
            {errors.aclaracion && <p className="text-xs text-red-600">{errors.aclaracion}</p>}
        </form>
    );
}
