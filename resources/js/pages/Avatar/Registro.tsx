/**
 * MODO AVATAR sobre una orden o una venta: datos, estado, importes, movimientos, papelera e
 * historial. Cada acción pide un motivo; Laravel vuelve a controlar todo.
 */
import { Link, router, useForm } from '@inertiajs/react';
import type { FormEvent, ReactNode } from 'react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { FilaIntervencion, PanelNeon, botonNeon } from '@/components/avatar/Avatar';
import { AvisoExito, Campo, Modal, botonPeligro, botonSecundario, inputClase } from '@/components/clientes/ui';
import BuscadorCliente from '@/components/operaciones/BuscadorCliente';
import SelectorDispositivo from '@/components/operaciones/SelectorDispositivo';
import AdminLayout from '@/layouts/AdminLayout';
import { soloImporte } from '@/lib/importe';
import type { CampoAvatar, DocumentoAvatar, GrupoAvatar, IntervencionDeFicha, Modulo, MovimientoAvatar, Valor } from '@/types/avatar';
import { moneda } from '@/types/clientes';
import type { DispositivoOpcion } from '@/types/inventario';
import type { ClienteElegido } from '@/types/operaciones';

type Props = {
    registro: {
        modulo: Modulo;
        id: number;
        numero: string;
        cliente: string | null;
        detalle: string | null;
        estado: string;
        estado_texto: string;
        eliminada: string | null;
        entregada: boolean;
    };
    grupos: GrupoAvatar[];
    estados: Record<string, string> | null;
    importes: DocumentoAvatar[];
    bloqueo_importes: string | null;
    movimientos: MovimientoAvatar[];
    cobros: { id: number; fecha: string; medio: string; importe: string; tipo: string }[];
    dependencias: { texto: string; cantidad: number; importe: string | null }[];
    historial: IntervencionDeFicha[];
};

type R = Props['registro'];

const PESTAÑAS = { datos: 'Datos', estado: 'Estado', importes: 'Importes', movimientos: 'Movimientos', eliminar: 'Eliminar', historial: 'Historial' };
type Pestaña = keyof typeof PESTAÑAS;

export default function Registro(props: Props) {
    const { registro } = props;
    const [pestaña, setPestaña] = useState<Pestaña>(registro.eliminada ? 'historial' : 'datos');
    const visibles = (Object.keys(PESTAÑAS) as Pestaña[]).filter((p) =>
        registro.eliminada ? p === 'historial' : p !== 'estado' || props.estados !== null,
    );

    return (
        <AdminLayout title={`MODO AVATAR · ${registro.numero}`}>
            <AvisoExito />
            <div className="space-y-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h2 className="font-mono text-xl font-semibold text-gray-800">{registro.numero}</h2>
                        <p className="text-sm text-gray-600">
                            {[registro.cliente ?? 'Sin cliente', registro.detalle, registro.estado_texto].filter(Boolean).join(' · ')}
                        </p>
                    </div>
                    {registro.eliminada ? (
                        <Link href={route('panel.avatar.index')} className={botonNeon}>
                            En la papelera desde el {registro.eliminada}: recuperar
                        </Link>
                    ) : (
                        <Link
                            href={route(registro.modulo === 'orden' ? 'panel.ordenes.show' : 'panel.ventas.show', registro.id)}
                            className={botonSecundario}
                        >
                            Volver a la ficha
                        </Link>
                    )}
                </div>
                <div role="tablist" className="flex gap-2 overflow-x-auto p-2">
                    {visibles.map((p) => (
                        <button
                            key={p}
                            type="button"
                            role="tab"
                            aria-selected={pestaña === p}
                            onClick={() => setPestaña(p)}
                            className={pestaña === p ? botonNeon : `${botonSecundario} h-10`}
                        >
                            {PESTAÑAS[p]}
                        </button>
                    ))}
                </div>
                {pestaña === 'datos' && <Datos registro={registro} grupos={props.grupos} />}
                {pestaña === 'estado' && props.estados && <Estado registro={registro} estados={props.estados} />}
                {pestaña === 'importes' && <Importes {...props} />}
                {pestaña === 'movimientos' && <Movimientos registro={registro} movimientos={props.movimientos} cobros={props.cobros} />}
                {pestaña === 'eliminar' && <Eliminar registro={registro} dependencias={props.dependencias} />}
                {pestaña === 'historial' && <Historial historial={props.historial} />}
            </div>
        </AdminLayout>
    );
}

