/**
 * Caja (/panel/finanzas/caja) — etapa 19A.
 *
 * Libro de movimientos de dinero: saldos por medio, filtros (fechas, medio, tipo, usuario),
 * entradas y salidas del período y alta de ingresos, ajustes y transferencias manuales. Los
 * movimientos no se editan ni se borran: se anulan con una reversión que queda a la vista.
 *
 * Vista normal: resumen del período (ingresos reales, costos de repuestos, mercadería y gastos,
 * resultado) y solo los movimientos vigentes. MODO AVATAR: todos los registros, uno por uno, con
 * eliminar (reversión por su módulo) y recuperar.
 */
import { Link, router, useForm, usePage } from '@inertiajs/react';
import { ArrowLeftRight, Plus } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { AvisoExito, botonPrimario, botonSecundario, Campo, inputClase, Modal } from '@/components/clientes/ui';
import { AvisoDemo, Importe, ModalMotivo, Opciones, Paginacion, PestanasFinanzas, SelectorPeriodo } from '@/components/finanzas/Comun';
import Filtros from '@/components/ui/Filtros';
import BuscadorVentas from '@/components/ventas/BuscadorVentas';
import AdminLayout from '@/layouts/AdminLayout';
import { SoloAvanzado, useAvanzado } from '@/lib/modo';
import { usePuede } from '@/lib/permisos';
import { moneda } from '@/types/clientes';
import type { MovimientoCaja, Opcion, ResumenCaja, RetiroEnCaja, SaldoMedio } from '@/types/finanzas';
import type { Paginado } from '@/types/inventario';
import { soloImporte } from '@/lib/importe';
import { CamposDivisa, cotizacionPropuesta, enMoneda } from '@/components/finanzas/Divisa';
import type { DivisaOpcion } from '@/components/finanzas/Divisa';
import { ModalTransferir } from '@/components/finanzas/cuentas/ModalesMovimiento';

type Filtro = { desde: string; hasta: string; medio: string; tipo: string; usuario: string; anulados: string; cuenta: string };
/** Saldo actual de una cuenta (o «Sin cuenta» de un medio: id «sin»). */
/** Saldo en la moneda de la cuenta: pesos o, en una cuenta en divisa, la cantidad en la divisa (sin convertir). */
type SaldoCuenta = { id: number | 'sin'; nombre: string; color: string | null; medio: string; saldo: string; sistema: boolean; moneda: string };
type RegistroJornada = {
    id: number;
    accion: string;
    texto: string;
    /** Día de la jornada y momento en que se hizo. */
    jornada: string;
    fecha: string;
    usuario: string | null;
    motivo: string | null;
    esperado: string | null;
    contado: string | null;
    diferencia: string | null;
    cuentas: { id: string; nombre: string; esperado: string; contado: string; diferencia: string }[];
    /** Ajustes de caja que registró (también figuran como movimientos). */
    ajustes: number;
};
type CuentaOpcion = Opcion & { medio: string; moneda?: string };
type Props = {
    filtros: Filtro;
    movimientos: Paginado<MovimientoCaja>;
    totales: { entradas: string; salidas: string };
    /** Entradas y salidas del período en cada divisa, en su moneda (no se suman a los pesos). */
    totales_divisas?: { moneda: string; entradas: string; salidas: string }[];
    resumen: ResumenCaja;
    saldos: SaldoMedio[];
    cuentas: SaldoCuenta[];
    opciones: { medios: Opcion[]; tipos: Opcion[]; usuarios: Opcion[]; cuentas: CuentaOpcion[]; cuentas_filtro: Opcion[]; divisas?: DivisaOpcion[] };
    /** Aperturas y cierres de Caja del día en el período. */
    jornadas?: RegistroJornada[];
    ahora: string;
    demo: boolean;
};

const ESTADO = {
    vigente: null,
    revertido: { texto: 'Anulado', clase: 'bg-gray-100 text-gray-600' },
    reversion: { texto: 'Reversión', clase: 'bg-amber-50 text-amber-800' },
} as const;

