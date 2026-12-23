/**
 * Cuentas y tesorería (/panel/finanzas/cuentas) — plan maestro económico, etapa 1.
 *
 * Entidades y cuentas financieras (caja, bancos, billeteras, procesadores) totalmente configurables,
 * cuenta por defecto de cada medio de pago, transferencias entre cuentas, acreditaciones con
 * comisión y retenciones, aportes y retiros de socios y cierres de caja. No hay nada precargado:
 * las cuentas, los saldos, los porcentajes y las cuentas contables se eligen a mano.
 */
import { Link, router, usePage } from '@inertiajs/react';
import { ArrowRightLeft, Landmark, Plus } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { AvisoExito, botonPrimario, botonSecundario, inputClase } from '@/components/clientes/ui';
import { AvisoDemo, ModalMotivo, Opciones, PestanasFinanzas } from '@/components/finanzas/Comun';
import { AccionesAvatarCuenta, ModalAvatarCuenta } from '@/components/finanzas/cuentas/AvatarCuenta';
import type { AccionCuenta } from '@/components/finanzas/cuentas/AvatarCuenta';
import { ModalCuenta, ModalEditarCuenta } from '@/components/finanzas/cuentas/ModalesCuenta';
import { ModalEditarEntidad, ModalEliminarEntidad, ModalEntidad } from '@/components/finanzas/cuentas/ModalesEntidad';
import { ModalAcreditar, ModalCierre, ModalTransferir, ModalTraspasoSistema } from '@/components/finanzas/cuentas/ModalesMovimiento';
import {
    ModalDevolverSocio,
    ModalEditarSocio,
    ModalEliminarSocio,
    ModalRetiroDesconocida,
    ModalSocio,
    ModalSocioMovimiento,
} from '@/components/finanzas/cuentas/ModalesSocio';
import type { Acreditacion, Cierre, Cuenta, DeudaSocio, Entidad, Medio, MovSocio, Op, SinAsignar, Socio } from '@/components/finanzas/cuentas/tipos';
import { enMoneda } from '@/components/finanzas/Divisa';
import type { DivisaOpcion } from '@/components/finanzas/Divisa';
import FlujoEfectivo from '@/components/finanzas/FlujoEfectivo';
import type { Flujo } from '@/components/finanzas/FlujoEfectivo';
import CuentasPorCategoria from '@/components/finanzas/cuentas/CuentasPorCategoria';
import type { CategoriaCuentas } from '@/components/finanzas/cuentas/CuentasPorCategoria';
import SelectorCuentas from '@/components/finanzas/SelectorCuentas';
import type { CuentaSeleccion } from '@/components/finanzas/SelectorCuentas';
import AdminLayout from '@/layouts/AdminLayout';
import { usePuede } from '@/lib/permisos';
import { moneda } from '@/types/clientes';

