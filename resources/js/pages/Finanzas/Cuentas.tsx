/**
 * Cuentas y tesorería (/panel/finanzas/cuentas) — plan maestro económico, etapa 1.
 *
 * Entidades y cuentas financieras (caja, bancos, billeteras, procesadores) totalmente configurables,
 * cuenta por defecto de cada medio de pago, transferencias entre cuentas, acreditaciones con
 * comisión y retenciones, aportes y retiros de socios y cierres de caja. No hay nada precargado:
 * las cuentas, los saldos, los porcentajes y las cuentas contables se eligen a mano.
 */
import { router, useForm } from '@inertiajs/react';
import { ArrowRightLeft, Landmark, Plus } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { route } from 'ziggy-js';
import { AvisoExito, botonPrimario, botonSecundario, Campo, inputClase, Modal } from '@/components/clientes/ui';
import { AvisoDemo, ModalMotivo, Opciones, PestanasFinanzas } from '@/components/finanzas/Comun';
import AdminLayout from '@/layouts/AdminLayout';
import { soloImporte } from '@/lib/importe';
import { usePuede } from '@/lib/permisos';
import { moneda } from '@/types/clientes';

type Op = { valor: string; texto: string };
type Entidad = { id: number; nombre: string; tipo: string; activa: boolean };
type Cuenta = {
    id: number;
    nombre: string;
    tipo: string;
    tipo_texto: string;
    medio: string;
    medio_texto: string;
    entidad_id: number | null;
    entidad: string | null;
    identificador: string | null;
    orden: number;
    activa: boolean;
    saldo: string;
    cuenta_contable: string | null;
};
type Socio = { id: number; nombre: string; activo: boolean };
type Medio = { clave: string; texto: string; cuenta_id: number | null };
type Acreditacion = {
    id: number;
    fecha: string;
    origen: string;
    destino: string;
    bruto: string;
    comision: string;
    retenciones: string;
    neto: string;
    anulable: boolean;
    caja_id: number | null;
};
type MovSocio = { id: number; fecha: string; tipo: string; socio: string; importe: string; contrapartida: string; cuenta: string; anulable: boolean };
type Cierre = { id: number; fecha: string; cuenta: string; sistema: string; contado: string; diferencia: string; observaciones: string | null };
type Props = {
    disponible: boolean;
    entidades: Entidad[];
    entidad_tipos: Op[];
    cuentas: Cuenta[];
    cuenta_tipos: Op[];
    medios: Medio[];
    socios: Socio[];
    contrapartidas: Op[];
    cuentas_cargo: Op[];
    recientes: { acreditaciones: Acreditacion[]; socios: MovSocio[]; cierres: Cierre[] };
    ahora: string;
    demo: boolean;
};

type Modo = 'entidad' | 'cuenta' | 'transferir' | 'acreditar' | 'socio' | 'movsocio' | null;