function MensajeError({ children }: { children?: ReactNode }) {
    return children ? <p className="text-sm text-red-600">{children}</p> : null;
}

/** Los errores que no son de un campo del formulario: nunca quedan sin mostrarse. */
function OtrosErrores({ errores, menos }: { errores: Record<string, string>; menos: string[] }) {
    return Object.entries(errores)
        .filter(([k]) => !menos.includes(k))
        .map(([k, t]) => <MensajeError key={k}>{t}</MensajeError>);
}

function Motivo({ valor, onChange, error }: { valor: string; onChange: (v: string) => void; error?: string }) {
    return (
        <Campo label="Motivo (obligatorio)" error={error}>
            <input value={valor} onChange={(e) => onChange(e.target.value)} maxLength={450} className={inputClase} />
        </Campo>
    );
}

/** Edición de cualquier dato: se envían solo los que cambiaron. */
function Datos({ registro, grupos }: { registro: R; grupos: GrupoAvatar[] }) {
    const [cambios, setCambios] = useState<Record<string, Valor>>({});
    const [motivo, setMotivo] = useState('');
    const [errores, setErrores] = useState<Record<string, string>>({});
    const [guardando, setGuardando] = useState(false);
    const [vuelta, setVuelta] = useState(0);

    const clave = (g: GrupoAvatar, c: CampoAvatar) => `${g.entidad}.${g.id}.${c.campo.replace(/\./g, '-')}`;
    const lista = grupos.flatMap((g) =>
        g.campos
            .filter((c) => clave(g, c) in cambios && cambios[clave(g, c)] !== c.valor)
            .map((c) => ({ entidad: g.entidad, id: g.id, campo: c.campo, valor: cambios[clave(g, c)], previo: c.valor })),
    );
    const guardar = (confirma: boolean) =>
        router.put(
            route('panel.avatar.editar', [registro.modulo, registro.id]),
            { motivo, cambios: lista, confirma_saldo: confirma },
            {
                preserveScroll: true,
                onStart: () => setGuardando(true),
                onFinish: () => setGuardando(false),
                onError: (e) => setErrores(e as Record<string, string>),
                onSuccess: () => {
                    setCambios({});
                    setErrores({});
                    setMotivo('');
                    setVuelta((v) => v + 1);
                },
            },
        );

    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                guardar(false);
            }}
            className="space-y-4"
        >
            {grupos
                .filter((g) => g.campos.length > 0)
                .map((g) => (
                    <PanelNeon key={`${g.entidad}-${g.id}-${vuelta}`} titulo={g.titulo}>
                        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                            {g.campos.map((c) => {
                                const k = clave(g, c);
                                return (
                                    <div key={k} className={c.tipo === 'largo' ? 'sm:col-span-2 lg:col-span-3' : ''}>
                                        <Editor
                                            campo={c}
                                            valor={k in cambios ? cambios[k] : c.valor}
                                            onChange={(v) => setCambios((x) => ({ ...x, [k]: v }))}
                                            error={errores[k]}
                                        />
                                    </div>
                                );
                            })}
                        </div>
                    </PanelNeon>
                ))}
            <div className="sticky bottom-0 z-10">
                <PanelNeon titulo={lista.length === 0 ? 'Sin cambios' : `${lista.length} ${lista.length === 1 ? 'cambio' : 'cambios'} sin guardar`}>
                    <div className="flex flex-wrap items-end gap-3">
                        <div className="min-w-64 flex-1">
                            <Motivo valor={motivo} onChange={setMotivo} error={errores.motivo} />
                        </div>
                        <button type="submit" disabled={guardando || lista.length === 0 || motivo.trim() === ''} className={botonNeon}>
                            Guardar cambios
                        </button>
                    </div>
                    {Object.entries(errores)
                        .filter(([k]) => !['motivo', 'saldo'].includes(k) && !(k.split('.').length === 3 && !k.startsWith('cambios.')))
                        .map(([k, t]) => (
                            <MensajeError key={k}>{t}</MensajeError>
                        ))}
                    {errores.saldo && (
                        <div className="mt-2 flex flex-wrap items-center gap-3">
                            <MensajeError>{errores.saldo}</MensajeError>
                            <button type="button" disabled={guardando} onClick={() => guardar(true)} className={botonPeligro}>
                                Confirmar el traslado del saldo
                            </button>
                        </div>
                    )}
                </PanelNeon>
            </div>
        </form>
    );
}

