/** Finanzas › Cuentas: socios y sus aportes y retiros. */
import { useForm } from '@inertiajs/react';
import { route } from 'ziggy-js';
import { botonPrimario, botonSecundario, Campo, inputClase, Modal } from '@/components/clientes/ui';
import { Opciones } from '@/components/finanzas/Comun';
import { Importe, Pie } from '@/components/finanzas/cuentas/campos';
import type { Cuenta, DeudaSocio, Op, Socio } from '@/components/finanzas/cuentas/tipos';
import { moneda } from '@/types/clientes';

/** MODO AVATAR: elimina un socio; sus aportes y retiros pasan al socio elegido (el servidor vuelve a controlar todo). */
export function ModalEliminarSocio({
    socio,
    socios,
    onClose,
}: {
    socio: Socio;
    socios: Socio[];
    onClose: () => void;
}) {
    const conMovimientos = (socio.movimientos ?? 0) > 0;
    const form = useForm({
        motivo: '',
        confirmacion: '',
        destino_id: conMovimientos && socios[0] ? String(socios[0].id) : '',
    });
    const listo =
        form.data.motivo.trim().length >= 5 &&
        form.data.confirmacion.trim() === socio.nombre &&
        (!conMovimientos || form.data.destino_id !== '');
    const errores = form.errors as Record<string, string | undefined>;
    return (
        <Modal abierto titulo="Eliminar socio (MODO AVATAR)" onClose={onClose}>
            <div className="space-y-3 text-sm text-gray-700">
                <p className="text-xs text-gray-600">
                    {conMovimientos
                        ? `«${socio.nombre}» tiene ${socio.movimientos} aportes o retiros: pasan al socio que elijas (los importes, la caja y los asientos no cambian). Después se borra. No se puede deshacer.`
                        : `«${socio.nombre}» no tiene aportes ni retiros: se borra. No se puede deshacer.`}
                </p>
                {errores.socio && (
                    <p role="alert" className="text-sm text-red-700">
                        {errores.socio}
                    </p>
                )}
                <Campo label="Motivo" error={errores.motivo}>
                    <input
                        value={form.data.motivo}
                        onChange={(e) => form.setData('motivo', e.target.value)}
                        className={inputClase}
                        maxLength={450}
                    />
                </Campo>
                {conMovimientos && (
                    <Campo
                        label="Pasar sus aportes y retiros a"
                        error={errores.destino_id}
                    >
                        {socios.length === 0 ? (
                            <p className="text-sm text-red-700">
                                No hay otro socio: agregá uno antes de eliminar
                                a «{socio.nombre}».
                            </p>
                        ) : (
                            <select
                                value={form.data.destino_id}
                                onChange={(e) =>
                                    form.setData('destino_id', e.target.value)
                                }
                                className={inputClase}
                            >
                                <Opciones
                                    opciones={socios.map((x) => ({
                                        valor: String(x.id),
                                        texto:
                                            x.nombre +
                                            (x.activo ? '' : ' (desactivado)'),
                                    }))}
                                />
                            </select>
                        )}
                    </Campo>
                )}
                <Campo
                    label={`Escribí ${socio.nombre} para confirmar`}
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
                        onClick={() =>
                            form.delete(
                                route('panel.avatar.socios.eliminar', socio.id),
                                { preserveScroll: true, onSuccess: onClose },
                            )
                        }
                        disabled={form.processing || !listo}
                        className={botonPrimario}
                    >
                        {form.processing ? 'Procesando…' : 'Eliminar socio'}
                    </button>
                </div>
            </div>
        </Modal>
    );
}