type Props = {
    disponible: boolean;
    entidades: Entidad[];
    entidad_tipos: Op[];
    cuentas: Cuenta[];
    cuenta_tipos: Op[];
    medios: Medio[];
    /** Cuenta preferida para cobrar cada categoría con cada medio (ventas); vacío sin la migración. */
    cuentas_por_categoria?: CategoriaCuentas[];
    socios: Socio[];
    /** Lo que cada socio puso de su bolsillo y hay que devolverle. */
    deudas_socios: DeudaSocio[];
    /** Billetera de cada cliente: plata de ellos que pueden usar para pagar (solo se muestra). */
    a_favor_clientes: { total: string; clientes: DeudaSocio[] };
    /** En qué cuenta está esa plata (por los últimos cobros de cada cliente; 0 = sin cuenta asignada). */
    a_favor_cuentas: { cuentas: Record<number, string> | string[]; sin_cobro: string };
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
    const [devolver, setDevolver] = useState<DeudaSocio | null>(null);
    // Tarjeta «Plata a favor de clientes»: desmarcada al entrar; marcada, señala las cuentas y muestra la lista.
    const [verAFavor, setVerAFavor] = useState(false);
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
            <SelectorCuentas
                cuentas={p.seleccion}
                conSaldo
                aFavor={{
                    total: p.a_favor_clientes.total,
                    cuentas: p.a_favor_cuentas.cuentas,
                    sin_cobro: p.a_favor_cuentas.sin_cobro,
                    marcada: verAFavor,
                    onAlternar: () => setVerAFavor((v) => !v),
                }}
            />
            {verAFavor && <PlataClientes datos={p.a_favor_clientes} conFicha={puede('clientes.ver')} />}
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

            {puede('tesoreria.cuentas') && (
                <CuentasPorCategoria categorias={p.cuentas_por_categoria ?? []} medios={p.medios} cuentas={activas.filter(enPesos)} />
            )}

            {p.deudas_socios.length > 0 && (
                <section className="mb-4 rounded-2xl border border-gray-200 bg-white">
                    <h2 className="border-b border-gray-100 px-4 py-3 text-sm font-semibold text-gray-800">Plata de socios a devolver</h2>
                    <ul className="divide-y divide-gray-100">
                        {p.deudas_socios.map((d) => (
                            <li key={d.id} className="flex flex-wrap items-center justify-between gap-3 px-4 py-2 text-sm">
                                <span className="text-gray-800">{d.nombre}</span>
                                <span className="flex items-center gap-3">
                                    <strong className="tabular-nums">{moneda(d.importe)}</strong>
                                    {puede('tesoreria.socios') && Number(d.importe) > 0 && (
                                        <button type="button" className="text-xs font-medium text-brand-600 hover:underline" onClick={() => setDevolver(d)}>
                                            Devolver
                                        </button>
                                    )}
                                </span>
                            </li>
                        ))}
                    </ul>
                    <p className="border-t border-gray-100 px-4 py-2 text-xs text-gray-500">
                        Lo que pusieron de su bolsillo para módulos u horas del personal y pidieron que se les devuelva.
                    </p>
                </section>
            )}
            {devolver && <ModalDevolverSocio deuda={devolver} cuentas={opcionesCuentas} onClose={() => setDevolver(null)} />}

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

/** Plata a favor de los clientes: es de ellos (como una deuda del negocio). Solo se muestra: no se le agrega ni se transfiere. */
function PlataClientes({ datos, conFicha }: { datos: { total: string; clientes: DeudaSocio[] }; conFicha: boolean }) {
    return (
        <section className="mb-4 rounded-2xl border border-gray-200 bg-white">
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-gray-100 px-4 py-3">
                <h2 className="text-sm font-semibold text-gray-800">Plata a favor de clientes</h2>
                <strong className="text-base text-gray-900 tabular-nums">{moneda(datos.total)}</strong>
            </div>
            {datos.clientes.length === 0 && <p className="px-4 py-3 text-sm text-gray-500">Ningún cliente tiene plata a favor.</p>}
            <ul className="max-h-72 divide-y divide-gray-100 overflow-y-auto">
                {datos.clientes.map((c) => (
                    <li key={c.id} className="flex items-center justify-between gap-3 px-4 py-2 text-sm">
                        {conFicha ? (
                            <Link href={route('panel.clientes.show', c.id)} className="min-w-0 truncate text-brand-600 hover:underline">
                                {c.nombre}
                            </Link>
                        ) : (
                            <span className="min-w-0 truncate text-gray-800">{c.nombre}</span>
                        )}
                        <span className="shrink-0 tabular-nums">{moneda(c.importe)}</span>
                    </li>
                ))}
            </ul>
            <p className="border-t border-gray-100 px-4 py-2 text-xs text-gray-500">
                Es plata de los clientes: la usan para pagar órdenes y ventas. No se le agrega ni se transfiere plata; baja sola cuando la usan o se
                les devuelve. No cuenta lo que deben ni las señas de pedidos u órdenes abiertos.
            </p>
        </section>
    );
}
