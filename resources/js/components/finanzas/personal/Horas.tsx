/** Finanzas › Personal: horas trabajadas, cargadas a mano, y su pago desde una cuenta o del bolsillo de un socio. */
import { router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { botonPrimario, Campo, inputClase, Modal } from '@/components/clientes/ui';
import { Opciones } from '@/components/finanzas/Comun';
import { Importe, Pie } from '@/components/finanzas/cuentas/campos';
import OrigenPlata, { plataCompleta, plataInicial } from '@/components/finanzas/OrigenPlata';
import type { Plata } from '@/components/finanzas/OrigenPlata';
import type { Hora, PropsPersonal } from '@/components/finanzas/personal/tipos';
import { soloImporte } from '@/lib/importe';
import { moneda } from '@/types/clientes';

const centavos = (importe: string) => Math.round(Number(importe) * 100);
const suma = (horas: Hora[]) => moneda((horas.reduce((s, h) => s + centavos(h.importe), 0) / 100).toFixed(2));
const cantidad = (horas: Hora[]) => `${String(horas.reduce((s, h) => s + centavos(h.horas.replace(',', '.')), 0) / 100).replace('.', ',')} h`;
const dia = (fecha: string) => fecha.split('-').reverse().join('/');
const mes = (periodo: string) => periodo.split('-').reverse().join('/');

type Edicion = { hora: Hora; accion: 'editar' | 'quitar' };

export default function Horas({ p, horas, plata }: { p: PropsPersonal; horas: NonNullable<PropsPersonal['horas']>; plata: Plata }) {
    const [elegidas, setElegidas] = useState<number[]>([]);
    const [pagando, setPagando] = useState(false);
    const [edicion, setEdicion] = useState<Edicion | null>(null);
    const avatar = Boolean(usePage().props.avatar?.activo);

    // Un pago es de una persona y un mes: la lista se arma en esos grupos.
    const grupos = Object.values(
        horas.pendientes.reduce<Record<string, Hora[]>>((g, h) => {
            (g[`${h.persona ?? ''}|${h.personal_id}|${h.periodo}`] ??= []).push(h);
            return g;
        }, {}),
    );
    const marcadas = horas.pendientes.filter((h) => elegidas.includes(h.id));
    const pagable = new Set(marcadas.map((h) => `${h.personal_id}|${h.periodo}`)).size === 1;
    const marcar = (ids: number[], si: boolean) => setElegidas((x) => [...x.filter((id) => !ids.includes(id)), ...(si ? ids : [])]);

    return (
        <section className="mb-4 rounded-2xl border border-gray-200 bg-white">
            <header className="flex flex-wrap items-center justify-between gap-3 border-b border-gray-100 px-4 py-3">
                <h2 className="text-sm font-semibold text-gray-800">Horas trabajadas</h2>
                <div className="flex flex-wrap items-center gap-2">
                    {marcadas.length > 0 && (
                        <span className="text-sm text-gray-700">
                            {cantidad(marcadas)} · <strong className="tabular-nums">{suma(marcadas)}</strong>
                        </span>
                    )}
                    <button type="button" className={botonPrimario} disabled={!pagable} onClick={() => setPagando(true)}>
                        Pagar horas
                    </button>
                </div>
            </header>
            <CargarHoras p={p} />
            {marcadas.length > 0 && !pagable && <p className="border-b border-gray-100 px-4 py-2 text-xs text-amber-800">Pagá de a una persona y un mes por vez.</p>}
            {grupos.length === 0 ? (
                <p className="p-4 text-sm text-gray-500">No hay horas sin pagar.</p>
            ) : (
                grupos.map((g) => {
                    const ids = g.map((h) => h.id);
                    return (
                        <div key={`${g[0].personal_id}-${g[0].periodo}`} className="border-b border-gray-100 last:border-0">
                            <label className="flex cursor-pointer items-center gap-3 bg-gray-50 px-4 py-2 text-sm">
                                <input type="checkbox" className="size-4 accent-brand-500" checked={ids.every((id) => elegidas.includes(id))} onChange={(e) => marcar(ids, e.target.checked)} />
                                <span className="font-medium text-gray-800">
                                    {g[0].persona} · {mes(g[0].periodo)}
                                </span>
                                <span className="ml-auto text-gray-700 tabular-nums">
                                    {cantidad(g)} · <strong>{suma(g)}</strong>
                                </span>
                            </label>
                            <ul className="divide-y divide-gray-100">
                                {g.map((h) => (
                                    <li key={h.id} className="flex items-center gap-3 px-4 py-2 text-sm">
                                        <input
                                            type="checkbox"
                                            aria-label={`Elegir las horas del ${dia(h.fecha)} de ${h.persona}`}
                                            className="size-4 accent-brand-500"
                                            checked={elegidas.includes(h.id)}
                                            onChange={(e) => marcar([h.id], e.target.checked)}
                                        />
                                        <Detalle h={h} onEdicion={setEdicion} acciones />
                                    </li>
                                ))}
                            </ul>
                        </div>
                    );
                })
            )}
            {horas.pagadas.length > 0 && (
                <details className="border-t border-gray-100">
                    <summary className="cursor-pointer px-4 py-2 text-sm font-medium text-gray-600">Últimas horas pagadas ({horas.pagadas.length})</summary>
                    <ul className="divide-y divide-gray-100">
                        {horas.pagadas.map((h) => (
                            <li key={h.id} className="flex items-center gap-3 px-4 py-2 text-sm">
                                <Detalle h={h} onEdicion={setEdicion} acciones={avatar} conPersona />
                            </li>
                        ))}
                    </ul>
                </details>
            )}
            {pagando && (
                <ModalPagar
                    horas={marcadas}
                    plata={plata}
                    onClose={() => setPagando(false)}
                    onPagadas={() => {
                        setPagando(false);
                        setElegidas([]);
                    }}
                />
            )}
            {edicion && <ModalHora {...edicion} avatar={avatar} hoy={p.hoy} onClose={() => setEdicion(null)} />}
        </section>
    );
}

function Detalle({ h, conPersona = false, acciones, onEdicion }: { h: Hora; conPersona?: boolean; acciones: boolean; onEdicion: (e: Edicion) => void }) {
    return (
        <>
            <span className="min-w-0 flex-1">
                <span className="text-gray-800">
                    {conPersona && `${h.persona} · `}
                    {dia(h.fecha)} · {h.horas} h
                </span>
                <span className="block text-xs text-gray-500">
                    {moneda(h.precio_hora)} la hora{h.nota && ` · ${h.nota}`}
                </span>
            </span>
            <span className="font-medium tabular-nums">{moneda(h.importe)}</span>
            {acciones && (
                <span className="flex gap-3">
                    <button type="button" className="text-xs font-medium text-brand-600 hover:underline" onClick={() => onEdicion({ hora: h, accion: 'editar' })}>
                        Editar
                    </button>
                    <button type="button" className="text-xs font-medium text-red-700 hover:underline" onClick={() => onEdicion({ hora: h, accion: 'quitar' })}>
                        Quitar
                    </button>
                </span>
            )}
        </>
    );
}

function CargarHoras({ p }: { p: PropsPersonal }) {
    const empleados = p.personal.filter((x) => x.activo && x.tipo === 'empleado' && x.precio_hora !== null);
    const f = useForm({ personal_id: empleados.length === 1 ? String(empleados[0].id) : '', fecha: p.hoy, horas: '', nota: '' });
    if (empleados.length === 0) {
        return <p className="border-b border-gray-100 px-4 py-3 text-sm text-gray-600">Para cargar horas, primero poné el precio por hora de un empleado en la tabla de arriba.</p>;
    }
    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                f.post(route('panel.finanzas.nomina.horas.store'), { preserveScroll: true, onSuccess: () => f.setData((d) => ({ ...d, horas: '', nota: '' })) });
            }}
            className="grid items-start gap-3 border-b border-gray-100 px-4 py-3 sm:grid-cols-[1fr_10rem_6rem] lg:grid-cols-[1fr_10rem_6rem_1fr_auto]"
        >
            <Campo label="Persona" error={f.errors.personal_id}>
                <select value={f.data.personal_id} onChange={(e) => f.setData('personal_id', e.target.value)} className={inputClase}>
                    <Opciones opciones={empleados.map((x) => ({ valor: String(x.id), texto: x.nombre }))} vacia="Elegí" />
                </select>
            </Campo>
            <Campo label="Día" error={f.errors.fecha}>
                <input type="date" max={p.hoy} value={f.data.fecha} onChange={(e) => f.setData('fecha', e.target.value)} className={inputClase} />
            </Campo>
            <Campo label="Horas" error={f.errors.horas}>
                <input inputMode="decimal" value={f.data.horas} onChange={(e) => f.setData('horas', soloImporte(e.target.value))} placeholder="8" className={inputClase} />
            </Campo>
            <Campo label="Nota (opcional)" error={f.errors.nota}>
                <input value={f.data.nota} onChange={(e) => f.setData('nota', e.target.value)} maxLength={255} className={inputClase} />
            </Campo>
            <button type="submit" disabled={f.processing || f.data.personal_id === '' || f.data.horas === ''} className={`${botonPrimario} lg:mt-6`}>
                Cargar horas
            </button>
        </form>
    );
}

