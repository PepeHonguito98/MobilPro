/** Finanzas › Cuentas: acciones del MODO AVATAR sobre una cuenta (eliminar, cambiar de tipo y desactivar con saldo). */
import { useForm } from '@inertiajs/react';
import { route } from 'ziggy-js';
import { botonPrimario, botonSecundario, Campo, inputClase, Modal } from '@/components/clientes/ui';
import type { Cuenta, Op } from '@/components/finanzas/cuentas/tipos';
import { moneda } from '@/types/clientes';

export type AccionCuenta = 'eliminar' | 'tipo' | 'desactivar';

/** MODO AVATAR: acciones extraordinarias sobre una cuenta (el servidor vuelve a controlar cada una). */
export function AccionesAvatarCuenta({
    cuenta,
    onAccion,
}: {
    cuenta: Cuenta;
    onAccion: (a: AccionCuenta) => void;
}) {
    const conSaldo = Number(cuenta.saldo) !== 0;
    return (
        <span className="flex items-center gap-3 rounded-lg border border-fuchsia-200 bg-fuchsia-50 px-2 py-1">
            {cuenta.activa && conSaldo && (
                <button
                    type="button"
                    onClick={() => onAccion('desactivar')}
                    className="text-xs font-medium text-fuchsia-700 hover:underline"
                >
                    Desactivar con saldo
                </button>
            )}
            <button
                type="button"
                onClick={() => onAccion('tipo')}
                className="text-xs font-medium text-fuchsia-700 hover:underline"
            >
                {cuenta.en_uso ? 'Tipo' : 'Tipo y medio'}
            </button>
            <button
                type="button"
                onClick={() => onAccion('eliminar')}
                className="text-xs font-medium text-red-700 hover:underline"
            >
                Eliminar
            </button>
        </span>
    );
}