export default function Cuentas(p: Props) {
    const puede = usePuede();
    const [modo, setModo] = useState<Modo>(null);
    const [cierre, setCierre] = useState<Cuenta | null>(null);
    const [anular, setAnular] = useState<{ id: number; texto: string } | null>(null);
    const activas = p.cuentas.filter((c) => c.activa);
    const opcionesCuentas = activas.map((c) => ({ valor: String(c.id), texto: `${c.nombre} (${c.medio_texto})` }));
    const cerrar = () => setModo(null);

    if (!p.disponible) {
        return (
            <AdminLayout title="Cuentas">
                <PestanasFinanzas actual="panel.finanzas.cuentas" />
                <p className="rounded-2xl border border-gray-200 bg-white p-6 text-sm text-gray-600">
                    Esta base todavía no tiene la tesorería preparada. Hay que aplicar la migración de la Etapa 1.
                </p>
            </AdminLayout>
        );
    }

    return (
        <AdminLayout title="Cuentas">
            <PestanasFinanzas actual="panel.finanzas.cuentas" />
            <AvisoDemo demo={p.demo} />
            <AvisoExito />

            <div className="mb-4 flex flex-wrap gap-2">
                {puede('tesoreria.cuentas') && (
                    <>
                        <button type="button" className={botonPrimario} onClick={() => setModo('cuenta')}>
                            <Plus className="size-4" aria-hidden /> Nueva cuenta
                        </button>
                        <button type="button" className={botonSecundario} onClick={() => setModo('entidad')}>
                            <Landmark className="size-4" aria-hidden /> Nueva entidad
                        </button>
                        <button type="button" className={botonSecundario} onClick={() => setModo('socio')}>
                            Nuevo socio
                        </button>
                    </>
                )}
                {puede('finanzas.registrar') && activas.length >= 2 && (
                    <>
                        <button type="button" className={botonSecundario} onClick={() => setModo('transferir')}>
                            <ArrowRightLeft className="size-4" aria-hidden /> Transferir
                        </button>
                        <button type="button" className={botonSecundario} onClick={() => setModo('acreditar')}>
                            Acreditación
                        </button>
                    </>
                )}
                {puede('tesoreria.socios') && p.socios.some((s) => s.activo) && activas.length > 0 && (
                    <button type="button" className={botonSecundario} onClick={() => setModo('movsocio')}>
                        Aporte / retiro de socio
                    </button>
                )}
            </div>

            <section className="mb-4 rounded-2xl border border-gray-200 bg-white">
                <h2 className="border-b border-gray-100 px-4 py-3 text-sm font-semibold text-gray-800">Cuentas financieras</h2>
                {p.cuentas.length === 0 ? (
                    <p className="p-6 text-center text-sm text-gray-500">
                        Todavía no hay cuentas. Se crean a mano (caja, bancos, billeteras, procesadores): el sistema no trae ninguna ni saldos iniciales.
                    </p>
                ) : (
                    <ul className="divide-y divide-gray-100">
                        {p.cuentas.map((c) => (
                            <li key={c.id} className={`flex flex-wrap items-center justify-between gap-2 px-4 py-3 ${c.activa ? '' : 'opacity-60'}`}>
                                <div className="min-w-0">
                                    <p className="text-sm font-medium text-gray-800">{c.nombre}</p>
                                    <p className="text-xs text-gray-500">
                                        {c.tipo_texto} · {c.medio_texto}
                                        {c.entidad && ` · ${c.entidad}`}
                                        {c.identificador && ` · ${c.identificador}`}
                                        {c.cuenta_contable && ` · cuenta ${c.cuenta_contable}`}
                                        {!c.activa && ' · desactivada'}
                                    </p>
                                </div>
                                <div className="flex items-center gap-3">
                                    <span className="text-sm font-semibold tabular-nums">{moneda(c.saldo)}</span>
                                    {c.activa && puede('finanzas.registrar') && (
                                        <button type="button" className="text-xs font-medium text-brand-600 hover:underline" onClick={() => setCierre(c)}>
                                            Cerrar caja
                                        </button>
                                    )}
                                    {puede('tesoreria.cuentas') && (
                                        <button
                                            type="button"
                                            className="text-xs font-medium text-gray-600 hover:underline"
                                            onClick={() =>
                                                router.put(
                                                    route('panel.finanzas.cuentas.update', c.id),
                                                    { nombre: c.nombre, entidad_id: c.entidad_id, identificador: c.identificador, orden: c.orden, activa: !c.activa },
                                                    { preserveScroll: true },
                                                )
                                            }
                                        >
                                            {c.activa ? 'Desactivar' : 'Activar'}
                                        </button>
                                    )}
                                </div>
                            </li>
                        ))}
                    </ul>
                )}
                <p className="border-t border-gray-100 px-4 py-2 text-xs text-gray-500">
                    El saldo es lo registrado en el libro de caja para cada cuenta. Los movimientos sin cuenta asignada siguen en la cuenta de su medio de pago.
                </p>
            </section>

            {puede('tesoreria.cuentas') && p.cuentas.length > 0 && (
                <section className="mb-4 rounded-2xl border border-gray-200 bg-white">
                    <h2 className="border-b border-gray-100 px-4 py-3 text-sm font-semibold text-gray-800">Cuenta por defecto de cada medio de pago</h2>
                    <ul className="divide-y divide-gray-100">
                        {p.medios.map((m) => (
                            <li key={m.clave} className="flex flex-wrap items-center justify-between gap-2 px-4 py-2">
                                <span className="text-sm text-gray-700">{m.texto}</span>
                                <select
                                    aria-label={`Cuenta por defecto de ${m.texto}`}
                                    className={`${inputClase} max-w-xs`}
                                    value={m.cuenta_id ? String(m.cuenta_id) : ''}
                                    onChange={(e) => router.put(route('panel.finanzas.cuentas.medio'), { medio: m.clave, cuenta_id: e.target.value || null }, { preserveScroll: true })}
                                >
                                    <option value="">Sin asignar</option>
                                    <Opciones opciones={activas.filter((c) => c.medio === m.clave).map((c) => ({ valor: String(c.id), texto: c.nombre }))} />
                                </select>
                            </li>
                        ))}
                    </ul>
                </section>
            )}

            <div className="mb-4 grid gap-4 lg:grid-cols-2">
                <section className="rounded-2xl border border-gray-200 bg-white">
                    <h2 className="border-b border-gray-100 px-4 py-3 text-sm font-semibold text-gray-800">Entidades</h2>
                    {p.entidades.length === 0 ? (
                        <p className="p-4 text-sm text-gray-500">Sin entidades. Agregá los bancos y billeteras con los que trabajás.</p>
                    ) : (
                        <ul className="divide-y divide-gray-100">
                            {p.entidades.map((e) => (
                                <li key={e.id} className={`px-4 py-2 text-sm ${e.activa ? 'text-gray-800' : 'text-gray-400'}`}>
                                    {e.nombre} <span className="text-xs text-gray-500">· {p.entidad_tipos.find((t) => t.valor === e.tipo)?.texto ?? e.tipo}</span>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
                <section className="rounded-2xl border border-gray-200 bg-white">
                    <h2 className="border-b border-gray-100 px-4 py-3 text-sm font-semibold text-gray-800">Socios</h2>
                    {p.socios.length === 0 ? (
                        <p className="p-4 text-sm text-gray-500">Sin socios cargados.</p>
                    ) : (
                        <ul className="divide-y divide-gray-100">
                            {p.socios.map((s) => (
                                <li key={s.id} className={`px-4 py-2 text-sm ${s.activo ? 'text-gray-800' : 'text-gray-400'}`}>
                                    {s.nombre}
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            </div>

            <section className="mb-4 rounded-2xl border border-gray-200 bg-white">
                <h2 className="border-b border-gray-100 px-4 py-3 text-sm font-semibold text-gray-800">Últimos movimientos de tesorería</h2>
                <ul className="divide-y divide-gray-100 text-sm">
                    {p.recientes.acreditaciones.map((a) => (
                        <li key={`a${a.id}`} className="flex flex-wrap items-center justify-between gap-2 px-4 py-2">
                            <span>
                                Acreditación · {a.fecha} · {a.origen} → {a.destino}
                                <span className="block text-xs text-gray-500">
                                    Bruto {moneda(a.bruto)} · comisión {moneda(a.comision)} · retenciones {moneda(a.retenciones)} · neto {moneda(a.neto)}
                                </span>
                            </span>
                            {a.anulable && a.caja_id && puede('finanzas.anular') && (
                                <button
                                    type="button"
                                    className="text-xs font-medium text-red-700 hover:underline"
                                    onClick={() => setAnular({ id: a.caja_id as number, texto: `Acreditación de ${a.origen} a ${a.destino}` })}
                                >
                                    Anular
                                </button>
                            )}
                        </li>
                    ))}
                    {p.recientes.socios.map((m) => (
                        <li key={`s${m.id}`} className="flex flex-wrap items-center justify-between gap-2 px-4 py-2">
                            <span>
                                {m.tipo === 'aporte' ? 'Aporte' : 'Retiro'} de {m.socio} · {m.fecha} · {m.cuenta} · {moneda(m.importe)}
                                <span className="block text-xs text-gray-500">Contrapartida: {m.contrapartida}</span>
                            </span>
                            {m.anulable && puede('finanzas.anular') && (
                                <button
                                    type="button"
                                    className="text-xs font-medium text-red-700 hover:underline"
                                    onClick={() => setAnular({ id: m.id, texto: `${m.tipo === 'aporte' ? 'Aporte' : 'Retiro'} de ${m.socio}` })}
                                >
                                    Anular
                                </button>
                            )}
                        </li>
                    ))}
                    {p.recientes.cierres.map((c) => (
                        <li key={`c${c.id}`} className="px-4 py-2">
                            Cierre de caja · {c.fecha} · {c.cuenta}: sistema {moneda(c.sistema)}, contado {moneda(c.contado)}, diferencia {moneda(c.diferencia)}
                            {c.observaciones && <span className="block text-xs text-gray-500">{c.observaciones}</span>}
                        </li>
                    ))}
                    {p.recientes.acreditaciones.length + p.recientes.socios.length + p.recientes.cierres.length === 0 && (
                        <li className="p-4 text-gray-500">Todavía no hay acreditaciones, aportes, retiros ni cierres.</li>
                    )}
                </ul>
            </section>

            {modo === 'entidad' && <ModalEntidad tipos={p.entidad_tipos} onClose={cerrar} />}
            {modo === 'cuenta' && <ModalCuenta tipos={p.cuenta_tipos} entidades={p.entidades.filter((e) => e.activa)} onClose={cerrar} />}
            {modo === 'socio' && <ModalSocio onClose={cerrar} />}
            {modo === 'transferir' && <ModalTransferir cuentas={opcionesCuentas} onClose={cerrar} />}
            {modo === 'acreditar' && <ModalAcreditar cuentas={opcionesCuentas} cargos={p.cuentas_cargo} onClose={cerrar} />}
            {modo === 'movsocio' && (
                <ModalSocioMovimiento
                    socios={p.socios.filter((s) => s.activo).map((s) => ({ valor: String(s.id), texto: s.nombre }))}
                    cuentas={opcionesCuentas}
                    contrapartidas={p.contrapartidas}
                    onClose={cerrar}
                />
            )}
            {cierre && <ModalCierre cuenta={cierre} onClose={() => setCierre(null)} />}
            {anular && (
                <ModalMotivo
                    abierto
                    titulo="Anular movimiento"
                    url={route('panel.finanzas.caja.anular', anular.id)}
                    boton="Anular"
                    onClose={() => setAnular(null)}
                    texto={<p>{anular.texto}. Se revierte con un movimiento inverso; el original queda registrado.</p>}
                />
            )}
        </AdminLayout>
    );
}

function Importe({ valor, onChange, error, label }: { valor: string; onChange: (v: string) => void; error?: string; label: string }) {
    return (
        <Campo label={label} error={error}>
            <input inputMode="decimal" value={valor} onChange={(e) => onChange(soloImporte(e.target.value))} className={inputClase} placeholder="0,00" />
        </Campo>
    );
}

function Pie({ enviando, onClose, texto, onEnviar }: { enviando: boolean; onClose: () => void; texto: ReactNode; onEnviar: () => void }) {
    return (
        <div className="flex justify-end gap-2 pt-2">
            <button type="button" className={botonSecundario} onClick={onClose}>
                Cancelar
            </button>
            <button type="button" className={botonPrimario} disabled={enviando} onClick={onEnviar}>
                {texto}
            </button>
        </div>
    );
}

function ModalEntidad({ tipos, onClose }: { tipos: Op[]; onClose: () => void }) {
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

function ModalCuenta({ tipos, entidades, onClose }: { tipos: Op[]; entidades: Entidad[]; onClose: () => void }) {
    const f = useForm({ nombre: '', tipo: tipos[0]?.valor ?? 'efectivo', entidad_id: '', identificador: '' });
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
                <Campo label="CBU / alias / identificador (opcional)" error={f.errors.identificador}>
                    <input value={f.data.identificador} onChange={(e) => f.setData('identificador', e.target.value)} className={inputClase} maxLength={80} />
                </Campo>
                <p className="text-xs text-gray-500">
                    Se crea con su cuenta contable en «Caja y bancos». No lleva saldo inicial: el saldo de arranque se carga aparte, con el inicio de la contabilidad.
                </p>
                <Pie enviando={f.processing} onClose={onClose} texto="Crear cuenta" onEnviar={() => f.post(route('panel.finanzas.cuentas.store'), { preserveScroll: true, onSuccess: onClose })} />
            </div>
        </Modal>
    );
}

function ModalSocio({ onClose }: { onClose: () => void }) {
    const f = useForm({ nombre: '' });
    return (
        <Modal abierto titulo="Nuevo socio" onClose={onClose}>
            <div className="space-y-3">
                <Campo label="Nombre" error={f.errors.nombre}>
                    <input value={f.data.nombre} onChange={(e) => f.setData('nombre', e.target.value)} className={inputClase} maxLength={80} />
                </Campo>
                <Pie enviando={f.processing} onClose={onClose} texto="Guardar" onEnviar={() => f.post(route('panel.finanzas.socios.store'), { preserveScroll: true, onSuccess: onClose })} />
            </div>
        </Modal>
    );
}

function ModalTransferir({ cuentas, onClose }: { cuentas: Op[]; onClose: () => void }) {
    const f = useForm({ cuenta_origen_id: cuentas[0]?.valor ?? '', cuenta_destino_id: cuentas[1]?.valor ?? '', importe: '', observaciones: '' });
    return (
        <Modal abierto titulo="Transferir entre cuentas" onClose={onClose}>
            <div className="space-y-3">
                <div className="grid gap-3 sm:grid-cols-2">
                    <Campo label="Desde" error={f.errors.cuenta_origen_id}>
                        <select value={f.data.cuenta_origen_id} onChange={(e) => f.setData('cuenta_origen_id', e.target.value)} className={inputClase}>
                            <Opciones opciones={cuentas} />
                        </select>
                    </Campo>
                    <Campo label="Hacia" error={f.errors.cuenta_destino_id}>
                        <select value={f.data.cuenta_destino_id} onChange={(e) => f.setData('cuenta_destino_id', e.target.value)} className={inputClase}>
                            <Opciones opciones={cuentas} />
                        </select>
                    </Campo>
                </div>
                <Importe label="Importe" valor={f.data.importe} onChange={(v) => f.setData('importe', v)} error={f.errors.importe} />
                <Campo label="Observaciones (opcional)" error={f.errors.observaciones}>
                    <input value={f.data.observaciones} onChange={(e) => f.setData('observaciones', e.target.value)} className={inputClase} maxLength={500} />
                </Campo>
                <Pie enviando={f.processing} onClose={onClose} texto="Transferir" onEnviar={() => f.post(route('panel.finanzas.transferencias.store'), { preserveScroll: true, onSuccess: onClose })} />
            </div>
        </Modal>
    );
}

function ModalAcreditar({ cuentas, cargos, onClose }: { cuentas: Op[]; cargos: Op[]; onClose: () => void }) {
    const f = useForm({
        cuenta_origen_id: cuentas[0]?.valor ?? '',
        cuenta_destino_id: cuentas[1]?.valor ?? '',
        bruto: '',
        comision: '',
        retenciones: '',
        cuenta_comision_id: '',
        cuenta_retencion_id: '',
        observaciones: '',
    });
    return (
        <Modal abierto titulo="Acreditación entre cuentas" onClose={onClose}>
            <div className="space-y-3">
                <p className="text-xs text-gray-500">
                    Por ejemplo, lo cobrado con tarjeta que el procesador acredita en el banco. Se carga el importe bruto; la comisión y las retenciones se cargan a mano, con la cuenta contable que
                    indique el contador.
                </p>
                <div className="grid gap-3 sm:grid-cols-2">
                    <Campo label="Sale de" error={f.errors.cuenta_origen_id}>
                        <select value={f.data.cuenta_origen_id} onChange={(e) => f.setData('cuenta_origen_id', e.target.value)} className={inputClase}>
                            <Opciones opciones={cuentas} />
                        </select>
                    </Campo>
                    <Campo label="Se acredita en" error={f.errors.cuenta_destino_id}>
                        <select value={f.data.cuenta_destino_id} onChange={(e) => f.setData('cuenta_destino_id', e.target.value)} className={inputClase}>
                            <Opciones opciones={cuentas} />
                        </select>
                    </Campo>
                </div>
                <Importe label="Importe bruto" valor={f.data.bruto} onChange={(v) => f.setData('bruto', v)} error={f.errors.bruto} />
                <div className="grid gap-3 sm:grid-cols-2">
                    <Importe label="Comisión" valor={f.data.comision} onChange={(v) => f.setData('comision', v)} error={f.errors.comision} />
                    <Campo label="Cuenta de la comisión" error={f.errors.cuenta_comision_id}>
                        <select value={f.data.cuenta_comision_id} onChange={(e) => f.setData('cuenta_comision_id', e.target.value)} className={inputClase}>
                            <Opciones opciones={cargos} vacia="Elegir" />
                        </select>
                    </Campo>
                    <Importe label="Retenciones" valor={f.data.retenciones} onChange={(v) => f.setData('retenciones', v)} error={f.errors.retenciones} />
                    <Campo label="Cuenta de las retenciones" error={f.errors.cuenta_retencion_id}>
                        <select value={f.data.cuenta_retencion_id} onChange={(e) => f.setData('cuenta_retencion_id', e.target.value)} className={inputClase}>
                            <Opciones opciones={cargos} vacia="Elegir" />
                        </select>
                    </Campo>
                </div>
                <Campo label="Observaciones (opcional)" error={f.errors.observaciones}>
                    <input value={f.data.observaciones} onChange={(e) => f.setData('observaciones', e.target.value)} className={inputClase} maxLength={500} />
                </Campo>
                <Pie enviando={f.processing} onClose={onClose} texto="Registrar" onEnviar={() => f.post(route('panel.finanzas.acreditaciones.store'), { preserveScroll: true, onSuccess: onClose })} />
            </div>
        </Modal>
    );
}

function ModalSocioMovimiento({ socios, cuentas, contrapartidas, onClose }: { socios: Op[]; cuentas: Op[]; contrapartidas: Op[]; onClose: () => void }) {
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

function ModalCierre({ cuenta, onClose }: { cuenta: Cuenta; onClose: () => void }) {
    const f = useForm({ saldo_contado: '', observaciones: '', ajustar: false });
    return (
        <Modal abierto titulo={`Cerrar caja: ${cuenta.nombre}`} onClose={onClose}>
            <div className="space-y-3">
                <p className="text-sm text-gray-600">El sistema registra {moneda(cuenta.saldo)}. Contá lo que hay realmente y cargalo.</p>
                <Importe label="Saldo contado" valor={f.data.saldo_contado} onChange={(v) => f.setData('saldo_contado', v)} error={f.errors.saldo_contado} />
                <Campo label="Motivo de la diferencia (obligatorio si hay)" error={f.errors.observaciones}>
                    <input value={f.data.observaciones} onChange={(e) => f.setData('observaciones', e.target.value)} className={inputClase} maxLength={500} />
                </Campo>
                <label className="flex items-center gap-2 text-sm text-gray-700">
                    <input type="checkbox" checked={f.data.ajustar} onChange={(e) => f.setData('ajustar', e.target.checked)} />
                    Registrar un ajuste de caja por la diferencia
                </label>
                <Pie enviando={f.processing} onClose={onClose} texto="Registrar cierre" onEnviar={() => f.post(route('panel.finanzas.cuentas.cierre', cuenta.id), { preserveScroll: true, onSuccess: onClose })} />
            </div>
        </Modal>
    );
}