function Editor({ campo, valor, onChange, error }: { campo: CampoAvatar; valor: Valor; onChange: (v: Valor) => void; error?: string }) {
    const [cliente, setCliente] = useState<ClienteElegido | null>(null);
    const [equipo, setEquipo] = useState<DispositivoOpcion | null>(null);
    const texto = valor === null ? '' : String(valor);

    if (campo.tipo === 'cliente' || campo.tipo === 'dispositivo') {
        return (
            <div>
                <p className="mb-1.5 text-sm font-medium text-gray-700">
                    {campo.etiqueta}: {campo.texto ?? 'sin elegir'}
                </p>
                {campo.tipo === 'cliente' ? (
                    <BuscadorCliente
                        valor={cliente}
                        opcional
                        onChange={(c) => {
                            setCliente(c);
                            onChange(c?.id ?? campo.valor);
                        }}
                    />
                ) : (
                    <SelectorDispositivo
                        valor={equipo}
                        onChange={(d) => {
                            setEquipo(d);
                            onChange(d?.id ?? campo.valor);
                        }}
                    />
                )}
                <MensajeError>{error}</MensajeError>
            </div>
        );
    }
    if (campo.tipo === 'booleano' || campo.tipo === 'opcion' || campo.tipo === 'usuario') {
        const opciones: Record<string, string> = campo.tipo === 'booleano' ? { si: 'Sí', no: 'No' } : (campo.opciones ?? {});
        const actual = campo.tipo === 'booleano' ? (valor === null ? '' : valor ? 'si' : 'no') : texto;
        const cambiar = (v: string) => onChange(v === '' ? null : campo.tipo === 'booleano' ? v === 'si' : campo.tipo === 'usuario' ? Number(v) : v);
        return (
            <Campo label={campo.etiqueta} error={error}>
                <select value={actual} onChange={(e) => cambiar(e.target.value)} className={inputClase}>
                    {(!campo.obligatorio || actual === '') && <option value="">—</option>}
                    {actual !== '' && !(actual in opciones) && <option value={actual}>{campo.texto ?? actual}</option>}
                    {Object.entries(opciones).map(([v, t]) => (
                        <option key={v} value={v}>
                            {t}
                        </option>
                    ))}
                </select>
            </Campo>
        );
    }
    const cambiar = (v: string) => onChange(v === '' && campo.valor === null ? null : campo.tipo === 'numero' && /^\d+$/.test(v) ? Number(v) : v);
    return (
        <Campo label={campo.etiqueta} error={error}>
            {campo.tipo === 'largo' ? (
                <textarea value={texto} onChange={(e) => cambiar(e.target.value)} rows={2} className={`${inputClase} h-auto py-2`} />
            ) : (
                <input
                    type={campo.tipo === 'fecha' ? 'datetime-local' : campo.tipo === 'dia' ? 'date' : 'text'}
                    inputMode={campo.tipo === 'importe' ? 'decimal' : campo.tipo === 'numero' ? 'numeric' : undefined}
                    value={texto}
                    onChange={(e) => cambiar(campo.tipo === 'importe' ? soloImporte(e.target.value) : e.target.value)}
                    className={inputClase}
                />
            )}
        </Campo>
    );
}

