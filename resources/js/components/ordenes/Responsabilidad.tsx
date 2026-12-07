/**
 * Etapa 22: responsabilidad de la orden en la ficha.
 *
 * - Responsables y participantes (registrados solos a partir de lo que cada uno hizo).
 * - Datos protegidos: cada dato muestra quién lo fijó y con qué nivel. El botón dice lo que
 *   va a pasar: «Cambiar» (se aplica con historial) o «Pedir cambio» (queda una solicitud
 *   para quien tenga autoridad). El servidor decide igual: el botón solo lo anticipa.
 * - Fallas del catálogo según el tipo de equipo (el texto del cliente no se toca).
 * - Observaciones internas (libres) e historial de cambios de datos.
 */
import { Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { Campo, Modal, botonPrimario, botonSecundario, inputClase } from '@/components/clientes/ui';
import { ErroresForm, Tarjeta, areaClase } from '@/components/ordenes/comun';
import SelectorDispositivo from '@/components/operaciones/SelectorDispositivo';
import type { DatoProtegido, Etapa22Orden } from '@/types/etapa22';
import type { DispositivoOpcion } from '@/types/inventario';

const CLASE_CHIP: Record<string, string> = {
    jerarquia: 'bg-blue-50 text-blue-700',
    aprobacion: 'bg-amber-50 text-amber-800',
    historial: 'bg-gray-100 text-gray-700',
    libre: 'bg-green-50 text-green-700',
};

const ENCENDIDO = [
    { valor: 'enciende', texto: 'Enciende' },
    { valor: 'no_enciende', texto: 'No enciende' },
    { valor: 'intermitente', texto: 'Enciende con intermitencias' },
    { valor: 'no_probado', texto: 'No probado' },
];

const MODALIDADES = [
    { valor: 'fijo', texto: 'Precio fijo' },
    { valor: 'rango', texto: 'Precio aproximado' },
    { valor: 'maximo', texto: 'Precio máximo' },
];

type Props = { ordenId: number; datos: Etapa22Orden; tecnico: string | null; responsable: string | null; cerrada: boolean };

/** Responsables, participantes y actividad de la orden. */
export function Responsables({ datos, tecnico, responsable }: Pick<Props, 'datos' | 'tecnico' | 'responsable'>) {
    const [verTodo, setVerTodo] = useState(false);
    const linea = verTodo ? datos.participantes.linea : datos.participantes.linea.slice(0, 8);

    return (
        <Tarjeta id="responsables" titulo="Responsables y participantes">
            <dl className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                <div>
                    <dt className="text-xs font-medium text-gray-500">Técnico que repara</dt>
                    <dd className="text-sm font-semibold text-gray-800">{tecnico ?? 'Sin asignar'}</dd>
                </div>
                <div>
                    <dt className="text-xs font-medium text-gray-500">Responsable o supervisor</dt>
                    <dd className="text-sm font-semibold text-gray-800">{responsable ?? 'Sin responsable'}</dd>
                </div>
                <div>
                    <dt className="text-xs font-medium text-gray-500">Tu nivel de autoridad</dt>
                    <dd className="text-sm text-gray-800">{datos.mi_nivel}</dd>
                </div>
            </dl>

            {datos.participantes.personas.length > 0 && (
                <ul className="mt-4 divide-y divide-gray-100 border-t border-gray-100">
                    {datos.participantes.personas.map((p) => (
                        <li key={p.id} className="flex flex-wrap items-baseline justify-between gap-2 py-2 text-sm">
                            <span>
                                <span className="font-medium text-gray-800">{p.nombre}</span>
                                <span className="ml-1.5 text-xs text-gray-500">
                                    {p.rol ?? 'Sin rol'} · nivel {p.nivel}
                                </span>
                                {p.roles_orden.map((r) => (
                                    <span key={r} className="ml-1.5 rounded-full bg-brand-50 px-2 py-0.5 text-xs font-medium text-brand-700">
                                        {r}
                                    </span>
                                ))}
                            </span>
                            <span className="text-xs text-gray-500">
                                {p.cantidad} {p.cantidad === 1 ? 'intervención' : 'intervenciones'}
                                {p.ultima && `, la última el ${p.ultima}`}
                            </span>
                        </li>
                    ))}
                </ul>
            )}

            {linea.length > 0 && (
                <details className="mt-3">
                    <summary className="cursor-pointer text-sm font-medium text-gray-700">Qué hizo cada uno</summary>
                    <ol className="mt-2 space-y-1.5 text-sm">
                        {linea.map((l, i) => (
                            <li key={i}>
                                <span className="text-gray-800">
                                    {l.usuario}: {l.texto}
                                </span>
                                <span className="block text-xs text-gray-500">{l.fecha}</span>
                            </li>
                        ))}
                    </ol>
                    {!verTodo && datos.participantes.linea.length > 8 && (
                        <button type="button" onClick={() => setVerTodo(true)} className="mt-2 text-xs font-medium text-brand-600 underline">
                            Ver las {datos.participantes.linea.length} intervenciones
                        </button>
                    )}
                </details>
            )}
        </Tarjeta>
    );
}

/** Datos protegidos con su autor y lo que pasa al cambiarlos. */
export function DatosProtegidosPanel({ ordenId, datos, cerrada }: Pick<Props, 'ordenId' | 'datos' | 'cerrada'>) {
    const [editando, setEditando] = useState<DatoProtegido | null>(null);
    const visibles = datos.datos.filter((d) => d.valor !== null || d.modo !== null);
    // Los cargados, a la vista en dos columnas; los vacíos, plegados (se pueden completar igual).
    const cargados = visibles.filter((d) => d.valor !== null);
    const vacios = visibles.filter((d) => d.valor === null);
    const fila = (d: DatoProtegido) => (
        <li key={d.campo} className="flex items-start justify-between gap-2 border-b border-gray-100 py-2.5">
            <div className="min-w-0">
                <p className="text-xs font-medium text-gray-500">
                    {d.etiqueta}
                    <span className={`ml-2 rounded px-1.5 py-0.5 text-[11px] font-medium ${CLASE_CHIP[d.clase] ?? ''}`}>{d.clase_texto}</span>
                </p>
                <p className="text-sm break-words whitespace-pre-line text-gray-800">{d.valor ?? 'Sin dato'}</p>
                {d.autor && (
                    <p className="text-xs text-gray-500">
                        Lo fijó {d.autor} (nivel {d.autor_nivel})
                    </p>
                )}
            </div>
            {!cerrada && d.modo && (
                <button type="button" onClick={() => setEditando(d)} className={`${d.modo === 'directo' ? botonSecundario : botonPrimario} shrink-0`}>
                    {d.modo === 'directo' ? 'Cambiar' : 'Pedir cambio'}
                </button>
            )}
        </li>
    );

    return (
        <Tarjeta id="datos-protegidos" titulo="Datos protegidos">
            <p className="mb-3 text-xs text-gray-500">
                Cada dato guarda quién lo fijó. Si lo fijó alguien con más autoridad que vos, tu cambio queda como solicitud de aprobación.
            </p>
            {cargados.length > 0 && <ul className="grid grid-cols-1 gap-x-6 md:grid-cols-2">{cargados.map(fila)}</ul>}
            {vacios.length > 0 && (
                <details className="mt-3">
                    <summary className="cursor-pointer text-sm font-medium text-gray-700">Datos sin cargar ({vacios.length})</summary>
                    <ul className="mt-1 grid grid-cols-1 gap-x-6 md:grid-cols-2">{vacios.map(fila)}</ul>
                </details>
            )}
            {editando && <EditarDato ordenId={ordenId} dato={editando} responsables={datos.responsables} onClose={() => setEditando(null)} />}
        </Tarjeta>
    );
}

function EditarDato({ ordenId, dato, responsables, onClose }: { ordenId: number; dato: DatoProtegido; responsables: Etapa22Orden['responsables']; onClose: () => void }) {
    const precio = typeof dato.editable === 'object' && dato.editable !== null ? dato.editable : null;
    const [modelo, setModelo] = useState<DispositivoOpcion | null>(null);
    const { data, setData, patch, transform, processing, errors } = useForm({
        valor: typeof dato.editable === 'string' ? dato.editable : '',
        modalidad: precio?.modalidad ?? 'fijo',
        desde: precio?.desde ?? '',
        hasta: precio?.hasta ?? '',
        motivo: '',
    });
    const pide = dato.modo === 'solicitud';
    const enviar = (e: FormEvent) => {
        e.preventDefault();
        transform((d) => ({
            campo: dato.campo,
            valor: dato.campo === 'precio' ? { modalidad: d.modalidad, desde: d.desde, hasta: d.hasta } : d.valor === '' ? null : d.valor,
            motivo: d.motivo,
        }));
        patch(route('panel.ordenes.dato-protegido', ordenId), { preserveScroll: true, onSuccess: onClose });
    };

    let control;
    if (dato.campo === 'dispositivo_id') {
        control = (
            <SelectorDispositivo
                valor={modelo}
                onChange={(d) => {
                    setModelo(d);
                    setData('valor', d ? String(d.id) : '');
                }}
            />
        );
    } else if (dato.campo === 'responsable_id') {
        control = (
            <select value={data.valor} onChange={(e) => setData('valor', e.target.value)} className={inputClase}>
                <option value="">Sin responsable</option>
                {responsables.map((r) => (
                    <option key={r.valor} value={r.valor}>
                        {r.texto}
                    </option>
                ))}
            </select>
        );
    } else if (dato.campo === 'estado_encendido' || dato.campo === 'variante') {
        const ops = dato.campo === 'variante' ? [{ valor: '4G', texto: '4G' }, { valor: '5G', texto: '5G' }] : ENCENDIDO;
        control = (
            <select value={data.valor} onChange={(e) => setData('valor', e.target.value)} className={inputClase}>
                <option value="">Sin dato</option>
                {ops.map((o) => (
                    <option key={o.valor} value={o.valor}>
                        {o.texto}
                    </option>
                ))}
            </select>
        );
    } else if (dato.campo === 'precio') {
        control = (
            <div className="grid grid-cols-1 gap-2 sm:grid-cols-3">
                <select value={data.modalidad} onChange={(e) => setData('modalidad', e.target.value)} className={inputClase} aria-label="Modalidad">
                    {MODALIDADES.map((o) => (
                        <option key={o.valor} value={o.valor}>
                            {o.texto}
                        </option>
                    ))}
                </select>
                {data.modalidad !== 'maximo' && (
                    <input value={data.desde} onChange={(e) => setData('desde', e.target.value)} inputMode="decimal" placeholder={data.modalidad === 'rango' ? 'Desde' : 'Precio'} className={inputClase} />
                )}
                {data.modalidad !== 'fijo' && (
                    <input value={data.hasta} onChange={(e) => setData('hasta', e.target.value)} inputMode="decimal" placeholder={data.modalidad === 'rango' ? 'Hasta' : 'Máximo'} className={inputClase} />
                )}
            </div>
        );
    } else if (dato.campo === 'falla_declarada' || dato.campo === 'observaciones_recepcion' || dato.campo === 'estado_general') {
        control = <textarea rows={3} value={data.valor} onChange={(e) => setData('valor', e.target.value)} className={areaClase} />;
    } else {
        control = <input value={data.valor} onChange={(e) => setData('valor', e.target.value)} className={inputClase} />;
    }

    return (
        <Modal abierto titulo={pide ? `Pedir cambio: ${dato.etiqueta}` : `Cambiar: ${dato.etiqueta}`} onClose={onClose}>
            <form onSubmit={enviar} className="space-y-3">
                <p className="text-sm text-gray-600">
                    Valor actual: <span className="font-medium text-gray-800">{dato.valor ?? 'Sin dato'}</span>
                    {dato.autor && ` (lo fijó ${dato.autor}, nivel ${dato.autor_nivel})`}
                </p>
                {pide && (
                    <p className="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">
                        No se cambia ahora: queda una solicitud con el valor actual, el nuevo y tu motivo para que la resuelva alguien con autoridad.
                    </p>
                )}
                <div>
                    <span className="mb-1.5 block text-sm font-medium text-gray-700">Nuevo valor</span>
                    {control}
                </div>
                <Campo label={pide ? 'Motivo (obligatorio)' : 'Motivo'} error={(errors as Record<string, string | undefined>).motivo}>
                    <input value={data.motivo} onChange={(e) => setData('motivo', e.target.value)} className={inputClase} required={pide} minLength={pide ? 5 : undefined} />
                </Campo>
                <ErroresForm errores={{ ...(errors as Record<string, string | undefined>), motivo: undefined }} />
                <div className="flex justify-end gap-2">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="submit" disabled={processing} className={botonPrimario}>
                        {pide ? 'Enviar solicitud' : 'Guardar cambio'}
                    </button>
                </div>
            </form>
        </Modal>
    );
}

/** Fallas del catálogo del tipo de equipo (varias por orden). */
export function FallasOrden({ ordenId, datos, cerrada, puede }: Pick<Props, 'ordenId' | 'datos' | 'cerrada'> & { puede: boolean }) {
    const [editando, setEditando] = useState(false);
    const actuales = datos.fallas.map((f) => f.valor);
    const { data, setData, put, processing, errors } = useForm<{ fallas: string[] }>({ fallas: actuales });
    const opciones = [...datos.fallas.filter((f) => !datos.fallas_opciones.some((o) => o.valor === f.valor)), ...datos.fallas_opciones];
    const alternar = (v: string) => setData('fallas', data.fallas.includes(v) ? data.fallas.filter((x) => x !== v) : [...data.fallas, v]);

    return (
        <div className="mb-4">
            <div className="mb-1.5 flex items-center justify-between gap-2">
                <p className="text-xs font-medium text-gray-500">Fallas del catálogo</p>
                {!cerrada && puede && opciones.length > 0 && !editando && (
                    <button type="button" onClick={() => setEditando(true)} className="text-xs font-medium text-brand-600 underline">
                        Editar fallas
                    </button>
                )}
            </div>
            {!editando ? (
                <p className="text-sm text-gray-800">{datos.fallas.length ? datos.fallas.map((f) => f.texto).join(', ') : 'Sin fallas del catálogo'}</p>
            ) : (
                <div className="space-y-2">
                    <div className="flex flex-wrap gap-1.5">
                        {opciones.map((o) => {
                            const activa = data.fallas.includes(o.valor);
                            return (
                                <button
                                    key={o.valor}
                                    type="button"
                                    aria-pressed={activa}
                                    onClick={() => alternar(o.valor)}
                                    className={`rounded-full border px-3 py-1 text-xs font-medium ${activa ? 'border-brand-500 bg-brand-50 text-brand-700' : 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50'}`}
                                >
                                    {o.texto}
                                </button>
                            );
                        })}
                    </div>
                    <ErroresForm errores={errors as Record<string, string | undefined>} />
                    <div className="flex gap-2">
                        <button
                            type="button"
                            disabled={processing}
                            onClick={() => put(route('panel.ordenes.fallas', ordenId), { preserveScroll: true, onSuccess: () => setEditando(false) })}
                            className={botonPrimario}
                        >
                            Guardar fallas
                        </button>
                        <button
                            type="button"
                            onClick={() => {
                                setData('fallas', actuales);
                                setEditando(false);
                            }}
                            className={botonSecundario}
                        >
                            Cancelar
                        </button>
                    </div>
                </div>
            )}
        </div>
    );
}

/** Observaciones internas (libres) e historial de cambios de datos. */
export function NotasYCambios({ ordenId, datos, cerrada }: Pick<Props, 'ordenId' | 'datos' | 'cerrada'>) {
    const { data, setData, post, processing, errors, reset } = useForm({ texto: '' });
    const enviar = (e: FormEvent) => {
        e.preventDefault();
        post(route('panel.ordenes.notas', ordenId), { preserveScroll: true, onSuccess: () => reset() });
    };

    return (
        <Tarjeta id="notas" titulo="Observaciones internas y cambios">
            {datos.puede_nota && !cerrada && (
                <form onSubmit={enviar} className="mb-4 flex flex-col gap-2 sm:flex-row sm:items-start">
                    <label className="sr-only" htmlFor="nota-interna">
                        Nueva observación interna
                    </label>
                    <textarea
                        id="nota-interna"
                        rows={2}
                        value={data.texto}
                        onChange={(e) => setData('texto', e.target.value)}
                        placeholder="Observación para el equipo (no la ve el cliente)"
                        className={areaClase}
                    />
                    <button type="submit" disabled={processing || data.texto.trim() === ''} className={`${botonPrimario} shrink-0`}>
                        Agregar
                    </button>
                </form>
            )}
            {errors.texto && <p className="mb-2 text-xs text-red-500">{errors.texto}</p>}
            {datos.notas.length > 0 ? (
                <ul className="space-y-2">
                    {datos.notas.map((n) => (
                        <li key={n.id} className="rounded-lg bg-gray-50 px-3 py-2 text-sm">
                            <p className="whitespace-pre-line text-gray-800">{n.texto}</p>
                            <p className="text-xs text-gray-500">
                                {n.usuario ?? 'Usuario'}, {n.fecha}
                            </p>
                        </li>
                    ))}
                </ul>
            ) : (
                <p className="text-sm text-gray-500">Todavía no hay observaciones internas.</p>
            )}

            {datos.cambios.length > 0 && (
                <div className="mt-4 border-t border-gray-100 pt-3">
                    <p className="mb-2 text-xs font-semibold text-gray-600">Cambios de datos</p>
                    <ul className="space-y-2 text-sm">
                        {datos.cambios.map((c) => (
                            <li key={c.id}>
                                <p className="text-gray-800">
                                    <span className="font-medium">{c.campo}:</span> {c.anterior ?? 'Vacío'} → <span className="font-semibold">{c.nuevo ?? 'Vacío'}</span>
                                    {c.solicitud_id && <span className="ml-2 rounded bg-amber-50 px-1.5 py-0.5 text-xs text-amber-800">Por solicitud aprobada</span>}
                                </p>
                                <p className="text-xs text-gray-500">
                                    {c.fecha}, {c.usuario ?? 'Sistema'} (nivel {c.nivel}){c.motivo && `: ${c.motivo}`}
                                </p>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
            <p className="mt-3 text-xs text-gray-500">
                Las solicitudes de aprobación están en{' '}
                <Link href={route('panel.solicitudes')} className="text-brand-600 underline">
                    Solicitudes
                </Link>
                .
            </p>
        </Tarjeta>
    );
}