export default function Caja({ filtros, movimientos, totales, totales_divisas = [], resumen, saldos, cuentas, opciones, jornadas = [], ahora, demo }: Props) {
    const puede = usePuede();
    const avatarActivo = Boolean(usePage().props.avatar?.activo);
    const [intervenir, setIntervenir] = useState<{ movimiento: MovimientoCaja; accion: AccionAvatar } | null>(null);
    // Etapa 20: en modo simple, solo el filtro por medio y sin ajustes de arqueo (los permisos no cambian).
    const avanzado = useAvanzado();
    const [alta, setAlta] = useState<null | 'ingreso' | 'ajuste' | 'transferencia'>(null);
    const [anular, setAnular] = useState<MovimientoCaja | null>(null);
    const aplicar = (c: Partial<Filtro> & { page?: number }) =>
        router.get(route('panel.finanzas.caja'), { ...filtros, ...c }, { preserveScroll: true, replace: true });
    const activos = [filtros.medio, filtros.tipo, filtros.usuario, filtros.cuenta].filter(Boolean).length;
    const total = saldos.reduce((a, s) => a + Number(s.saldo), 0);
    // Con dos o más cuentas activas se transfiere entre cuentas (como en Finanzas › Cuentas); si no, entre medios.
    const entreCuentas = opciones.cuentas.length >= 2;

    return (
        <AdminLayout title="Caja">
            <PestanasFinanzas actual="panel.finanzas.caja" />
            <AvisoDemo demo={demo} />
            <AvisoExito />
            {puede('ventas.ver') && <BuscadorVentas />}

            <section aria-labelledby="saldos" className="mb-4 rounded-2xl border border-gray-200 bg-white p-4">
                <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                    <h2 id="saldos" className="text-sm font-semibold text-gray-800">
                        {cuentas.length > 0 ? 'Saldo actual por cuenta' : 'Saldo actual por medio'}
                    </h2>
                    {puede('finanzas.registrar') && (
                        <div className="flex flex-wrap gap-2">
                            <button type="button" className={botonPrimario} onClick={() => setAlta('ingreso')}>
                                <Plus className="size-4" aria-hidden /> Ingreso
                            </button>
                            <button type="button" className={botonSecundario} onClick={() => setAlta('transferencia')}>
                                <ArrowLeftRight className="size-4" aria-hidden /> {entreCuentas ? 'Transferir entre cuentas' : 'Transferir entre medios'}
                            </button>
                            <SoloAvanzado>
                                <button type="button" className={botonSecundario} onClick={() => setAlta('ajuste')}>
                                    Ajuste (arqueo)
                                </button>
                            </SoloAvanzado>
                        </div>
                    )}
                </div>
                {cuentas.length > 0 ? (
                    <>
                        <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5">
                            {cuentas.map((c) => {
                                const valor = String(c.id);
                                const elegida = filtros.cuenta === valor;
                                return (
                                    <button
                                        key={`${valor}-${c.medio}`}
                                        type="button"
                                        onClick={() => aplicar({ cuenta: elegida ? '' : valor, page: 1 })}
                                        aria-pressed={elegida}
                                        title={elegida ? 'Ver todas las cuentas' : `Ver solo los movimientos de ${c.nombre}`}
                                        className={`rounded-xl border px-3 py-2 text-left ${elegida ? 'border-brand-400 bg-brand-50' : 'border-gray-100 bg-gray-50 hover:border-gray-300'}`}
                                    >
                                        <span className="flex items-center gap-1.5 truncate text-xs text-gray-700">
                                            <span className="size-2.5 shrink-0 rounded-full" style={{ backgroundColor: c.color ?? '#9ca3af' }} aria-hidden />
                                            <span className="truncate font-medium">{c.nombre}</span>
                                        </span>
                                        <span className="block text-[11px] text-gray-500">{c.medio}</span>
                                        <span className={`block text-lg font-semibold tabular-nums ${Number(c.saldo) < 0 ? 'text-red-700' : 'text-gray-800'}`}>
                                            {enMoneda(c.moneda, c.saldo)}
                                        </span>
                                    </button>
                                );
                            })}
                        </div>
                        <p className="mt-2 text-xs text-gray-600">
                            {saldos.map((s) => `${s.nombre} ${moneda(s.saldo)}`).join(' · ')}
                            {saldos.length > 0 && ' · '}
                            <span className="font-semibold text-brand-800">Total {moneda(total.toFixed(2))}</span>
                            {cuentas.some((c) => c.moneda !== 'ARS') && (
                                <span className="text-gray-500">
                                    {' '}
                                    · Además, en divisa:{' '}
                                    {Object.entries(
                                        cuentas
                                            .filter((c) => c.moneda !== 'ARS')
                                            .reduce<Record<string, number>>((a, c) => ({ ...a, [c.moneda]: (a[c.moneda] ?? 0) + Number(c.saldo) }), {}),
                                    )
                                        .map(([codigo, saldo]) => enMoneda(codigo, saldo.toFixed(2)))
                                        .join(' · ')}{' '}
                                    (no se suma a los pesos)
                                </span>
                            )}
                        </p>
                    </>
                ) : saldos.length === 0 ? (
                    <p className="text-sm text-gray-500">Todavía no hay movimientos de caja.</p>
                ) : (
                    <dl className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5">
                        {saldos.map((s) => (
                            <div key={s.medio || 'sin'} className="rounded-xl border border-gray-100 bg-gray-50 px-3 py-2">
                                <dt className="truncate text-xs text-gray-600">{s.nombre}</dt>
                                <dd className={`text-lg font-semibold tabular-nums ${Number(s.saldo) < 0 ? 'text-red-700' : 'text-gray-800'}`}>
                                    {moneda(s.saldo)}
                                </dd>
                            </div>
                        ))}
                        <div className="rounded-xl border border-brand-100 bg-brand-50 px-3 py-2">
                            <dt className="text-xs text-brand-700">Total</dt>
                            <dd className="text-lg font-semibold text-brand-800 tabular-nums">{moneda(total.toFixed(2))}</dd>
                        </div>
                    </dl>
                )}
            </section>

            <SelectorPeriodo ruta="panel.finanzas.caja" filtros={filtros} />

            <ResumenPeriodo resumen={resumen} />

            <AperturasCierres jornadas={jornadas} />

            {avatarActivo && (
                <p className="mb-3 rounded-xl border border-fuchsia-200 bg-fuchsia-50 px-4 py-2 text-sm text-fuchsia-800">
                    MODO AVATAR: se ven todos los registros, uno por uno. Eliminar no borra: revierte el movimiento por su módulo (caja, cuenta
                    corriente y contabilidad quedan al día) y queda en el historial de intervenciones. Lo eliminado se puede recuperar.
                </p>
            )}

            <div className="rounded-2xl border border-gray-200 bg-white">
                <div className="flex flex-col gap-3 border-b border-gray-200 p-4">
                    <Filtros activos={activos} onLimpiar={() => aplicar({ medio: '', tipo: '', usuario: '', cuenta: '' })}>
                        <div className="grid gap-3 sm:grid-cols-3">
                            <Campo label="Medio">
                                <select value={filtros.medio} onChange={(e) => aplicar({ medio: e.target.value })} className={inputClase}>
                                    <Opciones opciones={[...opciones.medios, { valor: 'sin', texto: 'Sin medio (histórico)' }]} vacia="Todos" />
                                </select>
                            </Campo>
                            {opciones.cuentas_filtro.length > 1 && (
                                <Campo label="Cuenta">
                                    <select value={filtros.cuenta} onChange={(e) => aplicar({ cuenta: e.target.value, page: 1 })} className={inputClase}>
                                        <Opciones opciones={opciones.cuentas_filtro} vacia="Todas" />
                                    </select>
                                </Campo>
                            )}
                            {avanzado && (
                                <>
                                    <Campo label="Tipo">
                                        <select value={filtros.tipo} onChange={(e) => aplicar({ tipo: e.target.value })} className={inputClase}>
                                            <Opciones opciones={opciones.tipos} vacia="Todos" />
                                        </select>
                                    </Campo>
                                    <Campo label="Usuario">
                                        <select value={filtros.usuario} onChange={(e) => aplicar({ usuario: e.target.value })} className={inputClase}>
                                            <Opciones opciones={opciones.usuarios} vacia="Todos" />
                                        </select>
                                    </Campo>
                                </>
                            )}
                        </div>
                    </Filtros>
                    {!avatarActivo && (
                        <label className="inline-flex items-center gap-2 text-sm text-gray-700">
                            <input
                                type="checkbox"
                                checked={filtros.anulados === '1'}
                                onChange={(e) => aplicar({ anulados: e.target.checked ? '1' : '' })}
                                className="rounded border-gray-300"
                            />
                            Incluir anulados y sus reversiones
                        </label>
                    )}
                    <p className="flex flex-wrap gap-x-4 gap-y-1 text-sm text-gray-700">
                        <span>
                            Entradas: <strong className="text-emerald-700 tabular-nums">{moneda(totales.entradas)}</strong>
                        </span>
                        <span>
                            Salidas: <strong className="text-red-700 tabular-nums">{moneda(totales.salidas)}</strong>
                        </span>
                        <span>
                            Neto: <strong className="tabular-nums">{moneda((Number(totales.entradas) - Number(totales.salidas)).toFixed(2))}</strong>
                        </span>
                        <span className="text-xs text-gray-500">(en pesos; incluye transferencias entre medios y reversiones)</span>
                    </p>
                    {totales_divisas.map((t) => (
                        <p key={t.moneda} className="flex flex-wrap gap-x-4 gap-y-1 text-sm text-gray-700">
                            <span>
                                {t.moneda}, entradas: <strong className="text-emerald-700 tabular-nums">{enMoneda(t.moneda, t.entradas)}</strong>
                            </span>
                            <span>
                                Salidas: <strong className="text-red-700 tabular-nums">{enMoneda(t.moneda, t.salidas)}</strong>
                            </span>
                        </p>
                    ))}
                </div>

                {movimientos.data.length === 0 ? (
                    <p className="p-6 text-center text-sm text-gray-500">No hay movimientos con estos filtros.</p>
                ) : (
                    <ul className="divide-y divide-gray-100">
                        {movimientos.data.map((m) => {
                            const est = ESTADO[m.estado];
                            return (
                                <li
                                    key={m.id}
                                    className={`flex flex-col gap-1 px-4 py-3 sm:flex-row sm:items-center sm:justify-between ${m.estado === 'revertido' ? 'opacity-70' : ''}`}
                                >
                                    <div className="min-w-0">
                                        <p className="text-sm font-medium text-gray-800">
                                            {m.venta?.abrible ? (
                                                <Link
                                                    href={
                                                        m.venta.eliminada
                                                            ? route('panel.avatar.show', { modulo: 'venta', id: m.venta.id })
                                                            : route('panel.ventas.show', m.venta.id)
                                                    }
                                                    className="text-brand-700 hover:underline"
                                                    title={m.venta.eliminada ? `Abrir ${m.venta.numero} en el Modo avatar (está en la papelera)` : `Abrir la venta ${m.venta.numero}`}
                                                >
                                                    {m.concepto}
                                                </Link>
                                            ) : (
                                                m.concepto
                                            )}
                                            {m.venta?.eliminada && (
                                                <span className="ml-2 rounded bg-fuchsia-50 px-1.5 py-0.5 text-[11px] font-medium text-fuchsia-700">
                                                    Venta en la papelera
                                                </span>
                                            )}
                                            {est && (
                                                <span className={`ml-2 rounded px-1.5 py-0.5 text-[11px] font-medium ${est.clase}`}>{est.texto}</span>
                                            )}
                                            {m.sin_orden && (
                                                <span
                                                    title="La orden de este cobro está en la papelera o ya no existe. Se revierte desde Modo Avatar."
                                                    className="ml-2 rounded bg-amber-100 px-1.5 py-0.5 text-[11px] font-medium text-amber-800"
                                                >
                                                    Orden eliminada
                                                </span>
                                            )}
                                            {m.avatar?.eliminado && (
                                                <span className="ml-2 rounded bg-fuchsia-100 px-1.5 py-0.5 text-[11px] font-medium text-fuchsia-800">
                                                    Eliminado en MODO AVATAR
                                                </span>
                                            )}
                                            {m.historico && (
                                                <span className="ml-2 rounded bg-gray-100 px-1.5 py-0.5 text-[11px] text-gray-600">Histórico</span>
                                            )}
                                            {cuentas.length > 0 && <DistintivoCuenta nombre={m.cuenta ?? null} color={m.cuenta_color ?? null} />}
                                        </p>
                                        <p className="text-xs text-gray-500">
                                            {m.fecha} · {m.tipo_texto} · {m.medio}
                                            {cuentas.length === 0 && m.cuenta && ` · ${m.cuenta}`}
                                            {m.usuario && ` · ${m.usuario}`}
                                        </p>
                                        {m.observaciones && <p className="text-xs text-gray-600">{m.observaciones}</p>}
                                        {m.retiro && <DetalleRetiro retiro={m.retiro} />}
                                    </div>
                                    <div className="flex shrink-0 items-center gap-3">
                                        <div className="text-right">
                                            <Importe valor={m.importe} signo={m.sentido} fuerte />
                                            {m.divisa && (
                                                <p className="text-[11px] text-gray-500 tabular-nums">
                                                    {enMoneda(m.divisa.moneda, m.divisa.cantidad)} · cot. {moneda(m.divisa.cotizacion)}
                                                </p>
                                            )}
                                        </div>
                                        {avatarActivo && m.avatar && <AccionesAvatar movimiento={m} onAccion={(accion) => setIntervenir({ movimiento: m, accion })} />}
                                        {!avatarActivo && m.anulable && puede('finanzas.anular') && (
                                            <button
                                                type="button"
                                                onClick={() => setAnular(m)}
                                                className="text-xs font-medium text-red-700 hover:underline"
                                            >
                                                Anular
                                            </button>
                                        )}
                                    </div>
                                </li>
                            );
                        })}
                    </ul>
                )}
                <Paginacion datos={movimientos} onPagina={(page) => aplicar({ page })} />
            </div>

            {intervenir && intervenir.accion === 'mover' && (
                <ModalMoverCuenta movimiento={intervenir.movimiento} cuentas={opciones.cuentas} onClose={() => setIntervenir(null)} />
            )}
            {intervenir && intervenir.accion !== 'mover' && (
                <ModalAvatarCaja movimiento={intervenir.movimiento} accion={intervenir.accion} onClose={() => setIntervenir(null)} />
            )}
            {alta === 'transferencia' && entreCuentas && (
                <ModalTransferir
                    cuentas={opciones.cuentas.map((c) => ({ valor: c.valor, texto: c.texto, moneda: c.moneda ?? 'ARS' }))}
                    divisas={opciones.divisas ?? []}
                    onClose={() => setAlta(null)}
                />
            )}
            {alta && !(alta === 'transferencia' && entreCuentas) && (
                <ModalAlta
                    tipo={alta}
                    medios={opciones.medios}
                    cuentas={opciones.cuentas}
                    divisas={opciones.divisas ?? []}
                    ahora={ahora}
                    onClose={() => setAlta(null)}
                />
            )}
            {anular && (
                <ModalMotivo
                    abierto
                    titulo="Anular movimiento"
                    url={route('panel.finanzas.caja.anular', anular.id)}
                    boton="Anular"
                    onClose={() => setAnular(null)}
                    texto={
                        <p>
                            «{anular.concepto}» por {moneda(anular.importe)}. Se registra un movimiento inverso (reversión) con tu usuario: el
                            original queda a la vista como anulado.
                        </p>
                    }
                />
            )}
        </AdminLayout>
    );
}

