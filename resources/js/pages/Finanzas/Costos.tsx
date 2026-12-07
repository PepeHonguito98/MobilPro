/**
 * Costos y márgenes (/panel/finanzas/costos) — etapa 19C.
 *
 * - Resumen del período: ingreso, costo y margen de ventas y reparaciones, con aviso de las
 *   operaciones sin costo registrado (las anteriores a la etapa 19 no lo tienen: no se estima).
 * - Detalle por venta o por reparación.
 * - Buscar un módulo o equipo y registrar su costo actual (queda el historial; el precio de
 *   venta no cambia).
 */
import { router, useForm } from '@inertiajs/react';
import { AlertTriangle, Search } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { AvisoExito, botonPrimario, Campo, inputClase } from '@/components/clientes/ui';
import { AvisoGestion, Paginacion, PestanasFinanzas, SelectorPeriodo } from '@/components/finanzas/Comun';
import { Cifra, Panel } from '@/components/graficos/Graficos';
import AdminLayout from '@/layouts/AdminLayout';
import { SoloAvanzado } from '@/lib/modo';
import { usePuede } from '@/lib/permisos';
import { moneda } from '@/types/clientes';
import type { CostoRegistrado, ItemCosto, Margen, MargenAcumulado } from '@/types/finanzas';
import type { Paginado } from '@/types/inventario';
import { soloImporte } from '@/lib/importe';

type Filtro = { desde: string; hasta: string; q: string; vista: 'ventas' | 'reparaciones' };
type FilaMargen = Margen & { id: number; numero: string; fecha: string | null };
type Props = {
    filtros: Filtro;
    resumen: { ventas: MargenAcumulado; reparaciones: MargenAcumulado };
    ventas: Paginado<FilaMargen> | null;
    reparaciones: Paginado<FilaMargen> | null;
    items: ItemCosto[];
    historial: CostoRegistrado[];
};

const pct = (margen: string | null, ingreso: string) =>
    margen === null || Number(ingreso) === 0 ? '—' : `${((Number(margen) / Number(ingreso)) * 100).toFixed(1).replace('.', ',')} %`;

