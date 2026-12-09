/**
 * Etapa 22: Ajustes → tipos de equipo y catálogo de fallas de cada uno.
 * Nada se borra: un tipo o una falla desactivados dejan de ofrecerse al recibir órdenes y
 * las órdenes anteriores los siguen mostrando.
 */
import { router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { Campo, botonPrimario, botonSecundario, inputClase } from '@/components/clientes/ui';
import Seccion from '@/components/ui/Seccion';

export type FallaAjuste = { id: number; nombre: string; activo: boolean; ordenes: number };
export type TipoEquipoAjuste = {
    id: number;
    clave: string;
    nombre: string;
    identificacion: 'imei' | 'serie';
    activo: boolean;
    orden: number;
    ordenes: number;
    fallas: FallaAjuste[];
};

type Props = { tipos: TipoEquipoAjuste[]; identificaciones: Record<string, string>; disponible: boolean; puede: boolean };

export default function TiposEquipoAjustes({ tipos, identificaciones, disponible, puede }: Props) {
    const nuevo = useForm({ nombre: '', identificacion: 'serie' });
    const activos = tipos.filter((t) => t.activo).length;

    return (
        <Seccion
            titulo="Tipos de equipo y fallas"
            ayuda="Qué equipos se reciben, si se identifican por IMEI o por número de serie y las fallas frecuentes de cada uno."
            abierta={false}
            resumen={disponible ? `${activos} en recepción de ${tipos.length}` : 'Disponible al actualizar la base'}
        >
            {!disponible ? (
                <p className="text-sm text-gray-600">
                    Esta base todavía no tiene los tipos de equipo configurables: se usan los tipos fijos de siempre.
                </p>
            ) : (
                <>
                    <p className="mb-2 text-xs text-gray-500">
                        «Se muestra en recepción» decide si el tipo aparece al recibir un equipo. Apagarlo no borra nada: las órdenes anteriores
                        conservan su tipo.
                    </p>
                    <ul className="space-y-2">
                        {tipos.map((t) => (
                            <FilaTipoEquipo key={t.id} tipo={t} identificaciones={identificaciones} puede={puede} />
                        ))}
                    </ul>
                    {puede && (
                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                nuevo.post(route('panel.ajustes.equipos.store'), { preserveScroll: true, onSuccess: () => nuevo.reset() });
                            }}
                            className="mt-3 flex flex-col gap-2 sm:flex-row sm:items-start"
                        >
                            <Campo label="Nuevo tipo de equipo" error={nuevo.errors.nombre} className="flex-1">
                                <input
                                    value={nuevo.data.nombre}
                                    onChange={(e) => nuevo.setData('nombre', e.target.value)}
                                    maxLength={60}
                                    className={inputClase}
                                />
                            </Campo>
                            <Campo label="Se identifica por" error={nuevo.errors.identificacion} className="sm:w-48">
                                <select
                                    value={nuevo.data.identificacion}
                                    onChange={(e) => nuevo.setData('identificacion', e.target.value)}
                                    className={inputClase}
                                >
                                    {Object.entries(identificaciones).map(([v, t]) => (
                                        <option key={v} value={v}>
                                            {t}
                                        </option>
                                    ))}
                                </select>
                            </Campo>
                            <button
                                type="submit"
                                disabled={nuevo.processing || nuevo.data.nombre.trim().length < 3}
                                className={`${botonPrimario} sm:mt-7`}
                            >
                                Agregar tipo
                            </button>
                        </form>
                    )}
                </>
            )}
        </Seccion>
    );
}