function ModalPagar({ horas, plata, onClose, onPagadas }: { horas: Hora[]; plata: Plata; onClose: () => void; onPagadas: () => void }) {
    const f = useForm(plataInicial(plata));
    const err = f.errors as Record<string, string | undefined>;
    f.transform((d) => ({ ...d, ids: horas.map((h) => h.id) }));
    return (
        <Modal abierto titulo="Pagar horas" onClose={onClose}>
            <div className="space-y-4">
                <p className="rounded-lg bg-gray-50 px-3 py-2 text-sm text-gray-700">
                    {horas[0]?.persona} · {cantidad(horas)} · <strong className="tabular-nums">{suma(horas)}</strong>
                </p>
                <OrigenPlata plata={plata} valor={f.data} errores={err} onChange={(v) => f.setData((d) => ({ ...d, ...v }))} />
                {(err.ids ?? err.importe ?? err.medio) && (
                    <p role="alert" className="text-sm text-red-700">
                        {err.ids ?? err.importe ?? err.medio}
                    </p>
                )}
                <p className="text-xs text-gray-500">Queda registrado como gasto en «Sueldos y cargas».</p>
                <div className="flex justify-end">
                    <button
                        type="button"
                        className={botonPrimario}
                        disabled={f.processing || !plataCompleta(f.data)}
                        onClick={() => f.post(route('panel.finanzas.nomina.horas.pagar'), { preserveScroll: true, onSuccess: onPagadas })}
                    >
                        Pagar {suma(horas)}
                    </button>
                </div>
            </div>
        </Modal>
    );
}

