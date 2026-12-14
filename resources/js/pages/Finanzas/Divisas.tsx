/**
 * Divisas (/panel/divisas): monedas (USD, USDT, EUR…) y cuántos pesos argentinos vale cada una. El peso es la
 * moneda principal y no se carga. Cada valor nuevo se agrega al historial con fecha y usuario; las divisas no se
 * borran, se desactivan (solo el MODO AVATAR elimina una divisa o un valor). Por ahora nada se convierte con esto.
 */
import { router, useForm, usePage } from '@inertiajs/react';
import { Coins, Plus } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { AvisoExito, botonPrimario, botonSecundario, Campo, inputClase, Modal } from '@/components/clientes/ui';
import AdminLayout from '@/layouts/AdminLayout';
import { soloImporte } from '@/lib/importe';
import { usePuede } from '@/lib/permisos';
import { moneda } from '@/types/clientes';

type Valor = { id: number; valor: string; vigente_desde: string; usuario: string | null; nota: string | null };
type Divisa = {
    id: number;
    codigo: string;
    nombre: string;
    simbolo: string | null;
    activa: boolean;
    actual: Valor | null;
    historial: Valor[];
};

/** «2026-12-14» → «14/12/2026». */
const fecha = (iso: string): string => iso.split('-').reverse().join('/');
const hoy = (): string => {
    const d = new Date();
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
};
const botonFila = 'rounded-lg border border-gray-300 px-3 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50';
const botonAvatar = 'rounded-lg border border-fuchsia-300 px-3 py-1 text-xs font-medium text-fuchsia-700 hover:bg-fuchsia-50';