function FilaTipoEquipo({ tipo, identificaciones, puede }: { tipo: TipoEquipoAjuste; identificaciones: Record<string, string>; puede: boolean }) {
    const [abierto, setAbierto] = useState(false);
    const { data, setData, put, processing, errors, isDirty } = useForm({
        nombre: tipo.nombre,
        identificacion: tipo.identificacion,
        activo: tipo.activo,
        orden: tipo.orden,
    });
    const falla = useForm({ nombre: '' });
    const activas = tipo.fallas.filter((f) => f.activo).length;
    const guardar = (cambios: Partial<typeof data> = {}) =>
        router.put(route('panel.ajustes.equipos.update', tipo.id), { ...data, ...cambios }, { preserveScroll: true });

    return (
        <li className="rounded-lg border border-gray-200">
            <div className="grid grid-cols-1 gap-2 px-3 py-2 sm:grid-cols-[1fr_11rem_auto_auto] sm:items-center">
                <div>
                    <input
                        value={data.nombre}
                        onChange={(e) => setData('nombre', e.target.value)}
                        disabled={!puede}
                        aria-label="Nombre del tipo de equipo"
                        className={`${inputClase} h-9 ${data.activo ? '' : 'text-gray-400 line-through'}`}
                    />
                    {(errors.nombre || (errors as Record<string, string | undefined>).activo) && (
                        <span className="text-xs text-red-500">{errors.nombre ?? (errors as Record<string, string | undefined>).activo}</span>
                    )}
                    <span className="block text-xs text-gray-500">
                        {tipo.ordenes === 1 ? '1 orden' : `${tipo.ordenes} órdenes`} · {activas} {activas === 1 ? 'falla activa' : 'fallas activas'}
                    </span>
                    {/* P01 v3: el reloj inteligente viene oculto; se habilita desde acá. */}
                    {tipo.clave === 'reloj' && (
                        <span className="mt-0.5 block text-xs text-gray-600">
                            {data.activo
                                ? 'Visible en recepción. Si no recibís relojes, podés ocultarlo.'
                                : 'Oculto por defecto en recepción. Si recibís relojes inteligentes, activá «Se muestra en recepción».'}
                        </span>
                    )}
                </div>
                <select
                    value={data.identificacion}
                    onChange={(e) => setData('identificacion', e.target.value as 'imei' | 'serie')}
                    disabled={!puede}
                    aria-label="Identificación"
                    className={`${inputClase} h-9`}
                >
                    {Object.entries(identificaciones).map(([v, t]) => (
                        <option key={v} value={v}>
                            {t}
                        </option>
                    ))}
                </select>
                <label
                    className="flex items-center gap-1.5 text-xs text-gray-700"
                    title="Si está apagado, no aparece para elegir al recibir un equipo. Las órdenes anteriores conservan su tipo."
                >
                    <input
                        type="checkbox"
                        checked={data.activo}
                        disabled={!puede || processing}
                        onChange={(e) => {
                            setData('activo', e.target.checked);
                            guardar({ activo: e.target.checked });
                        }}
                        className="size-4 rounded"
                    />
                    Se muestra en recepción
                </label>
                <div className="flex gap-2">
                    {puede && isDirty && (
                        <button
                            type="button"
                            onClick={() => put(route('panel.ajustes.equipos.update', tipo.id), { preserveScroll: true })}
                            className={botonPrimario}
                        >
                            Guardar
                        </button>
                    )}
                    <button type="button" onClick={() => setAbierto(!abierto)} aria-expanded={abierto} className={botonSecundario}>
                        {abierto ? 'Ocultar fallas' : 'Fallas'}
                    </button>
                </div>
            </div>
            {abierto && (
                <div className="border-t border-gray-100 px-3 py-2">
                    {tipo.fallas.length === 0 ? (
                        <p className="text-sm text-gray-500">Sin fallas cargadas.</p>
                    ) : (
                        <ul className="divide-y divide-gray-100">
                            {tipo.fallas.map((f) => (
                                <FilaFalla key={f.id} falla={f} puede={puede} />
                            ))}
                        </ul>
                    )}
                    {puede && (
                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                falla.post(route('panel.ajustes.fallas.store', tipo.id), { preserveScroll: true, onSuccess: () => falla.reset() });
                            }}
                            className="mt-2 flex flex-col gap-2 sm:flex-row sm:items-start"
                        >
                            <Campo label="Nueva falla" error={falla.errors.nombre} className="flex-1">
                                <input
                                    value={falla.data.nombre}
                                    onChange={(e) => falla.setData('nombre', e.target.value)}
                                    maxLength={80}
                                    className={`${inputClase} h-9`}
                                />
                            </Campo>
                            <button
                                type="submit"
                                disabled={falla.processing || falla.data.nombre.trim().length < 3}
                                className={`${botonPrimario} sm:mt-7`}
                            >
                                Agregar falla
                            </button>
                        </form>
                    )}
                </div>
            )}
        </li>
    );
}

function FilaFalla({ falla, puede }: { falla: FallaAjuste; puede: boolean }) {
    const { data, setData, put, processing, errors, isDirty } = useForm({ nombre: falla.nombre, activo: falla.activo });

    return (
        <li className="grid grid-cols-[1fr_auto] items-center gap-2 py-1.5 sm:grid-cols-[1fr_auto_auto]">
            <div>
                <input
                    value={data.nombre}
                    onChange={(e) => setData('nombre', e.target.value)}
                    disabled={!puede}
                    aria-label="Nombre de la falla"
                    className={`${inputClase} h-9 ${data.activo ? '' : 'text-gray-400 line-through'}`}
                />
                {errors.nombre && <span className="text-xs text-red-500">{errors.nombre}</span>}
                <span className="block text-xs text-gray-500">{falla.ordenes === 1 ? '1 orden' : `${falla.ordenes} órdenes`}</span>
            </div>
            <label className="flex items-center gap-1.5 text-xs text-gray-700">
                <input
                    type="checkbox"
                    checked={data.activo}
                    disabled={!puede || processing}
                    onChange={(e) => {
                        setData('activo', e.target.checked);
                        router.put(route('panel.ajustes.fallas.update', falla.id), { ...data, activo: e.target.checked }, { preserveScroll: true });
                    }}
                    className="size-4 rounded"
                />
                Activa
            </label>
            {puede && isDirty && (
                <button
                    type="button"
                    onClick={() => put(route('panel.ajustes.fallas.update', falla.id), { preserveScroll: true })}
                    className={botonPrimario}
                >
                    Guardar
                </button>
            )}
        </li>
    );
}