/** Corrige o quita una carga. Las pagadas solo se tocan con el MODO AVATAR: antes se anula su pago. */
function ModalHora({ hora, accion, avatar, hoy, onClose }: Edicion & { avatar: boolean; hoy: string; onClose: () => void }) {
    const pagada = hora.costo_id !== null;
    const conMotivo = avatar && pagada;
    const f = useForm({ fecha: hora.fecha, horas: hora.horas, nota: hora.nota ?? '', precio_hora: hora.precio_hora.replace('.', ','), motivo: '' });
    const err = f.errors as Record<string, string | undefined>;
    const [precio, setPrecio] = useState(false);
    const intervenir = conMotivo || precio;
    const opciones = { preserveScroll: true, onSuccess: onClose };
    const guardar = () => {
        if (accion === 'quitar') {
            if (conMotivo) {
                f.delete(route('panel.avatar.personal.horas.eliminar', hora.id), opciones);
            } else {
                router.delete(route('panel.finanzas.nomina.horas.anular', hora.id), opciones);
            }
        } else {
            f.put(route(intervenir ? 'panel.avatar.personal.horas.editar' : 'panel.finanzas.nomina.horas.update', hora.id), opciones);
        }
    };
    return (
        <Modal abierto titulo={accion === 'quitar' ? 'Quitar horas' : 'Corregir horas'} onClose={onClose}>
            <div className="space-y-3">
                <p className="text-sm text-gray-600">
                    {hora.persona} · {dia(hora.fecha)} · {hora.horas} h · {moneda(hora.importe)}
                </p>
                {pagada && (
                    <p className="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900">
                        Estas horas ya se pagaron: se anula ese pago completo (la plata vuelve a su cuenta) y las horas que queden vuelven a estar sin pagar.
                    </p>
                )}
                {accion === 'editar' && (
                    <>
                        <div className="grid gap-3 sm:grid-cols-2">
                            <Campo label="Día" error={err.fecha}>
                                <input type="date" max={hoy} value={f.data.fecha} onChange={(e) => f.setData('fecha', e.target.value)} className={inputClase} />
                            </Campo>
                            <Campo label="Horas" error={err.horas}>
                                <input inputMode="decimal" value={f.data.horas} onChange={(e) => f.setData('horas', soloImporte(e.target.value))} className={inputClase} />
                            </Campo>
                        </div>
                        <Campo label="Nota (opcional)" error={err.nota}>
                            <input value={f.data.nota} onChange={(e) => f.setData('nota', e.target.value)} maxLength={255} className={inputClase} />
                        </Campo>
                        {avatar && (
                            <Importe
                                label="Precio por hora (MODO AVATAR)"
                                valor={f.data.precio_hora}
                                onChange={(v) => {
                                    f.setData('precio_hora', v);
                                    setPrecio(true);
                                }}
                                error={err.precio_hora}
                            />
                        )}
                    </>
                )}
                {intervenir && (
                    <Campo label="Motivo" error={err.motivo}>
                        <input value={f.data.motivo} onChange={(e) => f.setData('motivo', e.target.value)} maxLength={450} className={inputClase} />
                    </Campo>
                )}
                {accion === 'quitar' && err.horas && (
                    <p role="alert" className="text-sm text-red-700">
                        {err.horas}
                    </p>
                )}
                <Pie enviando={f.processing || (intervenir && f.data.motivo.trim().length < 5)} onClose={onClose} texto={accion === 'quitar' ? 'Quitar' : 'Guardar'} onEnviar={guardar} />
            </div>
        </Modal>
    );
}