export default function Costos({ filtros, resumen, ventas, reparaciones, items, historial }: Props) {
    const puede = usePuede();
    const [texto, setTexto] = useState(filtros.q);
    const aplicar = (c: Partial<Filtro> & Record<string, string | number>) =>
        router.get(route('panel.finanzas.costos'), { ...filtros, ...c }, { preserveScroll: true, replace: true });
    const lista = filtros.vista === 'ventas' ? ventas : reparaciones;

    return (
        <AdminLayout title="Costos y márgenes">
            <PestanasFinanzas actual="panel.finanzas.costos" />
            <AvisoGestion />
            <AvisoExito />
            <SelectorPeriodo ruta="panel.finanzas.costos" filtros={filtros} />

            <div className="mb-4 grid gap-4 md:grid-cols-2">
                {(
                    [
                        ['Ventas', resumen.ventas],
                        ['Reparaciones entregadas', resumen.reparaciones],
                    ] as const
                ).map(([t, r]) => (
                    <Panel key={t} titulo={t} ayuda={`${r.cantidad} operaciones en el período.`}>
                        <div className="grid grid-cols-3 gap-2">
                            <Cifra titulo="Ingreso" valor={moneda(r.ingreso)} />
                            <Cifra titulo="Costo" valor={moneda(r.costo)} />
                            <Cifra
                                titulo="Margen"
                                valor={moneda(r.margen)}
                                detalle={pct(r.margen, r.ingreso)}
                                tono={Number(r.margen) < 0 ? 'mal' : undefined}
                            />
                        </div>
                        {r.sin_costo > 0 && (
                            <p className="mt-3 flex items-start gap-1.5 text-xs text-amber-800">
                                <AlertTriangle className="mt-0.5 size-3.5 shrink-0" aria-hidden />
                                {r.sin_costo} {r.sin_costo === 1 ? 'operación tiene' : 'operaciones tienen'} líneas sin costo registrado: el margen
                                real es menor que el que se muestra.
                            </p>
                        )}
                    </Panel>
                ))}
            </div>

            <div className="mb-4 rounded-2xl border border-gray-200 bg-white">
                <div className="flex flex-wrap gap-1 border-b border-gray-200 p-2" role="tablist">
                    {(
                        [
                            ['ventas', 'Margen por venta'],
                            ['reparaciones', 'Margen por reparación'],
                        ] as const
                    ).map(([v, t]) => (
                        <button
                            key={v}
                            type="button"
                            role="tab"
                            aria-selected={filtros.vista === v}
                            onClick={() => aplicar({ vista: v })}
                            className={`rounded-lg px-3 py-1.5 text-sm font-medium ${filtros.vista === v ? 'bg-brand-50 text-brand-700' : 'text-gray-600 hover:bg-gray-50'}`}
                        >
                            {t}
                        </button>
                    ))}
                </div>
                {lista && lista.data.length > 0 ? (
                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[36rem] text-sm">
                            <thead>
                                <tr className="text-left text-xs text-gray-500">
                                    <th className="px-4 py-2 font-medium">{filtros.vista === 'ventas' ? 'Venta' : 'Orden'}</th>
                                    <th className="px-4 py-2 text-right font-medium">Ingreso</th>
                                    <th className="px-4 py-2 text-right font-medium">Costo</th>
                                    <th className="px-4 py-2 text-right font-medium">Margen</th>
                                    <th className="px-4 py-2 text-right font-medium">%</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-gray-100">
                                {lista.data.map((f) => (
                                    <tr key={f.id}>
                                        <td className="px-4 py-2">
                                            <span className="font-medium text-gray-800">{f.numero}</span>
                                            <span className="ml-2 text-xs text-gray-500">{f.fecha}</span>
                                            {!f.completo && (
                                                <span className="ml-2 rounded bg-amber-50 px-1.5 py-0.5 text-[11px] text-amber-800">
                                                    Sin costo completo
                                                </span>
                                            )}
                                        </td>
                                        <td className="px-4 py-2 text-right tabular-nums">{moneda(f.ingreso)}</td>
                                        <td className="px-4 py-2 text-right tabular-nums">{f.costo === null ? '—' : moneda(f.costo)}</td>
                                        <td
                                            className={`px-4 py-2 text-right font-medium tabular-nums ${Number(f.margen) < 0 ? 'text-red-700' : 'text-gray-800'}`}
                                        >
                                            {f.margen === null ? '—' : moneda(f.margen)}
                                        </td>
                                        <td className="px-4 py-2 text-right text-gray-600 tabular-nums">{pct(f.margen, f.ingreso)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                ) : (
                    <p className="p-6 text-center text-sm text-gray-500">No hay operaciones en el período.</p>
                )}
                {lista && (
                    <Paginacion datos={lista} onPagina={(p) => aplicar(filtros.vista === 'ventas' ? { pagina_ventas: p } : { pagina_ordenes: p })} />
                )}
            </div>

            <div className="grid gap-4 lg:grid-cols-2">
                <Panel
                    titulo="Costo de módulos y equipos"
                    ayuda="Registrar un costo no cambia el precio de venta ni el stock: queda en el historial y se usa desde ahora."
                >
                    <form
                        className="mb-3 flex gap-2"
                        onSubmit={(e) => {
                            e.preventDefault();
                            aplicar({ q: texto.trim() });
                        }}
                    >
                        <input
                            type="search"
                            value={texto}
                            onChange={(e) => setTexto(e.target.value)}
                            placeholder="Modelo, marca o código…"
                            className={inputClase}
                            aria-label="Buscar ítem"
                        />
                        <button type="submit" className={botonPrimario} aria-label="Buscar">
                            <Search className="size-4" aria-hidden />
                        </button>
                    </form>
                    {filtros.q.length >= 2 && items.length === 0 && <p className="text-sm text-gray-500">Sin resultados para «{filtros.q}».</p>}
                    <ul className="divide-y divide-gray-100">
                        {items.map((i) => (
                            <FilaItem key={i.clave} item={i} editable={puede('finanzas.costos')} />
                        ))}
                    </ul>
                </Panel>

                <SoloAvanzado aviso="El historial de costos registrados está en el modo avanzado.">
                    <Panel titulo="Últimos costos registrados">
                        {historial.length === 0 ? (
                            <p className="text-sm text-gray-500">Todavía no se registraron costos.</p>
                        ) : (
                            <ul className="divide-y divide-gray-100">
                                {historial.map((h) => (
                                    <li key={h.id} className="flex items-start justify-between gap-3 py-2 text-sm">
                                        <span className="min-w-0">
                                            <span className="block truncate font-medium text-gray-800">{h.item}</span>
                                            <span className="block text-xs text-gray-500">
                                                {h.fecha} · {h.origen === 'compra' ? 'Compra a proveedor' : 'Carga manual'}
                                                {h.usuario && ` · ${h.usuario}`}
                                            </span>
                                            {h.observaciones && <span className="block text-xs text-gray-600">{h.observaciones}</span>}
                                        </span>
                                        <span className="shrink-0 font-semibold tabular-nums">{moneda(h.costo)}</span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Panel>
                </SoloAvanzado>
            </div>
        </AdminLayout>
    );
}

function FilaItem({ item, editable }: { item: ItemCosto; editable: boolean }) {
    const form = useForm({ tipo: item.tipo, id: item.id, costo: '', observaciones: '' });
    const margen = item.precio !== null && item.costo !== null ? Number(item.precio) - Number(item.costo) : null;
    return (
        <li className="py-2">
            <div className="flex items-start justify-between gap-3 text-sm">
                <span className="min-w-0">
                    <span className="mr-1.5 rounded bg-gray-100 px-1.5 py-0.5 text-[11px] font-medium text-gray-600 uppercase">
                        {item.tipo === 'equipo' ? 'Equipo' : 'Módulo'}
                    </span>
                    <span className="font-medium text-gray-800">{item.nombre}</span>
                </span>
                <span className="shrink-0 text-right text-xs text-gray-600">
                    <span className="block">Precio: {item.precio ? moneda(item.precio) : 'sin precio'}</span>
                    <span className="block">Costo: {item.costo ? moneda(item.costo) : <em>sin registrar</em>}</span>
                    {margen !== null && (
                        <span className={`block font-medium ${margen < 0 ? 'text-red-700' : 'text-emerald-700'}`}>
                            Margen: {moneda(margen.toFixed(2))}
                        </span>
                    )}
                </span>
            </div>
            {editable && (
                <form
                    className="mt-2 flex flex-wrap items-end gap-2"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.post(route('panel.finanzas.costos.store'), {
                            preserveScroll: true,
                            onSuccess: () => form.reset('costo', 'observaciones'),
                        });
                    }}
                >
                    <Campo label="Nuevo costo" error={form.errors.costo} className="w-32">
                        <input
                            inputMode="decimal"
                            value={form.data.costo}
                            onChange={(e) => form.setData('costo', soloImporte(e.target.value))}
                            className={`${inputClase} h-9`}
                            placeholder="0,00"
                        />
                    </Campo>
                    <Campo label="Nota (opcional)" className="min-w-0 flex-1">
                        <input
                            value={form.data.observaciones}
                            onChange={(e) => form.setData('observaciones', e.target.value)}
                            className={`${inputClase} h-9`}
                            maxLength={255}
                        />
                    </Campo>
                    <button type="submit" disabled={form.processing || form.data.costo.trim() === ''} className={`${botonPrimario} h-9`}>
                        Guardar
                    </button>
                </form>
            )}
        </li>
    );
}
