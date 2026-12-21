/**
 * Módulos usados en órdenes (/panel/modulos): la plata que se aparta por cada uno para reponerlo.
 *
 * Cada módulo del inventario entra solo al usarlo en una orden, por su precio de venta. Se marca cuando se apartó la plata
 * y cuando se repuso, con lo que se pagó. Apartar mueve el dinero (de una cuenta a otra o del bolsillo de un socio);
 * reponer es solo una marca: la compra se paga desde Proveedores.
 */
import { Link, router, useForm, usePage } from '@inertiajs/react';
import { AlertTriangle } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import {
    AvisoExito,
    botonPrimario,
    botonSecundario,
    Campo,
    inputClase,
    Modal,
} from '@/components/clientes/ui';
import { Importe, Pie } from '@/components/finanzas/cuentas/campos';
import OrigenPlata, {
    plataCompleta,
    plataInicial,
} from '@/components/finanzas/OrigenPlata';
import type { Plata } from '@/components/finanzas/OrigenPlata';
import AdminLayout from '@/layouts/AdminLayout';
import { soloImporte } from '@/lib/importe';
import { moneda } from '@/types/clientes';

type Situacion = 'por_apartar' | 'apartado' | 'repuesto' | 'revisar';
type Fila = {
    id: number;
    orden_id: number;
    numero: string;
    modulo: string;
    cantidad: number;
    fecha: string | null;
    valor: string | null;
    estado: string;
    motivo: string | null;
    apartado: string | null;
    apartado_por: string | null;
    repuesto: string | null;
    repuesto_por: string | null;
    pagado: string | null;
};
type Props = {
    situacion: Situacion;
    situaciones: Record<Situacion, string>;
    fondo: {
        filas: Fila[];
        totales: Record<Situacion, { cantidad: number; importe: string }>;
        fondo: string;
        recortado: boolean;
    } | null;
    /** Null: la base no tiene la migración y apartar es solo una marca. */
    plata: Plata | null;
};

const AYUDA: Record<Situacion, string> = {
    por_apartar:
        'Módulos usados en órdenes por los que todavía no se apartó la plata.',
    apartado: 'La plata ya está apartada: falta comprar el reemplazo.',
    repuesto: 'Ya se compró el reemplazo con la plata apartada.',
    revisar:
        'Se apartó la plata, pero el módulo se devolvió o se dio de baja: sacala del fondo si corresponde.',
};

export default function Modulos({
    situacion,
    situaciones,
    fondo,
    plata,
}: Props) {
    return (
        <AdminLayout title="Repuestos por reponer">
            <AvisoExito />
            {fondo === null ? (
                <p className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                    Esta base todavía no tiene la cuenta de módulos: falta
                    aplicar una actualización.
                </p>
            ) : (
                <>
                    <div className="mb-4 grid gap-3 sm:grid-cols-3">
                        <Total
                            titulo="Falta apartar"
                            cantidad={fondo.totales.por_apartar.cantidad}
                            importe={fondo.totales.por_apartar.importe}
                        />
                        <Total
                            titulo="Apartado, sin reponer"
                            cantidad={fondo.totales.apartado.cantidad}
                            importe={fondo.totales.apartado.importe}
                        />
                        <Total
                            titulo="Saldo del fondo"
                            importe={fondo.fondo}
                            ayuda="Lo apartado menos lo pagado al reponer."
                        />
                    </div>
                    <p className="mb-4 text-sm text-gray-600">
                        {plata === null
                            ? 'Esta cuenta es solo un control: apartar o reponer acá no mueve la caja.'
                            : 'Apartar pasa la plata a la cuenta que elijas. Marcar «Ya lo repuse» no paga la compra: esa se paga desde Proveedores.'}
                    </p>
                    {fondo.totales.revisar.cantidad > 0 &&
                        situacion !== 'revisar' && (
                            <p className="mb-4 flex items-center gap-2 rounded-xl border border-amber-200 bg-amber-50 px-4 py-2 text-sm text-amber-900">
                                <AlertTriangle
                                    className="size-4 shrink-0"
                                    aria-hidden
                                />
                                Hay plata apartada por módulos que se
                                devolvieron o se dieron de baja: mirá «Para
                                revisar».
                            </p>
                        )}
                    <nav
                        aria-label="Situación"
                        className="mb-3 flex max-w-full gap-1 self-start overflow-x-auto rounded-xl bg-gray-100 p-1"
                    >
                        {(Object.keys(situaciones) as Situacion[]).map((s) => (
                            <Link
                                key={s}
                                href={route('panel.modulos', { situacion: s })}
                                aria-current={
                                    s === situacion ? 'page' : undefined
                                }
                                className={`rounded-lg px-3 py-1.5 text-sm font-medium whitespace-nowrap ${s === situacion ? 'bg-white text-gray-800 shadow-theme-xs' : 'text-gray-600 hover:text-gray-800'}`}
                            >
                                {situaciones[s]} ({fondo.totales[s].cantidad})
                            </Link>
                        ))}
                    </nav>
                    {/* La clave reinicia la selección al cambiar de pestaña o de datos. */}
                    <Lista
                        key={`${situacion}-${fondo.filas.map((f) => f.id).join()}`}
                        situacion={situacion}
                        filas={fondo.filas}
                        recortado={fondo.recortado}
                        plata={plata}
                    />
                </>
            )}
        </AdminLayout>
    );
}