function Estado({ registro, estados }: { registro: R; estados: Record<string, string> }) {
    const { data, setData, post, processing, errors, reset, transform } = useForm({ estado: '', motivo: '', retirado_por: '' });
    const otros = errors as Record<string, string>;
    const enviar = (e: FormEvent) => {
        e.preventDefault();
        // Con el aviso del cargo a la vista, volver a enviar es confirmarlo.
        transform((d) => ({ ...d, confirma_cargo: Boolean(otros.cargo) }));
        post(route('panel.avatar.estado', registro.id), { preserveScroll: true, onSuccess: () => reset() });
    };
    return (
        <PanelNeon titulo={`Estado actual: ${registro.estado_texto}`}>
            <form onSubmit={enviar} className="max-w-xl space-y-4">
                <Campo label="Estado nuevo" error={errors.estado}>
                    <select value={data.estado} onChange={(e) => setData('estado', e.target.value)} className={inputClase}>
                        <option value="">Elegir…</option>
                        {Object.entries(estados)
                            .filter(([k]) => k !== registro.estado)
                            .map(([k, t]) => (
                                <option key={k} value={k}>
                                    {t}
                                </option>
                            ))}
                    </select>
                </Campo>
                {data.estado === 'entregado' && !registro.entregada && (
                    <Campo label="Quién retiró el equipo" error={errors.retirado_por}>
                        <input value={data.retirado_por} onChange={(e) => setData('retirado_por', e.target.value)} className={inputClase} />
                    </Campo>
                )}
                {registro.entregada && (
                    <p className="text-sm text-gray-600">La entrega ya registrada se conserva, con su garantía y su importe. No se devuelve dinero.</p>
                )}
                <Motivo valor={data.motivo} onChange={(v) => setData('motivo', v)} error={errors.motivo} />
                <OtrosErrores errores={otros} menos={['estado', 'motivo', 'retirado_por']} />
                <button type="submit" disabled={processing || data.estado === '' || data.motivo.trim() === ''} className={botonNeon}>
                    {otros.cargo ? 'Confirmar el cargo y cambiar estado' : 'Cambiar estado'}
                </button>
            </form>
        </PanelNeon>
    );
}

function Importes({ registro, importes, bloqueo_importes }: Props) {
    const aviso =
        bloqueo_importes ??
        (importes.length === 0 ? 'La orden no tiene un presupuesto. El precio informado al recibir se cambia en la pestaña Datos.' : null);
    if (aviso) {
        return (
            <PanelNeon titulo="Importes">
                <p className="text-sm text-gray-700">{aviso}</p>
            </PanelNeon>
        );
    }
    return importes.map((d) => <Importe key={`${d.id}-${d.total}-${d.descuento}`} registro={registro} doc={d} />);
}

