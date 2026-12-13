/**
 * Alícuotas del desglose impositivo (plan maestro económico, etapa 3A).
 * Configuración neutral: no hay ninguna precargada ni por defecto; se elige a mano en cada
 * comprobante. Qué alícuotas corresponden lo define el contador. No se borran: se desactivan.
 */
import { router, useForm } from '@inertiajs/react';
import { route } from 'ziggy-js';
import { Campo, botonPrimario, inputClase } from '@/components/clientes/ui';
import Seccion from '@/components/ui/Seccion';
import { soloImporte } from '@/lib/importe';

export type AlicuotaAjuste = { id: number; nombre: string; tasa: string; activa: boolean };

type Props = { alicuotas: AlicuotaAjuste[]; disponible: boolean; puede: boolean };

export default function AlicuotasAjustes({ alicuotas, disponible, puede }: Props) {
    const nueva = useForm({ nombre: '', tasa: '' });
    const activas = alicuotas.filter((a) => a.activa).length;
    return (
        <Seccion
            titulo="Impuestos (alícuotas)"
            ayuda="Alícuotas para discriminar el neto, el impuesto y el total de ventas, gastos y compras. No hay ninguna cargada de antemano: la que corresponde la define el contador y se elige a mano en cada comprobante. No se borran: se desactivan, y un cambio de tasa no altera lo ya registrado."
            abierta={false}
            resumen={disponible ? `${activas} activas de ${alicuotas.length}` : 'Sin preparar'}
        >
            {!disponible ? (
                <p className="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900">Esta base todavía no tiene el desglose impositivo preparado.</p>
            ) : (
                <>
                    {alicuotas.length === 0 ? (
                        <p className="rounded-lg border border-dashed border-gray-300 px-3 py-4 text-sm text-gray-600">Todavía no hay alícuotas configuradas.</p>
                    ) : (
                        <ul className="divide-y divide-gray-100 rounded-lg border border-gray-200">
                            {alicuotas.map((a) => (
                                <FilaAlicuota key={a.id} alicuota={a} puede={puede} />
                            ))}
                        </ul>
                    )}
                    {puede && (
                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                nueva.post(route('panel.ajustes.alicuotas.store'), { preserveScroll: true, onSuccess: () => nueva.reset() });
                            }}
                            className="mt-3 flex flex-col gap-2 sm:flex-row sm:items-start"
                        >
                            <Campo label="Nombre de la alícuota" error={nueva.errors.nombre} className="flex-1">
                                <input
                                    value={nueva.data.nombre}
                                    onChange={(e) => nueva.setData('nombre', e.target.value)}
                                    maxLength={60}
                                    className={inputClase}
                                />
                            </Campo>
                            <Campo label="Tasa (%)" error={nueva.errors.tasa} className="sm:w-32">
                                <input
                                    value={nueva.data.tasa}
                                    onChange={(e) => nueva.setData('tasa', soloImporte(e.target.value))}
                                    inputMode="decimal"
                                    className={inputClase}
                                />
                            </Campo>
                            <button type="submit" disabled={nueva.processing || nueva.data.nombre.trim().length < 2 || nueva.data.tasa === ''} className={`${botonPrimario} sm:mt-7`}>
                                Agregar
                            </button>
                        </form>
                    )}
                </>
            )}
        </Seccion>
    );
}

function FilaAlicuota({ alicuota, puede }: { alicuota: AlicuotaAjuste; puede: boolean }) {
    const { data, setData, put, processing, errors, isDirty } = useForm({ nombre: alicuota.nombre, tasa: alicuota.tasa, activa: alicuota.activa });
    const err = errors as Record<string, string | undefined>;
    return (
        <li className="grid grid-cols-[1fr_auto] items-center gap-2 px-3 py-2 sm:grid-cols-[1fr_7rem_auto_auto]">
            <div>
                <input
                    value={data.nombre}
                    onChange={(e) => setData('nombre', e.target.value)}
                    disabled={!puede}
                    aria-label="Nombre de la alícuota"
                    className={`${inputClase} h-9 ${data.activa ? '' : 'text-gray-400 line-through'}`}
                />
                {err.nombre && <span className="text-xs text-red-500">{err.nombre}</span>}
            </div>
            <div className="flex items-center gap-1">
                <input
                    value={data.tasa}
                    onChange={(e) => setData('tasa', soloImporte(e.target.value))}
                    disabled={!puede}
                    inputMode="decimal"
                    aria-label="Tasa en porcentaje"
                    className={`${inputClase} h-9`}
                />
                <span className="text-xs text-gray-500">%</span>
                {err.tasa && <span className="text-xs text-red-500">{err.tasa}</span>}
            </div>
            <label className="flex items-center gap-1.5 text-xs text-gray-700">
                <input
                    type="checkbox"
                    checked={data.activa}
                    disabled={!puede || processing}
                    onChange={(e) => router.put(route('panel.ajustes.alicuotas.update', alicuota.id), { ...data, activa: e.target.checked }, { preserveScroll: true })}
                    className="size-4 rounded"
                />
                Activa
            </label>
            {puede && isDirty && (
                <button type="button" onClick={() => put(route('panel.ajustes.alicuotas.update', alicuota.id), { preserveScroll: true })} className={`${botonPrimario} col-span-2 sm:col-span-1`}>
                    Guardar
                </button>
            )}
        </li>
    );
}