function Total({
    titulo,
    importe,
    cantidad,
    ayuda,
}: {
    titulo: string;
    importe: string;
    cantidad?: number;
    ayuda?: string;
}) {
    return (
        <div className="rounded-2xl border border-gray-200 bg-white p-4">
            <p className="text-sm text-gray-600">{titulo}</p>
            <p
                className={`text-2xl font-semibold tabular-nums ${Number(importe) < 0 ? 'text-red-600' : 'text-gray-900'}`}
            >
                {moneda(importe)}
            </p>
            <p className="text-xs text-gray-500">
                {ayuda ??
                    (cantidad === 1 ? '1 registro' : `${cantidad} registros`)}
            </p>
        </div>
    );
}

function Lista({
    situacion,
    filas,
    recortado,
    plata,
}: {
    situacion: Situacion;
    filas: Fila[];
    recortado: boolean;
    plata: Plata | null;
}) {
    const avatar = Boolean(usePage().props.avatar?.activo);
    const [apartando, setApartando] = useState(false);
    const [corrigiendo, setCorrigiendo] = useState<Fila | null>(null);
    const [elegidos, setElegidos] = useState<number[]>([]);
    const [reponiendo, setReponiendo] = useState(false);
    const [enviando, setEnviando] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const enviar = (ruta: 'panel.modulos.apartar' | 'panel.modulos.deshacer') =>
        router.post(
            route(ruta),
            ruta === 'panel.modulos.deshacer'
                ? { ids: elegidos, situacion }
                : { ids: elegidos },
            {
                preserveScroll: true,
                onStart: () => setEnviando(true),
                onError: (e) =>
                    setError(Object.values(e)[0] ?? 'No se pudo guardar.'),
                onFinish: () => setEnviando(false),
            },
        );
    const total = filas
        .filter((f) => elegidos.includes(f.id))
        .reduce((a, f) => a + Math.round(Number(f.valor ?? 0) * 100), 0);

    return (
        <section className="rounded-2xl border border-gray-200 bg-white">
            <header className="flex flex-wrap items-center justify-between gap-3 border-b border-gray-200 px-4 py-3">
                <p className="text-sm text-gray-600">{AYUDA[situacion]}</p>
                {filas.length > 0 && (
                    <div className="flex flex-wrap items-center gap-2">
                        {elegidos.length > 0 && (
                            <span className="text-sm text-gray-700">
                                {elegidos.length} ·{' '}
                                <strong className="tabular-nums">
                                    {moneda((total / 100).toFixed(2))}
                                </strong>
                            </span>
                        )}
                        {situacion === 'por_apartar' && (
                            <button
                                type="button"
                                disabled={enviando || elegidos.length === 0}
                                onClick={() =>
                                    plata === null
                                        ? enviar('panel.modulos.apartar')
                                        : setApartando(true)
                                }
                                className={botonPrimario}
                            >
                                Aparté la plata
                            </button>
                        )}
                        {situacion === 'apartado' && (
                            <button
                                type="button"
                                disabled={elegidos.length === 0}
                                onClick={() => setReponiendo(true)}
                                className={botonPrimario}
                            >
                                Ya lo repuse
                            </button>
                        )}
                        {situacion !== 'por_apartar' && (
                            <button
                                type="button"
                                disabled={enviando || elegidos.length === 0}
                                onClick={() => enviar('panel.modulos.deshacer')}
                                className={botonSecundario}
                            >
                                {situacion === 'revisar'
                                    ? 'Sacar del fondo'
                                    : 'Deshacer'}
                            </button>
                        )}
                    </div>
                )}
            </header>
            {error && (
                <p
                    role="alert"
                    className="border-b border-red-100 bg-red-50 px-4 py-2 text-sm text-red-700"
                >
                    {error}
                </p>
            )}
            {filas.length === 0 ? (
                <p className="px-4 py-8 text-center text-sm text-gray-500">
                    Nada por acá.
                </p>
            ) : (
                <>
                    <label className="flex cursor-pointer items-center gap-3 border-b border-gray-100 px-4 py-2 text-xs font-medium text-gray-600">
                        <input
                            type="checkbox"
                            checked={elegidos.length === filas.length}
                            onChange={(e) =>
                                setElegidos(
                                    e.target.checked
                                        ? filas.map((f) => f.id)
                                        : [],
                                )
                            }
                            className="size-4 accent-brand-500"
                        />
                        Elegir todos
                    </label>
                    <ul className="divide-y divide-gray-100">
                        {filas.map((f) => (
                            <li
                                key={f.id}
                                className="flex items-center gap-3 px-4 py-3 text-sm"
                            >
                                <input
                                    type="checkbox"
                                    aria-label={`Elegir ${f.modulo} de ${f.numero}`}
                                    checked={elegidos.includes(f.id)}
                                    onChange={(e) =>
                                        setElegidos((x) =>
                                            e.target.checked
                                                ? [...x, f.id]
                                                : x.filter((id) => id !== f.id),
                                        )
                                    }
                                    className="size-4 accent-brand-500"
                                />
                                <div className="min-w-0 flex-1">
                                    <p className="font-medium text-gray-800">
                                        {f.cantidad > 1 && `${f.cantidad} × `}
                                        {f.modulo}
                                    </p>
                                    <p className="text-xs text-gray-500">
                                        <Link
                                            href={route(
                                                'panel.ordenes.show',
                                                f.orden_id,
                                            )}
                                            className="font-mono font-medium text-brand-600 hover:underline"
                                        >
                                            {f.numero}
                                        </Link>{' '}
                                        · usado el {f.fecha}
                                        {f.apartado &&
                                            ` · apartado el ${f.apartado}${f.apartado_por ? ` por ${f.apartado_por}` : ''}`}
                                        {f.repuesto &&
                                            ` · repuesto el ${f.repuesto}${f.repuesto_por ? ` por ${f.repuesto_por}` : ''}`}
                                        {f.estado === 'devuelto' &&
                                            ' · devuelto al stock'}
                                        {f.estado === 'baja' &&
                                            ` · dado de baja${f.motivo ? `: ${f.motivo}` : ''}`}
                                    </p>
                                </div>
                                <p className="text-right font-semibold tabular-nums">
                                    {f.valor === null ? (
                                        <span className="text-xs font-normal text-gray-500">
                                            Sin precio
                                        </span>
                                    ) : (
                                        moneda(f.valor)
                                    )}
                                    {f.pagado !== null && (
                                        <span className="block text-xs font-normal text-gray-500">
                                            Se pagó {moneda(f.pagado)}
                                        </span>
                                    )}
                                    {avatar && situacion !== 'por_apartar' && (
                                        <button
                                            type="button"
                                            onClick={() => setCorrigiendo(f)}
                                            className="block w-full text-right text-xs font-medium text-brand-600 hover:underline"
                                        >
                                            Corregir importe
                                        </button>
                                    )}
                                </p>
                            </li>
                        ))}
                    </ul>
                    {recortado && (
                        <p className="px-4 py-2 text-xs text-gray-500">
                            Se muestran los primeros {filas.length}. Los totales
                            cuentan todo.
                        </p>
                    )}
                </>
            )}
            {apartando && plata !== null && (
                <ModalApartar
                    ids={elegidos}
                    total={moneda((total / 100).toFixed(2))}
                    plata={plata}
                    onClose={() => setApartando(false)}
                />
            )}
            {corrigiendo && (
                <ModalImporte
                    fila={corrigiendo}
                    repuesto={situacion === 'repuesto'}
                    onClose={() => setCorrigiendo(null)}
                />
            )}
            {reponiendo && (
                <ModalReponer
                    filas={filas.filter((f) => elegidos.includes(f.id))}
                    onClose={() => setReponiendo(false)}
                />
            )}
        </section>
    );
}

