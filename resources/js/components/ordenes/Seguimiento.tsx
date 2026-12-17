/**
 * Seguimiento de una orden, igual en la ficha, el tablero, el listado y el inicio: pausar con su motivo, retomar, pasarla
 * a otro técnico, liberarla y marcar «Cliente informado». Quién puede y cuándo lo decide el servidor
 * (App\Support\Ordenes: Pausas, Tecnicos y ClienteInformado); acá solo se muestra.
 */
import { router, useForm } from '@inertiajs/react';
import {
    ArrowRightLeft,
    CircleCheck,
    LogOut,
    MessageCircle,
    Pause,
    Play,
} from 'lucide-react';
import type { ReactNode } from 'react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import {
    Campo,
    Modal,
    botonPrimario,
    botonSecundario,
    inputClase,
} from '@/components/clientes/ui';
import BuscadorProducto from '@/components/operaciones/BuscadorProducto';
import type {
    ClienteInformado,
    OrdenDetalle,
    PausaOrden,
} from '@/types/operaciones';

type Orden = { id: number; numero: string };
type Tecnico = { valor: string; texto: string };
const chico = 'px-3 py-1 text-xs';
const area = `${inputClase} h-auto py-2`;

function Pie({
    onClose,
    deshabilitado,
    children,
}: {
    onClose: () => void;
    deshabilitado: boolean;
    children: ReactNode;
}) {
    return (
        <div className="flex justify-end gap-2">
            <button type="button" onClick={onClose} className={botonSecundario}>
                Cancelar
            </button>
            <button
                type="submit"
                disabled={deshabilitado}
                className={botonPrimario}
            >
                {children}
            </button>
        </div>
    );
}

function ErrorOrden({ texto }: { texto?: string }) {
    return texto ? (
        <p
            role="alert"
            className="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700"
        >
            {texto}
        </p>
    ) : null;
}

// ------------------------------------------------------------------ Liberar

export function BotonLiberar({
    orden,
    compacto = false,
}: {
    orden: Orden;
    compacto?: boolean;
}) {
    const [abierto, setAbierto] = useState(false);
    return (
        <>
            <button
                type="button"
                onClick={() => setAbierto(true)}
                className={`${botonSecundario} ${compacto ? chico : ''}`}
            >
                <LogOut
                    className={compacto ? 'size-3.5' : 'size-4'}
                    aria-hidden
                />{' '}
                Liberar
            </button>
            {abierto && (
                <ModalLiberar orden={orden} onClose={() => setAbierto(false)} />
            )}
        </>
    );
}

function ModalLiberar({
    orden,
    onClose,
}: {
    orden: Orden;
    onClose: () => void;
}) {
    const { data, setData, post, processing, errors } = useForm({ motivo: '' });
    const err = errors as Record<string, string | undefined>;
    return (
        <Modal abierto titulo={`Liberar ${orden.numero}`} onClose={onClose}>
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    post(route('panel.ordenes.liberar', orden.id), {
                        preserveScroll: true,
                        onSuccess: onClose,
                    });
                }}
                className="space-y-3"
            >
                <p className="text-sm text-gray-600">
                    La orden queda disponible para otro técnico. Queda en el
                    historial con tu usuario y la hora.
                </p>
                <Campo
                    label="Motivo (opcional)"
                    error={err.motivo ?? err.orden}
                >
                    <input
                        value={data.motivo}
                        onChange={(e) => setData('motivo', e.target.value)}
                        maxLength={255}
                        className={inputClase}
                        autoFocus
                    />
                </Campo>
                <Pie onClose={onClose} deshabilitado={processing}>
                    Liberar
                </Pie>
            </form>
        </Modal>
    );
}

// ------------------------------------------------------------------ Pausar y retomar

export function AvisoPausa({ pausa }: { pausa: PausaOrden }) {
    return (
        <p className="rounded-lg border border-amber-300 bg-amber-50 px-2.5 py-1.5 text-xs text-amber-950">
            <span className="font-bold">
                <Pause
                    className="mr-1 inline size-3.5 align-[-2px]"
                    aria-hidden
                />
                En pausa: {pausa.texto}
            </span>
            {pausa.detalle && ` · ${pausa.detalle}`}
            <span className="text-amber-800"> · desde el {pausa.desde}</span>
        </p>
    );
}

