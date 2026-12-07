/**
 * Contabilidad (/panel/contabilidad) — etapa 19E.
 *
 * Libro diario (asientos numerados de partida doble), libro mayor por cuenta, sumas y saldos
 * con el estado de resultados, plan de cuentas y períodos mensuales. Los asientos no se
 * editan ni se borran: se corrigen con un asiento de reversión. Un período cerrado no admite
 * asientos. Los asientos automáticos (ventas, entregas, caja, proveedores) se generan solos.
 */
import { router, useForm } from '@inertiajs/react';
import { Lock, LockOpen, Plus, RefreshCw, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { AvisoExito, botonPrimario, botonSecundario, Campo, inputClase, Modal } from '@/components/clientes/ui';
import { AvisoGestion, ModalMotivo, Opciones, Paginacion, PestanasFinanzas, SelectorPeriodo } from '@/components/finanzas/Comun';
import { Cifra, Panel } from '@/components/graficos/Graficos';
import { ErroresForm } from '@/components/ordenes/comun';
import AdminLayout from '@/layouts/AdminLayout';
import { useAvanzado } from '@/lib/modo';
import { usePuede } from '@/lib/permisos';
import { moneda } from '@/types/clientes';
import type { AsientoFila, CuentaContable, FilaBalance, LibroMayor, Opcion, PeriodoContable, Resultado } from '@/types/finanzas';
import type { Paginado } from '@/types/inventario';
import AvisoFallo from '@/components/finanzas/AvisoFalloSincronizacion';
import { soloImporte } from '@/lib/importe';

type Vista = 'diario' | 'mayor' | 'balance' | 'conciliacion' | 'cuentas' | 'periodos';
/** Etapa 21.9: conciliación de cuentas corrientes con la cuenta «Clientes». */
type Explicacion = { clave: string; texto: string; importe: string; cantidad: number };
type ConceptoConciliacion = {
    clave: string;
    nombre: string;
    cuenta_corriente: string;
    contable: string;
    diferencia: string;
    explicaciones: Explicacion[];
    sin_explicar: string;
};
type DatosConciliacion = {
    cuenta_corriente: string;
    contable: string;
    diferencia: string;
    sin_explicar: string;
    conceptos: ConceptoConciliacion[];
};
type Filtro = { desde: string; hasta: string; vista: Vista; cuenta: string };
type Props = {
    filtros: Filtro;
    diario: Paginado<AsientoFila> | null;
    mayor: LibroMayor | null;
    balance: FilaBalance[] | null;
    resultado: Resultado | null;
    cuentas: CuentaContable[];
    periodos: PeriodoContable[] | null;
    conciliacion: DatosConciliacion | null;
    /** Código de la cuenta elegida para los cargos manuales de cuenta corriente (null = sin asiento). */
    cargos_manuales: string | null;
    pendientes: number;
    /** Etapa 21.5: último fallo de la sincronización automática (hasta que una termine bien). */
    fallo_sincronizacion: { mensaje: string; fecha: string } | null;
    tipos_cuenta: Opcion[];
    hoy: string;
};

const VISTAS: [Vista, string][] = [
    ['diario', 'Libro diario'],
    ['mayor', 'Libro mayor'],
    ['balance', 'Sumas y saldos'],
    ['conciliacion', 'Conciliación'],
    ['cuentas', 'Plan de cuentas'],
    ['periodos', 'Períodos'],
];

const importe = (v: string) => (Number(v) === 0 ? '' : moneda(v));

export default function Contabilidad(props: Props) {
    const { filtros, pendientes, fallo_sincronizacion } = props;
    const puede = usePuede();
    const admin = puede('contabilidad.administrar');
    // Etapa 20: en modo simple, libro diario y sumas y saldos; el resto en avanzado (la URL sigue abriendo cualquier vista).
    const avanzado = useAvanzado();
    const [asiento, setAsiento] = useState(false);
    const aplicar = (c: Partial<Filtro> & { page?: number }) =>
        router.get(route('panel.contabilidad'), { ...filtros, ...c }, { preserveScroll: true, replace: true });

    return (
        <AdminLayout title="Contabilidad">
            <PestanasFinanzas actual="panel.contabilidad" />
            <AvisoGestion />
            <AvisoExito />

            <div className="mb-4 flex flex-wrap items-center justify-between gap-2">
                <div className="-mx-1 overflow-x-auto px-1" role="tablist">
                    <div className="flex min-w-max gap-1">
                        {VISTAS.filter(([v]) => avanzado || v === 'diario' || v === 'balance' || v === 'conciliacion' || v === filtros.vista).map(
                            ([v, t]) => (
                                <button
                                    key={v}
                                    type="button"
                                    role="tab"
                                    aria-selected={filtros.vista === v}
                                    onClick={() => aplicar({ vista: v, page: undefined })}
                                    className={`rounded-lg px-3 py-1.5 text-sm font-medium ${filtros.vista === v ? 'bg-brand-500 text-white' : 'border border-gray-300 bg-white text-gray-700 hover:bg-gray-50'}`}
                                >
                                    {t}
                                </button>
                            ),
                        )}
                    </div>
                </div>
                {admin && (
                    <div className="flex flex-wrap gap-2">
                        <button type="button" className={botonPrimario} onClick={() => setAsiento(true)}>
                            <Plus className="size-4" aria-hidden /> Asiento manual
                        </button>
                        <button
                            type="button"
                            className={botonSecundario}
                            onClick={() => router.post(route('panel.contabilidad.sincronizar'), {}, { preserveScroll: true })}
                            title="Genera los asientos automáticos que falten"
                        >
                            <RefreshCw className="size-4" aria-hidden /> Sincronizar
                        </button>
                    </div>
                )}
            </div>
            {fallo_sincronizacion && <AvisoFallo fallo={fallo_sincronizacion} />}
            {pendientes > 0 && (
                <p className="mb-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-2 text-sm text-amber-900" role="alert">
                    {pendientes} operaciones todavía no tienen asiento. Se generan solas al confirmar cada operación; si quedaron pendientes, usá
                    «Sincronizar». Las que caen en un período cerrado solo se asientan si se reabre el período.
                </p>
            )}

            {filtros.vista !== 'cuentas' && filtros.vista !== 'periodos' && filtros.vista !== 'conciliacion' && (
                <SelectorPeriodo ruta="panel.contabilidad" filtros={filtros}>
                    {filtros.vista === 'mayor' && (
                        <label className="col-span-2 text-xs text-gray-600 sm:col-span-1 sm:min-w-64">
                            Cuenta
                            <select value={filtros.cuenta} onChange={(e) => aplicar({ cuenta: e.target.value })} className={inputClase}>
                                <Opciones
                                    opciones={props.cuentas
                                        .filter((c) => c.imputable)
                                        .map((c) => ({ valor: String(c.id), texto: `${c.codigo} ${c.nombre}` }))}
                                    vacia="Elegí una cuenta"
                                />
                            </select>
                        </label>
                    )}
                </SelectorPeriodo>
            )}

            {filtros.vista === 'diario' && props.diario && <Diario diario={props.diario} admin={admin} onPagina={(page) => aplicar({ page })} />}
            {filtros.vista === 'mayor' && <Mayor mayor={props.mayor} />}
            {filtros.vista === 'balance' && props.balance && props.resultado && <Balance balance={props.balance} resultado={props.resultado} />}
            {filtros.vista === 'cuentas' && <Cuentas cuentas={props.cuentas} tipos={props.tipos_cuenta} admin={admin} />}
            {filtros.vista === 'periodos' && props.periodos && <Periodos periodos={props.periodos} admin={admin} />}
            {filtros.vista === 'conciliacion' && props.conciliacion && (
                <Conciliacion datos={props.conciliacion} cuentas={props.cuentas} actual={props.cargos_manuales} admin={admin} />
            )}

            {asiento && (
                <ModalAsiento cuentas={props.cuentas.filter((c) => c.imputable && c.activa)} hoy={props.hoy} onClose={() => setAsiento(false)} />
            )}
        </AdminLayout>
    );
}

function Diario({ diario, admin, onPagina }: { diario: Paginado<AsientoFila>; admin: boolean; onPagina: (p: number) => void }) {
    const [revertir, setRevertir] = useState<AsientoFila | null>(null);
    return (
        <div className="rounded-2xl border border-gray-200 bg-white">
            {diario.data.length === 0 ? (
                <p className="p-6 text-center text-sm text-gray-500">No hay asientos en el período.</p>
            ) : (
                <ul className="divide-y divide-gray-200">
                    {diario.data.map((a) => (
                        <li key={a.id} className="px-4 py-3">
                            <div className="mb-2 flex flex-wrap items-start justify-between gap-2">
                                <div className="min-w-0">
                                    <p className="text-sm font-medium text-gray-800">
                                        <span className="mr-2 text-gray-500 tabular-nums">N.º {a.numero}</span>
                                        {a.descripcion}
                                    </p>
                                    <p className="text-xs text-gray-500">
                                        {a.fecha} · {a.tipo_texto}
                                        {a.usuario && ` · ${a.usuario}`}
                                        {a.revierte && ` · revierte el N.º ${a.revierte}`}
                                        {a.revertido_por && <span className="text-red-700"> · revertido por el N.º {a.revertido_por}</span>}
                                    </p>
                                </div>
                                {admin && a.revertible && (
                                    <button type="button" onClick={() => setRevertir(a)} className="text-xs font-medium text-red-700 hover:underline">
                                        Revertir
                                    </button>
                                )}
                            </div>
                            <div className="overflow-x-auto">
                                <table className="w-full min-w-[30rem] text-sm">
                                    <thead>
                                        <tr className="text-left text-xs text-gray-500">
                                            <th className="py-1 font-medium">Cuenta</th>
                                            <th className="w-32 py-1 text-right font-medium">Debe</th>
                                            <th className="w-32 py-1 text-right font-medium">Haber</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {a.lineas.map((l, i) => (
                                            <tr key={i}>
                                                <td className={`py-0.5 ${Number(l.haber) > 0 ? 'pl-6' : ''}`}>
                                                    {l.cuenta}
                                                    {l.detalle && <span className="block text-xs text-gray-500">{l.detalle}</span>}
                                                </td>
                                                <td className="py-0.5 text-right tabular-nums">{importe(l.debe)}</td>
                                                <td className="py-0.5 text-right tabular-nums">{importe(l.haber)}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </li>
                    ))}
                </ul>
            )}
            <Paginacion datos={diario} onPagina={onPagina} />
            {revertir && (
                <ModalMotivo
                    abierto
                    titulo={`Revertir el asiento N.º ${revertir.numero}`}
                    url={route('panel.contabilidad.asientos.revertir', revertir.id)}
                    boton="Revertir"
                    onClose={() => setRevertir(null)}
                    texto={<p>Se registra hoy un asiento nuevo con el debe y el haber invertidos. El original no cambia.</p>}
                />
            )}
        </div>
    );
}

function Mayor({ mayor }: { mayor: LibroMayor | null }) {
    if (!mayor) {
        return (
            <p className="rounded-2xl border border-gray-200 bg-white p-6 text-center text-sm text-gray-500">
                Elegí una cuenta para ver su libro mayor.
            </p>
        );
    }
    return (
        <Panel
            titulo={`${mayor.cuenta.codigo} ${mayor.cuenta.nombre}`}
            ayuda={`Saldo anterior: ${moneda(mayor.anterior)} · Saldo final: ${moneda(mayor.final)}`}
        >
            {mayor.lineas.length === 0 ? (
                <p className="text-sm text-gray-500">Sin movimientos en el período.</p>
            ) : (
                <div className="-mx-4 overflow-x-auto px-4">
                    <table className="w-full min-w-[40rem] text-sm">
                        <thead>
                            <tr className="text-left text-xs text-gray-500">
                                <th className="py-1.5 font-medium">Fecha</th>
                                <th className="py-1.5 font-medium">Asiento</th>
                                <th className="py-1.5 font-medium">Concepto</th>
                                <th className="py-1.5 text-right font-medium">Debe</th>
                                <th className="py-1.5 text-right font-medium">Haber</th>
                                <th className="py-1.5 text-right font-medium">Saldo</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-gray-100">
                            {mayor.lineas.map((l, i) => (
                                <tr key={i}>
                                    <td className="py-1.5 whitespace-nowrap">{l.fecha}</td>
                                    <td className="py-1.5 text-gray-500 tabular-nums">{l.numero}</td>
                                    <td className="py-1.5">{l.descripcion}</td>
                                    <td className="py-1.5 text-right tabular-nums">{importe(l.debe)}</td>
                                    <td className="py-1.5 text-right tabular-nums">{importe(l.haber)}</td>
                                    <td className={`py-1.5 text-right font-medium tabular-nums ${Number(l.saldo) < 0 ? 'text-red-700' : ''}`}>
                                        {moneda(l.saldo)}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            {mayor.recortado && (
                <p className="mt-2 text-xs text-amber-800">Se muestran las primeras 500 líneas: acotá el período para ver el resto.</p>
            )}
        </Panel>
    );
}

function Conciliacion({
    datos,
    cuentas,
    actual,
    admin,
}: {
    datos: DatosConciliacion;
    cuentas: CuentaContable[];
    actual: string | null;
    admin: boolean;
}) {
    const [codigo, setCodigo] = useState(actual ?? '');
    const elegibles = cuentas.filter((c) => c.imputable && c.activa && (c.tipo === 'ingreso' || c.tipo === 'egreso'));
    const conProblema = Number(datos.sin_explicar) !== 0;
    return (
        <div className="space-y-4">
            <div className="grid gap-3 sm:grid-cols-3">
                <Cifra titulo="Deuda según cuentas corrientes" valor={moneda(datos.cuenta_corriente)} />
                <Cifra titulo="Saldo de «Clientes» en contabilidad" valor={moneda(datos.contable)} />
                <Cifra titulo="Diferencia" valor={moneda(datos.diferencia)} tono={conProblema ? 'mal' : 'bien'} />
            </div>
            <p
                className={`rounded-xl border px-4 py-2 text-sm ${conProblema ? 'border-red-200 bg-red-50 text-red-800' : 'border-green-200 bg-green-50 text-green-800'}`}
            >
                {conProblema
                    ? `Quedan ${moneda(datos.sin_explicar)} sin explicar: revisá los conceptos marcados.`
                    : 'Toda la diferencia está explicada por los criterios vigentes y lo pendiente de asentar.'}{' '}
                La cuenta corriente carga las órdenes al aprobar; la contabilidad reconoce el servicio al entregar. Esta vista solo lee: no crea ni
                corrige asientos.
            </p>
            {datos.conceptos.map((c) => (
                <Panel key={c.clave} titulo={c.nombre}>
                    <dl className="grid grid-cols-3 gap-2 text-sm">
                        <div>
                            <dt className="text-xs text-gray-500">Cuentas corrientes</dt>
                            <dd className="tabular-nums">{moneda(c.cuenta_corriente)}</dd>
                        </div>
                        <div>
                            <dt className="text-xs text-gray-500">Contabilidad</dt>
                            <dd className="tabular-nums">{moneda(c.contable)}</dd>
                        </div>
                        <div>
                            <dt className="text-xs text-gray-500">Diferencia</dt>
                            <dd className="font-semibold tabular-nums">{moneda(c.diferencia)}</dd>
                        </div>
                    </dl>
                    {(c.explicaciones.length > 0 || Number(c.sin_explicar) !== 0) && (
                        <ul className="mt-3 divide-y divide-gray-100 border-t border-gray-100 text-sm">
                            {c.explicaciones.map((e) => (
                                <li key={e.clave} className="flex items-start justify-between gap-3 py-1.5">
                                    <span className="text-gray-700">
                                        {e.texto} <span className="text-xs text-gray-500">({e.cantidad})</span>
                                    </span>
                                    <span className="shrink-0 tabular-nums">{moneda(e.importe)}</span>
                                </li>
                            ))}
                            {Number(c.sin_explicar) !== 0 && (
                                <li className="flex items-start justify-between gap-3 py-1.5 font-semibold text-red-700">
                                    <span>Sin explicar: revisar</span>
                                    <span className="shrink-0 tabular-nums">{moneda(c.sin_explicar)}</span>
                                </li>
                            )}
                        </ul>
                    )}
                </Panel>
            ))}
            <Panel
                titulo="Cargos manuales de cuenta corriente"
                ayuda="Los cargos y ajustes cargados a mano en la ficha del cliente no tienen operación de origen. Mientras no se elija su contrapartida, no generan asiento."
            >
                {admin ? (
                    <form
                        className="flex flex-wrap items-end gap-2"
                        onSubmit={(e) => {
                            e.preventDefault();
                            router.put(route('panel.contabilidad.cargos-manuales'), { codigo: codigo || null }, { preserveScroll: true });
                        }}
                    >
                        <label className="min-w-64 flex-1 text-sm">
                            <span className="mb-1 block text-xs font-medium text-gray-600">Cuenta contrapartida</span>
                            <select
                                value={codigo}
                                onChange={(e) => setCodigo(e.target.value)}
                                className="h-10 w-full rounded-lg border border-gray-300 bg-white px-3"
                            >
                                <option value="">Sin asiento (criterio actual)</option>
                                {elegibles.map((c) => (
                                    <option key={c.id} value={c.codigo}>
                                        {c.codigo} {c.nombre}
                                    </option>
                                ))}
                            </select>
                        </label>
                        <button
                            type="submit"
                            disabled={codigo === (actual ?? '')}
                            className="h-10 rounded-lg bg-brand-500 px-4 text-sm font-medium text-white disabled:opacity-50"
                        >
                            Guardar
                        </button>
                    </form>
                ) : (
                    <p className="text-sm text-gray-700">{actual ? `Se asientan contra la cuenta ${actual}.` : 'Sin asiento (criterio actual).'}</p>
                )}
            </Panel>
        </div>
    );
}

function Balance({ balance, resultado }: { balance: FilaBalance[]; resultado: Resultado }) {
    const debe = balance.reduce((a, f) => a + Number(f.debe), 0);
    const haber = balance.reduce((a, f) => a + Number(f.haber), 0);
    return (
        <div className="grid gap-4 lg:grid-cols-3">
            <div className="lg:col-span-2">
                <Panel
                    titulo="Sumas y saldos"
                    ayuda="El saldo se expresa en el sentido natural de cada cuenta (deudor para activo y egresos; acreedor para el resto)."
                >
                    {balance.length === 0 ? (
                        <p className="text-sm text-gray-500">Sin asientos en el período.</p>
                    ) : (
                        <div className="-mx-4 overflow-x-auto px-4">
                            <table className="w-full min-w-[34rem] text-sm">
                                <thead>
                                    <tr className="text-left text-xs text-gray-500">
                                        <th className="py-1.5 font-medium">Cuenta</th>
                                        <th className="py-1.5 text-right font-medium">Debe</th>
                                        <th className="py-1.5 text-right font-medium">Haber</th>
                                        <th className="py-1.5 text-right font-medium">Saldo</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-gray-100">
                                    {balance.map((f) => (
                                        <tr key={f.id}>
                                            <td className="py-1.5">
                                                <span className="mr-2 text-gray-500 tabular-nums">{f.codigo}</span>
                                                {f.nombre}
                                            </td>
                                            <td className="py-1.5 text-right tabular-nums">{moneda(f.debe)}</td>
                                            <td className="py-1.5 text-right tabular-nums">{moneda(f.haber)}</td>
                                            <td className={`py-1.5 text-right font-medium tabular-nums ${Number(f.saldo) < 0 ? 'text-red-700' : ''}`}>
                                                {moneda(f.saldo)}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                                <tfoot>
                                    <tr className="border-t-2 border-gray-200 font-semibold">
                                        <td className="py-1.5">Totales</td>
                                        <td className="py-1.5 text-right tabular-nums">{moneda(debe.toFixed(2))}</td>
                                        <td className="py-1.5 text-right tabular-nums">{moneda(haber.toFixed(2))}</td>
                                        <td className="py-1.5 text-right text-xs font-normal text-gray-500">
                                            {Math.abs(debe - haber) < 0.005 ? 'Debe = Haber ✓' : 'Debe ≠ Haber'}
                                        </td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    )}
                </Panel>
            </div>
            <div className="space-y-3">
                <Cifra titulo="Ventas y servicios" valor={moneda(resultado.ingresos_operativos)} />
                <Cifra titulo="Costo de lo vendido" valor={moneda(resultado.costos)} />
                <Cifra titulo="Resultado bruto" valor={moneda(resultado.resultado_bruto)} />
                <Cifra titulo="Otros ingresos − gastos" valor={moneda((Number(resultado.otros_ingresos) - Number(resultado.gastos)).toFixed(2))} />
                <Cifra
                    titulo="Resultado neto"
                    valor={moneda(resultado.resultado_neto)}
                    tono={Number(resultado.resultado_neto) < 0 ? 'mal' : 'bien'}
                />
            </div>
        </div>
    );
}

function Cuentas({ cuentas, tipos, admin }: { cuentas: CuentaContable[]; tipos: Opcion[]; admin: boolean }) {
    const nueva = useForm({ codigo: '', nombre: '', tipo: tipos[0]?.valor ?? 'activo', imputable: true });
    return (
        <div className="grid gap-4 lg:grid-cols-3">
            <div className="rounded-2xl border border-gray-200 bg-white lg:col-span-2">
                <ul className="divide-y divide-gray-100">
                    {cuentas.map((c) => (
                        <FilaCuenta key={c.id} cuenta={c} admin={admin} />
                    ))}
                </ul>
            </div>
            {admin && (
                <Panel titulo="Agregar cuenta">
                    <div className="space-y-3">
                        <ErroresForm errores={nueva.errors} />
                        <Campo label="Código" ayuda="Números separados por puntos, por ejemplo 5.2.20.">
                            <input
                                value={nueva.data.codigo}
                                onChange={(e) => nueva.setData('codigo', e.target.value)}
                                className={inputClase}
                                maxLength={20}
                            />
                        </Campo>
                        <Campo label="Nombre">
                            <input
                                value={nueva.data.nombre}
                                onChange={(e) => nueva.setData('nombre', e.target.value)}
                                className={inputClase}
                                maxLength={120}
                            />
                        </Campo>
                        <Campo label="Tipo">
                            <select value={nueva.data.tipo} onChange={(e) => nueva.setData('tipo', e.target.value)} className={inputClase}>
                                <Opciones opciones={tipos} />
                            </select>
                        </Campo>
                        <label className="flex items-center gap-2 text-sm text-gray-700">
                            <input
                                type="checkbox"
                                checked={nueva.data.imputable}
                                onChange={(e) => nueva.setData('imputable', e.target.checked)}
                                className="size-4 rounded border-gray-300"
                            />
                            Imputable (recibe asientos; si no, agrupa otras cuentas)
                        </label>
                        <button
                            type="button"
                            className={botonPrimario}
                            disabled={nueva.processing}
                            onClick={() =>
                                nueva.post(route('panel.contabilidad.cuentas.store'), { preserveScroll: true, onSuccess: () => nueva.reset() })
                            }
                        >
                            Agregar
                        </button>
                    </div>
                </Panel>
            )}
        </div>
    );
}

function FilaCuenta({ cuenta, admin }: { cuenta: CuentaContable; admin: boolean }) {
    const form = useForm({ nombre: cuenta.nombre, activa: cuenta.activa });
    const guardar = (activa: boolean) => {
        form.transform((d) => ({ ...d, activa }));
        form.put(route('panel.contabilidad.cuentas.update', cuenta.id), { preserveScroll: true });
    };
    const nivel = cuenta.codigo.split('.').length - 1;
    return (
        <li
            className={`flex flex-wrap items-center gap-2 px-4 py-2 text-sm ${!cuenta.activa ? 'opacity-60' : ''}`}
            style={{ paddingLeft: `${1 + nivel * 1.25}rem` }}
        >
            <span className="w-16 shrink-0 text-gray-500 tabular-nums">{cuenta.codigo}</span>
            {admin && cuenta.imputable ? (
                <input
                    value={form.data.nombre}
                    onChange={(e) => form.setData('nombre', e.target.value)}
                    className={`${inputClase} h-8 min-w-0 flex-1`}
                    aria-label="Nombre de la cuenta"
                />
            ) : (
                <span className={`min-w-0 flex-1 ${cuenta.imputable ? 'text-gray-800' : 'font-semibold text-gray-800'}`}>{cuenta.nombre}</span>
            )}
            <span className="text-xs text-gray-500">{cuenta.tipo_texto}</span>
            {cuenta.sistema && <span className="rounded bg-gray-100 px-1.5 py-0.5 text-[11px] text-gray-600">Sistema</span>}
            {admin && cuenta.imputable && form.data.nombre !== cuenta.nombre && (
                <button type="button" className="text-xs font-medium text-brand-600 hover:underline" onClick={() => guardar(cuenta.activa)}>
                    Guardar
                </button>
            )}
            {admin && cuenta.imputable && !cuenta.sistema && (
                <button type="button" className="text-xs font-medium text-gray-600 hover:underline" onClick={() => guardar(!cuenta.activa)}>
                    {cuenta.activa ? 'Desactivar' : 'Activar'}
                </button>
            )}
            {(form.errors.nombre || form.errors.activa) && (
                <span className="w-full text-xs text-red-600">{form.errors.nombre || form.errors.activa}</span>
            )}
        </li>
    );
}

function Periodos({ periodos, admin }: { periodos: PeriodoContable[]; admin: boolean }) {
    const [reabrir, setReabrir] = useState<string | null>(null);
    const [cerrar, setCerrar] = useState<string | null>(null);
    const nombreMes = (p: string) => {
        const [a, m] = p.split('-').map(Number);
        return new Date(a, m - 1, 1).toLocaleDateString('es-AR', { month: 'long', year: 'numeric' });
    };
    return (
        <div className="rounded-2xl border border-gray-200 bg-white">
            <p className="border-b border-gray-200 px-4 py-3 text-xs text-gray-600">
                Cerrar un mes impide registrar o revertir asientos con fecha de ese mes. Antes de cerrar se generan los asientos automáticos que
                falten.
            </p>
            <ul className="divide-y divide-gray-100">
                {periodos.map((p) => (
                    <li key={p.periodo} className="flex flex-wrap items-center justify-between gap-2 px-4 py-2.5 text-sm">
                        <span className="min-w-0">
                            <span className="font-medium text-gray-800 capitalize">{nombreMes(p.periodo)}</span>
                            <span className="ml-2 text-xs text-gray-500">{p.asientos} asientos</span>
                            {p.cerrado_at && (
                                <span className="block text-xs text-gray-500">
                                    Cerrado el {p.cerrado_at}
                                    {p.cerrado_por && ` por ${p.cerrado_por}`}
                                </span>
                            )}
                        </span>
                        <span className="flex items-center gap-2">
                            {p.estado === 'cerrado' ? (
                                <span className="inline-flex items-center gap-1 rounded-full bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-700">
                                    <Lock className="size-3" aria-hidden /> Cerrado
                                </span>
                            ) : (
                                <span className="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2 py-0.5 text-xs font-medium text-emerald-700">
                                    <LockOpen className="size-3" aria-hidden /> {p.en_curso ? 'En curso' : 'Abierto'}
                                </span>
                            )}
                            {admin && p.estado === 'abierto' && !p.en_curso && (
                                <button type="button" className={botonSecundario} onClick={() => setCerrar(p.periodo)}>
                                    Cerrar
                                </button>
                            )}
                            {admin && p.estado === 'cerrado' && (
                                <button
                                    type="button"
                                    className="text-xs font-medium text-red-700 hover:underline"
                                    onClick={() => setReabrir(p.periodo)}
                                >
                                    Reabrir
                                </button>
                            )}
                        </span>
                    </li>
                ))}
            </ul>
            {cerrar && <ModalCerrar periodo={cerrar} titulo={nombreMes(cerrar)} onClose={() => setCerrar(null)} />}
            {reabrir && <ModalReabrir periodo={reabrir} titulo={nombreMes(reabrir)} onClose={() => setReabrir(null)} />}
        </div>
    );
}

function ModalCerrar({ periodo, titulo, onClose }: { periodo: string; titulo: string; onClose: () => void }) {
    const form = useForm({ periodo, observaciones: '' });
    return (
        <Modal abierto titulo={`Cerrar ${titulo}`} onClose={onClose}>
            <div className="space-y-3 text-sm text-gray-700">
                <p>
                    Se generan los asientos automáticos que falten y el mes queda cerrado: no admite asientos nuevos ni reversiones con fecha de ese
                    mes.
                </p>
                <ErroresForm errores={form.errors} />
                <Campo label="Observaciones (opcional)">
                    <input
                        value={form.data.observaciones}
                        onChange={(e) => form.setData('observaciones', e.target.value)}
                        className={inputClase}
                        maxLength={500}
                    />
                </Campo>
                <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button
                        type="button"
                        className={botonPrimario}
                        disabled={form.processing}
                        onClick={() => form.post(route('panel.contabilidad.cerrar'), { preserveScroll: true, onSuccess: onClose })}
                    >
                        Cerrar período
                    </button>
                </div>
            </div>
        </Modal>
    );
}

function ModalReabrir({ periodo, titulo, onClose }: { periodo: string; titulo: string; onClose: () => void }) {
    const form = useForm({ periodo, motivo: '' });
    return (
        <Modal abierto titulo={`Reabrir ${titulo}`} onClose={onClose}>
            <div className="space-y-3 text-sm text-gray-700">
                <p>Reabrir un período cerrado queda registrado en la actividad con tu usuario y el motivo.</p>
                <ErroresForm errores={form.errors} />
                <Campo label="Motivo (al menos 10 caracteres)">
                    <textarea
                        value={form.data.motivo}
                        onChange={(e) => form.setData('motivo', e.target.value)}
                        rows={3}
                        className={`${inputClase} h-auto py-2`}
                    />
                </Campo>
                <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button
                        type="button"
                        className={botonPrimario}
                        disabled={form.processing || form.data.motivo.trim().length < 10}
                        onClick={() => form.post(route('panel.contabilidad.reabrir'), { preserveScroll: true, onSuccess: onClose })}
                    >
                        Reabrir
                    </button>
                </div>
            </div>
        </Modal>
    );
}

type LineaAsiento = { cuenta_id: string; debe: string; haber: string; detalle: string };

function ModalAsiento({ cuentas, hoy, onClose }: { cuentas: CuentaContable[]; hoy: string; onClose: () => void }) {
    const vacia: LineaAsiento = { cuenta_id: '', debe: '', haber: '', detalle: '' };
    const form = useForm<{ fecha: string; descripcion: string; lineas: LineaAsiento[] }>({
        fecha: hoy,
        descripcion: '',
        lineas: [{ ...vacia }, { ...vacia }],
    });
    const num = (s: string) => Number(s.replace(',', '.')) || 0;
    const debe = form.data.lineas.reduce((a, l) => a + num(l.debe), 0);
    const haber = form.data.lineas.reduce((a, l) => a + num(l.haber), 0);
    const cuadra = debe > 0 && Math.abs(debe - haber) < 0.005;
    const cambiar = (i: number, c: Partial<LineaAsiento>) =>
        form.setData(
            'lineas',
            form.data.lineas.map((l, j) => (j === i ? { ...l, ...c } : l)),
        );
    const opciones = cuentas.map((c) => ({ valor: String(c.id), texto: `${c.codigo} ${c.nombre}` }));

    return (
        <Modal abierto titulo="Asiento manual" onClose={onClose}>
            <div className="space-y-3">
                <ErroresForm errores={form.errors} />
                <div className="grid gap-3 sm:grid-cols-3">
                    <Campo label="Fecha">
                        <input type="date" value={form.data.fecha} onChange={(e) => form.setData('fecha', e.target.value)} className={inputClase} />
                    </Campo>
                    <Campo label="Descripción" className="sm:col-span-2">
                        <input
                            value={form.data.descripcion}
                            onChange={(e) => form.setData('descripcion', e.target.value)}
                            className={inputClase}
                            maxLength={255}
                        />
                    </Campo>
                </div>
                <ul className="space-y-2">
                    {form.data.lineas.map((l, i) => (
                        <li
                            key={i}
                            className="grid grid-cols-[1fr_auto] gap-2 rounded-lg border border-gray-200 p-2 sm:grid-cols-[1fr_7rem_7rem_auto]"
                        >
                            <select
                                value={l.cuenta_id}
                                onChange={(e) => cambiar(i, { cuenta_id: e.target.value })}
                                className={`${inputClase} col-span-2 sm:col-span-1`}
                                aria-label="Cuenta"
                            >
                                <Opciones opciones={opciones} vacia="Cuenta…" />
                            </select>
                            <input
                                inputMode="decimal"
                                value={l.debe}
                                onChange={(e) => cambiar(i, { debe: soloImporte(e.target.value), haber: '' })}
                                placeholder="Debe"
                                className={inputClase}
                                aria-label="Debe"
                            />
                            <input
                                inputMode="decimal"
                                value={l.haber}
                                onChange={(e) => cambiar(i, { haber: soloImporte(e.target.value), debe: '' })}
                                placeholder="Haber"
                                className={inputClase}
                                aria-label="Haber"
                            />
                            <button
                                type="button"
                                disabled={form.data.lineas.length <= 2}
                                onClick={() =>
                                    form.setData(
                                        'lineas',
                                        form.data.lineas.filter((_, j) => j !== i),
                                    )
                                }
                                className="flex size-10 items-center justify-center rounded-lg text-gray-500 hover:bg-gray-100 disabled:opacity-30"
                                aria-label="Quitar línea"
                            >
                                <Trash2 className="size-4" aria-hidden />
                            </button>
                        </li>
                    ))}
                </ul>
                <button
                    type="button"
                    className="text-sm font-medium text-brand-600 hover:underline"
                    onClick={() => form.setData('lineas', [...form.data.lineas, { ...vacia }])}
                >
                    + Agregar línea
                </button>
                <p className={`text-sm tabular-nums ${cuadra ? 'text-emerald-700' : 'text-amber-800'}`}>
                    Debe {moneda(debe.toFixed(2))} · Haber {moneda(haber.toFixed(2))} {cuadra ? '✓ cuadra' : '— el debe tiene que ser igual al haber'}
                </p>
                <div className="flex flex-col-reverse gap-2 pt-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button
                        type="button"
                        disabled={form.processing || !cuadra || form.data.descripcion.trim().length < 5}
                        onClick={() => form.post(route('panel.contabilidad.asientos.store'), { preserveScroll: true, onSuccess: onClose })}
                        className={botonPrimario}
                    >
                        Registrar asiento
                    </button>
                </div>
            </div>
        </Modal>
    );
}