function ModalApartar({
    ids,
    total,
    plata,
    onClose,
}: {
    ids: number[];
    total: string;
    plata: Plata;
    onClose: () => void;
}) {
    const f = useForm(plataInicial(plata));
    const err = f.errors as Record<string, string | undefined>;
    f.transform((d) => ({ ...d, ids }));
    return (
        <Modal abierto titulo="Apartar la plata" onClose={onClose}>
            <div className="space-y-4">
                <p className="rounded-lg bg-gray-50 px-3 py-2 text-sm text-gray-700">
                    {ids.length === 1 ? '1 módulo' : `${ids.length} módulos`} ·{' '}
                    <strong className="tabular-nums">{total}</strong>
                </p>
                <OrigenPlata
                    plata={plata}
                    destino
                    valor={f.data}
                    errores={err}
                    onChange={(v) => f.setData((d) => ({ ...d, ...v }))}
                />
                {(err.ids ?? err.importe) && (
                    <p role="alert" className="text-sm text-red-600">
                        {err.ids ?? err.importe}
                    </p>
                )}
                <div className="flex justify-end gap-2">
                    <button
                        type="button"
                        onClick={onClose}
                        className={botonSecundario}
                    >
                        Cancelar
                    </button>
                    <button
                        type="button"
                        disabled={f.processing || !plataCompleta(f.data, true)}
                        onClick={() =>
                            f.post(route('panel.modulos.apartar'), {
                                preserveScroll: true,
                                onSuccess: onClose,
                            })
                        }
                        className={botonPrimario}
                    >
                        Apartar {total}
                    </button>
                </div>
            </div>
        </Modal>
    );
}

