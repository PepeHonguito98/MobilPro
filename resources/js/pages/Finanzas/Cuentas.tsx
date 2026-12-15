/**
 * Cuentas y tesorería (/panel/finanzas/cuentas) — plan maestro económico, etapa 1.
 *
 * Entidades y cuentas financieras (caja, bancos, billeteras, procesadores) totalmente configurables,
 * cuenta por defecto de cada medio de pago, transferencias entre cuentas, acreditaciones con
 * comisión y retenciones, aportes y retiros de socios y cierres de caja. No hay nada precargado:
 * las cuentas, los saldos, los porcentajes y las cuentas contables se eligen a mano.
 */
import { router, useForm, usePage } from '@inertiajs/react';
import { ArrowRightLeft, Landmark, Plus } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { route } from 'ziggy-js';
import { AvisoExito, botonPrimario, botonSecundario, Campo, inputClase, Modal } from '@/components/clientes/ui';
import { AvisoDemo, ModalMotivo, Opciones, PestanasFinanzas } from '@/components/finanzas/Comun';
import FlujoEfectivo from '@/components/finanzas/FlujoEfectivo';
import type { Flujo } from '@/components/finanzas/FlujoEfectivo';
import SelectorCuentas from '@/components/finanzas/SelectorCuentas';
import type { CuentaSeleccion } from '@/components/finanzas/SelectorCuentas';
import AdminLayout from '@/layouts/AdminLayout';
import { cotizacionPropuesta, enMoneda } from '@/components/finanzas/Divisa';
import type { DivisaOpcion } from '@/components/finanzas/Divisa';
import { normalizarImporte, soloImporte } from '@/lib/importe';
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
    /** En la moneda de la cuenta: pesos o la cantidad en su divisa. */
    saldo: string;
    /** ARS o el código de la divisa en que se lleva la cuenta. */
    moneda?: string;
    /** Cuenta en divisa: pesos de su libro (lo que costó lo que tiene). */
    saldo_pesos_libro?: string | null;
    /** Con movimientos, la moneda no se cambia. */
    con_movimientos?: boolean;
    cuenta_contable: string | null;
    alias?: string | null;
    cbu?: string | null;
    titular?: string | null;
    /** Color para tarjetas y gráficos: el elegido o el de la paleta según el orden. */
    color: string;
    /** El elegido (null = el de la paleta). */
    color_elegido?: string | null;
    /** «Cuenta desconocida»: cuenta del sistema (no se renombra, desactiva ni elimina). */
    sistema?: boolean;
    /** Solo con el MODO AVATAR: qué uso tiene (null = nunca se usó; eliminarla pide a qué cuenta pasar lo suyo). */
    en_uso?: string | null;
};
/** movimientos: solo con el MODO AVATAR (aportes y retiros a su nombre; eliminarlo pide a qué socio pasarlos). */
type Socio = { id: number; nombre: string; activo: boolean;
    movimientos?: number };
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
    /** Usuarios activos que todavía no son socios (el socio se elige entre ellos). */
    usuarios_socio: string[];
    cuentas_cargo: Op[];
    recientes: { acreditaciones: Acreditacion[]; socios: MovSocio[]; cierres: Cierre[] };
    ahora: string;
    demo: boolean;
    /** Tarjeta «Flujo de efectivo» (null sin la tesorería migrada). */
    flujo?: Flujo | null;
    /** Cuentas marcadas o no para los gráficos (Cuentas, Balances e Informes). */
    seleccion: CuentaSeleccion[];
    paleta: string[];
    /** Saldo sin cuenta asignada por medio (solo los distintos de cero), para pasarlo a las cuentas del sistema. */
    sin_asignar: SinAsignar[];
    /** Divisas activas con su valor cargado (moneda de una cuenta nueva y cotización al transferir). */
    divisas?: DivisaOpcion[];
};

type SinAsignar = { medio: string; texto: string; cuenta: string; saldo: string; movimientos: number };