export function BotonPausar({ orden }: { orden: OrdenDetalle }) {
    const [abierto, setAbierto] = useState(false);
    if (!orden.seguimiento?.puede_pausar) return null;
    return (
        <>
            <button
                type="button"
                onClick={() => setAbierto(true)}
                className={botonSecundario}
            >
                <Pause className="size-4" aria-hidden /> Pausar orden
            </button>
            {abierto && (
                <ModalPausar
                    orden={orden}
                    motivos={orden.seguimiento.motivos}
                    onClose={() => setAbierto(false)}
                />
            )}
        </>
    );
}

function ModalPausar({
    orden,
    motivos,
    onClose,
}: {
    orden: Orden;
    motivos: { valor: string; texto: string }[];
    onClose: () => void;
}) {
    const { data, setData, post, processing, errors } = useForm({
        motivo: '',
        detalle: '',
        material: '',
        cantidad: '1',
        articulo_inventario_id: null as number | null,
    });
    const err = errors as Record<string, string | undefined>;
    const repuesto = data.motivo === 'repuesto';
    return (
        <Modal abierto titulo={`Pausar ${orden.numero}`} onClose={onClose}>
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    post(route('panel.ordenes.pausar', orden.id), {
                        preserveScroll: true,
                        onSuccess: onClose,
                    });
                }}
                className="space-y-4"
            >
                <p className="text-sm text-gray-600">
                    La orden pasa a «En espera», se detiene el reloj y sigue con
                    el mismo técnico.
                </p>
                <fieldset>
                    <legend className="mb-1.5 text-sm font-medium text-gray-700">
                        ¿Por qué se pausa?
                    </legend>
                    <div className="grid gap-2 sm:grid-cols-2">
                        {motivos.map((m) => (
                            <label
                                key={m.valor}
                                className={`flex min-h-11 cursor-pointer items-center gap-2 rounded-lg border px-3 py-2 text-sm ${data.motivo === m.valor ? 'border-brand-500 bg-brand-50 font-semibold text-brand-700' : 'border-gray-300 text-gray-700 hover:bg-gray-50'}`}
                            >
                                <input
                                    type="radio"
                                    name="motivo"
                                    value={m.valor}
                                    checked={data.motivo === m.valor}
                                    onChange={() => setData('motivo', m.valor)}
                                    className="accent-brand-500"
                                />
                                {m.texto}
                            </label>
                        ))}
                    </div>
                    {err.motivo && (
                        <p className="mt-1 text-xs text-red-500">
                            {err.motivo}
                        </p>
                    )}
                </fieldset>
                {repuesto && (
                    <div className="space-y-3 rounded-xl border border-gray-200 p-3">
                        {data.articulo_inventario_id === null && (
                            <BuscadorProducto
                                tipo="articulo"
                                permitirSinStock
                                placeholder="Buscarlo en el inventario (opcional)…"
                                onElegir={(p) =>
                                    setData((d) => ({
                                        ...d,
                                        articulo_inventario_id: p.id,
                                        material: p.nombre.slice(0, 160),
                                    }))
                                }
                            />
                        )}
                        <div className="grid grid-cols-[1fr_6rem] gap-3">
                            <Campo
                                label="Qué repuesto o material falta"
                                error={err.material}
                            >
                                <input
                                    value={data.material}
                                    onChange={(e) =>
                                        setData((d) => ({
                                            ...d,
                                            material: e.target.value,
                                            articulo_inventario_id: null,
                                        }))
                                    }
                                    maxLength={160}
                                    className={inputClase}
                                />
                            </Campo>
                            <Campo label="Cantidad" error={err.cantidad}>
                                <input
                                    type="number"
                                    min={1}
                                    value={data.cantidad}
                                    onChange={(e) =>
                                        setData('cantidad', e.target.value)
                                    }
                                    className={inputClase}
                                />
                            </Campo>
                        </div>
                        <p className="text-xs text-gray-500">
                            Se anota en «Faltantes» para pedirlo al proveedor.
                        </p>
                    </div>
                )}
                <Campo label="Detalle (opcional)" error={err.detalle}>
                    <textarea
                        value={data.detalle}
                        onChange={(e) => setData('detalle', e.target.value)}
                        rows={2}
                        maxLength={300}
                        className={area}
                    />
                </Campo>
                <ErrorOrden texto={err.orden ?? err.estado} />
                <Pie
                    onClose={onClose}
                    deshabilitado={
                        processing ||
                        data.motivo === '' ||
                        (repuesto && data.material.trim().length < 2)
                    }
                >
                    Pausar orden
                </Pie>
            </form>
        </Modal>
    );
}

