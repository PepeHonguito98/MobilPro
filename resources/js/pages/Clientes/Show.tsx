/**
 * Ficha del cliente (/panel/clientes/{id}). La renderiza ClienteController::show().
 *
 * Arriba, siempre visible: nombre, saldo y botones de la cuenta corriente.
 * Secciones: datos personales, contactos, datos de facturación, cuenta corriente con su
 * historial (filtros por período y tipo, saldo resultante, reversiones) y observaciones.
 * Todo cálculo de saldo y toda validación los hace Laravel; acá solo se muestra.
 */
import { Link, router } from '@inertiajs/react';
import { ArrowLeft, Pencil, Plus, RotateCcw, Star, Trash2 } from 'lucide-react';
import type { ReactNode } from 'react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import AccionesContacto from '@/components/clientes/AccionesContacto';
import BilleteraCliente from '@/components/clientes/BilleteraCliente';
import type { DatosBilletera } from '@/components/clientes/BilleteraCliente';
import ModalPagoBilletera from '@/components/clientes/ModalPagoBilletera';
import type { PendienteBilletera } from '@/components/clientes/ModalPagoBilletera';
import ModalContacto from '@/components/clientes/ModalContacto';
import ModalMovimiento from '@/components/clientes/ModalMovimiento';
import type { TipoManual } from '@/components/clientes/ModalMovimiento';
import type { CuentaCobro } from '@/types/finanzas';
import ModalReversion from '@/components/clientes/ModalReversion';
import { AvisoExito, Dato, ModalConfirmar, botonPrimario, botonSecundario, inputClase } from '@/components/clientes/ui';
import PestanasCliente from '@/components/clientes/HistorialComercial';
import type { HistorialCliente } from '@/components/clientes/HistorialComercial';
import FiltrosPanel from '@/components/ui/Filtros';
import AdminLayout from '@/layouts/AdminLayout';
import { usePuede } from '@/lib/permisos';
import { AnotarAviso, ListaAvisos } from '@/components/clientes/AvisosIngreso';
import type { AvisoIngreso } from '@/components/clientes/AvisosIngreso';
import { ESTADOS_CUENTA, claseSaldo, moneda, textoSaldo } from '@/types/clientes';
import type { Contacto, Cuenta, DatosFiscales, Movimiento, Opciones } from '@/types/clientes';
import type { Paginado } from '@/types/inventario';

type Props = {
    cliente: {
        id: number;
        nombre: string;
        apellido: string;
        nombre_completo: string;
        categoria: 'minorista' | 'mayorista';
        /** Correcciones funcionales: altas y cambios de clasificación. */
        categoria_historial?: { fecha: string | null; anterior: string | null; nueva: string; usuario: string | null; motivo: string | null }[];
        fecha_nacimiento: string | null;
        edad: number | null;
        observaciones: string | null;
        alta: string | null;
        dado_de_baja: boolean;
    };
    contactos: Contacto[];
    fiscal: (DatosFiscales & { tipo_identificacion_texto: string | null; condicion_iva_texto: string | null }) | null;
    /** null sin la capacidad "cuentas.ver" (etapa 16A). */
    cuenta: Cuenta | null;
    /** Billetera (con «cuentas.ver»): dinero a favor para pagar, pendientes y señas aparte. */
    billetera?: DatosBilletera | null;
    movimientos: Paginado<Movimiento> | null;
    filtros: { desde: string; hasta: string; tipo: string };
    ahora: string;
    opciones: Opciones;
    medios_pago: { valor: string; texto: string }[];
    cuentas_cobro?: CuentaCobro[];
    /** Etapa 22: pestañas Órdenes, Compras, Pagos y Devoluciones (null las que el usuario no puede ver). */
    historial?: HistorialCliente;
    /** K1: avisos de nuevo ingreso (null sin la migración). */
    avisos_ingreso?: AvisoIngreso[] | null;
};

