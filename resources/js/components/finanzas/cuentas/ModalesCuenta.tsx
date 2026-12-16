/** Finanzas › Cuentas: alta y edición de una cuenta. */
import { useForm } from '@inertiajs/react';
import { route } from 'ziggy-js';
import { Campo, inputClase, Modal } from '@/components/clientes/ui';
import { Opciones } from '@/components/finanzas/Comun';
import { CampoColor, CampoMoneda, CamposAliasCbu, Pie } from '@/components/finanzas/cuentas/campos';
import type { Cuenta, Entidad, Op } from '@/components/finanzas/cuentas/tipos';
import type { DivisaOpcion } from '@/components/finanzas/Divisa';

export function ModalCuenta({
    tipos,
    entidades,
    paleta,
    divisas,
    onClose,
}: {
    tipos: Op[];
    entidades: Entidad[];
    paleta: string[];
    divisas: DivisaOpcion[];
    onClose: () => void;
}) {
    const f = useForm({ nombre: '', tipo: tipos[0]?.valor ?? 'efectivo', entidad_id: '', identificador: '',
        moneda: 'ARS',
        color: '',
        alias: '',
        cbu: '',
        titular: '' });
    return (
        <Modal abierto titulo="Nueva cuenta financiera" onClose={onClose}>
            <div className="space-y-3">
                <Campo label="Nombre" error={f.errors.nombre}>
                    <input value={f.data.nombre} onChange={(e) => f.setData('nombre', e.target.value)} className={inputClase} maxLength={80} />
                </Campo>
                <div className="grid gap-3 sm:grid-cols-2">
                    <Campo label="Tipo" error={f.errors.tipo}>
                        <select value={f.data.tipo} onChange={(e) => f.setData('tipo', e.target.value)} className={inputClase}>
                            <Opciones opciones={tipos} />
                        </select>
                    </Campo>
                    <Campo label="Entidad (opcional)" error={f.errors.entidad_id}>
                        <select value={f.data.entidad_id} onChange={(e) => f.setData('entidad_id', e.target.value)} className={inputClase}>
                            <Opciones opciones={entidades.map((e) => ({ valor: String(e.id), texto: e.nombre }))} vacia="Ninguna" />
                        </select>
                    </Campo>
                </div>
                <CampoMoneda valor={f.data.moneda} divisas={divisas} error={f.errors.moneda} onChange={(v) => f.setData('moneda', v)} />
                <CampoColor valor={f.data.color} paleta={paleta} error={f.errors.color} onChange={(v) => f.setData('color', v)} />
                <CamposAliasCbu f={f} />
                <p className="text-xs text-gray-500">
                    Se crea con su cuenta contable en «Caja y bancos». No lleva saldo inicial: el saldo de arranque se carga aparte, con el inicio de la contabilidad.
                </p>
                <Pie enviando={f.processing} onClose={onClose} texto="Crear cuenta" onEnviar={() => f.post(route('panel.finanzas.cuentas.store'), { preserveScroll: true, onSuccess: onClose })} />
            </div>
        </Modal>
    );
}

/** Edita nombre, entidad y datos de la cuenta (el tipo y el medio no cambian, salvo en MODO AVATAR). */
export function ModalEditarCuenta({
    cuenta,
    entidades, paleta, divisas, onClose }: {
    cuenta: Cuenta;
    entidades: Entidad[]; paleta: string[]; divisas: DivisaOpcion[]; onClose: () => void }) {
    const f = useForm({ nombre: cuenta.nombre,
        moneda: cuenta.moneda ?? 'ARS',
        color: cuenta.color_elegido ?? '',
        entidad_id: cuenta.entidad_id ? String(cuenta.entidad_id) : '',
        identificador: cuenta.identificador ?? '',
        alias: cuenta.alias ?? '',
        cbu: cuenta.cbu ?? '',
        titular: cuenta.titular ?? '',
        orden: cuenta.orden,
        activa: cuenta.activa });
    return (
        <Modal abierto titulo={`Editar · ${cuenta.nombre}`} onClose={onClose}>
            <div className="space-y-3">
                <div className="grid gap-3 sm:grid-cols-2">
                <Campo label="Nombre" error={f.errors.nombre}>
                    <input value={f.data.nombre} onChange={(e) => f.setData('nombre', e.target.value)} className={inputClase} maxLength={80}
                            disabled={cuenta.sistema} />
                </Campo>
                    <Campo
                        label="Entidad (opcional)"
                        error={f.errors.entidad_id}
                    >
                        <select
                            value={f.data.entidad_id}
                            onChange={(e) =>
                                f.setData('entidad_id', e.target.value)
                            }
                            className={inputClase}
                        >
                            <Opciones
                                opciones={entidades.map((e) => ({
                                    valor: String(e.id),
                                    texto: e.nombre,
                                }))}
                                vacia="Ninguna"
                            />
                        </select>
                    </Campo>
                </div>
                {!cuenta.sistema && (
                    <CampoMoneda
                        valor={f.data.moneda}
                        divisas={divisas}
                        fija={cuenta.con_movimientos}
                        error={f.errors.moneda}
                        onChange={(v) => f.setData('moneda', v)}
                    />
                )}
                <CampoColor valor={f.data.color} paleta={paleta} porDefecto={cuenta.color} error={f.errors.color} onChange={(v) => f.setData('color', v)} />
                <CamposAliasCbu f={f} />
                <Campo
                    label="Orden en las listas"
                    ayuda="Las de número menor aparecen primero."
                    error={f.errors.orden}
                >
                    <input
                        type="number"
                        min={0}
                        value={f.data.orden}
                        onChange={(e) =>
                            f.setData('orden', Number(e.target.value) || 0)
                        }
                        className={inputClase}
                    />
                </Campo>
                {(f.errors as Record<string, string | undefined>).activa && (
                    <p className="text-sm text-red-700">
                        {(f.errors as Record<string, string>).activa}
                    </p>
                )}
                <Pie
                    enviando={f.processing}
                    onClose={onClose}
                    texto="Guardar"
                    onEnviar={() =>
                        f.put(
                            route('panel.finanzas.cuentas.update', cuenta.id),
                            { preserveScroll: true, onSuccess: onClose },
                        )
                    }
                />
            </div>
        </Modal>
    );
}