/** Retiro propio (Programador o Socio) desde «Cuenta desconocida»: queda como retiro de socio a nombre de quien lo registra. */
export function ModalRetiroDesconocida({
    cuenta,
    ahora,
    onClose,
}: {
    cuenta: Cuenta;
    ahora: string;
    onClose: () => void;
}) {
    const f = useForm({ importe: '', observaciones: '', fecha: ahora, cuenta_financiera_id: cuenta.id });
    return (
        <Modal
            abierto
            titulo={`Registrar retiro de ${cuenta.nombre}`}
            onClose={onClose}
        >
            <div className="space-y-3">
                <p className="text-sm text-gray-600">
                    Saldo:{' '}
                    <span className="font-semibold">
                        {moneda(cuenta.saldo)}
                    </span>
                    . El retiro queda a tu nombre como retiro de socio, con su
                    asiento en «Retiros de socios».
                </p>
                <Importe
                    label="Importe retirado"
                    valor={f.data.importe}
                    onChange={(v) => f.setData('importe', v)}
                    error={f.errors.importe}
                />
                <Campo label="Fecha" error={f.errors.fecha}>
                    <input
                        type="datetime-local"
                        value={f.data.fecha}
                        onChange={(e) => f.setData('fecha', e.target.value)}
                        className={inputClase}
                    />
                </Campo>
                <Campo label="Motivo" error={f.errors.observaciones}>
                    <input
                        value={f.data.observaciones}
                        onChange={(e) =>
                            f.setData('observaciones', e.target.value)
                        }
                        className={inputClase}
                        maxLength={500}
                    />
                </Campo>
                <Pie
                    enviando={f.processing}
                    onClose={onClose}
                    texto="Registrar retiro"
                    onEnviar={() =>
                        f.post(
                            route('panel.finanzas.cuenta_desconocida.retiro'),
                            { preserveScroll: true, onSuccess: onClose },
                        )
                    }
                />
            </div>
        </Modal>
    );
}

/** Devuelve a un socio, desde una cuenta en pesos, todo o parte de lo que puso de su bolsillo. */
export function ModalDevolverSocio({ deuda, cuentas, onClose }: { deuda: DeudaSocio; cuentas: Op[]; onClose: () => void }) {
    const f = useForm({ socio_id: deuda.id, cuenta_financiera_id: '', importe: deuda.importe.replace('.', ',').replace(/,00$/, ''), observaciones: '' });
    return (
        <Modal abierto titulo={`Devolver a ${deuda.nombre}`} onClose={onClose}>
            <div className="space-y-3">
                <p className="text-sm text-gray-600">
                    Se le deben <strong>{moneda(deuda.importe)}</strong>.
                </p>
                <Campo label="Sale de" error={f.errors.cuenta_financiera_id}>
                    <select value={f.data.cuenta_financiera_id} onChange={(e) => f.setData('cuenta_financiera_id', e.target.value)} className={inputClase}>
                        <Opciones opciones={cuentas} vacia="Elegí una cuenta" />
                    </select>
                </Campo>
                <Importe label="Importe" valor={f.data.importe} onChange={(v) => f.setData('importe', v)} error={f.errors.importe} />
                <Campo label="Nota (opcional)" error={f.errors.observaciones}>
                    <input value={f.data.observaciones} onChange={(e) => f.setData('observaciones', e.target.value)} className={inputClase} maxLength={500} />
                </Campo>
                <Pie
                    enviando={f.processing || f.data.cuenta_financiera_id === ''}
                    onClose={onClose}
                    texto="Devolver"
                    onEnviar={() => f.post(route('panel.finanzas.socios.devolver'), { preserveScroll: true, onSuccess: onClose })}
                />
            </div>
        </Modal>
    );
}

export function ModalEditarSocio({
    socio,
    onClose,
}: {
    socio: { id: number; nombre: string; activo: boolean };
    onClose: () => void;
}) {
    const f = useForm({ nombre: socio.nombre, activo: socio.activo });
    return (
        <Modal
            abierto
            titulo={`Editar socio · ${socio.nombre}`}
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
                <label className="flex items-center gap-2 text-sm text-gray-700">
                    <input
                        type="checkbox"
                        checked={f.data.activo}
                        onChange={(e) => f.setData('activo', e.target.checked)}
                    />
                    Activo (se ofrece para aportes y retiros)
                </label>
                <Pie
                    enviando={f.processing}
                    onClose={onClose}
                    texto="Guardar"
                    onEnviar={() =>
                        f.put(route('panel.finanzas.socios.update', socio.id), {
                            preserveScroll: true,
                            onSuccess: onClose,
                        })
                    }
                />
            </div>
        </Modal>
    );
}