/** Pasa el saldo sin cuenta asignada a «Efectivo desconocido» y «Cuenta desconocida», con vista previa y confirmación. */
function ModalTraspasoSistema({ filas, onClose }: { filas: SinAsignar[]; onClose: () => void }) {
    const f = useForm({ confirmo: false });
    return (
        <Modal abierto titulo="Pasar el dinero sin cuenta a las cuentas del sistema" onClose={onClose}>
            <div className="space-y-3">
                <p className="text-sm text-gray-600">
                    Se registra una transferencia por medio, con fecha de hoy, desde «sin cuenta asignada» hacia la cuenta del sistema. Los movimientos
                    viejos no se modifican. Después podés transferir ese dinero a la cuenta real o registrar un retiro.
                </p>
                <ul className="divide-y divide-gray-100 rounded-xl border border-gray-200 text-sm">
                    {filas.map((x) => (
                        <li key={x.medio} className="flex justify-between gap-3 px-3 py-2">
                            <span>
                                {x.texto} ({x.movimientos} movimientos) → «{x.cuenta}»
                            </span>
                            <span className={`font-semibold tabular-nums ${x.saldo.startsWith('-') ? 'text-red-700' : ''}`}>{moneda(x.saldo)}</span>
                        </li>
                    ))}
                </ul>
                {filas.some((x) => x.saldo.startsWith('-')) && (
                    <p className="text-xs text-amber-800">Un saldo negativo pasa como faltante: la cuenta del sistema queda en negativo hasta que se compense.</p>
                )}
                <label className="flex items-center gap-2 text-sm text-gray-700">
                    <input type="checkbox" checked={f.data.confirmo} onChange={(e) => f.setData('confirmo', e.target.checked)} />
                    Confirmo el traspaso
                </label>
                {f.errors.confirmo && <p className="text-xs text-red-700">{f.errors.confirmo}</p>}
                <Pie
                    enviando={f.processing}
                    onClose={onClose}
                    texto="Pasar el saldo"
                    onEnviar={() => f.post(route('panel.finanzas.cuentas_sistema.traspaso'), { preserveScroll: true, onSuccess: onClose })}
                />
            </div>
        </Modal>
    );
}

type Modo = 'entidad' | 'cuenta' | 'transferir' | 'acreditar' | 'socio' | 'movsocio' | null;