function ModalAlta({
    tipo,
    medios,
    cuentas,
    divisas,
    ahora,
    onClose,
}: {
    tipo: 'ingreso' | 'ajuste' | 'transferencia';
    medios: Opcion[];
    cuentas: CuentaOpcion[];
    divisas: DivisaOpcion[];
    ahora: string;
    onClose: () => void;
}) {
    const form = useForm({
        tipo,
        importe: '',
        // Cuenta (opcional): sin elegir, va a la cuenta por defecto del medio. Una cuenta en divisa pide cantidad y cotización.
        cuenta_financiera_id: '',
        importe_moneda: '',
        cotizacion: '',
        medio: medios[0]?.valor ?? '',
        medio_destino: medios[1]?.valor ?? '',
        sentido: 1,
        concepto: '',
        observaciones: '',
        fecha: ahora,
    });
    const titulo = { ingreso: 'Ingreso de dinero', ajuste: 'Ajuste de caja (arqueo)', transferencia: 'Transferencia entre medios' }[tipo];
    const cuenta = cuentas.find((c) => c.valor === form.data.cuenta_financiera_id);
    const divisa = cuenta?.moneda && cuenta.moneda !== 'ARS' ? cuenta.moneda : null;
    const elegirCuenta = (valor: string) => {
        const c = cuentas.find((x) => x.valor === valor);
        form.setData((d) => ({
            ...d,
            cuenta_financiera_id: valor,
            medio: c?.medio ?? d.medio,
            importe_moneda: '',
            cotizacion: c?.moneda && c.moneda !== 'ARS' ? cotizacionPropuesta(divisas, c.moneda) : '',
        }));
    };
    // En una transferencia, «Hacia» nunca ofrece el medio de origen.
    const elegirMedio = (valor: string) =>
        form.setData((d) => ({
            ...d,
            medio: valor,
            medio_destino: d.medio_destino === valor ? (medios.find((m) => m.valor !== valor)?.valor ?? '') : d.medio_destino,
        }));
    const enviar = () => form.post(route('panel.finanzas.caja.store'), { preserveScroll: true, onSuccess: onClose });
    return (
        <Modal abierto titulo={titulo} onClose={onClose}>
            <div className="space-y-3">
                {tipo === 'ingreso' && (
                    <p className="text-xs text-gray-600">
                        Dinero que entra sin ser un cobro de venta u orden (por ejemplo, un aporte o un ingreso extraordinario).
                    </p>
                )}
                {tipo === 'ajuste' && (
                    <p className="text-xs text-gray-600">Diferencia encontrada al contar la caja: sobrante (entra) o faltante (sale).</p>
                )}
                {tipo === 'transferencia' && (
                    <p className="text-xs text-gray-600">
                        Mueve dinero de un medio a otro (por ejemplo, depositar efectivo en la cuenta). No es ingreso ni egreso.
                    </p>
                )}
                <div className="grid gap-3 sm:grid-cols-2">
                    {tipo !== 'transferencia' && cuentas.length > 0 && (
                        <Campo label="Cuenta" error={form.errors.cuenta_financiera_id}>
                            <select value={form.data.cuenta_financiera_id} onChange={(e) => elegirCuenta(e.target.value)} className={inputClase}>
                                <option value="">La cuenta por defecto del medio</option>
                                {cuentas.map((c) => (
                                    <option key={c.valor} value={c.valor}>
                                        {c.texto}
                                        {c.moneda && c.moneda !== 'ARS' ? ` (${c.moneda})` : ''}
                                    </option>
                                ))}
                            </select>
                        </Campo>
                    )}
                    {divisa ? (
                        <CamposDivisa
                            codigo={divisa}
                            cantidad={form.data.importe_moneda}
                            cotizacion={form.data.cotizacion}
                            onCantidad={(v) => form.setData('importe_moneda', v)}
                            onCotizacion={(v) => form.setData('cotizacion', v)}
                            errores={{ cantidad: form.errors.importe_moneda, cotizacion: form.errors.cotizacion, importe: form.errors.importe }}
                        />
                    ) : (
                        <Campo label="Importe" error={form.errors.importe}>
                            <input
                                inputMode="decimal"
                                value={form.data.importe}
                                onChange={(e) => form.setData('importe', soloImporte(e.target.value))}
                                className={inputClase}
                                placeholder="0,00"
                            />
                        </Campo>
                    )}
                    <Campo label="Fecha y hora" error={form.errors.fecha}>
                        <input
                            type="datetime-local"
                            value={form.data.fecha}
                            max={ahora}
                            onChange={(e) => form.setData('fecha', e.target.value)}
                            className={inputClase}
                        />
                    </Campo>
                    {!cuenta && (
                        <Campo label={tipo === 'transferencia' ? 'Desde' : 'Medio'} error={form.errors.medio}>
                            <select value={form.data.medio} onChange={(e) => elegirMedio(e.target.value)} className={inputClase}>
                                <Opciones opciones={medios} />
                            </select>
                        </Campo>
                    )}
                    {tipo === 'transferencia' && (
                        <Campo label="Hacia" error={form.errors.medio_destino}>
                            <select
                                value={form.data.medio_destino}
                                onChange={(e) => form.setData('medio_destino', e.target.value)}
                                className={inputClase}
                            >
                                <Opciones opciones={medios.filter((m) => m.valor !== form.data.medio)} />
                            </select>
                        </Campo>
                    )}
                    {tipo === 'ajuste' && (
                        <Campo label="Tipo de diferencia" error={form.errors.sentido}>
                            <select
                                value={form.data.sentido}
                                onChange={(e) => form.setData('sentido', Number(e.target.value))}
                                className={inputClase}
                            >
                                <option value={1}>Sobrante (entra)</option>
                                <option value={-1}>Faltante (sale)</option>
                            </select>
                        </Campo>
                    )}
                </div>
                {tipo !== 'transferencia' && (
                    <Campo label="Concepto" error={form.errors.concepto}>
                        <input
                            value={form.data.concepto}
                            onChange={(e) => form.setData('concepto', e.target.value)}
                            className={inputClase}
                            maxLength={190}
                        />
                    </Campo>
                )}
                <Campo label={tipo === 'ajuste' ? 'Motivo del ajuste' : 'Observaciones (opcional)'} error={form.errors.observaciones}>
                    <input
                        value={form.data.observaciones}
                        onChange={(e) => form.setData('observaciones', e.target.value)}
                        className={inputClase}
                        maxLength={500}
                    />
                </Campo>
                <div className="flex flex-col-reverse gap-2 pt-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="button" onClick={enviar} disabled={form.processing} className={botonPrimario}>
                        {form.processing ? 'Guardando…' : 'Registrar'}
                    </button>
                </div>
            </div>
        </Modal>
    );
}