/** MODO AVATAR: corrige cuánto se apartó (se mueve la plata de nuevo) o cuánto se pagó al reponer. */
function ModalImporte({
    fila,
    repuesto,
    onClose,
}: {
    fila: Fila;
    repuesto: boolean;
    onClose: () => void;
}) {
    const f = useForm({
        importe: ((repuesto ? fila.pagado : fila.valor) ?? '').replace(
            '.',
            ',',
        ),
        motivo: '',
    });
    const err = f.errors as Record<string, string | undefined>;
    return (
        <Modal
            abierto
            titulo="Corregir importe (MODO AVATAR)"
            onClose={onClose}
        >
            <div className="space-y-3">
                <p className="text-sm text-gray-600">
                    {fila.modulo} · {fila.numero}.{' '}
                    {repuesto
                        ? 'Corrige lo que se pagó al reponer.'
                        : 'La plata apartada vuelve a su lugar y se aparta de nuevo por este importe.'}
                </p>
                <Importe
                    label={repuesto ? 'Se pagó' : 'Plata apartada'}
                    valor={f.data.importe}
                    onChange={(v) => f.setData('importe', v)}
                    error={err.importe}
                />
                <Campo label="Motivo" error={err.motivo}>
                    <input
                        value={f.data.motivo}
                        onChange={(e) => f.setData('motivo', e.target.value)}
                        maxLength={450}
                        className={inputClase}
                    />
                </Campo>
                {err.ids && (
                    <p role="alert" className="text-sm text-red-600">
                        {err.ids}
                    </p>
                )}
                <Pie
                    enviando={
                        f.processing || f.data.motivo.trim().length < 5
                    }
                    onClose={onClose}
                    texto="Guardar"
                    onEnviar={() =>
                        f.put(route('panel.avatar.modulos.importe', fila.id), {
                            preserveScroll: true,
                            onSuccess: onClose,
                        })
                    }
                />
            </div>
        </Modal>
    );
}