export function BotonRetomar({
    orden,
    enPausa,
}: {
    orden: Orden;
    enPausa: boolean;
}) {
    const [abierto, setAbierto] = useState(false);
    const { data, setData, post, processing, errors } = useForm({ nota: '' });
    const err = errors as Record<string, string | undefined>;
    return (
        <>
            <button
                type="button"
                onClick={() => setAbierto(true)}
                className={botonPrimario}
            >
                <Play className="size-4" aria-hidden /> Retomar orden
            </button>
            {abierto && (
                <Modal
                    abierto
                    titulo={`Retomar ${orden.numero}`}
                    onClose={() => setAbierto(false)}
                >
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            post(route('panel.ordenes.retomar', orden.id), {
                                preserveScroll: true,
                                onSuccess: () => setAbierto(false),
                            });
                        }}
                        className="space-y-4"
                    >
                        <p className="text-sm text-gray-600">
                            {enPausa
                                ? 'Termina la pausa y la orden sigue donde estaba.'
                                : 'La orden vuelve a «En reparación».'}
                        </p>
                        <Campo label="Nota (opcional)" error={err.nota}>
                            <textarea
                                value={data.nota}
                                onChange={(e) =>
                                    setData('nota', e.target.value)
                                }
                                rows={2}
                                maxLength={2000}
                                placeholder="Por ejemplo: llegó el repuesto"
                                className={area}
                                autoFocus
                            />
                        </Campo>
                        <ErrorOrden texto={err.orden ?? err.estado} />
                        <Pie
                            onClose={() => setAbierto(false)}
                            deshabilitado={processing}
                        >
                            Retomar
                        </Pie>
                    </form>
                </Modal>
            )}
        </>
    );
}

// ------------------------------------------------------------------ Pasar a otro técnico

export function BotonTraspasar({
    orden,
    tecnicos,
}: {
    orden: OrdenDetalle;
    tecnicos: Tecnico[];
}) {
    const [abierto, setAbierto] = useState(false);
    if (!orden.seguimiento?.puede_traspasar) return null;
    return (
        <>
            <button
                type="button"
                onClick={() => setAbierto(true)}
                className={botonSecundario}
            >
                <ArrowRightLeft className="size-4" aria-hidden /> Pasar a otro
                técnico
            </button>
            {abierto && (
                <ModalTraspasar
                    orden={orden}
                    tecnicos={tecnicos.filter(
                        (t) => t.valor !== String(orden.tecnico_id),
                    )}
                    onClose={() => setAbierto(false)}
                />
            )}
        </>
    );
}

function ModalTraspasar({
    orden,
    tecnicos,
    onClose,
}: {
    orden: Orden;
    tecnicos: Tecnico[];
    onClose: () => void;
}) {
    const { data, setData, post, processing, errors } = useForm({
        tecnico_id: '',
        con_trabajo: false,
        trabajo: '',
    });
    const err = errors as Record<string, string | undefined>;
    return (
        <Modal
            abierto
            titulo={`Pasar ${orden.numero} a otro técnico`}
            onClose={onClose}
        >
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    post(route('panel.ordenes.traspasar', orden.id), {
                        preserveScroll: true,
                        onSuccess: onClose,
                    });
                }}
                className="space-y-4"
            >
                <Campo label="¿A quién?" error={err.tecnico_id}>
                    <select
                        value={data.tecnico_id}
                        onChange={(e) => setData('tecnico_id', e.target.value)}
                        className={inputClase}
                    >
                        <option value="">Elegir técnico…</option>
                        {tecnicos.map((t) => (
                            <option key={t.valor} value={t.valor}>
                                {t.texto}
                            </option>
                        ))}
                    </select>
                </Campo>
                <div
                    role="radiogroup"
                    aria-label="Qué se registra"
                    className="grid gap-2 sm:grid-cols-2"
                >
                    {(
                        [
                            [false, 'Solo traspaso'],
                            [true, 'Registrar trabajo realizado'],
                        ] as const
                    ).map(([valor, texto]) => (
                        <button
                            key={texto}
                            type="button"
                            role="radio"
                            aria-checked={data.con_trabajo === valor}
                            onClick={() => setData('con_trabajo', valor)}
                            className={`min-h-11 rounded-lg border px-3 text-sm ${data.con_trabajo === valor ? 'border-brand-500 bg-brand-50 font-semibold text-brand-700' : 'border-gray-300 text-gray-700 hover:bg-gray-50'}`}
                        >
                            {texto}
                        </button>
                    ))}
                </div>
                {data.con_trabajo && (
                    <Campo
                        label="Trabajo realizado"
                        ayuda="Queda en las notas y en el historial de la orden."
                        error={err.trabajo}
                    >
                        <textarea
                            value={data.trabajo}
                            onChange={(e) => setData('trabajo', e.target.value)}
                            rows={3}
                            maxLength={1500}
                            className={area}
                            autoFocus
                        />
                    </Campo>
                )}
                <ErrorOrden texto={err.orden} />
                <Pie
                    onClose={onClose}
                    deshabilitado={
                        processing ||
                        data.tecnico_id === '' ||
                        (data.con_trabajo && data.trabajo.trim().length < 3)
                    }
                >
                    Pasar orden
                </Pie>
            </form>
        </Modal>
    );
}