function Importe({ registro, doc }: { registro: R; doc: DocumentoAvatar }) {
    const { data, setData, put, processing, errors, transform } = useForm({
        motivo: '',
        documento: doc.id,
        lineas: Object.fromEntries(doc.lineas.map((l) => [String(l.id), l.precio])) as Record<string, string>,
        descuento: doc.descuento,
    });
    const otros = errors as Record<string, string>;
    const enviar = (e: FormEvent) => {
        e.preventDefault();
        transform((d) => ({ ...d, confirma_cargo: Boolean(otros.cargo) }));
        put(route('panel.avatar.importe', [registro.modulo, registro.id]), { preserveScroll: true });
    };
    return (
        <PanelNeon titulo={`${doc.titulo} · total ${moneda(doc.total)}`}>
            <form onSubmit={enviar} className="max-w-xl space-y-4">
                {doc.lineas.map((l) => (
                    <Campo key={l.id} label={`${l.descripcion} (${l.cantidad} u.) · precio unitario`}>
                        <input
                            inputMode="decimal"
                            value={data.lineas[String(l.id)]}
                            onChange={(e) => setData('lineas', { ...data.lineas, [String(l.id)]: soloImporte(e.target.value) })}
                            className={inputClase}
                        />
                    </Campo>
                ))}
                <Campo label="Descuento">
                    <input
                        inputMode="decimal"
                        value={data.descuento}
                        onChange={(e) => setData('descuento', soloImporte(e.target.value))}
                        className={inputClase}
                    />
                </Campo>
                <p className="text-sm text-gray-600">
                    Si ya se cargó al cliente, el cargo se revierte y se registra otro por el importe nuevo; la diferencia contable va con fecha de hoy.
                    No se cobra ni se devuelve dinero.
                </p>
                <Motivo valor={data.motivo} onChange={(v) => setData('motivo', v)} error={errors.motivo} />
                <OtrosErrores errores={otros} menos={['motivo']} />
                <button type="submit" disabled={processing || data.motivo.trim() === ''} className={botonNeon}>
                    {otros.cargo ? 'Confirmar el cargo nuevo' : 'Corregir importe'}
                </button>
            </form>
        </PanelNeon>
    );
}

function CorregirCobro({ registro, cobro }: { registro: R; cobro: Props['cobros'][number] }) {
    const { data, setData, put, processing, errors, reset } = useForm({ pago: cobro.id, importe: cobro.importe, motivo: '' });
    const enviar = (e: FormEvent) => {
        e.preventDefault();
        put(route('panel.avatar.cobro', [registro.modulo, registro.id]), { preserveScroll: true, onSuccess: () => reset('motivo') });
    };
    return (
        <form onSubmit={enviar} className="space-y-2 rounded-lg border border-gray-200 p-3">
            <p className="text-sm text-gray-700">
                {cobro.fecha} · {cobro.tipo} · {cobro.medio} · cobrado <strong>{moneda(cobro.importe)}</strong>
            </p>
            <Campo label="Importe correcto del cobro">
                <input inputMode="decimal" value={data.importe} onChange={(e) => setData('importe', soloImporte(e.target.value))} className={inputClase} />
            </Campo>
            <Motivo valor={data.motivo} onChange={(v) => setData('motivo', v)} error={errors.motivo} />
            <OtrosErrores errores={errors as Record<string, string>} menos={['motivo']} />
            <button type="submit" disabled={processing || data.motivo.trim() === '' || data.importe === cobro.importe} className={botonNeon}>
                Corregir cobro
            </button>
        </form>
    );
}

function Movimientos({ registro, movimientos, cobros }: { registro: R; movimientos: MovimientoAvatar[]; cobros: Props['cobros'] }) {
    const [elegido, setElegido] = useState<MovimientoAvatar | null>(null);
    return (
        <>
            {cobros.length > 0 && (
                <PanelNeon titulo="Cobros de la orden">
                    <p className="mb-2 text-sm text-gray-600">
                        Corregir un cobro revierte el original (con su caja) y registra otro por el importe nuevo, con el mismo medio y fecha de hoy. El saldo y el
                        estado de pago se recalculan solos.
                    </p>
                    <div className="space-y-3">
                        {cobros.map((c) => (
                            <CorregirCobro key={`${c.id}-${c.importe}`} registro={registro} cobro={c} />
                        ))}
                    </div>
                </PanelNeon>
            )}
            <MovimientosCuenta registro={registro} movimientos={movimientos} elegido={elegido} setElegido={setElegido} />
        </>
    );
}