export default function Divisas({ migrada, principal, divisas }: { migrada: boolean; principal: string; divisas: Divisa[] }) {
    const puedeEditar = usePuede()('divisas.editar');
    const avatarActivo = Boolean(usePage().props.avatar?.activo);
    const [nueva, setNueva] = useState(false);
    const [editar, setEditar] = useState<Divisa | null>(null);
    const [valor, setValor] = useState<Divisa | null>(null);
    const [abierta, setAbierta] = useState<number | null>(null);
    const [eliminar, setEliminar] = useState<Divisa | null>(null);
    const [eliminarValor, setEliminarValor] = useState<{ divisa: Divisa; valor: Valor } | null>(null);

    return (
        <AdminLayout title="Divisas">
            <div className="space-y-4">
                <AvisoExito />
                <div className="rounded-2xl border border-gray-200 bg-white">
                    <div className="flex flex-wrap items-start justify-between gap-3 border-b border-gray-200 p-5 md:p-6">
                        <div>
                            <h2 className="text-lg font-semibold text-gray-800">Divisas</h2>
                            <p className="text-sm text-gray-500">
                                Cuántos pesos argentinos ({principal}, la moneda principal) vale cada divisa. Cada valor nuevo queda en el historial.
                            </p>
                        </div>
                        {puedeEditar && migrada && (
                            <button type="button" onClick={() => setNueva(true)} className={botonPrimario}>
                                <Plus className="size-4" /> Nueva divisa
                            </button>
                        )}
                    </div>

                    {!migrada ? (
                        <p className="p-6 text-sm text-amber-700">Esta base todavía no tiene divisas: falta aplicar su migración.</p>
                    ) : divisas.length === 0 ? (
                        <p className="p-10 text-center text-sm text-gray-500">Todavía no hay divisas.</p>
                    ) : (
                        <div className="custom-scrollbar overflow-x-auto">
                            <table className="w-full min-w-[640px]">
                                <thead className="border-b border-gray-200 bg-gray-50">
                                    <tr>
                                        <th className="px-4 py-3 text-left text-xs font-medium text-gray-500">Divisa</th>
                                        <th className="px-4 py-3 text-right text-xs font-medium text-gray-500">Valor en pesos</th>
                                        <th className="px-4 py-3 text-left text-xs font-medium text-gray-500">Desde</th>
                                        <th className="px-4 py-3 text-left text-xs font-medium text-gray-500">Estado</th>
                                        <th className="px-4 py-3 text-right text-xs font-medium text-gray-500">Acciones</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-gray-100">
                                    {divisas.map((d) => (
                                        <FilaDivisa
                                            key={d.id}
                                            divisa={d}
                                            abierta={abierta === d.id}
                                            onHistorial={() => setAbierta(abierta === d.id ? null : d.id)}
                                            puedeEditar={puedeEditar}
                                            avatarActivo={avatarActivo}
                                            onEditar={() => setEditar(d)}
                                            onValor={() => setValor(d)}
                                            onEliminar={() => setEliminar(d)}
                                            onEliminarValor={(v) => setEliminarValor({ divisa: d, valor: v })}
                                        />
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </div>
            </div>

            {nueva && <ModalDivisa onClose={() => setNueva(false)} />}
            {editar && <ModalDivisa divisa={editar} onClose={() => setEditar(null)} />}
            {valor && <ModalValor divisa={valor} onClose={() => setValor(null)} />}
            {eliminar && <ModalEliminarDivisa divisa={eliminar} onClose={() => setEliminar(null)} />}
            {eliminarValor && <ModalEliminarValor {...eliminarValor} onClose={() => setEliminarValor(null)} />}
        </AdminLayout>
    );
}

function FilaDivisa({
    divisa: d,
    abierta,
    onHistorial,
    puedeEditar,
    avatarActivo,
    onEditar,
    onValor,
    onEliminar,
    onEliminarValor,
}: {
    divisa: Divisa;
    abierta: boolean;
    onHistorial: () => void;
    puedeEditar: boolean;
    avatarActivo: boolean;
    onEditar: () => void;
    onValor: () => void;
    onEliminar: () => void;
    onEliminarValor: (v: Valor) => void;
}) {
    const activar = () => router.put(route('panel.divisas.update', d.id), { codigo: d.codigo, nombre: d.nombre, simbolo: d.simbolo ?? '', activa: !d.activa }, { preserveScroll: true });
    return (
        <>
            <tr className="hover:bg-gray-50">
                <td className="px-4 py-3 text-sm">
                    <div className="flex items-center gap-2 font-medium text-gray-800">
                        <Coins className="size-4 text-gray-400" />
                        {d.codigo}
                        {d.simbolo && <span className="text-gray-400">({d.simbolo})</span>}
                    </div>
                    <div className="text-xs text-gray-500">{d.nombre}</div>
                </td>
                <td className="px-4 py-3 text-right text-sm text-gray-800 tabular-nums">
                    {d.actual ? (
                        <>
                            <span className="font-semibold">{moneda(d.actual.valor)}</span>
                            <span className="block text-xs text-gray-500">por 1 {d.codigo}</span>
                        </>
                    ) : (
                        <span className="text-gray-400">Sin valor</span>
                    )}
                </td>
                <td className="px-4 py-3 text-sm text-gray-600">
                    {d.actual ? (
                        <>
                            {fecha(d.actual.vigente_desde)}
                            {d.actual.usuario && <span className="block text-xs text-gray-500">{d.actual.usuario}</span>}
                        </>
                    ) : (
                        '—'
                    )}
                </td>
                <td className="px-4 py-3">
                    <span className={`inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium ${d.activa ? 'bg-green-50 text-green-700' : 'bg-gray-100 text-gray-500'}`}>
                        {d.activa ? 'Activa' : 'Inactiva'}
                    </span>
                </td>
                <td className="px-4 py-3 text-right whitespace-nowrap">
                    <span className="inline-flex flex-wrap justify-end gap-2">
                        {d.historial.length > 0 && (
                            <button type="button" onClick={onHistorial} className={botonFila}>
                                {abierta ? 'Ocultar historial' : `Historial (${d.historial.length})`}
                            </button>
                        )}
                        {puedeEditar && (
                            <>
                                <button type="button" onClick={onValor} className={botonFila}>
                                    Nuevo valor
                                </button>
                                <button type="button" onClick={onEditar} className={botonFila}>
                                    Editar
                                </button>
                                <button type="button" onClick={activar} className={botonFila}>
                                    {d.activa ? 'Desactivar' : 'Activar'}
                                </button>
                            </>
                        )}
                        {avatarActivo && (
                            <button type="button" onClick={onEliminar} className={botonAvatar}>
                                Eliminar
                            </button>
                        )}
                    </span>
                </td>
            </tr>
            {abierta && (
                <tr>
                    <td colSpan={5} className="bg-gray-50 px-6 py-3">
                        <ul className="divide-y divide-gray-200 text-sm">
                            {d.historial.map((v, i) => (
                                <li key={v.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
                                    <span className="text-gray-700">
                                        <span className="font-medium tabular-nums">{moneda(v.valor)}</span> desde {fecha(v.vigente_desde)}
                                        {v.usuario && <span className="text-gray-500"> · {v.usuario}</span>}
                                        {v.nota && <span className="text-gray-500"> · {v.nota}</span>}
                                        {i === 0 && <span className="ml-2 rounded-full bg-brand-50 px-2 py-0.5 text-xs text-brand-600">Actual</span>}
                                    </span>
                                    {avatarActivo && (
                                        <button type="button" onClick={() => onEliminarValor(v)} className={botonAvatar}>
                                            Eliminar
                                        </button>
                                    )}
                                </li>
                            ))}
                        </ul>
                    </td>
                </tr>
            )}
        </>
    );
}

/** Alta (con un primer valor opcional) o edición de código, nombre y símbolo. */
function ModalDivisa({ divisa, onClose }: { divisa?: Divisa; onClose: () => void }) {
    const form = useForm({ codigo: divisa?.codigo ?? '', nombre: divisa?.nombre ?? '', simbolo: divisa?.simbolo ?? '', valor: '', activa: divisa?.activa ?? true });
    const errores = form.errors as Record<string, string | undefined>;
    const guardar = () => {
        const opciones = { preserveScroll: true, onSuccess: onClose };
        if (divisa) {
            form.put(route('panel.divisas.update', divisa.id), opciones);
        } else {
            form.post(route('panel.divisas.store'), opciones);
        }
    };
    return (
        <Modal abierto titulo={divisa ? `Editar ${divisa.codigo}` : 'Nueva divisa'} onClose={onClose}>
            <div className="space-y-3">
                <div className="grid grid-cols-2 gap-3">
                    <Campo label="Código" ayuda="3 a 5 letras, ej. USD o USDT" error={errores.codigo}>
                        <input
                            value={form.data.codigo}
                            onChange={(e) => form.setData('codigo', e.target.value.toUpperCase().replace(/[^A-Z]/g, '').slice(0, 5))}
                            className={inputClase}
                        />
                    </Campo>
                    <Campo label="Símbolo (opcional)" error={errores.simbolo}>
                        <input value={form.data.simbolo} onChange={(e) => form.setData('simbolo', e.target.value)} className={inputClase} maxLength={6} placeholder="US$" />
                    </Campo>
                </div>
                <Campo label="Nombre" error={errores.nombre}>
                    <input value={form.data.nombre} onChange={(e) => form.setData('nombre', e.target.value)} className={inputClase} maxLength={60} placeholder="Dólar estadounidense" />
                </Campo>
                {!divisa && (
                    <Campo label="Valor en pesos de 1 unidad (opcional)" ayuda="Se puede cargar después con «Nuevo valor»." error={errores.valor}>
                        <input value={form.data.valor} onChange={(e) => form.setData('valor', soloImporte(e.target.value))} className={inputClase} inputMode="decimal" />
                    </Campo>
                )}
                <div className="flex flex-col-reverse gap-2 pt-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="button" onClick={guardar} disabled={form.processing} className={botonPrimario}>
                        {form.processing ? 'Guardando…' : 'Guardar'}
                    </button>
                </div>
            </div>
        </Modal>
    );
}

/** Nuevo valor: se agrega al historial; el anterior se conserva. */
function ModalValor({ divisa, onClose }: { divisa: Divisa; onClose: () => void }) {
    const form = useForm({ valor: '', vigente_desde: hoy(), nota: '' });
    const errores = form.errors as Record<string, string | undefined>;
    return (
        <Modal abierto titulo={`Nuevo valor de ${divisa.codigo}`} onClose={onClose}>
            <div className="space-y-3">
                {divisa.actual && (
                    <p className="text-sm text-gray-600">
                        Valor actual: <span className="font-medium tabular-nums">{moneda(divisa.actual.valor)}</span> desde {fecha(divisa.actual.vigente_desde)}.
                    </p>
                )}
                <Campo label={`Pesos por 1 ${divisa.codigo}`} error={errores.valor}>
                    <input value={form.data.valor} onChange={(e) => form.setData('valor', soloImporte(e.target.value))} className={inputClase} inputMode="decimal" autoFocus />
                </Campo>
                <Campo label="Vigente desde" error={errores.vigente_desde}>
                    <input type="date" value={form.data.vigente_desde} max={hoy()} onChange={(e) => form.setData('vigente_desde', e.target.value)} className={inputClase} />
                </Campo>
                <Campo label="Nota (opcional)" error={errores.nota}>
                    <input value={form.data.nota} onChange={(e) => form.setData('nota', e.target.value)} className={inputClase} maxLength={255} placeholder="Ej. cotización blue" />
                </Campo>
                <div className="flex flex-col-reverse gap-2 pt-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button
                        type="button"
                        onClick={() => form.post(route('panel.divisas.cotizar', divisa.id), { preserveScroll: true, onSuccess: onClose })}
                        disabled={form.processing || form.data.valor === ''}
                        className={botonPrimario}
                    >
                        {form.processing ? 'Guardando…' : 'Guardar valor'}
                    </button>
                </div>
            </div>
        </Modal>
    );
}

/** MODO AVATAR: elimina la divisa con todo su historial (el servidor vuelve a controlar todo). */
function ModalEliminarDivisa({ divisa, onClose }: { divisa: Divisa; onClose: () => void }) {
    const form = useForm({ motivo: '', confirmacion: '' });
    const listo = form.data.motivo.trim().length >= 5 && form.data.confirmacion.trim().toUpperCase() === divisa.codigo;
    const errores = form.errors as Record<string, string | undefined>;
    return (
        <Modal abierto titulo="Eliminar divisa (MODO AVATAR)" onClose={onClose}>
            <div className="space-y-3 text-sm text-gray-700">
                <p className="text-xs text-gray-600">
                    Se borra {divisa.codigo} «{divisa.nombre}»
                    {divisa.historial.length > 0 ? ` con sus ${divisa.historial.length} valores del historial` : ''}. No se puede deshacer.
                </p>
                <Campo label="Motivo" error={errores.motivo}>
                    <input value={form.data.motivo} onChange={(e) => form.setData('motivo', e.target.value)} className={inputClase} maxLength={450} />
                </Campo>
                <Campo label={`Escribí ${divisa.codigo} para confirmar`} error={errores.confirmacion}>
                    <input value={form.data.confirmacion} onChange={(e) => form.setData('confirmacion', e.target.value)} className={inputClase} />
                </Campo>
                <div className="flex flex-col-reverse gap-2 pt-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button
                        type="button"
                        onClick={() => form.delete(route('panel.avatar.divisas.eliminar', divisa.id), { preserveScroll: true, onSuccess: onClose })}
                        disabled={form.processing || !listo}
                        className={botonPrimario}
                    >
                        {form.processing ? 'Procesando…' : 'Eliminar divisa'}
                    </button>
                </div>
            </div>
        </Modal>
    );
}

/** MODO AVATAR: elimina un valor del historial; si era el actual, pasa a valer el anterior. */
function ModalEliminarValor({ divisa, valor, onClose }: { divisa: Divisa; valor: Valor; onClose: () => void }) {
    const form = useForm({ motivo: '' });
    const errores = form.errors as Record<string, string | undefined>;
    return (
        <Modal abierto titulo="Eliminar valor (MODO AVATAR)" onClose={onClose}>
            <div className="space-y-3 text-sm text-gray-700">
                <p className="text-xs text-gray-600">
                    Se borra el valor de {divisa.codigo} de {moneda(valor.valor)} desde {fecha(valor.vigente_desde)}.
                    {divisa.actual?.id === valor.id ? ' Es el valor actual: pasa a valer el anterior.' : ''} No se puede deshacer.
                </p>
                <Campo label="Motivo" error={errores.motivo}>
                    <input value={form.data.motivo} onChange={(e) => form.setData('motivo', e.target.value)} className={inputClase} maxLength={450} />
                </Campo>
                <div className="flex flex-col-reverse gap-2 pt-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button
                        type="button"
                        onClick={() => form.delete(route('panel.avatar.divisas.valores.eliminar', valor.id), { preserveScroll: true, onSuccess: onClose })}
                        disabled={form.processing || form.data.motivo.trim().length < 5}
                        className={botonPrimario}
                    >
                        {form.processing ? 'Procesando…' : 'Eliminar valor'}
                    </button>
                </div>
            </div>
        </Modal>
    );
}
