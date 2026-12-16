/** Finanzas › Cuentas: alta, edición y eliminación (MODO AVATAR) de entidades financieras. */
import { useForm } from '@inertiajs/react';
import { route } from 'ziggy-js';
import { botonPrimario, botonSecundario, Campo, inputClase, Modal } from '@/components/clientes/ui';
import { Opciones } from '@/components/finanzas/Comun';
import { Pie } from '@/components/finanzas/cuentas/campos';
import type { Entidad, Op } from '@/components/finanzas/cuentas/tipos';

/** MODO AVATAR: elimina una entidad; las cuentas que la tenían quedan sin entidad (el servidor vuelve a controlar todo). */
export function ModalEliminarEntidad({ entidad, cuentas, onClose }: { entidad: Entidad; cuentas: string[]; onClose: () => void }) {
    const form = useForm({ motivo: '', confirmacion: '' });
    const listo = form.data.motivo.trim().length >= 5 && form.data.confirmacion.trim() === entidad.nombre;
    const errores = form.errors as Record<string, string | undefined>;
    return (
        <Modal abierto titulo="Eliminar entidad (MODO AVATAR)" onClose={onClose}>
            <div className="space-y-3 text-sm text-gray-700">
                <p className="text-xs text-gray-600">
                    {cuentas.length > 0
                        ? `Estas cuentas quedan sin entidad: ${cuentas.join(', ')}. Sus movimientos, saldos y asientos no cambian. No se puede deshacer.`
                        : `«${entidad.nombre}» no tiene cuentas: se borra. No se puede deshacer.`}
                </p>
                {errores.entidad && (
                    <p role="alert" className="text-sm text-red-700">
                        {errores.entidad}
                    </p>
                )}
                <Campo label="Motivo" error={errores.motivo}>
                    <input value={form.data.motivo} onChange={(e) => form.setData('motivo', e.target.value)} className={inputClase} maxLength={450} />
                </Campo>
                <Campo label={`Escribí ${entidad.nombre} para confirmar`} error={errores.confirmacion}>
                    <input value={form.data.confirmacion} onChange={(e) => form.setData('confirmacion', e.target.value)} className={inputClase} />
                </Campo>
                <div className="flex flex-col-reverse gap-2 pt-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button
                        type="button"
                        onClick={() => form.delete(route('panel.avatar.entidades.eliminar', entidad.id), { preserveScroll: true, onSuccess: onClose })}
                        disabled={form.processing || !listo}
                        className={botonPrimario}
                    >
                        {form.processing ? 'Procesando…' : 'Eliminar entidad'}
                    </button>
                </div>
            </div>
        </Modal>
    );
}

export function ModalEntidad({ tipos, onClose }: { tipos: Op[]; onClose: () => void }) {
    const f = useForm({ nombre: '', tipo: tipos[0]?.valor ?? 'banco' });
    return (
        <Modal abierto titulo="Nueva entidad" onClose={onClose}>
            <div className="space-y-3">
                <Campo label="Nombre" error={f.errors.nombre}>
                    <input value={f.data.nombre} onChange={(e) => f.setData('nombre', e.target.value)} className={inputClase} maxLength={80} />
                </Campo>
                <Campo label="Tipo" error={f.errors.tipo}>
                    <select value={f.data.tipo} onChange={(e) => f.setData('tipo', e.target.value)} className={inputClase}>
                        <Opciones opciones={tipos} />
                    </select>
                </Campo>
                <Pie enviando={f.processing} onClose={onClose} texto="Guardar" onEnviar={() => f.post(route('panel.finanzas.entidades.store'), { preserveScroll: true, onSuccess: onClose })} />
            </div>
        </Modal>
    );
}

export function ModalEditarEntidad({
    entidad,
    tipos,
    onClose,
}: {
    entidad: Entidad;
    tipos: Op[];
    onClose: () => void;
}) {
    const f = useForm({
        nombre: entidad.nombre,
        tipo: entidad.tipo,
        activa: entidad.activa,
    });
    return (
        <Modal
            abierto
            titulo={`Editar entidad · ${entidad.nombre}`}
            onClose={onClose}
        >
            <div className="space-y-3">
                <Campo label="Nombre" error={f.errors.nombre}>
                    <input
                        value={f.data.nombre}
                        onChange={(e) => f.setData('nombre', e.target.value)}
                        className={inputClase}
                        maxLength={80}
                    />
                </Campo>
                <Campo label="Tipo" error={f.errors.tipo}>
                    <select
                        value={f.data.tipo}
                        onChange={(e) => f.setData('tipo', e.target.value)}
                        className={inputClase}
                    >
                        <Opciones opciones={tipos} />
                    </select>
                </Campo>
                <label className="flex items-center gap-2 text-sm text-gray-700">
                    <input
                        type="checkbox"
                        checked={f.data.activa}
                        onChange={(e) => f.setData('activa', e.target.checked)}
                    />
                    Activa (se ofrece al crear o editar cuentas)
                </label>
                <Pie
                    enviando={f.processing}
                    onClose={onClose}
                    texto="Guardar"
                    onEnviar={() =>
                        f.put(
                            route(
                                'panel.finanzas.entidades.update',
                                entidad.id,
                            ),
                            { preserveScroll: true, onSuccess: onClose },
                        )
                    }
                />
            </div>
        </Modal>
    );
}