export default function Cuentas(p: Props) {
    const puede = usePuede();
    const [modo, setModo] = useState<Modo>(null);
    const [cierre, setCierre] = useState<Cuenta | null>(null);
    const [anular, setAnular] = useState<{ id: number; texto: string } | null>(null);
    const [avatarCuenta, setAvatarCuenta] = useState<{
        cuenta: Cuenta;
        accion: AccionCuenta;
    } | null>(null);
    const [editar, setEditar] = useState<Cuenta | null>(null);
    const [editarEntidad, setEditarEntidad] = useState<Entidad | null>(null);
    const [editarSocio, setEditarSocio] = useState<{
        id: number;
        nombre: string;
        activo: boolean;
    } | null>(null);
    const [retiro, setRetiro] = useState<Cuenta | null>(null);
    const [traspaso, setTraspaso] = useState(false);
    const [eliminarSocio, setEliminarSocio] = useState<Socio | null>(null);
    const [eliminarEntidad, setEliminarEntidad] = useState<Entidad | null>(null);
    const avatarActivo = Boolean(usePage().props.avatar?.activo);
    const activas = p.cuentas.filter((c) => c.activa);
    // Acreditaciones y aportes o retiros de socios van en pesos; las transferencias admiten cuentas en divisa.
    const enPesos = (c: Cuenta) => (c.moneda ?? 'ARS') === 'ARS';
    const opcionesCuentas = activas.filter(enPesos).map((c) => ({ valor: String(c.id), texto: `${c.nombre} (${c.medio_texto})` }));
    const opcionesTransferir = activas.map((c) => ({
        valor: String(c.id),
        texto: `${c.nombre} (${enPesos(c) ? c.medio_texto : c.moneda})`,
        moneda: c.moneda ?? 'ARS',
    }));
    const enDivisas = p.cuentas.filter((c) => !enPesos(c));
    const grupos = [
        { titulo: 'Cuentas en pesos', cuentas: p.cuentas.filter(enPesos) },
        { titulo: 'Cuentas en divisas', cuentas: enDivisas },
    ].filter((g) => g.cuentas.length > 0);
    // Saldo en pesos de una cuenta en divisa, al valor actual cargado en Divisas (null: sin valor o sin saldo).
    const convertido = (c: Cuenta) => p.seleccion.find((s) => s.id === c.id && s.valor !== null && Number(s.saldo_moneda) !== 0)?.saldo ?? null;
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

            {p.sin_asignar.length > 0 && (
                <div className="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                    <p>
                        Hay dinero sin cuenta asignada: {p.sin_asignar.map((x) => `${x.texto.toLowerCase()} ${moneda(x.saldo)}`).join(', ')}. Pasalo a las cuentas del
                        sistema para poder transferirlo o retirarlo.
                    </p>
                    {puede('tesoreria.cuentas') && (
                        <button type="button" className={botonPrimario} onClick={() => setTraspaso(true)}>
                            Pasar a las cuentas del sistema
                        </button>
                    )}
                </div>
            )}
            {traspaso && <ModalTraspasoSistema filas={p.sin_asignar} onClose={() => setTraspaso(false)} />}
            <SelectorCuentas cuentas={p.seleccion} conSaldo />
            {p.flujo && <FlujoEfectivo flujo={p.flujo} />}

            <section className="mb-4 rounded-2xl border border-gray-200 bg-white">
                <h2 className="border-b border-gray-100 px-4 py-3 text-sm font-semibold text-gray-800">Cuentas financieras</h2>
                {p.cuentas.length === 0 ? (
                    <p className="p-6 text-center text-sm text-gray-500">
                        Todavía no hay cuentas. Se crean a mano (caja, bancos, billeteras, procesadores): el sistema no trae ninguna ni saldos iniciales.
                    </p>
                ) : (
                    grupos.map((g) => (
                    <div key={g.titulo} role="group" aria-label={g.titulo}>
                    {enDivisas.length > 0 && (
                        <h3 className="border-y border-gray-100 bg-gray-50 px-4 py-1.5 text-xs font-semibold text-gray-600">{g.titulo}</h3>
                    )}
                    <ul className="divide-y divide-gray-100">
                        {g.cuentas.map((c) => (
                            <li key={c.id} className={`flex flex-wrap items-center justify-between gap-2 px-4 py-3 ${c.activa ? '' : 'opacity-60'}`}>
                                <div className="min-w-0">
                                    <p className="flex items-center gap-1.5 text-sm font-medium text-gray-800">
                                        <span className="size-3 shrink-0 rounded-full" style={{ backgroundColor: c.color }} aria-hidden="true" />
                                        {c.nombre}
                                    </p>
                                    {c.sistema && (
                                        <p className="text-xs text-gray-500">
                                            Cuenta del sistema: recibe lo que se
                                            cobra o paga {c.medio === 'efectivo' ? 'en efectivo' : 'por transferencia'} sin
                                            cuenta indicada. Desde acá se
                                            transfiere a la cuenta real.
                                        </p>
                                    )}
                                    <p className="text-xs text-gray-500">
                                        {c.tipo_texto} · {c.medio_texto}
                                        {c.entidad && ` · ${c.entidad}`}
                                        {c.identificador && ` · ${c.identificador}`}
                                        {c.alias && ` · alias ${c.alias}`}
                                        {c.cbu && ` · CBU ${c.cbu}`}
                                        {c.titular &&
                                            ` · a nombre de ${c.titular}`}
                                        {c.cuenta_contable && ` · cuenta ${c.cuenta_contable}`}
                                        {!c.activa && ' · desactivada'}
                                    </p>
                                </div>
                                <div className="flex items-center gap-3">
                                    <span className="text-right">
                                        <span className="block text-sm font-semibold tabular-nums">{enMoneda(c.moneda, c.saldo)}</span>
                                        {convertido(c) !== null && (
                                            <span className="block text-xs text-gray-600 tabular-nums" title="Al valor actual cargado en Divisas">
                                                = {moneda(convertido(c) ?? '0')}
                                            </span>
                                        )}
                                        {c.saldo_pesos_libro != null && Number(c.saldo) !== 0 && (
                                            <span className="block text-[11px] text-gray-500 tabular-nums" title="Lo que costó en pesos la divisa que hay en la cuenta (promedio)">
                                                costó {moneda(c.saldo_pesos_libro)}
                                            </span>
                                        )}
                                    </span>
                                    {c.activa && puede('finanzas.registrar') && (
                                        <button type="button" className="text-xs font-medium text-brand-600 hover:underline" onClick={() => setCierre(c)}>
                                            Cerrar caja
                                        </button>
                                    )}
                                    {puede('tesoreria.cuentas') && (
                                        <button
                                            type="button"
                                            className="text-xs font-medium text-brand-600 hover:underline"
                                            onClick={() => setEditar(c)}
                                        >
                                            Editar
                                        </button>
                                    )}
                                    {c.sistema &&
                                        c.activa &&
                                        puede(
                                            'tesoreria.retiro_desconocida',
                                        ) && (
                                            <button
                                                type="button"
                                                className="text-xs font-medium text-brand-600 hover:underline"
                                                onClick={() => setRetiro(c)}
                                            >
                                                Registrar retiro
                                            </button>
                                        )}
                                    {puede('tesoreria.cuentas') &&
                                        !c.sistema && (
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
                                    {avatarActivo &&
                                        c.en_uso !== undefined &&
                                        !c.sistema && (
                                            <AccionesAvatarCuenta
                                                cuenta={c}
                                                onAccion={(accion) =>
                                                    setAvatarCuenta({
                                                        cuenta: c,
                                                        accion,
                                                    })
                                                }
                                            />
                                    )}
                                </div>
                            </li>
                        ))}
                    </ul>
                    </div>
                    ))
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
                                <li key={e.id} className={`flex items-center justify-between gap-2 px-4 py-2 text-sm ${e.activa ? 'text-gray-800' : 'text-gray-400'}`}>
                                    <span>
                                        {e.nombre} <span className="text-xs text-gray-500">· {p.entidad_tipos.find((t) => t.valor === e.tipo)?.texto ?? e.tipo}</span>
                                        {!e.activa && (
                                            <span className="text-xs text-gray-500">
                                                {' '}
                                                · desactivada
                                            </span>
                                        )}
                                    </span>
                                    <span className="flex items-center gap-3">
                                    {puede('tesoreria.cuentas') && (
                                        <button
                                            type="button"
                                            className="text-xs font-medium text-brand-600 hover:underline"
                                            onClick={() => setEditarEntidad(e)}
                                        >
                                            Editar
                                        </button>
                                    )}
                                    {avatarActivo && (
                                        <button
                                            type="button"
                                            className="rounded-lg border border-fuchsia-200 bg-fuchsia-50 px-2 py-0.5 text-xs font-medium text-red-700 hover:underline"
                                            onClick={() => setEliminarEntidad(e)}
                                        >
                                            Eliminar
                                        </button>
                                    )}
                                    </span>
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
                                <li key={s.id} className={`flex items-center justify-between gap-2 px-4 py-2 text-sm ${s.activo ? 'text-gray-800' : 'text-gray-400'}`}>
                                    <span>
                                    {s.nombre}
                                        {!s.activo && (
                                            <span className="text-xs text-gray-500">
                                                {' '}
                                                · desactivado
                                            </span>
                                        )}
                                    </span>
                                    <span className="flex items-center gap-3">
                                        {puede('tesoreria.cuentas') && (
                                            <button
                                                type="button"
                                                className="text-xs font-medium text-brand-600 hover:underline"
                                                onClick={() =>
                                                    setEditarSocio(s)
                                                }
                                            >
                                                Editar
                                            </button>
                                        )}
                                        {avatarActivo &&
                                            s.movimientos !== undefined && (
                                                <button
                                                    type="button"
                                                    className="rounded-lg border border-fuchsia-200 bg-fuchsia-50 px-2 py-0.5 text-xs font-medium text-red-700 hover:underline"
                                                    onClick={() =>
                                                        setEliminarSocio(s)
                                                    }
                                                >
                                                    Eliminar
                                                </button>
                                            )}
                                    </span>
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
            {modo === 'cuenta' && (
                <ModalCuenta tipos={p.cuenta_tipos} entidades={p.entidades.filter((e) => e.activa)} paleta={p.paleta} divisas={p.divisas ?? []} onClose={cerrar} />
            )}
            {modo === 'socio' && <ModalSocio usuarios={p.usuarios_socio} onClose={cerrar} />}
            {modo === 'transferir' && <ModalTransferir cuentas={opcionesTransferir} divisas={p.divisas ?? []} onClose={cerrar} />}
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
            {editar && (
                <ModalEditarCuenta
                    divisas={p.divisas ?? []}
                    cuenta={editar}
                    entidades={p.entidades}
                    paleta={p.paleta}
                    onClose={() => setEditar(null)}
                />
            )}
            {editarEntidad && (
                <ModalEditarEntidad
                    entidad={editarEntidad}
                    tipos={p.entidad_tipos}
                    onClose={() => setEditarEntidad(null)}
                />
            )}
            {editarSocio && (
                <ModalEditarSocio
                    socio={editarSocio}
                    onClose={() => setEditarSocio(null)}
                />
            )}
            {avatarCuenta && (
                <ModalAvatarCuenta
                    {...avatarCuenta}
                    tipos={p.cuenta_tipos}
                    medios={p.medios.map((m) => ({
                        valor: m.clave,
                        texto: m.texto,
                    }))}
                    cuentas={p.cuentas}
                    onClose={() => setAvatarCuenta(null)}
                />
            )}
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
            {eliminarEntidad && (
                <ModalEliminarEntidad
                    entidad={eliminarEntidad}
                    cuentas={p.cuentas.filter((c) => c.entidad_id === eliminarEntidad.id).map((c) => c.nombre)}
                    onClose={() => setEliminarEntidad(null)}
                />
            )}
            {eliminarSocio && (
                <ModalEliminarSocio
                    socio={eliminarSocio}
                    socios={p.socios.filter((x) => x.id !== eliminarSocio.id)}
                    onClose={() => setEliminarSocio(null)}
                />
            )}
            {retiro && (
                <ModalRetiroDesconocida
                    cuenta={retiro}
                    ahora={p.ahora}
                    onClose={() => setRetiro(null)}
                />
            )}
        </AdminLayout>
    );
}

/** MODO AVATAR: elimina una entidad; las cuentas que la tenían quedan sin entidad (el servidor vuelve a controlar todo). */
function ModalEliminarEntidad({ entidad, cuentas, onClose }: { entidad: Entidad; cuentas: string[]; onClose: () => void }) {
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

/** MODO AVATAR: elimina un socio; sus aportes y retiros pasan al socio elegido (el servidor vuelve a controlar todo). */
function ModalEliminarSocio({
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
function ModalRetiroDesconocida({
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

type AccionCuenta = 'eliminar' | 'tipo' | 'desactivar';

/** MODO AVATAR: acciones extraordinarias sobre una cuenta (el servidor vuelve a controlar cada una). */
function AccionesAvatarCuenta({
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

function ModalAvatarCuenta({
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

function ModalEditarEntidad({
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

function ModalEditarSocio({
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

function ModalCuenta({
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

/** Moneda en que se lleva la cuenta: pesos o una divisa activa. Con movimientos ya no se cambia. */
function CampoMoneda({
    valor,
    divisas,
    fija = false,
    error,
    onChange,
}: {
    valor: string;
    divisas: DivisaOpcion[];
    fija?: boolean;
    error?: string;
    onChange: (v: string) => void;
}) {
    if (divisas.length === 0 && valor === 'ARS') return null;
    return (
        <Campo
            label="Moneda"
            ayuda={fija ? 'La cuenta ya tiene movimientos: su moneda no se cambia. Para otra moneda, creá una cuenta nueva.' : undefined}
            error={error}
        >
            <select value={valor} disabled={fija} onChange={(e) => onChange(e.target.value)} className={inputClase}>
                <option value="ARS">Pesos</option>
                {divisas.map((d) => (
                    <option key={d.codigo} value={d.codigo}>
                        {d.nombre} ({d.codigo})
                    </option>
                ))}
                {/* Divisa desactivada después de crear la cuenta. */}
                {valor !== 'ARS' && !divisas.some((d) => d.codigo === valor) && <option value={valor}>{valor}</option>}
            </select>
            {valor !== 'ARS' && !fija && (
                <span className="mt-1 block text-xs text-gray-500">
                    Su saldo se ve en {valor}, sin convertir. El dinero entra y sale con transferencias (comprar o vender divisa), ingresos, ajustes y
                    pagos. No puede ser la cuenta por defecto de un medio de pago.
                </span>
            )}
        </Campo>
    );
}

/** Color de la cuenta para tarjetas y gráficos: la paleta o uno a elección. Vacío = el de la paleta según el orden. */
function CampoColor({ valor, paleta, porDefecto, error, onChange }: { valor: string; paleta: string[]; porDefecto?: string; error?: string; onChange: (v: string) => void }) {
    const actual = valor || porDefecto || '';
    return (
        <Campo label="Color (opcional)" error={error}>
            <div className="flex flex-wrap items-center gap-1.5">
                {paleta.map((c) => (
                    <button
                        key={c}
                        type="button"
                        onClick={() => onChange(c)}
                        aria-label={`Color ${c}`}
                        aria-pressed={actual.toLowerCase() === c}
                        className={`size-7 rounded-full border-2 ${actual.toLowerCase() === c ? 'border-gray-900 ring-2 ring-white ring-inset' : 'border-transparent'}`}
                        style={{ backgroundColor: c }}
                    />
                ))}
                <label className="flex items-center gap-1 text-xs text-gray-600" title="Otro color">
                    <input type="color" value={actual || '#64748b'} onChange={(e) => onChange(e.target.value)} className="size-7 cursor-pointer rounded border border-gray-300 bg-white p-0.5" />
                    Otro
                </label>
                {valor && (
                    <button type="button" onClick={() => onChange('')} className="text-xs text-gray-500 hover:underline">
                        Automático
                    </button>
                )}
            </div>
        </Campo>
    );
}

/** Alias, CBU/CVU y otro identificador (todos opcionales), para el alta y la edición. */

function CamposAliasCbu({
    f,
}: {
    f: {
        data: {
            alias: string;
            cbu: string;
            titular: string;
            identificador: string;
        };
        setData: (
            campo: 'alias' | 'cbu' | 'titular' | 'identificador',
            valor: string,
        ) => void;
        errors: Partial<Record<string, string>>;
    };
}) {
    return (
        <>
            <div className="grid gap-3 sm:grid-cols-2">
                <Campo label="Alias (opcional)" error={f.errors.alias}>
                    <input
                        value={f.data.alias}
                        onChange={(e) => f.setData('alias', e.target.value)}
                        className={inputClase}
                        maxLength={20}
                        placeholder="mi.alias.mp"
                    />
                </Campo>
                <Campo label="CBU / CVU (opcional)" error={f.errors.cbu}>
                    <input
                        value={f.data.cbu}
                        onChange={(e) =>
                            f.setData(
                                'cbu',
                                e.target.value.replace(/[^\d\s-]/g, ''),
                            )
                        }
                        inputMode="numeric"
                        className={inputClase}
                        maxLength={30}
                        placeholder="22 números"
                    />
                </Campo>
            </div>
            <Campo
                label="A nombre de (opcional)"
                ayuda="Titular con el que figura la cuenta: lo ve el cliente al transferir."
                error={f.errors.titular}
            >
                <input
                    value={f.data.titular}
                    onChange={(e) => f.setData('titular', e.target.value)}
                    className={inputClase}
                    maxLength={120}
                />
            </Campo>
            <Campo
                label="Otro identificador (opcional)"
                ayuda="Número de cuenta, últimos dígitos, etc."
                error={f.errors.identificador}
            >
                <input
                    value={f.data.identificador}
                    onChange={(e) => f.setData('identificador', e.target.value)}
                    className={inputClase}
                    maxLength={80}
                />
            </Campo>
        </>
    );
}

/** Edita nombre, entidad y datos de la cuenta (el tipo y el medio no cambian, salvo en MODO AVATAR). */
function ModalEditarCuenta({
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

function ModalSocio({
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

function ModalTransferir({ cuentas, divisas, onClose }: { cuentas: (Op & { moneda: string })[]; divisas: DivisaOpcion[]; onClose: () => void }) {
    const f = useForm({
        cuenta_origen_id: cuentas[0]?.valor ?? '',
        cuenta_destino_id: cuentas[1]?.valor ?? '',
        importe: '',
        cantidad_origen: '',
        cantidad_destino: '',
        observaciones: '',
    });
    const origen = cuentas.find((c) => c.valor === f.data.cuenta_origen_id)?.moneda ?? 'ARS';
    const destino = cuentas.find((c) => c.valor === f.data.cuenta_destino_id)?.moneda ?? 'ARS';
    const mismaMoneda = origen === destino;
    // Cotización resultante (pesos por unidad) de una compra o venta de divisa.
    const divisa = origen !== 'ARS' ? origen : destino;
    const cantidad = Number(normalizarImporte(origen !== 'ARS' ? f.data.cantidad_origen : f.data.cantidad_destino));
    const pesos = Number(normalizarImporte(f.data.importe));
    const cotizacion = !mismaMoneda && cantidad > 0 && pesos > 0 ? pesos / cantidad : null;
    const usarCotizacion = () => {
        const valor = Number(normalizarImporte(cotizacionPropuesta(divisas, divisa)));
        if (valor > 0 && cantidad > 0) {
            f.setData('importe', (Math.round(valor * cantidad * 100) / 100).toFixed(2).replace('.', ','));
        }
    };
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
                {origen !== 'ARS' && (
                    <Importe
                        label={`Sale (${origen})`}
                        valor={f.data.cantidad_origen}
                        onChange={(v) => f.setData('cantidad_origen', v)}
                        error={f.errors.cantidad_origen ?? (f.errors as Record<string, string | undefined>).importe_moneda}
                    />
                )}
                {destino !== 'ARS' && !mismaMoneda && (
                    <Importe label={`Entra (${destino})`} valor={f.data.cantidad_destino} onChange={(v) => f.setData('cantidad_destino', v)} error={f.errors.cantidad_destino} />
                )}
                {mismaMoneda && origen !== 'ARS' && f.errors.importe && (
                    <p className="text-sm text-red-700" role="alert">
                        {f.errors.importe}
                    </p>
                )}
                {(origen === 'ARS' || destino === 'ARS' || !mismaMoneda) && (
                    <Importe
                        label={
                            mismaMoneda ? 'Importe' : origen === 'ARS' ? 'Pesos que salen' : destino === 'ARS' ? 'Pesos que entran' : 'Valor en pesos de la operación'
                        }
                        valor={f.data.importe}
                        onChange={(v) => f.setData('importe', v)}
                        error={f.errors.importe}
                    />
                )}
                {!mismaMoneda && (
                    <p className="text-xs text-gray-600">
                        {cotizacion === null
                            ? `Cargá la cantidad de ${divisa} y los pesos: la cotización resulta de los dos.`
                            : `Cotización: ${moneda(cotizacion.toFixed(2))} por ${divisa}.`}{' '}
                        {cotizacionPropuesta(divisas, divisa) !== '' && cantidad > 0 && (
                            <button type="button" className="font-medium text-brand-600 hover:underline" onClick={usarCotizacion}>
                                Usar la cargada en Divisas ({moneda(normalizarImporte(cotizacionPropuesta(divisas, divisa)))})
                            </button>
                        )}
                        {origen !== 'ARS' && ' Lo que sale de la divisa se da de baja a lo que costó; la diferencia va a «Diferencia de cambio».'}
                    </p>
                )}
                {mismaMoneda && origen !== 'ARS' && (
                    <p className="text-xs text-gray-600">Pasa al valor en pesos que tenía en la cuenta de origen (sin diferencia de cambio).</p>
                )}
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
                <p className="text-sm text-gray-600">El sistema registra {enMoneda(cuenta.moneda, cuenta.saldo)}. Contá lo que hay realmente y cargalo.</p>
                <Importe label={cuenta.moneda && cuenta.moneda !== 'ARS' ? `Saldo contado (${cuenta.moneda})` : 'Saldo contado'} valor={f.data.saldo_contado} onChange={(v) => f.setData('saldo_contado', v)} error={f.errors.saldo_contado} />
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