function ModalReponer({
    filas,
    onClose,
}: {
    filas: Fila[];
    onClose: () => void;
}) {
    const [importes, setImportes] = useState<Record<number, string>>({});
    const [enviando, setEnviando] = useState(false);
    const [error, setError] = useState<string | null>(null);
    return (
        <Modal abierto titulo="Módulos repuestos" onClose={onClose}>
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    router.post(
                        route('panel.modulos.reponer'),
                        {
                            pagos: filas.map((f) => ({
                                id: f.id,
                                importe: importes[f.id] ?? '',
                            })),
                        },
                        {
                            preserveScroll: true,
                            onStart: () => setEnviando(true),
                            onSuccess: onClose,
                            onError: (e2) =>
                                setError(
                                    Object.values(e2)[0] ??
                                        'No se pudo guardar.',
                                ),
                            onFinish: () => setEnviando(false),
                        },
                    );
                }}
                className="space-y-4"
            >
                <p className="text-sm text-gray-600">
                    ¿Cuánto se pagó por el reemplazo? Vacío: lo mismo que se
                    apartó. La diferencia queda en el fondo. Esto no paga la
                    compra: registrala desde Proveedores.
                </p>
                <ul className="divide-y divide-gray-100">
                    {filas.map((f) => (
                        <li
                            key={f.id}
                            className="flex items-center justify-between gap-3 py-2 text-sm"
                        >
                            <span className="min-w-0">
                                <span className="block font-medium text-gray-800">
                                    {f.modulo}
                                </span>
                                <span className="text-xs text-gray-500">
                                    {f.numero} · apartado{' '}
                                    {f.valor === null ? '—' : moneda(f.valor)}
                                </span>
                            </span>
                            <input
                                value={importes[f.id] ?? ''}
                                onChange={(e) =>
                                    setImportes((x) => ({
                                        ...x,
                                        [f.id]: soloImporte(e.target.value),
                                    }))
                                }
                                inputMode="decimal"
                                placeholder={f.valor ?? ''}
                                aria-label={`Importe pagado por ${f.modulo} de ${f.numero}`}
                                className={`${inputClase} w-32 shrink-0 text-right`}
                            />
                        </li>
                    ))}
                </ul>
                {error && (
                    <p role="alert" className="text-sm text-red-600">
                        {error}
                    </p>
                )}
                <div className="flex justify-end gap-2">
                    <button
                        type="button"
                        onClick={onClose}
                        className={botonSecundario}
                    >
                        Cancelar
                    </button>
                    <button
                        type="submit"
                        disabled={enviando}
                        className={botonPrimario}
                    >
                        Guardar
                    </button>
                </div>
            </form>
        </Modal>
    );
}