// ------------------------------------------------------------------ Cliente informado

export function ClienteInformadoControl({
    orden,
    dato,
    compacto = false,
}: {
    orden: Orden;
    dato: ClienteInformado | null | undefined;
    compacto?: boolean;
}) {
    const [enviando, setEnviando] = useState(false);
    if (!dato) return null;
    const presupuesto = dato.etapa === 'presupuesto';
    const marcar = (informado: boolean) =>
        router.patch(
            route('panel.ordenes.cliente-informado', orden.id),
            { informado },
            {
                preserveScroll: true,
                onStart: () => setEnviando(true),
                onFinish: () => setEnviando(false),
            },
        );
    if (dato.fecha) {
        return (
            <p className="flex flex-wrap items-center gap-x-2 text-xs font-medium text-emerald-900">
                <span className="inline-flex items-center gap-1">
                    <CircleCheck className="size-4 shrink-0" aria-hidden />{' '}
                    Cliente informado{presupuesto && ' del presupuesto'} el{' '}
                    {dato.fecha}
                    {dato.usuario && ` por ${dato.usuario}`}
                </span>
                {dato.puede && (
                    <button
                        type="button"
                        disabled={enviando}
                        onClick={() => marcar(false)}
                        className="underline"
                    >
                        Quitar
                    </button>
                )}
            </p>
        );
    }
    if (!dato.puede)
        return <p className="text-xs text-gray-600">Cliente sin avisar</p>;
    return (
        <button
            type="button"
            disabled={enviando}
            onClick={() => marcar(true)}
            title={`Confirma que ya se le avisó al cliente ${presupuesto ? 'del presupuesto' : 'que puede retirar el equipo'}. No envía ningún mensaje.`}
            className={`${botonSecundario} whitespace-nowrap ${compacto ? chico : ''}`}
        >
            <MessageCircle
                className={compacto ? 'size-3.5' : 'size-4'}
                aria-hidden
            />{' '}
            Cliente informado
        </button>
    );
}

// ------------------------------------------------------------------ Riesgo de apagado

/** «Acepta riesgos de apagado»: el cliente sabe que el equipo puede no volver a encender. */
export function RiesgoApagado({ orden }: { orden: OrdenDetalle }) {
    const [enviando, setEnviando] = useState(false);
    const acepta = orden.acepta_riesgo_apagado;
    if (acepta === null || acepta === undefined) return null;
    const puede =
        orden.seguimiento?.puede_riesgo && orden.estado !== 'entregado';
    return (
        <label
            className={`inline-flex items-center gap-2 rounded-full px-2.5 py-1 text-xs font-semibold ${acepta ? 'bg-amber-100 text-amber-950' : 'bg-gray-100 text-gray-600'} ${puede ? 'cursor-pointer' : ''}`}
        >
            <input
                type="checkbox"
                checked={acepta}
                disabled={!puede || enviando}
                onChange={(e) =>
                    router.patch(
                        route('panel.ordenes.riesgo-apagado', orden.id),
                        { acepta: e.target.checked },
                        {
                            preserveScroll: true,
                            onStart: () => setEnviando(true),
                            onFinish: () => setEnviando(false),
                        },
                    )
                }
                className="size-4 accent-amber-600"
            />
            Acepta riesgos de apagado
        </label>
    );
}
