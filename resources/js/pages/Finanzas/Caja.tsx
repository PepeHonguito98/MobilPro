/**
 * Caja (/panel/finanzas/caja) — etapa 19A.
 *
 * Libro de movimientos de dinero: saldos por medio, filtros (fechas, medio, tipo, usuario),
 * entradas y salidas del período y alta de ingresos, ajustes y transferencias manuales. Los
 * movimientos no se editan ni se borran: se anulan con una reversión que queda a la vista.
 */
import { router, useForm } from '@inertiajs/react';
import { ArrowLeftRight, Plus } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { AvisoExito, botonPrimario, botonSecundario, Campo, inputClase, Modal } from '@/components/clientes/ui';
import { AvisoDemo, Importe, ModalMotivo, Opciones, Paginacion, PestanasFinanzas, SelectorPeriodo } from '@/components/finanzas/Comun';
import Filtros from '@/components/ui/Filtros';
import AdminLayout from '@/layouts/AdminLayout';
import { SoloAvanzado, useAvanzado } from '@/lib/modo';
import { usePuede } from '@/lib/permisos';
import { moneda } from '@/types/clientes';
import type { MovimientoCaja, Opcion, SaldoMedio } from '@/types/finanzas';
import type { Paginado } from '@/types/inventario';
import { soloImporte } from '@/lib/importe';

type Filtro = { desde: string; hasta: string; medio: string; tipo: string; usuario: string };
type Props = {
    filtros: Filtro;
    movimientos: Paginado<MovimientoCaja>;
    totales: { entradas: string; salidas: string };
    saldos: SaldoMedio[];
    opciones: { medios: Opcion[]; tipos: Opcion[]; usuarios: Opcion[] };
    ahora: string;
    demo: boolean;
};

const ESTADO = {
    vigente: null,
    revertido: { texto: 'Anulado', clase: 'bg-gray-100 text-gray-600' },
    reversion: { texto: 'Reversión', clase: 'bg-amber-50 text-amber-800' },
} as const;