export function ModalSocio({
    usuarios,
    onClose,
}: {
    usuarios: string[];
    onClose: () => void;
}) {
    const f = useForm({ nombre: usuarios[0] ?? '' });
    return (
        <Modal abierto titulo="Nuevo socio" onClose={onClose}>
            <div className="space-y-3">
                {usuarios.length === 0 ? (
                    <p className="text-sm text-gray-600">
                        Todos los usuarios activos del sistema ya figuran como
                        socios.
                    </p>
                ) : (
                    <Campo label="Usuario" error={f.errors.nombre}>
                        <select
                            value={f.data.nombre}
                            onChange={(e) =>
                                f.setData('nombre', e.target.value)
                            }
                            className={inputClase}
                        >
                            <Opciones
                                opciones={usuarios.map((n) => ({
                                    valor: n,
                                    texto: n,
                                }))}
                            />
                        </select>
                    </Campo>
                )}
                <Pie enviando={f.processing} onClose={onClose} texto="Guardar" onEnviar={() => f.post(route('panel.finanzas.socios.store'), { preserveScroll: true, onSuccess: onClose })} />
            </div>
        </Modal>
    );
}

export function ModalSocioMovimiento({ socios, cuentas, contrapartidas, onClose }: { socios: Op[]; cuentas: Op[]; contrapartidas: Op[]; onClose: () => void }) {
    const f = useForm({ tipo: 'aporte', socio_id: socios[0]?.valor ?? '', cuenta_financiera_id: cuentas[0]?.valor ?? '', cuenta_contrapartida_id: '', importe: '', observaciones: '' });
    return (
        <Modal abierto titulo="Aporte o retiro de socio" onClose={onClose}>
            <div className="space-y-3">
                <div className="grid gap-3 sm:grid-cols-2">
                    <Campo label="Tipo" error={f.errors.tipo}>
                        <select value={f.data.tipo} onChange={(e) => f.setData('tipo', e.target.value)} className={inputClase}>
                            <option value="aporte">Aporte (entra dinero)</option>
                            <option value="retiro">Retiro (sale dinero)</option>
                        </select>
                    </Campo>
                    <Campo label="Socio" error={f.errors.socio_id}>
                        <select value={f.data.socio_id} onChange={(e) => f.setData('socio_id', e.target.value)} className={inputClase}>
                            <Opciones opciones={socios} />
                        </select>
                    </Campo>
                    <Campo label="Cuenta del dinero" error={f.errors.cuenta_financiera_id}>
                        <select value={f.data.cuenta_financiera_id} onChange={(e) => f.setData('cuenta_financiera_id', e.target.value)} className={inputClase}>
                            <Opciones opciones={cuentas} />
                        </select>
                    </Campo>
                    <Importe label="Importe" valor={f.data.importe} onChange={(v) => f.setData('importe', v)} error={f.errors.importe} />
                </div>
                <Campo label="Cuenta contable de contrapartida (la define el contador)" error={f.errors.cuenta_contrapartida_id}>
                    <select value={f.data.cuenta_contrapartida_id} onChange={(e) => f.setData('cuenta_contrapartida_id', e.target.value)} className={inputClase}>
                        <Opciones opciones={contrapartidas} vacia="Elegir" />
                    </select>
                </Campo>
                <Campo label={f.data.tipo === 'retiro' ? 'Motivo (obligatorio)' : 'Observaciones (opcional)'} error={f.errors.observaciones}>
                    <input value={f.data.observaciones} onChange={(e) => f.setData('observaciones', e.target.value)} className={inputClase} maxLength={500} />
                </Campo>
                <Pie enviando={f.processing} onClose={onClose} texto="Registrar" onEnviar={() => f.post(route('panel.finanzas.socios.movimiento'), { preserveScroll: true, onSuccess: onClose })} />
            </div>
        </Modal>
    );
}