/** Resumen del período: ingresos reales, costos de repuestos, mercadería y gastos, y el resultado. */
function ResumenPeriodo({ resumen }: { resumen: ResumenCaja }) {
    const grupo = (clave: ResumenCaja['grupos'][number]['clave']) => resumen.grupos.find((g) => g.clave === clave);
    const ingresos = grupo('ingresos_reales');
    const costos = grupo('costos');
    const visibles = resumen.grupos.filter((g) => Number(g.entradas) !== 0 || Number(g.salidas) !== 0);
    return (
        <section aria-labelledby="resumen-caja" className="mb-4 rounded-2xl border border-gray-200 bg-white p-4">
            <h2 id="resumen-caja" className="mb-3 text-sm font-semibold text-gray-800">
                Resumen del período
            </h2>
            <dl className="grid gap-3 sm:grid-cols-3">
                <div className="rounded-xl border border-emerald-100 bg-emerald-50 px-3 py-2">
                    <dt className="text-xs text-emerald-800">Ingresos reales (cobros)</dt>
                    <dd className="text-lg font-semibold text-emerald-800 tabular-nums">{moneda(ingresos?.neto ?? '0')}</dd>
                </div>
                <div className="rounded-xl border border-red-100 bg-red-50 px-3 py-2">
                    <dt className="text-xs text-red-800">Costos de repuestos, mercadería y gastos</dt>
                    <dd className="text-lg font-semibold text-red-800 tabular-nums">{moneda(Math.abs(Number(costos?.neto ?? 0)).toFixed(2))}</dd>
                </div>
                <div className="rounded-xl border border-brand-100 bg-brand-50 px-3 py-2">
                    <dt className="text-xs text-brand-700">Resultado del período (entradas − salidas)</dt>
                    <dd className={`text-lg font-semibold tabular-nums ${Number(resumen.resultado) < 0 ? 'text-red-700' : 'text-brand-800'}`}>
                        {moneda(resumen.resultado)}
                    </dd>
                </div>
            </dl>
            {visibles.length > 0 && (
                <ul className="mt-3 divide-y divide-gray-100 text-sm">
                    {visibles.map((g) => (
                        <li key={g.clave} className="py-2">
                            <div className="flex items-center justify-between gap-3">
                                <span className="text-gray-700">{g.texto}</span>
                                <Importe valor={g.neto} />
                            </div>
                            {g.clave === 'cobros_eliminadas' && (
                                <p className="text-xs text-amber-700">
                                    Cobros de órdenes que están en la papelera o ya no existen: no cuentan como ingresos reales, pero siguen en el
                                    saldo hasta que se reviertan desde MODO AVATAR.
                                </p>
                            )}
                            {g.detalle.length > 0 && (
                                <ul className="mt-1 space-y-0.5 pl-4 text-xs text-gray-600">
                                    {g.detalle.map((d) => (
                                        <li key={d.texto} className="flex justify-between gap-3">
                                            <span>{d.texto}</span>
                                            <Importe valor={d.neto} />
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </li>
                    ))}
                </ul>
            )}
            <p className="mt-2 text-xs text-gray-500">Lo anulado se compensa con su reversión dentro de cada grupo.</p>
        </section>
    );
}

type AccionAvatar = 'eliminar' | 'recuperar' | 'mover';

function AccionesAvatar({ movimiento, onAccion }: { movimiento: MovimientoCaja; onAccion: (a: AccionAvatar) => void }) {
    const av = movimiento.avatar;
    if (!av || movimiento.estado === 'reversion') return null;
    if (movimiento.estado === 'vigente') {
        return (
            <>
                {av.bloqueo_mover === null && (
                    <button type="button" onClick={() => onAccion('mover')} className="text-xs font-medium text-fuchsia-700 hover:underline">
                        Cambiar cuenta
                    </button>
                )}
                {av.bloqueo_eliminar ? (
                    <span title={av.bloqueo_eliminar} className="cursor-help text-xs text-gray-400">
                        No se elimina
                    </span>
                ) : (
                    <button type="button" onClick={() => onAccion('eliminar')} className="text-xs font-medium text-red-700 hover:underline">
                        Eliminar
                    </button>
                )}
            </>
        );
    }
    return av.bloqueo_recuperar ? (
        <span title={av.bloqueo_recuperar} className="cursor-help text-xs text-gray-400">
            No se recupera
        </span>
    ) : (
        <button type="button" onClick={() => onAccion('recuperar')} className="text-xs font-medium text-fuchsia-700 hover:underline">
            Recuperar
        </button>
    );
}

/** MODO AVATAR: pasa un cobro o una devolución a otra cuenta del mismo medio (revierte y registra uno igual). */
function ModalMoverCuenta({
    movimiento,
    cuentas,
    onClose,
}: {
    movimiento: MovimientoCaja;
    cuentas: CuentaOpcion[];
    onClose: () => void;
}) {
    const actual = movimiento.avatar?.cuenta_id ?? null;
    // Los cobros y devoluciones van en pesos: no se pasan a una cuenta en divisa.
    const destinos = cuentas.filter((c) => c.medio === movimiento.avatar?.medio && c.valor !== String(actual) && (c.moneda ?? 'ARS') === 'ARS');
    const form = useForm({ motivo: '', cuenta_financiera_id: destinos[0]?.valor ?? '' });
    const listo = form.data.motivo.trim().length >= 5 && form.data.cuenta_financiera_id !== '';
    const enviar = () => form.post(route('panel.avatar.caja.mover', movimiento.id), { preserveScroll: true, onSuccess: onClose });
    return (
        <Modal abierto titulo="Cambiar de cuenta (MODO AVATAR)" onClose={onClose}>
            <div className="space-y-3 text-sm text-gray-700">
                <p>
                    #{movimiento.id} · {movimiento.tipo_texto} · «{movimiento.concepto}» por {moneda(movimiento.importe)} ·{' '}
                    {movimiento.cuenta ?? 'sin asignar'}.
                </p>
                <p className="text-xs text-gray-600">
                    Se revierte este movimiento y se registra uno igual en la cuenta elegida, con la fecha de hoy. La cuenta corriente del
                    cliente no cambia y los dos quedan a la vista y en el historial de intervenciones.
                </p>
                {destinos.length === 0 ? (
                    <p className="text-sm text-amber-800">No hay otra cuenta activa que opere con {movimiento.medio}.</p>
                ) : (
                    <Campo label="Cuenta nueva" error={form.errors.cuenta_financiera_id}>
                        <select
                            value={form.data.cuenta_financiera_id}
                            onChange={(e) => form.setData('cuenta_financiera_id', e.target.value)}
                            className={inputClase}
                        >
                            {destinos.map((c) => (
                                <option key={c.valor} value={c.valor}>
                                    {c.texto}
                                </option>
                            ))}
                        </select>
                    </Campo>
                )}
                <Campo label="Motivo" error={form.errors.motivo}>
                    <input value={form.data.motivo} onChange={(e) => form.setData('motivo', e.target.value)} className={inputClase} maxLength={450} />
                </Campo>
                <div className="flex flex-col-reverse gap-2 pt-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="button" onClick={enviar} disabled={form.processing || !listo} className={botonPrimario}>
                        {form.processing ? 'Procesando…' : 'Cambiar cuenta'}
                    </button>
                </div>
            </div>
        </Modal>
    );
}

function ModalAvatarCaja({ movimiento, accion, onClose }: { movimiento: MovimientoCaja; accion: 'eliminar' | 'recuperar'; onClose: () => void }) {
    const form = useForm({ motivo: '', confirmacion: '' });
    const eliminar = accion === 'eliminar';
    const enviar = () =>
        form.post(route(eliminar ? 'panel.avatar.caja.eliminar' : 'panel.avatar.caja.recuperar', movimiento.id), { preserveScroll: true, onSuccess: onClose });
    const listo = form.data.motivo.trim().length >= 5 && (!eliminar || form.data.confirmacion.trim() === 'ELIMINAR');
    return (
        <Modal abierto titulo={eliminar ? 'Eliminar movimiento (MODO AVATAR)' : 'Recuperar movimiento (MODO AVATAR)'} onClose={onClose}>
            <div className="space-y-3 text-sm text-gray-700">
                <p>
                    #{movimiento.id} · {movimiento.tipo_texto} · «{movimiento.concepto}» por {moneda(movimiento.importe)}.
                </p>
                <p className="text-xs text-gray-600">
                    {eliminar
                        ? 'Se revierte por su módulo (gasto, proveedor, cuenta corriente o caja): el original y su reversión quedan a la vista y en la auditoría.'
                        : 'Se registra otro movimiento igual por su módulo. El eliminado queda como está, enlazado en el historial.'}
                </p>
                {/* Cualquier error que no sea de un campo de esta ventana (por ejemplo, de la cuenta corriente). */}
                {Object.entries(form.errors as Record<string, string>)
                    .filter(([campo]) => campo !== 'motivo' && campo !== 'confirmacion')
                    .map(([campo, mensaje]) => (
                        <p key={campo} role="alert" className="text-sm text-red-700">
                            {mensaje}
                        </p>
                    ))}
                <Campo label="Motivo" error={form.errors.motivo}>
                    <input value={form.data.motivo} onChange={(e) => form.setData('motivo', e.target.value)} className={inputClase} maxLength={450} />
                </Campo>
                {eliminar && (
                    <Campo label="Escribí ELIMINAR para confirmar" error={form.errors.confirmacion}>
                        <input value={form.data.confirmacion} onChange={(e) => form.setData('confirmacion', e.target.value)} className={inputClase} />
                    </Campo>
                )}
                <div className="flex flex-col-reverse gap-2 pt-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="button" onClick={enviar} disabled={form.processing || !listo} className={botonPrimario}>
                        {form.processing ? 'Procesando…' : eliminar ? 'Eliminar' : 'Recuperar'}
                    </button>
                </div>
            </div>
        </Modal>
    );
}

/** Qué pasó con un retiro del personal: lo comprado (entra al inventario, no mueve la caja), el vuelto y lo que falta. */
function DetalleRetiro({ retiro }: { retiro: RetiroEnCaja }) {
    const compras = (retiro.compras ?? []).filter((c) => !c.revertida);
    const devuelto = Number(retiro.devuelto ?? 0);
    const estado =
        retiro.estado === 'rendido' ? 'Rendido' : retiro.estado === 'anulado' ? 'Anulado' : `Falta rendir ${moneda(retiro.falta ?? '0')}`;
    return (
        <div className="mt-0.5 text-xs text-gray-600">
            {compras.map((c) => (
                <p key={c.id}>
                    Compró {c.cantidad} × {c.articulo}
                    {c.proveedor && ` a ${c.proveedor}`} · {moneda(c.importe)}
                </p>
            ))}
            <p>
                {devuelto > 0 && `Vuelto a la caja ${moneda(retiro.devuelto ?? '0')} · `}
                <span className={retiro.estado === 'pendiente' ? 'font-medium text-amber-700' : ''}>{estado}</span>
                {' · '}
                <Link href={route('panel.caja_dia.index')} className="text-brand-700 hover:underline">
                    Ver en Caja del día
                </Link>
            </p>
        </div>
    );
}

/** Cuenta donde quedó registrado el movimiento, con el color de la cuenta. */
function DistintivoCuenta({ nombre, color }: { nombre: string | null; color: string | null }) {
    if (nombre === null) {
        return <span className="ml-2 rounded border border-dashed border-gray-300 px-1.5 py-0.5 text-[11px] text-gray-500">Sin cuenta</span>;
    }
    return (
        <span
            className="ml-2 inline-flex items-center gap-1 rounded border px-1.5 py-0.5 text-[11px] font-medium text-gray-700"
            style={{ borderColor: color ?? '#d1d5db' }}
        >
            <span className="size-2 rounded-full" style={{ backgroundColor: color ?? '#9ca3af' }} aria-hidden />
            {nombre}
        </span>
    );
}

/** Aperturas y cierres de Caja del día, con lo contado en cada cuenta de efectivo. */
function AperturasCierres({ jornadas }: { jornadas: RegistroJornada[] }) {
    const puede = usePuede();
    return (
        <section aria-labelledby="aperturas" className="mb-4 rounded-2xl border border-gray-200 bg-white">
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-gray-100 px-4 py-3">
                <h2 id="aperturas" className="text-sm font-semibold text-gray-800">
                    Aperturas y cierres
                </h2>
                {puede('caja.cerrar') && (
                    <Link href={route('panel.caja_dia.index')} className="text-xs font-medium text-brand-600 hover:underline">
                        Abrir o cerrar la caja
                    </Link>
                )}
            </div>
            {jornadas.length === 0 ? (
                <p className="p-4 text-sm text-gray-500">No hay aperturas ni cierres en el período.</p>
            ) : (
                <ul className="max-h-80 divide-y divide-gray-100 overflow-y-auto text-sm">
                    {jornadas.map((j) => (
                        <li key={j.id} className="flex flex-col gap-1 px-4 py-2 sm:flex-row sm:items-center sm:justify-between">
                            <div className="min-w-0">
                                <p className="font-medium text-gray-800">
                                    {j.texto} · caja del {j.jornada}
                                </p>
                                <p className="text-xs text-gray-500">
                                    {j.fecha}
                                    {j.usuario && ` · ${j.usuario}`}
                                    {j.motivo && ` · ${j.motivo}`}
                                </p>
                                {j.cuentas.length > 1 && (
                                    <p className="text-xs text-gray-600">{j.cuentas.map((c) => `${c.nombre}: ${moneda(c.contado)}`).join(' · ')}</p>
                                )}
                            </div>
                            {j.contado !== null && (
                                <div className="shrink-0 tabular-nums sm:text-right">
                                    <p className="font-semibold text-gray-800">Contado {moneda(j.contado)}</p>
                                    <p className="text-xs text-gray-500">
                                        Esperado {moneda(j.esperado ?? '0')}
                                        {Number(j.diferencia ?? 0) !== 0 && (
                                            <span className="text-red-700">
                                                {' '}
                                                · diferencia {moneda(j.diferencia ?? '0')} ({j.ajustes > 0 ? 'registrada como ajuste' : 'sin registrar en la caja'})
                                            </span>
                                        )}
                                    </p>
                                </div>
                            )}
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}