function MovimientosCuenta({
    registro,
    movimientos,
    elegido,
    setElegido,
}: {
    registro: R;
    movimientos: MovimientoAvatar[];
    elegido: MovimientoAvatar | null;
    setElegido: (m: MovimientoAvatar | null) => void;
}) {
    return (
        <PanelNeon titulo="Movimientos en la cuenta corriente">
            {registro.modulo === 'venta' && (
                <p className="mb-2 text-sm text-gray-600">El cargo de la venta y los cobros sin cliente se deshacen anulando la venta, desde su ficha.</p>
            )}
            {movimientos.length === 0 && <p className="text-sm text-gray-500">No hay movimientos.</p>}
            <ul className="divide-y divide-gray-100 text-sm text-gray-700">
                {movimientos.map((m) => (
                    <li key={m.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
                        <span>
                            {m.fecha} · {m.tipo} · {m.concepto} · {m.cliente} ·{' '}
                            <strong>
                                {m.signo < 0 ? '−' : '+'} {moneda(m.importe)}
                            </strong>
                            {m.revertido && <span className="ml-2 text-gray-500">(revertido)</span>}
                        </span>
                        {m.reversible && (
                            <button type="button" className={botonSecundario} onClick={() => setElegido(m)}>
                                Revertir
                            </button>
                        )}
                    </li>
                ))}
            </ul>
            {elegido && <ModalRevertir registro={registro} m={elegido} onClose={() => setElegido(null)} />}
        </PanelNeon>
    );
}

function ModalRevertir({ registro, m, onClose }: { registro: R; m: MovimientoAvatar; onClose: () => void }) {
    const { data, setData, post, processing, errors } = useForm({ movimiento: m.id, motivo: '', confirmacion: '' });
    const enviar = (e: FormEvent) => {
        e.preventDefault();
        post(route('panel.avatar.revertir', [registro.modulo, registro.id]), { preserveScroll: true, onSuccess: onClose });
    };
    return (
        <Modal abierto titulo="Revertir un movimiento" onClose={onClose}>
            <form onSubmit={enviar} className="space-y-4 text-sm text-gray-700">
                <p>
                    Se registra el movimiento contrario a «{m.concepto}» por {moneda(m.importe)}. Si ese movimiento pasó por la caja, también se registra
                    la entrada o salida de caja. No se puede deshacer.
                </p>
                <Motivo valor={data.motivo} onChange={(v) => setData('motivo', v)} error={errors.motivo} />
                <Campo label="Escribí REVERTIR para confirmar" error={errors.confirmacion}>
                    <input value={data.confirmacion} onChange={(e) => setData('confirmacion', e.target.value)} className={inputClase} />
                </Campo>
                <OtrosErrores errores={errors as Record<string, string>} menos={['motivo', 'confirmacion']} />
                <button
                    type="submit"
                    disabled={processing || data.confirmacion !== 'REVERTIR' || data.motivo.trim() === ''}
                    className={botonPeligro}
                >
                    Revertir
                </button>
            </form>
        </Modal>
    );
}

function Eliminar({ registro, dependencias }: { registro: R; dependencias: Props['dependencias'] }) {
    const { data, setData, delete: borrar, processing, errors } = useForm({ motivo: '', confirmacion: '', revertir_cobros: false });
    const enviar = (e: FormEvent) => {
        e.preventDefault();
        borrar(route('panel.avatar.eliminar', [registro.modulo, registro.id]));
    };
    return (
        <PanelNeon titulo="Enviar a la papelera">
            <form onSubmit={enviar} className="max-w-xl space-y-4 text-sm text-gray-700">
                <p>
                    Deja de verse y de poder operarse, y se puede recuperar. <strong>No se borra nada</strong>. Una orden con cobros vigentes en la caja
                    no se elimina sin revertirlos: hacelo antes en la pestaña Movimientos o marcá la opción de abajo.
                </p>
                {dependencias.length === 0 ? (
                    <p>No tiene movimientos ni datos relacionados.</p>
                ) : (
                    <div>
                        <p className="mb-1 font-medium">Esto queda como está:</p>
                        <ul className="list-disc space-y-1 pl-5">
                            {dependencias.map((d) => (
                                <li key={d.texto}>
                                    {d.texto}: {d.cantidad}
                                    {d.importe !== null && ` · ${moneda(d.importe)}`}
                                </li>
                            ))}
                        </ul>
                    </div>
                )}
                <Motivo valor={data.motivo} onChange={(v) => setData('motivo', v)} error={errors.motivo} />
                {registro.modulo === 'orden' && (
                    <label className="flex items-start gap-2">
                        <input
                            type="checkbox"
                            checked={data.revertir_cobros}
                            onChange={(e) => setData('revertir_cobros', e.target.checked)}
                            className="mt-1"
                        />
                        <span>Revertir también los cobros vigentes de la orden (con su caja y su cuenta corriente), con este mismo motivo.</span>
                    </label>
                )}
                <OtrosErrores errores={errors as Record<string, string>} menos={['motivo', 'confirmacion']} />
                <Campo label={`Escribí ${registro.numero} para confirmar`} error={errors.confirmacion}>
                    <input value={data.confirmacion} onChange={(e) => setData('confirmacion', e.target.value)} className={inputClase} />
                </Campo>
                <button
                    type="submit"
                    disabled={processing || data.confirmacion !== registro.numero || data.motivo.trim() === ''}
                    className={botonPeligro}
                >
                    Enviar a la papelera
                </button>
            </form>
        </PanelNeon>
    );
}

function Historial({ historial }: { historial: IntervencionDeFicha[] }) {
    const [elegida, setElegida] = useState<IntervencionDeFicha | null>(null);
    return (
        <PanelNeon titulo="Intervenciones en este registro">
            {historial.length === 0 && <p className="text-sm text-gray-500">Todavía no hay intervenciones.</p>}
            <ul className="divide-y divide-gray-100 text-sm text-gray-700">
                {historial.map((x) => (
                    <li key={x.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
                        <div className="min-w-0 flex-1">
                            <FilaIntervencion x={x} conRegistro={false} />
                        </div>
                        {x.recuperable && (
                            <button type="button" className={botonSecundario} onClick={() => setElegida(x)}>
                                Recuperar el valor anterior
                            </button>
                        )}
                    </li>
                ))}
            </ul>
            {elegida && <ModalDeshacer x={elegida} onClose={() => setElegida(null)} />}
        </PanelNeon>
    );
}

function ModalDeshacer({ x, onClose }: { x: IntervencionDeFicha; onClose: () => void }) {
    const [motivo, setMotivo] = useState('');
    const [errores, setErrores] = useState<Record<string, string>>({});
    const [enviando, setEnviando] = useState(false);
    const enviar = (e: FormEvent) => {
        e.preventDefault();
        router.post(
            route('panel.avatar.deshacer', x.id),
            { motivo, forzar: x.cambio || Boolean(errores.forzar), confirma_saldo: Boolean(errores.saldo), confirma_cargo: Boolean(errores.cargo) },
            {
                preserveScroll: true,
                onStart: () => setEnviando(true),
                onFinish: () => setEnviando(false),
                onError: (er) => setErrores((previos) => ({ ...previos, ...(er as Record<string, string>) })),
                onSuccess: onClose,
            },
        );
    };
    return (
        <Modal abierto titulo="Recuperar el valor anterior" onClose={onClose}>
            <form onSubmit={enviar} className="space-y-4 text-sm text-gray-700">
                <p>
                    {x.campo ?? x.operacion}: vuelve a «{x.anterior ?? 'vacío'}».
                </p>
                {x.cambio && (
                    <p className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-amber-800">
                        Ese dato volvió a cambiar después de esta intervención: si seguís, se pierde el valor actual.
                    </p>
                )}
                <Motivo valor={motivo} onChange={setMotivo} error={errores.motivo} />
                {Object.entries(errores)
                    .filter(([k]) => k !== 'motivo')
                    .map(([k, t]) => (
                        <MensajeError key={k}>{t}</MensajeError>
                    ))}
                <button type="submit" disabled={enviando || motivo.trim() === ''} className={botonPeligro}>
                    {errores.saldo || errores.forzar || errores.cargo ? 'Confirmar y recuperar' : 'Recuperar'}
                </button>
            </form>
        </Modal>
    );
}