export default function Caja({ filtros, movimientos, totales, saldos, opciones, ahora, demo }: Props) {
    const puede = usePuede();
    // Etapa 20: en modo simple, solo el filtro por medio y sin ajustes de arqueo (los permisos no cambian).
    const avanzado = useAvanzado();
    const [alta, setAlta] = useState<null | 'ingreso' | 'ajuste' | 'transferencia'>(null);
    const [anular, setAnular] = useState<MovimientoCaja | null>(null);
    const aplicar = (c: Partial<Filtro> & { page?: number }) =>
        router.get(route('panel.finanzas.caja'), { ...filtros, ...c }, { preserveScroll: true, replace: true });
    const activos = [filtros.medio, filtros.tipo, filtros.usuario].filter(Boolean).length;
    const total = saldos.reduce((a, s) => a + Number(s.saldo), 0);

    return (
        <AdminLayout title="Caja">
            <PestanasFinanzas actual="panel.finanzas.caja" />
            <AvisoDemo demo={demo} />
            <AvisoExito />

            <section aria-labelledby="saldos" className="mb-4 rounded-2xl border border-gray-200 bg-white p-4">
                <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                    <h2 id="saldos" className="text-sm font-semibold text-gray-800">
                        Saldo actual por medio
                    </h2>
                    {puede('finanzas.registrar') && (
                        <div className="flex flex-wrap gap-2">
                            <button type="button" className={botonPrimario} onClick={() => setAlta('ingreso')}>
                                <Plus className="size-4" aria-hidden /> Ingreso
                            </button>
                            <button type="button" className={botonSecundario} onClick={() => setAlta('transferencia')}>
                                <ArrowLeftRight className="size-4" aria-hidden /> Transferir entre medios
                            </button>
                            <SoloAvanzado>
                                <button type="button" className={botonSecundario} onClick={() => setAlta('ajuste')}>
                                    Ajuste (arqueo)
                                </button>
                            </SoloAvanzado>
                        </div>
                    )}
                </div>
                {saldos.length === 0 ? (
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

            <div className="rounded-2xl border border-gray-200 bg-white">
                <div className="flex flex-col gap-3 border-b border-gray-200 p-4">
                    <Filtros activos={activos} onLimpiar={() => aplicar({ medio: '', tipo: '', usuario: '' })}>
                        <div className="grid gap-3 sm:grid-cols-3">
                            <Campo label="Medio">
                                <select value={filtros.medio} onChange={(e) => aplicar({ medio: e.target.value })} className={inputClase}>
                                    <Opciones opciones={[...opciones.medios, { valor: 'sin', texto: 'Sin medio (histórico)' }]} vacia="Todos" />
                                </select>
                            </Campo>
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
                        <span className="text-xs text-gray-500">(incluye transferencias entre medios y reversiones)</span>
                    </p>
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
                                            {m.concepto}
                                            {est && (
                                                <span className={`ml-2 rounded px-1.5 py-0.5 text-[11px] font-medium ${est.clase}`}>{est.texto}</span>
                                            )}
                                            {m.historico && (
                                                <span className="ml-2 rounded bg-gray-100 px-1.5 py-0.5 text-[11px] text-gray-600">Histórico</span>
                                            )}
                                        </p>
                                        <p className="text-xs text-gray-500">
                                            {m.fecha} · {m.tipo_texto} · {m.medio}
                                            {m.cuenta && ` · ${m.cuenta}`}
                                            {m.usuario && ` · ${m.usuario}`}
                                        </p>
                                        {m.observaciones && <p className="text-xs text-gray-600">{m.observaciones}</p>}
                                    </div>
                                    <div className="flex shrink-0 items-center gap-3">
                                        <Importe valor={m.importe} signo={m.sentido} fuerte />
                                        {m.anulable && puede('finanzas.anular') && (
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

            {alta && <ModalAlta tipo={alta} medios={opciones.medios} ahora={ahora} onClose={() => setAlta(null)} />}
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
    ahora,
    onClose,
}: {
    tipo: 'ingreso' | 'ajuste' | 'transferencia';
    medios: Opcion[];
    ahora: string;
    onClose: () => void;
}) {
    const form = useForm({
        tipo,
        importe: '',
        medio: medios[0]?.valor ?? '',
        medio_destino: medios[1]?.valor ?? '',
        sentido: 1,
        concepto: '',
        observaciones: '',
        fecha: ahora,
    });
    const titulo = { ingreso: 'Ingreso de dinero', ajuste: 'Ajuste de caja (arqueo)', transferencia: 'Transferencia entre medios' }[tipo];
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
                    <Campo label="Importe" error={form.errors.importe}>
                        <input
                            inputMode="decimal"
                            value={form.data.importe}
                            onChange={(e) => form.setData('importe', soloImporte(e.target.value))}
                            className={inputClase}
                            placeholder="0,00"
                        />
                    </Campo>
                    <Campo label="Fecha y hora" error={form.errors.fecha}>
                        <input
                            type="datetime-local"
                            value={form.data.fecha}
                            max={ahora}
                            onChange={(e) => form.setData('fecha', e.target.value)}
                            className={inputClase}
                        />
                    </Campo>
                    <Campo label={tipo === 'transferencia' ? 'Desde' : 'Medio'} error={form.errors.medio}>
                        <select value={form.data.medio} onChange={(e) => form.setData('medio', e.target.value)} className={inputClase}>
                            <Opciones opciones={medios} />
                        </select>
                    </Campo>
                    {tipo === 'transferencia' && (
                        <Campo label="Hacia" error={form.errors.medio_destino}>
                            <select
                                value={form.data.medio_destino}
                                onChange={(e) => form.setData('medio_destino', e.target.value)}
                                className={inputClase}
                            >
                                <Opciones opciones={medios} />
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