const BOTONES_MOVIMIENTO: { tipo: TipoManual; texto: string }[] = [
    { tipo: 'credito', texto: 'Dinero a favor' },
    { tipo: 'cargo', texto: 'Deuda o cargo' },
    { tipo: 'pago', texto: 'Pago' },
    { tipo: 'devolucion', texto: 'Devolución' },
    { tipo: 'ajuste', texto: 'Ajuste' },
];

function Seccion({ titulo, accion, children, id }: { titulo: string; accion?: ReactNode; children: ReactNode; id?: string }) {
    return (
        <section id={id} className="rounded-2xl border border-gray-200 bg-white">
            <div className="flex items-center justify-between gap-3 border-b border-gray-200 px-5 py-3.5">
                <h3 className="text-base font-semibold text-gray-800">{titulo}</h3>
                {accion}
            </div>
            <div className="p-5">{children}</div>
        </section>
    );
}

const sinDato = <span className="font-normal text-gray-400">Sin informar</span>;

export default function Show({
    cliente,
    contactos,
    fiscal,
    cuenta,
    billetera = null,
    movimientos,
    filtros,
    ahora,
    opciones,
    medios_pago,
    cuentas_cobro = [],
    historial,
    avisos_ingreso = null,
}: Props) {
    const hayHistorial = Boolean(historial && (historial.ordenes || historial.compras || historial.pagos || historial.devoluciones));
    const activo = !cliente.dado_de_baja;
    // Etapa 16A: cada botón según la capacidad del usuario (Laravel lo vuelve a controlar).
    const puede = usePuede();
    const editable = activo && puede('clientes.editar');
    // Cuenta separada: lo que debe (órdenes y ventas, más otras deudas) y las señas reservadas, aparte de la billetera.
    const debeTotal = billetera ? Number(billetera.debe) : 0;
    const senasTotal = billetera ? Number(billetera.senas_total) : 0;
    const botonesMovimiento = BOTONES_MOVIMIENTO.filter((b) => puede(b.tipo === 'pago' ? 'cuentas.cobrar' : 'cuentas.ajustar'));
    const [movimientoNuevo, setMovimientoNuevo] = useState<TipoManual | null>(null);
    const [ultimoTipo, setUltimoTipo] = useState<TipoManual>('credito');
    const [aRevertir, setARevertir] = useState<Movimiento | null>(null);
    const [pagando, setPagando] = useState<PendienteBilletera | null>(null);
    const [contactoEditado, setContactoEditado] = useState<Contacto | null>(null);
    const [modalContacto, setModalContacto] = useState(false);
    const [contactoAEliminar, setContactoAEliminar] = useState<Contacto | null>(null);
    const [confirmarBaja, setConfirmarBaja] = useState(false);
    const [procesando, setProcesando] = useState(false);

    const abrirMovimiento = (tipo: TipoManual) => {
        setUltimoTipo(tipo);
        setMovimientoNuevo(tipo);
    };

    const filtrarHistorial = (cambios: Partial<Props['filtros']> & { page?: number }) => {
        const params = { ...filtros, page: 1, ...cambios };
        const limpios = Object.fromEntries(Object.entries(params).filter(([, v]) => v !== '' && v !== null));
        router.get(route('panel.clientes.show', cliente.id), limpios, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            only: ['movimientos', 'filtros'],
        });
    };
    const hayFiltros = filtros.desde !== '' || filtros.hasta !== '' || filtros.tipo !== '';

    const enviar = (metodo: 'delete' | 'patch', url: string, alTerminar?: () => void) => {
        setProcesando(true);
        const opciones = { preserveScroll: true, onFinish: () => setProcesando(false), onSuccess: () => alTerminar?.() };
        if (metodo === 'delete') {
            router.delete(url, opciones);
        } else {
            router.patch(url, {}, opciones);
        }
    };

    return (
        <AdminLayout title={cliente.nombre_completo}>
            <AvisoExito />

            <div className="space-y-6">
                {/* Encabezado: nombre y cuenta corriente siempre a la vista */}
                <div className="rounded-2xl border border-gray-200 bg-white p-5 md:p-6">
                    <Link
                        href={route('panel.clientes.index')}
                        className="mb-3 inline-flex items-center gap-1 text-sm text-brand-500 hover:text-brand-600"
                    >
                        <ArrowLeft className="size-4" aria-hidden="true" />
                        Clientes
                    </Link>
                    <div className="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                        <div className="min-w-0">
                            <h2 className="flex flex-wrap items-center gap-2 text-xl font-semibold break-words text-gray-800">
                                {cliente.nombre_completo}
                                {!activo && (
                                    <span className="rounded-full bg-gray-100 px-2.5 py-0.5 text-xs font-medium text-gray-600">Dado de baja</span>
                                )}
                            </h2>
                            {activo && (
                                <div className="mt-1 flex items-center gap-1.5" role="radiogroup" aria-label="Categoría del cliente">
                                    {(
                                        [
                                            ['minorista', 'Minorista'],
                                            ['mayorista', 'Mayorista'],
                                        ] as const
                                    ).map(([v, t]) => (
                                        <button
                                            key={v}
                                            type="button"
                                            role="radio"
                                            aria-checked={cliente.categoria === v}
                                            disabled={!editable}
                                            onClick={() => {
                                                if (cliente.categoria === v) return;
                                                // Correcciones funcionales: se confirma y se pide el motivo (queda en el historial).
                                                const motivo = window.prompt(
                                                    `¿Cambiar la clasificación a ${t}? Se aplica a las órdenes nuevas; las anteriores conservan la suya.\n\nMotivo (opcional):`,
                                                    '',
                                                );
                                                if (motivo === null) return;
                                                router.patch(route('panel.clientes.categoria', cliente.id), { categoria: v, motivo }, { preserveScroll: true });
                                            }}
                                            className={`rounded-full border px-2.5 py-0.5 text-xs font-medium ${
                                                cliente.categoria === v
                                                    ? v === 'mayorista'
                                                        ? 'border-indigo-500 bg-indigo-50 text-indigo-700'
                                                        : 'border-gray-400 bg-gray-100 text-gray-700'
                                                    : 'border-gray-200 text-gray-500 hover:bg-gray-50'
                                            }`}
                                        >
                                            {t}
                                        </button>
                                    ))}
                                </div>
                            )}
                            {cliente.alta && <p className="text-sm text-gray-500">Cliente desde el {cliente.alta}</p>}
                            {(cliente.categoria_historial?.length ?? 0) > 0 && (
                                <details className="mt-1 text-xs text-gray-600">
                                    <summary className="cursor-pointer">Historial de clasificación</summary>
                                    <ul className="mt-1 space-y-0.5">
                                        {cliente.categoria_historial!.map((h, i) => (
                                            <li key={i}>
                                                {h.fecha} · {h.anterior ? `${h.anterior} → ${h.nueva}` : h.nueva} · {h.usuario ?? '—'}
                                                {h.motivo && ` · ${h.motivo}`}
                                            </li>
                                        ))}
                                    </ul>
                                </details>
                            )}
                        </div>
                        <div className="flex flex-wrap gap-2">
                            {activo ? (
                                <>
                                    {editable && (
                                        <Link href={route('panel.clientes.edit', cliente.id)} className={botonSecundario}>
                                            <Pencil className="size-4" aria-hidden="true" />
                                            Editar cliente
                                        </Link>
                                    )}
                                    {puede('clientes.eliminar') && (
                                        <button
                                            type="button"
                                            onClick={() => setConfirmarBaja(true)}
                                            className={`${botonSecundario} text-red-600 hover:bg-red-50`}
                                        >
                                            <Trash2 className="size-4" aria-hidden="true" />
                                            Dar de baja
                                        </button>
                                    )}
                                </>
                            ) : (
                                puede('clientes.eliminar') && (
                                    <button
                                        type="button"
                                        disabled={procesando}
                                        onClick={() => enviar('patch', route('panel.clientes.restore', cliente.id))}
                                        className={botonPrimario}
                                    >
                                        <RotateCcw className="size-4" aria-hidden="true" />
                                        Restaurar cliente
                                    </button>
                                )
                            )}
                        </div>
                    </div>

                    {cuenta && (
                        <div className="mt-5 flex flex-col gap-4 rounded-xl bg-gray-50 p-4 sm:flex-row sm:items-center sm:justify-between">
                            <div>
                                <p className="text-xs font-medium tracking-wide text-gray-500 uppercase">Cuenta corriente</p>
                                {billetera ? (
                                    <>
                                        {/* Separada: lo que tiene a favor y lo que debe, sin descontar uno del otro. */}
                                        <dl className="mt-1 flex flex-wrap gap-x-8 gap-y-1">
                                            <div>
                                                <dt className="text-xs text-gray-500">A favor (billetera)</dt>
                                                <dd className="text-2xl font-semibold text-green-700 tabular-nums">{moneda(billetera.billetera)}</dd>
                                            </div>
                                            <div>
                                                <dt className="text-xs text-gray-500">Debe</dt>
                                                <dd className={`text-2xl font-semibold tabular-nums ${debeTotal > 0 ? 'text-red-600' : 'text-gray-400'}`}>
                                                    {moneda(billetera.debe)}
                                                </dd>
                                            </div>
                                        </dl>
                                        <p className="mt-1 text-xs text-gray-500">
                                            Saldo neto de la cuenta: {textoSaldo(cuenta)}
                                            {senasTotal > 0 && <> · Señas reservadas {moneda(billetera.senas_total)}</>}
                                        </p>
                                    </>
                                ) : (
                                    <>
                                        <p className={`text-2xl font-semibold tabular-nums ${claseSaldo(cuenta)}`}>{textoSaldo(cuenta)}</p>
                                        <p className="mt-1 flex flex-wrap items-center gap-2 text-xs text-gray-600">
                                            <span className={`rounded-full px-2 py-0.5 font-medium ${ESTADOS_CUENTA[cuenta.estado].clase}`}>
                                                {ESTADOS_CUENTA[cuenta.estado].texto}
                                            </span>
                                            <span>
                                                A favor {moneda(cuenta.a_favor)} · Deuda {moneda(cuenta.deuda)}
                                            </span>
                                        </p>
                                    </>
                                )}
                            </div>
                            {activo && botonesMovimiento.length > 0 && (
                                <div className="flex flex-wrap gap-2">
                                    {botonesMovimiento.map((b) => (
                                        <button
                                            key={b.tipo}
                                            type="button"
                                            onClick={() => abrirMovimiento(b.tipo)}
                                            className={b.tipo === 'credito' || b.tipo === 'pago' ? botonPrimario : botonSecundario}
                                        >
                                            <Plus className="size-4" aria-hidden="true" />
                                            {b.texto}
                                        </button>
                                    ))}
                                </div>
                            )}
                        </div>
                    )}
                    {cuenta && billetera && (
                        <div className="mt-3">
                            <BilleteraCliente
                                datos={billetera}
                                onPagar={activo ? setPagando : undefined}
                                puedePagar={(p) => puede(p.tipo === 'orden' ? 'ordenes.cobrar' : 'ventas.cobrar')}
                            />
                            <ModalPagoBilletera pendiente={pagando} billetera={billetera.billetera} onClose={() => setPagando(null)} />
                        </div>
                    )}
                    {!activo && (
                        <p className="mt-3 text-sm text-gray-500">
                            Dado de baja: se conservan sus contactos, datos e historial. Para registrar movimientos o cambiar datos, restauralo.
                        </p>
                    )}
                </div>

                <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
                    <div className="space-y-6">
                        <Seccion titulo="Datos personales">
                            <dl className="grid grid-cols-2 gap-3">
                                <Dato etiqueta="Nombre">{cliente.nombre}</Dato>
                                <Dato etiqueta="Apellido">{cliente.apellido}</Dato>
                                <Dato etiqueta="Fecha de nacimiento">
                                    {cliente.fecha_nacimiento ? (
                                        <>
                                            {cliente.fecha_nacimiento}
                                            {cliente.edad !== null && <span className="font-normal text-gray-500"> ({cliente.edad} años)</span>}
                                        </>
                                    ) : (
                                        sinDato
                                    )}
                                </Dato>
                            </dl>
                        </Seccion>

                        <Seccion
                            titulo="Contactos"
                            accion={
                                editable && (
                                    <button
                                        type="button"
                                        onClick={() => {
                                            setContactoEditado(null);
                                            setModalContacto(true);
                                        }}
                                        className={`${botonSecundario} px-2.5 py-1.5 text-xs`}
                                    >
                                        <Plus className="size-3.5" aria-hidden="true" />
                                        Agregar contacto
                                    </button>
                                )
                            }
                        >
                            {contactos.length === 0 ? (
                                <p className="text-sm text-gray-500">Sin contactos cargados.</p>
                            ) : (
                                <ul className="divide-y divide-gray-100">
                                    {contactos.map((c) => (
                                        <li key={c.id} className="py-3 first:pt-0 last:pb-0">
                                            <div className="flex items-start justify-between gap-2">
                                                <div className="min-w-0">
                                                    <p className="flex flex-wrap items-center gap-1.5 text-xs text-gray-500">
                                                        {c.tipo_texto}
                                                        {c.etiqueta && <span>· {c.etiqueta}</span>}
                                                        {c.principal && (
                                                            <span className="inline-flex items-center gap-0.5 rounded-full bg-brand-50 px-1.5 py-0.5 text-[11px] font-medium text-brand-700">
                                                                <Star className="size-3" aria-hidden="true" />
                                                                Principal
                                                            </span>
                                                        )}
                                                    </p>
                                                    <p className="text-sm font-medium break-all text-gray-800">{c.valor}</p>
                                                    {c.normalizado && c.normalizado.replace(/\D/g, '') !== c.valor.replace(/\D/g, '') && (
                                                        <p className="font-mono text-xs text-gray-500">
                                                            {c.normalizado}
                                                            {c.normalizacion === 'manual' && ' · corregido a mano'}
                                                        </p>
                                                    )}
                                                    {c.observaciones && <p className="text-xs text-gray-500">{c.observaciones}</p>}
                                                    {c.aviso && <p className="mt-0.5 text-xs text-amber-700">{c.aviso}</p>}
                                                </div>
                                                <AccionesContacto acciones={c.acciones} valor={c.valor} />
                                            </div>
                                            {editable && (
                                                <div className="mt-1.5 flex flex-wrap gap-3 text-xs">
                                                    <button
                                                        type="button"
                                                        onClick={() => {
                                                            setContactoEditado(c);
                                                            setModalContacto(true);
                                                        }}
                                                        className="text-brand-600 hover:text-brand-700"
                                                    >
                                                        Editar
                                                    </button>
                                                    {!c.principal && (
                                                        <button
                                                            type="button"
                                                            disabled={procesando}
                                                            onClick={() =>
                                                                enviar(
                                                                    'patch',
                                                                    route('panel.clientes.contactos.principal', {
                                                                        cliente: cliente.id,
                                                                        contacto: c.id,
                                                                    }),
                                                                )
                                                            }
                                                            className="text-brand-600 hover:text-brand-700"
                                                        >
                                                            Hacer principal
                                                        </button>
                                                    )}
                                                    <button
                                                        type="button"
                                                        onClick={() => setContactoAEliminar(c)}
                                                        className="text-gray-500 hover:text-red-600"
                                                    >
                                                        Eliminar
                                                    </button>
                                                </div>
                                            )}
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </Seccion>

                        <Seccion
                            titulo="Datos de facturación"
                            accion={
                                editable && (
                                    <Link
                                        href={route('panel.clientes.edit', cliente.id)}
                                        className="text-xs font-medium text-brand-600 hover:text-brand-700"
                                    >
                                        {fiscal ? 'Editar' : 'Completar'}
                                    </Link>
                                )
                            }
                        >
                            {fiscal ? (
                                <dl className="grid grid-cols-2 gap-3">
                                    <Dato etiqueta={fiscal.tipo_identificacion_texto ?? 'Identificación'}>
                                        {fiscal.numero_identificacion ?? sinDato}
                                    </Dato>
                                    <Dato etiqueta="Condición IVA">{fiscal.condicion_iva_texto ?? sinDato}</Dato>
                                    {fiscal.razon_social && <Dato etiqueta="Razón social">{fiscal.razon_social}</Dato>}
                                    {fiscal.nombre_fiscal && <Dato etiqueta="Nombre fiscal">{fiscal.nombre_fiscal}</Dato>}
                                    {fiscal.domicilio_fiscal && <Dato etiqueta="Domicilio fiscal">{fiscal.domicilio_fiscal}</Dato>}
                                    {(fiscal.localidad || fiscal.provincia) && (
                                        <Dato etiqueta="Localidad">{[fiscal.localidad, fiscal.provincia].filter(Boolean).join(', ')}</Dato>
                                    )}
                                    {fiscal.codigo_postal && <Dato etiqueta="Código postal">{fiscal.codigo_postal}</Dato>}
                                    {fiscal.pais && <Dato etiqueta="País">{fiscal.pais}</Dato>}
                                    {fiscal.email_facturacion && <Dato etiqueta="Correo de facturación">{fiscal.email_facturacion}</Dato>}
                                </dl>
                            ) : (
                                <p className="text-sm text-gray-500">Sin datos de facturación (son opcionales).</p>
                            )}
                        </Seccion>
                    </div>

                    {(movimientos || hayHistorial) && (
                        <div className="lg:col-span-2">
                            <PestanasCliente
                                historial={historial}
                                cuenta={
                                    movimientos && (
                            <Seccion titulo="Cuenta corriente: historial de movimientos" id="historial">
                                <FiltrosPanel
                                    className="mb-4"
                                    activos={[filtros.desde, filtros.hasta, filtros.tipo].filter((v) => v !== '').length}
                                    onLimpiar={() => filtrarHistorial({ desde: '', hasta: '', tipo: '' })}
                                >
                                    <div className="grid grid-cols-2 gap-3 sm:grid-cols-3">
                                        <label className="block">
                                            <span className="mb-1 block text-xs text-gray-500">Desde</span>
                                            <input
                                                type="date"
                                                value={filtros.desde}
                                                onChange={(e) => filtrarHistorial({ desde: e.target.value })}
                                                className={inputClase}
                                            />
                                        </label>
                                        <label className="block">
                                            <span className="mb-1 block text-xs text-gray-500">Hasta</span>
                                            <input
                                                type="date"
                                                value={filtros.hasta}
                                                onChange={(e) => filtrarHistorial({ hasta: e.target.value })}
                                                className={inputClase}
                                            />
                                        </label>
                                        <label className="col-span-2 block sm:col-span-1">
                                            <span className="mb-1 block text-xs text-gray-500">Tipo</span>
                                            <select
                                                value={filtros.tipo}
                                                onChange={(e) => filtrarHistorial({ tipo: e.target.value })}
                                                className={inputClase}
                                            >
                                                <option value="">Todos</option>
                                                {opciones.tipos_movimiento.map((t) => (
                                                    <option key={t.valor} value={t.valor}>
                                                        {t.texto}
                                                    </option>
                                                ))}
                                            </select>
                                        </label>
                                    </div>
                                </FiltrosPanel>

                                {movimientos.data.length === 0 ? (
                                    <p className="py-6 text-center text-sm text-gray-500">
                                        {hayFiltros ? 'No hay movimientos con estos filtros.' : 'Todavía no hay movimientos en la cuenta corriente.'}
                                    </p>
                                ) : (
                                    <ul className="divide-y divide-gray-100">
                                        {movimientos.data.map((m) => (
                                            <li key={m.id} className={`flex items-start gap-3 py-3 ${m.revertido_por ? 'opacity-60' : ''}`}>
                                                <div className="min-w-0 flex-1">
                                                    <p className="flex flex-wrap items-center gap-1.5 text-xs text-gray-500">
                                                        <span className="tabular-nums">{m.fecha}</span>
                                                        <span className="rounded-full bg-gray-100 px-2 py-0.5 font-medium text-gray-700">
                                                            {m.tipo_texto}
                                                        </span>
                                                        {m.revertido_por && (
                                                            <span className="rounded-full bg-amber-50 px-2 py-0.5 font-medium text-amber-700">
                                                                Revertido por #{m.revertido_por}
                                                            </span>
                                                        )}
                                                        <span className="text-gray-400">#{m.id}</span>
                                                    </p>
                                                    <p
                                                        className={`text-sm font-medium break-words text-gray-800 ${m.revertido_por ? 'line-through decoration-gray-400' : ''}`}
                                                    >
                                                        {m.concepto}
                                                    </p>
                                                    {m.observaciones && (
                                                        <p className="text-xs break-words whitespace-pre-line text-gray-500">{m.observaciones}</p>
                                                    )}
                                                    <p className="text-[11px] text-gray-400">
                                                        Registrado por {m.usuario ?? '—'} el {m.registrado}
                                                        {m.origen_texto && m.origen_enlace ? (
                                                            <>
                                                                {' · Origen: '}
                                                                <Link href={m.origen_enlace} className="font-medium text-brand-600 hover:underline">
                                                                    {m.origen_texto}
                                                                </Link>
                                                            </>
                                                        ) : (
                                                            m.origen && ` · Origen: ${m.origen}`
                                                        )}
                                                    </p>
                                                    {activo && m.puede_revertir && puede('cuentas.anular') && (
                                                        <button
                                                            type="button"
                                                            onClick={() => setARevertir(m)}
                                                            className="mt-1 text-xs text-gray-500 hover:text-red-600"
                                                        >
                                                            Revertir
                                                        </button>
                                                    )}
                                                </div>
                                                <div className="shrink-0 text-right">
                                                    <p
                                                        className={`text-sm font-semibold whitespace-nowrap tabular-nums ${m.signo > 0 ? 'text-green-700' : 'text-red-600'}`}
                                                    >
                                                        {m.signo > 0 ? '+' : '−'}
                                                        {moneda(m.importe)}
                                                    </p>
                                                    <p className="text-xs whitespace-nowrap text-gray-500 tabular-nums">
                                                        Saldo {moneda(m.saldo_resultante)}
                                                    </p>
                                                </div>
                                            </li>
                                        ))}
                                    </ul>
                                )}

                                {movimientos.last_page > 1 && (
                                    <div className="mt-4 flex items-center justify-between gap-2 border-t border-gray-100 pt-4">
                                        <button
                                            type="button"
                                            disabled={movimientos.current_page <= 1}
                                            onClick={() => filtrarHistorial({ page: movimientos.current_page - 1 })}
                                            className="rounded-lg border border-gray-300 px-3 py-1.5 text-sm text-gray-700 hover:bg-gray-50 disabled:opacity-40"
                                        >
                                            Anteriores
                                        </button>
                                        <span className="text-sm text-gray-600">
                                            Página {movimientos.current_page} de {movimientos.last_page}
                                        </span>
                                        <button
                                            type="button"
                                            disabled={movimientos.current_page >= movimientos.last_page}
                                            onClick={() => filtrarHistorial({ page: movimientos.current_page + 1 })}
                                            className="rounded-lg border border-gray-300 px-3 py-1.5 text-sm text-gray-700 hover:bg-gray-50 disabled:opacity-40"
                                        >
                                            Siguientes
                                        </button>
                                    </div>
                                )}
                                <p className="mt-3 text-xs text-gray-400">
                                    Saldo positivo = dinero a favor del cliente · negativo = deuda. Los movimientos no se editan ni se borran: se
                                    revierten.
                                </p>
                            </Seccion>
                                    )
                                }
                            />
                        </div>
                    )}
                </div>

                {avisos_ingreso && (
                    <Seccion titulo="Avisarle cuando entre" id="avisos-ingreso">
                        <ListaAvisos avisos={avisos_ingreso} puedeCancelar={editable} />
                        {editable && (
                            <div className="mt-3">
                                <AnotarAviso clienteId={cliente.id} />
                            </div>
                        )}
                    </Seccion>
                )}

                <Seccion
                    titulo="Observaciones"
                    accion={
                        editable && (
                            <Link href={route('panel.clientes.edit', cliente.id)} className="text-xs font-medium text-brand-600 hover:text-brand-700">
                                Editar
                            </Link>
                        )
                    }
                >
                    {cliente.observaciones ? (
                        <p className="text-sm break-words whitespace-pre-line text-gray-700">{cliente.observaciones}</p>
                    ) : (
                        <p className="text-sm text-gray-500">Sin observaciones.</p>
                    )}
                </Seccion>
            </div>

            {cuenta && (
                <ModalMovimiento
                    abierto={movimientoNuevo !== null}
                    clienteId={cliente.id}
                    tipo={movimientoNuevo ?? ultimoTipo}
                    ahora={ahora}
                    cuenta={cuenta}
                    medios={medios_pago}
                    cuentas={cuentas_cobro}
                    onClose={() => setMovimientoNuevo(null)}
                />
            )}
            <ModalReversion clienteId={cliente.id} movimiento={aRevertir} onClose={() => setARevertir(null)} />
            <ModalContacto
                abierto={modalContacto}
                clienteId={cliente.id}
                contacto={contactoEditado}
                esPrimero={contactos.length === 0}
                tipos={opciones.tipos_contacto}
                onClose={() => setModalContacto(false)}
            />
            <ModalConfirmar
                abierto={contactoAEliminar !== null}
                titulo="Eliminar contacto"
                textoBoton="Eliminar contacto"
                peligro
                procesando={procesando}
                onClose={() => setContactoAEliminar(null)}
                onConfirmar={() =>
                    contactoAEliminar &&
                    enviar('delete', route('panel.clientes.contactos.destroy', { cliente: cliente.id, contacto: contactoAEliminar.id }), () =>
                        setContactoAEliminar(null),
                    )
                }
            >
                <p>
                    ¿Eliminar{' '}
                    <span className="font-semibold">
                        {contactoAEliminar?.tipo_texto}: {contactoAEliminar?.valor}
                    </span>
                    ?{contactoAEliminar?.principal && ' Era el principal: pasa a serlo el siguiente contacto.'}
                </p>
            </ModalConfirmar>
            <ModalConfirmar
                abierto={confirmarBaja}
                titulo="Dar de baja al cliente"
                textoBoton="Dar de baja"
                peligro
                procesando={procesando}
                onClose={() => setConfirmarBaja(false)}
                onConfirmar={() => enviar('delete', route('panel.clientes.destroy', cliente.id))}
            >
                <p>
                    <span className="font-semibold">{cliente.nombre_completo}</span> deja de aparecer en el listado de clientes activos.
                </p>
                <p>
                    No se borra nada: se conservan sus contactos, sus datos de facturación y todo el historial de la cuenta corriente. Se puede
                    restaurar.
                </p>
                {cuenta && cuenta.estado !== 'sin_movimientos' && cuenta.estado !== 'al_dia' && (
                    <p className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-amber-800">
                        Atención: el cliente tiene saldo pendiente ({textoSaldo(cuenta)}).
                    </p>
                )}
            </ModalConfirmar>
        </AdminLayout>
    );
}
