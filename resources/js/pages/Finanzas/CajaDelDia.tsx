/**
 * Caja del día (/panel/caja-del-dia) — caja, etapa B.
 *
 * Una sola caja física (el efectivo) y un único cierre por jornada:
 * - Apertura: conteo inicial; si no coincide con el sistema pide motivo. No bloquea.
 * - Cierre: lo inicia vendedor, socio o Programador y bloquea el dinero para los demás hasta terminarlo.
 *   Solo socio o Programador lo desbloquean. Efectivo obligatorio; los demás medios pueden quedar en borrador.
 * - Retiros del personal con motivo y comprobante opcional; un socio los rinde (devolución o gasto) o los anula.
 * Todo queda en el historial de la jornada.
 */
import { useForm } from '@inertiajs/react';
import { Lock, LockOpen, Plus } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { AvisoExito, botonPeligro, botonPrimario, botonSecundario, Campo, inputClase, Modal } from '@/components/clientes/ui';
import { AvisoDemo, ModalMotivo, Opciones } from '@/components/finanzas/Comun';
import AdminLayout from '@/layouts/AdminLayout';
import { soloImporte } from '@/lib/importe';
import { usePuede } from '@/lib/permisos';
import { moneda } from '@/types/clientes';
import type { Opcion } from '@/types/finanzas';
import { ListaTransferencias } from '@/components/finanzas/LlegadaTransferencia';
import type { TransferenciaFila } from '@/components/finanzas/LlegadaTransferencia';

type Evento = {
    id: number;
    hora: string;
    accion: string;
    usuario: string | null;
    motivo: string | null;
};
type Conteo = {
    hora: string;
    por: string | null;
    esperado: string | null;
    contado: string | null;
    diferencia: string | null;
    observaciones: string | null;
};
type Jornada = {
    id: number;
    estado: 'abierta' | 'cerrando' | 'cerrada';
    estado_texto: string;
    apertura: Conteo | null;
    cierre_iniciado: {
        hora: string;
        por: string | null;
        soy_yo: boolean;
    } | null;
    desbloqueo: { hora: string; por: string | null } | null;
    cierre: Conteo | null;
    eventos: Evento[];
};
type Retiro = {
    id: number;
    fecha: string;
    responsable: string | null;
    importe: string;
    motivo: string;
    comprobante: boolean;
    estado: 'pendiente' | 'rendido' | 'anulado';
};
type MedioCierre = {
    id: number;
    nombre: string;
    esperado: string | null;
    contado: string | null;
    diferencia: string | null;
    estado: 'borrador' | 'conciliado';
};
type Reciente = {
    id: number;
    fecha: string;
    estado: Jornada['estado'];
    estado_texto: string;
    cerrada_por: string | null;
    efectivo_diferencia: string | null;
    medios: MedioCierre[];
};
type Props = {
    migrada: boolean;
    hoy: string;
    jornada: Jornada | null;
    efectivo_esperado: string;
    medios: { medio: string; nombre: string; esperado: string }[];
    retiros_hoy: Retiro[];
    pendientes: Retiro[];
    /** Transferencias que «llegan más tarde» y nadie confirmó todavía. */
    transferencias_pendientes?: TransferenciaFila[];
    recientes: Reciente[];
    categorias: Opcion[];
    ahora: string;
    demo: boolean;
};

const ESTADO_RETIRO = {
    pendiente: 'bg-amber-50 text-amber-800',
    rendido: 'bg-emerald-50 text-emerald-800',
    anulado: 'bg-gray-100 text-gray-600',
} as const;

