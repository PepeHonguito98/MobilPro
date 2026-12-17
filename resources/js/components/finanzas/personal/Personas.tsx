/** Finanzas › Personal: las personas con lo que cuestan por jornada, semana y mes, y su ficha. */
import { router, useForm, usePage } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { botonPeligro, botonPrimario, botonSecundario, Campo, inputClase, Modal } from '@/components/clientes/ui';
import { Opciones } from '@/components/finanzas/Comun';
import { Importe, Pie } from '@/components/finanzas/cuentas/campos';
import type { Op, Persona, PropsPersonal } from '@/components/finanzas/personal/tipos';
import { moneda } from '@/types/clientes';

const accion = 'text-xs font-medium hover:underline';
const aTexto = (importe: string | null) => (importe ?? '').replace('.', ',').replace(/,00$/, '');

export default function Personas({ p }: { p: PropsPersonal }) {
    const [ficha, setFicha] = useState<Persona | 'nueva' | null>(null);
    const [eliminar, setEliminar] = useState<Persona | null>(null);
    const avatar = Boolean(usePage().props.avatar?.activo);
    const conSueldos = p.horas !== null;
    return (
        <section className="mb-4 rounded-2xl border border-gray-200 bg-white">
            <header className="flex flex-wrap items-center justify-between gap-2 border-b border-gray-100 px-4 py-3">
                <h2 className="text-sm font-semibold text-gray-800">Personas</h2>
                <button type="button" className={botonSecundario} onClick={() => setFicha('nueva')}>
                    <Plus className="size-4" aria-hidden /> Nueva persona
                </button>
            </header>
            {p.personal.length === 0 ? (
                <p className="p-4 text-sm text-gray-500">Todavía no hay personas cargadas.</p>
            ) : (
                <div className="relative overflow-x-auto">
                    <table className="w-full min-w-[720px] text-sm">
                        <thead>
                            <tr className="text-left text-xs text-gray-500">
                                <th className="px-4 py-2">Persona</th>
                                {conSueldos && (
                                    <>
                                        <th className="px-3 py-2 text-right">Precio por hora / sueldo asignado</th>
                                        <th className="px-3 py-2 text-right">Costo por jornada ({p.jornada.dia} h)</th>
                                        <th className="px-3 py-2 text-right">Costo semanal ({p.jornada.semana} h)</th>
                                        <th className="px-3 py-2 text-right">Costo mensual ({p.jornada.mes} h)</th>
                                    </>
                                )}
                                <th className="px-4 py-2">
                                    <span className="sr-only">Acciones</span>
                                </th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-gray-100">
                            {p.personal.map((x) => (
                                <tr key={x.id} className={x.activo ? '' : 'opacity-60'}>
                                    <td className="px-4 py-2.5">
                                        <span className="font-medium text-gray-800">{x.nombre}</span>
                                        <span className="block text-xs text-gray-500">
                                            {[conSueldos && (x.tipo === 'socio' ? 'Socio' : 'Empleado'), x.puesto, !x.activo && 'desactivada'].filter(Boolean).join(' · ')}
                                        </span>
                                    </td>
                                    {conSueldos &&
                                        (x.costos === null ? (
                                            <td colSpan={4} className="px-3 py-2.5 text-right text-xs text-gray-500">
                                                Falta cargar {x.tipo === 'socio' ? 'el sueldo' : 'el precio por hora'}
                                            </td>
                                        ) : (
                                            <>
                                                <td className="px-3 py-2.5 text-right font-medium tabular-nums">
                                                    {moneda((x.tipo === 'socio' ? x.sueldo_mensual : x.precio_hora) ?? '0')}
                                                    <span className="block text-xs font-normal text-gray-500">{x.tipo === 'socio' ? 'por mes' : 'la hora'}</span>
                                                </td>
                                                <td className="px-3 py-2.5 text-right tabular-nums">{moneda(x.costos.jornada)}</td>
                                                <td className="px-3 py-2.5 text-right tabular-nums">{moneda(x.costos.semana)}</td>
                                                <td className="px-3 py-2.5 text-right font-semibold tabular-nums">{moneda(x.costos.mes)}</td>
                                            </>
                                        ))}
                                    <td className="px-4 py-2.5">
                                        <div className="flex justify-end gap-3">
                                            <button type="button" className={`${accion} text-brand-600`} onClick={() => setFicha(x)}>
                                                Editar
                                            </button>
                                            <button
                                                type="button"
                                                className={`${accion} text-gray-600`}
                                                onClick={() => router.put(route('panel.finanzas.nomina.activo', x.id), { activo: !x.activo }, { preserveScroll: true })}
                                            >
                                                {x.activo ? 'Desactivar' : 'Activar'}
                                            </button>
                                            {avatar && (
                                                <button type="button" className={`${accion} text-red-700`} onClick={() => setEliminar(x)}>
                                                    Eliminar
                                                </button>
                                            )}
                                        </div>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            {conSueldos && p.personal.length > 0 && (
                <p className="border-t border-gray-100 px-4 py-2 text-xs text-gray-500">
                    Es una estimación: lunes a viernes {p.jornada.dia} horas y sábados 5. Este mes tiene {p.jornada.mes} horas, sin descontar feriados. Para un socio, la jornada y la semana
                    salen de repartir su sueldo en esas horas.
                </p>
            )}
            {ficha !== null && <ModalPersona persona={ficha === 'nueva' ? null : ficha} usuarios={p.usuarios} conSueldos={conSueldos} onClose={() => setFicha(null)} />}
            {eliminar && <ModalEliminarPersona persona={eliminar} otras={p.personal.filter((x) => x.id !== eliminar.id)} onClose={() => setEliminar(null)} />}
        </section>
    );
}

function ModalPersona({ persona, usuarios, conSueldos, onClose }: { persona: Persona | null; usuarios: Op[]; conSueldos: boolean; onClose: () => void }) {
    const f = useForm({
        nombre: persona?.nombre ?? '',
        puesto: persona?.puesto ?? '',
        user_id: persona?.user_id ? String(persona.user_id) : '',
        tipo: persona?.tipo ?? ('empleado' as Persona['tipo']),
        precio_hora: aTexto(persona?.precio_hora ?? null),
        sueldo_mensual: aTexto(persona?.sueldo_mensual ?? null),
    });
    const guardar = () => {
        const opciones = { preserveScroll: true, onSuccess: onClose };
        if (persona) {
            f.put(route('panel.finanzas.nomina.persona.update', persona.id), opciones);
        } else {
            f.post(route('panel.finanzas.nomina.persona'), opciones);
        }
    };
    return (
        <Modal abierto titulo={persona ? `Editar a ${persona.nombre}` : 'Nueva persona'} onClose={onClose}>
            <div className="space-y-3">
                <Campo label="Nombre" error={f.errors.nombre}>
                    <input value={f.data.nombre} onChange={(e) => f.setData('nombre', e.target.value)} className={inputClase} maxLength={120} />
                </Campo>
                {conSueldos && (
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Campo label="Es" error={f.errors.tipo}>
                            <select value={f.data.tipo} onChange={(e) => f.setData('tipo', e.target.value as Persona['tipo'])} className={inputClase}>
                                <option value="empleado">Empleado (cobra por hora)</option>
                                <option value="socio">Socio (sueldo asignado)</option>
                            </select>
                        </Campo>
                        {f.data.tipo === 'socio' ? (
                            <Importe label="Sueldo asignado por mes" valor={f.data.sueldo_mensual} onChange={(v) => f.setData('sueldo_mensual', v)} error={f.errors.sueldo_mensual} />
                        ) : (
                            <Importe label="Precio por hora" valor={f.data.precio_hora} onChange={(v) => f.setData('precio_hora', v)} error={f.errors.precio_hora} />
                        )}
                    </div>
                )}
                {persona && f.data.tipo === 'empleado' && conSueldos && (
                    <p className="text-xs text-gray-500">Un precio nuevo vale para las horas que cargues desde ahora: las ya cargadas conservan el suyo.</p>
                )}
                <Campo label="Puesto (opcional)" error={f.errors.puesto}>
                    <input value={f.data.puesto} onChange={(e) => f.setData('puesto', e.target.value)} className={inputClase} maxLength={80} />
                </Campo>
                <Campo label="Usuario del sistema (opcional)" error={f.errors.user_id}>
                    <select value={f.data.user_id} onChange={(e) => f.setData('user_id', e.target.value)} className={inputClase}>
                        <Opciones opciones={usuarios} vacia="Sin usuario" />
                    </select>
                </Campo>
                <Pie enviando={f.processing} onClose={onClose} texto="Guardar" onEnviar={guardar} />
            </div>
        </Modal>
    );
}

/** MODO AVATAR: elimina la ficha; sus costos y horas pasan a la persona elegida. */
function ModalEliminarPersona({ persona, otras, onClose }: { persona: Persona; otras: Persona[]; onClose: () => void }) {
    const conRegistros = (persona.registros ?? 0) > 0;
    const f = useForm({ motivo: '', confirmacion: '', destino_id: conRegistros && otras[0] ? String(otras[0].id) : '' });
    const err = f.errors as Record<string, string | undefined>;
    const listo = f.data.motivo.trim().length >= 5 && f.data.confirmacion.trim() === persona.nombre && (!conRegistros || f.data.destino_id !== '');
    return (
        <Modal abierto titulo="Eliminar persona (MODO AVATAR)" onClose={onClose}>
            <div className="space-y-3">
                <p className="text-sm text-gray-600">
                    {conRegistros
                        ? `«${persona.nombre}» tiene ${persona.registros} costos u horas: pasan a la persona que elijas (los importes y la caja no cambian). Después se borra. No se puede deshacer.`
                        : `«${persona.nombre}» no tiene costos ni horas: se borra. No se puede deshacer.`}
                </p>
                {err.persona && (
                    <p role="alert" className="text-sm text-red-700">
                        {err.persona}
                    </p>
                )}
                {conRegistros && (
                    <Campo label="Pasar sus costos y horas a" error={err.destino_id}>
                        <select value={f.data.destino_id} onChange={(e) => f.setData('destino_id', e.target.value)} className={inputClase}>
                            <Opciones opciones={otras.map((x) => ({ valor: String(x.id), texto: x.nombre }))} vacia="Elegí una persona" />
                        </select>
                    </Campo>
                )}
                <Campo label="Motivo" error={err.motivo}>
                    <input value={f.data.motivo} onChange={(e) => f.setData('motivo', e.target.value)} className={inputClase} maxLength={450} />
                </Campo>
                <Campo label={`Escribí ${persona.nombre} para confirmar`} error={err.confirmacion}>
                    <input value={f.data.confirmacion} onChange={(e) => f.setData('confirmacion', e.target.value)} className={inputClase} />
                </Campo>
                <div className="flex justify-end gap-2 pt-2">
                    <button type="button" className={botonSecundario} onClick={onClose}>
                        Cancelar
                    </button>
                    <button
                        type="button"
                        className={listo ? botonPeligro : botonPrimario}
                        disabled={f.processing || !listo}
                        onClick={() => f.delete(route('panel.avatar.personal.eliminar', persona.id), { preserveScroll: true, onSuccess: onClose })}
                    >
                        Eliminar persona
                    </button>
                </div>
            </div>
        </Modal>
    );
}