export function ModalAvatarCuenta({
    cuenta,
    accion,
    tipos,
    medios,
    cuentas,
    onClose,
}: {
    cuenta: Cuenta;
    accion: AccionCuenta;
    tipos: Op[];
    medios: Op[];
    cuentas: Cuenta[];
    onClose: () => void;
}) {
    // Eliminar una cuenta con uso: lo suyo pasa a otra del mismo medio («» = sin asignar, si no tiene acreditaciones, extractos ni cierres).
    const destinos = cuentas.filter(
        (c) => c.id !== cuenta.id && c.medio === cuenta.medio,
    );
    const form = useForm({
        motivo: '',
        confirmacion: '',
        tipo: cuenta.tipo,
        medio: cuenta.medio,
        destino_id: destinos[0] ? String(destinos[0].id) : '',
    });
    const motivoOk = form.data.motivo.trim().length >= 5;
    const listo =
        motivoOk &&
        (accion !== 'eliminar' ||
            form.data.confirmacion.trim() === cuenta.nombre) &&
        (accion !== 'tipo' ||
            form.data.tipo !== cuenta.tipo ||
            form.data.medio !== cuenta.medio);
    const opcionesEnvio = { preserveScroll: true, onSuccess: onClose };
    const enviar = () => {
        if (accion === 'eliminar')
            form.delete(
                route('panel.avatar.cuentas.eliminar', cuenta.id),
                opcionesEnvio,
            );
        else if (accion === 'tipo')
            form.put(
                route('panel.avatar.cuentas.tipo', cuenta.id),
                opcionesEnvio,
            );
        else
            form.post(
                route('panel.avatar.cuentas.desactivar', cuenta.id),
                opcionesEnvio,
            );
    };
    const titulo = {
        eliminar: 'Eliminar cuenta',
        tipo: 'Cambiar tipo y medio',
        desactivar: 'Desactivar con saldo',
    }[accion];
    const errores = form.errors as Record<string, string | undefined>;
    return (
        <Modal abierto titulo={`${titulo} (MODO AVATAR)`} onClose={onClose}>
            <div className="space-y-3 text-sm text-gray-700">
                <p>
                    «{cuenta.nombre}» · {cuenta.tipo_texto} ·{' '}
                    {cuenta.medio_texto} · saldo {moneda(cuenta.saldo)}.
                </p>
                <p className="text-xs text-gray-600">
                    {accion === 'eliminar' &&
                        (cuenta.en_uso
                            ? `La cuenta tiene uso (${cuenta.en_uso.replace(/\.$/, '')}). Todo lo suyo (movimientos de caja, asientos, acreditaciones, extractos y cierres) pasa a la cuenta que elijas; los importes no cambian. Después se borra junto con su cuenta contable. No se puede deshacer.`
                            : 'La cuenta nunca se usó: se borra junto con su cuenta contable y deja de ser la cuenta por defecto de su medio. No se puede deshacer.')}
                    {accion === 'tipo' &&
                        (cuenta.en_uso
                            ? 'La cuenta tiene uso: se puede cambiar el tipo, no el medio (sus movimientos quedaron con ese medio).'
                            : 'La cuenta nunca se usó. Si cambia el medio, deja de ser la cuenta por defecto del medio anterior.')}
                    {accion === 'desactivar' &&
                        'La cuenta deja de ofrecerse para cobrar y pagar. Su saldo no se mueve: sigue en los balances hasta que lo transfieras o ajustes.'}
                </p>
                {Object.entries(errores)
                    .filter(
                        ([campo]) =>
                            ![
                                'motivo',
                                'confirmacion',
                                'tipo',
                                'medio',
                                'destino_id',
                            ].includes(campo),
                    )
                    .map(([campo, mensaje]) => (
                        <p
                            key={campo}
                            role="alert"
                            className="text-sm text-red-700"
                        >
                            {mensaje}
                        </p>
                    ))}
                {accion === 'tipo' && (
                    <div className="grid grid-cols-2 gap-2">
                        <Campo label="Tipo" error={errores.tipo}>
                            <select
                                value={form.data.tipo}
                                onChange={(e) =>
                                    form.setData('tipo', e.target.value)
                                }
                                className={inputClase}
                            >
                                {tipos.map((t) => (
                                    <option key={t.valor} value={t.valor}>
                                        {t.texto}
                                    </option>
                                ))}
                            </select>
                        </Campo>
                        <Campo label="Medio" error={errores.medio}>
                            <select
                                value={form.data.medio}
                                onChange={(e) =>
                                    form.setData('medio', e.target.value)
                                }
                                className={inputClase}
                                disabled={Boolean(cuenta.en_uso)}
                            >
                                {medios.map((m) => (
                                    <option key={m.valor} value={m.valor}>
                                        {m.texto}
                                    </option>
                                ))}
                            </select>
                        </Campo>
                    </div>
                )}
                <Campo label="Motivo" error={errores.motivo}>
                    <input
                        value={form.data.motivo}
                        onChange={(e) => form.setData('motivo', e.target.value)}
                        className={inputClase}
                        maxLength={450}
                    />
                </Campo>
                {accion === 'eliminar' && cuenta.en_uso && (
                    <Campo label="Pasar lo suyo a" error={errores.destino_id}>
                        <select
                            value={form.data.destino_id}
                            onChange={(e) =>
                                form.setData('destino_id', e.target.value)
                            }
                            className={inputClase}
                        >
                            {destinos.map((c) => (
                                <option key={c.id} value={String(c.id)}>
                                    {c.nombre}
                                    {c.activa ? '' : ' (desactivada)'}
                                </option>
                            ))}
                            <option value="">
                                Sin asignar (en la cuenta del medio)
                            </option>
                        </select>
                    </Campo>
                )}
                {accion === 'eliminar' && (
                    <Campo
                        label={`Escribí ${cuenta.nombre} para confirmar`}
                        error={errores.confirmacion}
                    >
                        <input
                            value={form.data.confirmacion}
                            onChange={(e) =>
                                form.setData('confirmacion', e.target.value)
                            }
                            className={inputClase}
                        />
                    </Campo>
                )}
                <div className="flex flex-col-reverse gap-2 pt-2 sm:flex-row sm:justify-end">
                    <button
                        type="button"
                        onClick={onClose}
                        className={botonSecundario}
                    >
                        Cancelar
                    </button>
                    <button
                        type="button"
                        onClick={enviar}
                        disabled={form.processing || !listo}
                        className={botonPrimario}
                    >
                        {form.processing ? 'Procesando…' : titulo}
                    </button>
                </div>
            </div>
        </Modal>
    );
}