export default function CajaDelDia(props: Props) {
    const { migrada, jornada, efectivo_esperado, retiros_hoy, pendientes, recientes, demo } = props;
    const puede = usePuede();
    const [motivo, setMotivo] = useState<null | {
        titulo: string;
        url: string;
        boton: string;
        texto: string;
    }>(null);
    const [rendir, setRendir] = useState<Retiro | null>(null);
    const [conciliar, setConciliar] = useState<MedioCierre | null>(null);
    const [retirar, setRetirar] = useState(false);
    const estado = jornada?.estado ?? 'abierta';
    const bloqueada = estado === 'cerrando' && !jornada?.cierre_iniciado?.soy_yo;

    if (!migrada) {
        return (
            <AdminLayout title="Caja del día">
                <p className="rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800">
                    Esta base todavía no tiene las jornadas de caja: falta aplicar la migración.
                </p>
            </AdminLayout>
        );
    }

    return (
        <AdminLayout title="Caja del día">
            <AvisoDemo demo={demo} />
            <AvisoExito />

            <section className="mb-4 rounded-2xl border border-gray-200 bg-white p-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h2 className="text-sm font-semibold text-gray-800">Caja de hoy</h2>
                        <p className="text-xs text-gray-500">Una sola caja física (efectivo) y un único cierre por día.</p>
                    </div>
                    <span
                        className={`rounded-full px-3 py-1 text-sm font-medium ${
                            estado === 'cerrada'
                                ? 'bg-gray-100 text-gray-700'
                                : estado === 'cerrando'
                                  ? 'bg-amber-100 text-amber-800'
                                  : 'bg-emerald-50 text-emerald-800'
                        }`}
                    >
                        {jornada?.estado_texto ?? 'Abierta'}
                    </span>
                </div>
                <dl className="mt-3 grid gap-3 sm:grid-cols-3">
                    <div className="rounded-xl border border-gray-100 bg-gray-50 px-3 py-2">
                        <dt className="text-xs text-gray-600">Efectivo esperado (sistema)</dt>
                        <dd className="text-lg font-semibold text-gray-800 tabular-nums">{moneda(efectivo_esperado)}</dd>
                    </div>
                    <div className="rounded-xl border border-gray-100 bg-gray-50 px-3 py-2">
                        <dt className="text-xs text-gray-600">Apertura</dt>
                        <dd className="text-sm text-gray-800">
                            {jornada?.apertura ? `${jornada.apertura.hora} · ${jornada.apertura.por ?? ''}` : 'Todavía no se abrió (se puede operar igual)'}
                        </dd>
                    </div>
                    <div className="rounded-xl border border-gray-100 bg-gray-50 px-3 py-2">
                        <dt className="text-xs text-gray-600">Cierre</dt>
                        <dd className="text-sm text-gray-800">
                            {jornada?.cierre
                                ? `${jornada.cierre.hora} · ${jornada.cierre.por ?? ''}`
                                : jornada?.cierre_iniciado
                                  ? `Iniciado ${jornada.cierre_iniciado.hora} por ${jornada.cierre_iniciado.por ?? ''}`
                                  : 'Sin iniciar'}
                        </dd>
                    </div>
                </dl>

                {bloqueada && (
                    <div className="mt-3 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                        <span className="inline-flex items-center gap-2">
                            <Lock className="size-4" aria-hidden /> {jornada?.cierre_iniciado?.por} está haciendo el cierre: no se puede registrar dinero hasta
                            que termine.
                        </span>
                        {puede('caja.supervisar') && jornada && (
                            <button
                                type="button"
                                className={botonSecundario}
                                onClick={() =>
                                    setMotivo({
                                        titulo: 'Desbloquear la caja',
                                        url: route('panel.caja_dia.desbloquear', jornada.id),
                                        boton: 'Desbloquear',
                                        texto: `Se cancela el cierre que inició ${jornada.cierre_iniciado?.por ?? ''} y todos pueden volver a operar. Queda registrado quién desbloqueó y por qué.`,
                                    })
                                }
                            >
                                <LockOpen className="size-4" aria-hidden /> Desbloquear
                            </button>
                        )}
                    </div>
                )}
                {estado === 'cerrada' && puede('caja.supervisar') && jornada && (
                    <div className="mt-3 flex justify-end">
                        <button
                            type="button"
                            className={botonSecundario}
                            onClick={() =>
                                setMotivo({
                                    titulo: 'Reabrir el día',
                                    url: route('panel.caja_dia.reabrir', jornada.id),
                                    boton: 'Reabrir',
                                    texto: 'Vuelve a permitir dinero con fecha de hoy. El cierre actual queda en el historial; después hay que cerrar de nuevo.',
                                })
                            }
                        >
                            Reabrir el día
                        </button>
                    </div>
                )}
            </section>

            <div className="grid gap-4 lg:grid-cols-2">
                {!jornada?.apertura && estado === 'abierta' && puede('caja.cerrar') && <FormApertura esperado={efectivo_esperado} />}
                {jornada?.apertura && <ResumenConteo titulo="Apertura" c={jornada.apertura} />}

                {estado === 'abierta' && puede('caja.cerrar') && <IniciarCierre />}
                {estado === 'cerrando' && jornada?.cierre_iniciado?.soy_yo && <FormCierre {...props} />}
                {jornada?.cierre && <ResumenConteo titulo="Cierre del efectivo" c={jornada.cierre} />}
            </div>

            {(props.transferencias_pendientes ?? []).length > 0 && (
                <section className="mt-4 rounded-2xl border border-amber-200 bg-white">
                    <h2 className="border-b border-gray-100 px-4 py-3 text-sm font-semibold text-gray-800">
                        Transferencias sin confirmar ({(props.transferencias_pendientes ?? []).length})
                    </h2>
                    <p className="px-4 pt-2 text-xs text-gray-500">
                        Se cobraron como «llega más tarde». Confirmá las que ya se ven en la cuenta; si una no llegó, se revierte su pago.
                    </p>
                    <ListaTransferencias filas={props.transferencias_pendientes ?? []} conEnlace />
                </section>
            )}

            <section className="mt-4 rounded-2xl border border-gray-200 bg-white p-4">
                <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                    <h2 className="text-sm font-semibold text-gray-800">Retiros de hoy</h2>
                    {puede('caja.retirar') && estado !== 'cerrada' && !bloqueada && (
                        <button type="button" className={botonPrimario} onClick={() => setRetirar(true)}>
                            <Plus className="size-4" aria-hidden /> Retirar efectivo
                        </button>
                    )}
                </div>
                <ListaRetiros retiros={retiros_hoy} />
            </section>

            {puede('caja.supervisar') && (
                <section className="mt-4 rounded-2xl border border-gray-200 bg-white p-4">
                    <h2 className="mb-1 text-sm font-semibold text-gray-800">Retiros a rendir</h2>
                    <p className="mb-3 text-xs text-gray-500">
                        Lo devuelto vuelve a la caja; lo gastado se imputa a una categoría de gasto (sin otra salida de caja).
                    </p>
                    <ListaRetiros
                        retiros={pendientes}
                        acciones={(r) => (
                            <>
                                <button type="button" onClick={() => setRendir(r)} className="text-xs font-medium text-brand-700 hover:underline">
                                    Rendir
                                </button>
                                <button
                                    type="button"
                                    onClick={() =>
                                        setMotivo({
                                            titulo: 'Anular retiro',
                                            url: route('panel.caja_dia.retiros.anular', r.id),
                                            boton: 'Anular',
                                            texto: `Retiro de ${r.responsable ?? ''} por ${moneda(r.importe)}. El dinero vuelve a la caja con una reversión.`,
                                        })
                                    }
                                    className="text-xs font-medium text-red-700 hover:underline"
                                >
                                    Anular
                                </button>
                            </>
                        )}
                    />
                </section>
            )}

            <section className="mt-4 rounded-2xl border border-gray-200 bg-white p-4">
                <h2 className="mb-3 text-sm font-semibold text-gray-800">Últimas jornadas</h2>
                {recientes.length === 0 ? (
                    <p className="text-sm text-gray-500">Todavía no hay jornadas.</p>
                ) : (
                    <ul className="divide-y divide-gray-100 text-sm">
                        {recientes.map((j) => (
                            <li key={j.id} className="py-2">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <span className="font-medium text-gray-800">
                                        {j.fecha} · {j.estado_texto}
                                        {j.cerrada_por && <span className="font-normal text-gray-500"> · cerró {j.cerrada_por}</span>}
                                    </span>
                                    {j.efectivo_diferencia !== null && (
                                        <span className={`tabular-nums ${Number(j.efectivo_diferencia) === 0 ? 'text-gray-600' : 'text-red-700'}`}>
                                            Diferencia en efectivo: {moneda(j.efectivo_diferencia)}
                                        </span>
                                    )}
                                </div>
                                {j.medios.length > 0 && (
                                    <ul className="mt-1 space-y-0.5 pl-4 text-xs text-gray-600">
                                        {j.medios.map((m) => (
                                            <li key={m.id} className="flex flex-wrap items-center justify-between gap-2">
                                                <span>
                                                    {m.nombre}: esperado {moneda(m.esperado ?? '0')}
                                                    {m.contado !== null && ` · contado ${moneda(m.contado)} · diferencia ${moneda(m.diferencia ?? '0')}`}
                                                </span>
                                                {m.estado === 'borrador' ? (
                                                    puede('caja.supervisar') ? (
                                                        <button
                                                            type="button"
                                                            onClick={() => setConciliar(m)}
                                                            className="font-medium text-brand-700 hover:underline"
                                                        >
                                                            Conciliar
                                                        </button>
                                                    ) : (
                                                        <span className="text-amber-700">Borrador</span>
                                                    )
                                                ) : (
                                                    <span className="text-emerald-700">Conciliado</span>
                                                )}
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </section>

            {jornada && jornada.eventos.length > 0 && (
                <section className="mt-4 rounded-2xl border border-gray-200 bg-white p-4">
                    <h2 className="mb-3 text-sm font-semibold text-gray-800">Historial de hoy</h2>
                    <ul className="space-y-1 text-sm text-gray-700">
                        {jornada.eventos.map((e) => (
                            <li key={e.id}>
                                <span className="text-gray-500">{e.hora}</span> · <strong>{e.accion}</strong> · {e.usuario}
                                {e.motivo && <span className="text-gray-600"> · {e.motivo}</span>}
                            </li>
                        ))}
                    </ul>
                </section>
            )}

            {retirar && <ModalRetiro ahora={props.ahora} onClose={() => setRetirar(false)} />}
            {rendir && <ModalRendir retiro={rendir} categorias={props.categorias} onClose={() => setRendir(null)} />}
            {conciliar && <ModalConciliar medio={conciliar} onClose={() => setConciliar(null)} />}
            {motivo && (
                <ModalMotivo
                    abierto
                    titulo={motivo.titulo}
                    url={motivo.url}
                    boton={motivo.boton}
                    texto={<p>{motivo.texto}</p>}
                    onClose={() => setMotivo(null)}
                />
            )}
        </AdminLayout>
    );
}

function ResumenConteo({ titulo, c }: { titulo: string; c: Conteo }) {
    return (
        <section className="rounded-2xl border border-gray-200 bg-white p-4 text-sm">
            <h2 className="mb-2 font-semibold text-gray-800">{titulo}</h2>
            <p className="text-xs text-gray-500">
                {c.hora} · {c.por}
            </p>
            <dl className="mt-2 grid grid-cols-3 gap-2">
                <Cifra etiqueta="Esperado" valor={c.esperado} />
                <Cifra etiqueta="Contado" valor={c.contado} />
                <Cifra etiqueta="Diferencia" valor={c.diferencia} resaltar />
            </dl>
            {c.observaciones && <p className="mt-2 text-xs text-gray-600">Motivo: {c.observaciones}</p>}
        </section>
    );
}

function Cifra({ etiqueta, valor, resaltar = false }: { etiqueta: string; valor: string | null; resaltar?: boolean }) {
    const rojo = resaltar && valor !== null && Number(valor) !== 0;
    return (
        <div>
            <dt className="text-xs text-gray-500">{etiqueta}</dt>
            <dd className={`font-semibold tabular-nums ${rojo ? 'text-red-700' : 'text-gray-800'}`}>{valor === null ? '—' : moneda(valor)}</dd>
        </div>
    );
}

function FormApertura({ esperado }: { esperado: string }) {
    const form = useForm({ contado: '', observaciones: '' });
    const diferencia = form.data.contado === '' ? null : Number(form.data.contado.replace(',', '.')) - Number(esperado);
    return (
        <section className="rounded-2xl border border-gray-200 bg-white p-4">
            <h2 className="mb-1 text-sm font-semibold text-gray-800">Abrir la caja</h2>
            <p className="mb-3 text-xs text-gray-500">
                Contá el efectivo al empezar el día. Si no coincide con el sistema ({moneda(esperado)}), explicá el motivo.
            </p>
            <div className="grid gap-3 sm:grid-cols-2">
                <Campo label="Efectivo contado" error={form.errors.contado}>
                    <input
                        inputMode="decimal"
                        value={form.data.contado}
                        onChange={(e) => form.setData('contado', soloImporte(e.target.value))}
                        className={inputClase}
                    />
                </Campo>
                <Campo label="Motivo de la diferencia" error={form.errors.observaciones}>
                    <input
                        value={form.data.observaciones}
                        onChange={(e) => form.setData('observaciones', e.target.value)}
                        className={inputClase}
                        maxLength={500}
                    />
                </Campo>
            </div>
            {diferencia !== null && !Number.isNaN(diferencia) && Math.abs(diferencia) >= 0.005 && (
                <p className="mt-2 text-sm text-red-700">Diferencia: {moneda(diferencia.toFixed(2))}</p>
            )}
            <div className="mt-3 flex justify-end">
                <button
                    type="button"
                    className={botonPrimario}
                    disabled={form.processing}
                    onClick={() =>
                        form.post(route('panel.caja_dia.apertura'), {
                            preserveScroll: true,
                        })
                    }
                >
                    Abrir caja
                </button>
            </div>
        </section>
    );
}

function IniciarCierre() {
    const form = useForm({});
    const errores = form.errors as Record<string, string>;
    return (
        <section className="rounded-2xl border border-gray-200 bg-white p-4">
            <h2 className="mb-1 text-sm font-semibold text-gray-800">Cerrar la caja</h2>
            <p className="mb-3 text-xs text-gray-500">
                Al iniciar el cierre, nadie más puede registrar dinero (cobros, ventas, gastos, retiros) hasta que lo termines. Solo un socio o el Programador
                puede desbloquearlo.
            </p>
            {errores.cierre && <p className="mb-2 text-sm text-red-700">{errores.cierre}</p>}
            <div className="flex justify-end">
                <button
                    type="button"
                    className={botonPeligro}
                    disabled={form.processing}
                    onClick={() =>
                        form.post(route('panel.caja_dia.cierre.iniciar'), {
                            preserveScroll: true,
                        })
                    }
                >
                    <Lock className="size-4" aria-hidden /> Iniciar cierre
                </button>
            </div>
        </section>
    );
}

function FormCierre({ efectivo_esperado, medios }: Props) {
    const form = useForm<{
        efectivo_contado: string;
        observaciones: string;
        ajustar: boolean;
        medios: Record<string, string>;
    }>({
        efectivo_contado: '',
        observaciones: '',
        ajustar: true,
        medios: {},
    });
    const errores = form.errors as Record<string, string>;
    const contado = Number(form.data.efectivo_contado.replace(',', '.'));
    const diferencia = form.data.efectivo_contado === '' || Number.isNaN(contado) ? null : contado - Number(efectivo_esperado);
    return (
        <section className="rounded-2xl border border-amber-200 bg-white p-4">
            <h2 className="mb-1 text-sm font-semibold text-gray-800">Cierre en curso (la caja está bloqueada para los demás)</h2>
            <p className="mb-3 text-xs text-gray-500">
                El efectivo es obligatorio. Transferencias y tarjetas pueden quedar en borrador para conciliarlas después.
            </p>
            <dl className="mb-3 grid grid-cols-3 gap-2 text-sm">
                <Cifra etiqueta="Esperado" valor={efectivo_esperado} />
                <Cifra etiqueta="Contado" valor={diferencia === null ? null : contado.toFixed(2)} />
                <Cifra etiqueta="Diferencia" valor={diferencia === null ? null : diferencia.toFixed(2)} resaltar />
            </dl>
            <div className="grid gap-3 sm:grid-cols-2">
                <Campo label="Efectivo contado" error={errores.efectivo_contado}>
                    <input
                        inputMode="decimal"
                        value={form.data.efectivo_contado}
                        onChange={(e) => form.setData('efectivo_contado', soloImporte(e.target.value))}
                        className={inputClase}
                    />
                </Campo>
                <Campo label="Motivo de la diferencia" error={errores.observaciones}>
                    <input
                        value={form.data.observaciones}
                        onChange={(e) => form.setData('observaciones', e.target.value)}
                        className={inputClase}
                        maxLength={500}
                    />
                </Campo>
            </div>
            <label className="mt-2 inline-flex items-center gap-2 text-sm text-gray-700">
                <input
                    type="checkbox"
                    checked={form.data.ajustar}
                    onChange={(e) => form.setData('ajustar', e.target.checked)}
                    className="rounded border-gray-300"
                />
                Registrar la diferencia como ajuste de caja (sobrante o faltante)
            </label>
            {medios.length > 0 && (
                <div className="mt-3 space-y-2">
                    <p className="text-xs font-semibold text-gray-600">Otros medios (opcional: vacío = borrador)</p>
                    {medios.map((m) => (
                        <Campo key={m.medio} label={`${m.nombre} · esperado ${moneda(m.esperado)}`} error={errores[`medios.${m.medio}`]}>
                            <input
                                inputMode="decimal"
                                value={form.data.medios[m.medio] ?? ''}
                                onChange={(e) =>
                                    form.setData('medios', {
                                        ...form.data.medios,
                                        [m.medio]: soloImporte(e.target.value),
                                    })
                                }
                                className={inputClase}
                            />
                        </Campo>
                    ))}
                </div>
            )}
            <div className="mt-3 flex justify-end">
                <button
                    type="button"
                    className={botonPrimario}
                    disabled={form.processing}
                    onClick={() =>
                        form.post(route('panel.caja_dia.cierre'), {
                            preserveScroll: true,
                        })
                    }
                >
                    Cerrar la caja
                </button>
            </div>
        </section>
    );
}

function ListaRetiros({ retiros, acciones }: { retiros: Retiro[]; acciones?: (r: Retiro) => React.ReactNode }) {
    if (retiros.length === 0) return <p className="text-sm text-gray-500">No hay retiros.</p>;
    return (
        <ul className="divide-y divide-gray-100">
            {retiros.map((r) => (
                <li key={r.id} className="flex flex-col gap-1 py-2 sm:flex-row sm:items-center sm:justify-between">
                    <div className="min-w-0 text-sm">
                        <p className="font-medium text-gray-800">
                            {r.motivo}
                            <span className={`ml-2 rounded px-1.5 py-0.5 text-[11px] font-medium ${ESTADO_RETIRO[r.estado]}`}>{r.estado}</span>
                        </p>
                        <p className="text-xs text-gray-500">
                            {r.fecha} · {r.responsable}
                            {r.comprobante && (
                                <>
                                    {' · '}
                                    <a
                                        href={route('panel.caja_dia.retiros.comprobante', r.id)}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="text-brand-700 hover:underline"
                                    >
                                        comprobante
                                    </a>
                                </>
                            )}
                        </p>
                    </div>
                    <div className="flex shrink-0 items-center gap-3">
                        <span className="font-semibold text-red-700 tabular-nums">−{moneda(r.importe)}</span>
                        {acciones?.(r)}
                    </div>
                </li>
            ))}
        </ul>
    );
}

function ModalRetiro({ ahora, onClose }: { ahora: string; onClose: () => void }) {
    const form = useForm<{
        importe: string;
        motivo: string;
        fecha: string;
        comprobante: File | null;
    }>({ importe: '', motivo: '', fecha: ahora, comprobante: null });
    return (
        <Modal abierto titulo="Retirar efectivo de la caja" onClose={onClose}>
            <div className="space-y-3">
                <p className="text-xs text-gray-600">Queda a tu nombre como responsable y pendiente de rendir hasta que un socio lo clasifique.</p>
                <div className="grid gap-3 sm:grid-cols-2">
                    <Campo label="Importe" error={form.errors.importe}>
                        <input
                            inputMode="decimal"
                            value={form.data.importe}
                            onChange={(e) => form.setData('importe', soloImporte(e.target.value))}
                            className={inputClase}
                        />
                    </Campo>
                    <Campo label="Fecha y hora" error={form.errors.fecha}>
                        <input
                            type="datetime-local"
                            value={form.data.fecha}
                            max={ahora}
                            onChange={(e) => form.setData('fecha', e.target.value)}
                            className={inputClase}
                        />
                    </Campo>
                </div>
                <Campo label="Motivo" error={form.errors.motivo}>
                    <input value={form.data.motivo} onChange={(e) => form.setData('motivo', e.target.value)} className={inputClase} maxLength={255} />
                </Campo>
                <Campo label="Comprobante (opcional)" error={form.errors.comprobante}>
                    <input
                        type="file"
                        accept=".pdf,.jpg,.jpeg,.png,.webp"
                        onChange={(e) => form.setData('comprobante', e.target.files?.[0] ?? null)}
                        className="text-sm"
                    />
                </Campo>
                <div className="flex flex-col-reverse gap-2 pt-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button
                        type="button"
                        className={botonPrimario}
                        disabled={form.processing}
                        onClick={() =>
                            form.post(route('panel.caja_dia.retiros.store'), {
                                preserveScroll: true,
                                forceFormData: true,
                                onSuccess: onClose,
                            })
                        }
                    >
                        Registrar retiro
                    </button>
                </div>
            </div>
        </Modal>
    );
}

type LineaRendicion = {
    tipo: 'devolucion' | 'gasto';
    importe: string;
    categoria_id: string;
};

function ModalRendir({ retiro, categorias, onClose }: { retiro: Retiro; categorias: Opcion[]; onClose: () => void }) {
    const form = useForm<{ lineas: LineaRendicion[] }>({
        lineas: [
            {
                tipo: 'gasto',
                importe: retiro.importe,
                categoria_id: categorias[0]?.valor ?? '',
            },
        ],
    });
    const errores = form.errors as Record<string, string>;
    const total = form.data.lineas.reduce((s, l) => s + (Number(l.importe.replace(',', '.')) || 0), 0);
    const cambiar = (i: number, c: Partial<LineaRendicion>) =>
        form.setData(
            'lineas',
            form.data.lineas.map((l, j) => (j === i ? { ...l, ...c } : l)),
        );
    return (
        <Modal abierto titulo="Rendir retiro" onClose={onClose}>
            <div className="space-y-3 text-sm">
                <p>
                    {retiro.responsable} retiró {moneda(retiro.importe)} el {retiro.fecha}: «{retiro.motivo}». La rendición tiene que sumar lo retirado.
                </p>
                {Object.entries(errores).map(([k, v]) => (
                    <p key={k} role="alert" className="text-red-700">
                        {v}
                    </p>
                ))}
                {form.data.lineas.map((l, i) => (
                    <div key={i} className="grid gap-2 sm:grid-cols-3">
                        <select
                            value={l.tipo}
                            onChange={(e) =>
                                cambiar(i, {
                                    tipo: e.target.value as LineaRendicion['tipo'],
                                })
                            }
                            className={inputClase}
                        >
                            <option value="gasto">Gasto</option>
                            <option value="devolucion">Devolución a la caja</option>
                        </select>
                        <input
                            inputMode="decimal"
                            value={l.importe}
                            onChange={(e) =>
                                cambiar(i, {
                                    importe: soloImporte(e.target.value),
                                })
                            }
                            className={inputClase}
                        />
                        {l.tipo === 'gasto' ? (
                            <select value={l.categoria_id} onChange={(e) => cambiar(i, { categoria_id: e.target.value })} className={inputClase}>
                                <Opciones opciones={categorias} />
                            </select>
                        ) : (
                            <span />
                        )}
                    </div>
                ))}
                <div className="flex items-center justify-between">
                    <button
                        type="button"
                        className="text-xs font-medium text-brand-700 hover:underline"
                        onClick={() =>
                            form.setData('lineas', [
                                ...form.data.lineas,
                                {
                                    tipo: 'devolucion',
                                    importe: '',
                                    categoria_id: categorias[0]?.valor ?? '',
                                },
                            ])
                        }
                    >
                        + Agregar línea
                    </button>
                    <span className={Math.abs(total - Number(retiro.importe)) < 0.005 ? 'text-emerald-700' : 'text-red-700'}>
                        Suma: {moneda(total.toFixed(2))}
                    </span>
                </div>
                <div className="flex flex-col-reverse gap-2 pt-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button
                        type="button"
                        className={botonPrimario}
                        disabled={form.processing}
                        onClick={() => form.post(route('panel.caja_dia.retiros.rendir', retiro.id), { preserveScroll: true, onSuccess: onClose })}
                    >
                        Rendir
                    </button>
                </div>
            </div>
        </Modal>
    );
}

function ModalConciliar({ medio, onClose }: { medio: MedioCierre; onClose: () => void }) {
    const form = useForm({ contado: '', observaciones: '' });
    return (
        <Modal abierto titulo={`Conciliar ${medio.nombre}`} onClose={onClose}>
            <div className="space-y-3 text-sm">
                <p>Esperado al cierre: {moneda(medio.esperado ?? '0')}. Si lo verificado no coincide, explicá el motivo.</p>
                <Campo label="Importe verificado" error={form.errors.contado}>
                    <input
                        inputMode="decimal"
                        value={form.data.contado}
                        onChange={(e) => form.setData('contado', soloImporte(e.target.value))}
                        className={inputClase}
                    />
                </Campo>
                <Campo label="Motivo de la diferencia" error={form.errors.observaciones}>
                    <input
                        value={form.data.observaciones}
                        onChange={(e) => form.setData('observaciones', e.target.value)}
                        className={inputClase}
                        maxLength={500}
                    />
                </Campo>
                <div className="flex flex-col-reverse gap-2 pt-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button
                        type="button"
                        className={botonPrimario}
                        disabled={form.processing}
                        onClick={() => form.post(route('panel.caja_dia.medios.conciliar', medio.id), { preserveScroll: true, onSuccess: onClose })}
                    >
                        Conciliar
                    </button>
                </div>
            </div>
        </Modal>
    );
}
