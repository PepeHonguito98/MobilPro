/**
 * Precios de la competencia (/panel/competencia): las listas de precios de cada competidor, guardadas con su fecha.
 * Quien usa Clini sube una lista (texto o PDF); Clini la lee y la cruza con el inventario.
 */
import { Link, useForm } from '@inertiajs/react';
import { Upload } from 'lucide-react';
import type { FormEvent } from 'react';
import { route } from 'ziggy-js';
import { botonPrimario, Campo, inputClase } from '@/components/clientes/ui';
import AdminLayout from '@/layouts/AdminLayout';

type Props = {
    migrada: boolean;
    puede_cargar: boolean;
    cupo: { hoy: number; limite: number } | null;
    competidores: { id: number; nombre: string; listas: { id: number; fecha: string; productos: number; archivo: string | null; subida_por: string | null }[] }[];
};

function Subir({ competidores, cupo }: { competidores: Props['competidores']; cupo: Props['cupo'] }) {
    const form = useForm<{ competidor: string; fecha: string; texto: string; archivo: File | null }>({ competidor: '', fecha: '', texto: '', archivo: null });
    const enviar = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('panel.competencia.store'), { forceFormData: true });
    };
    return (
        <form onSubmit={enviar} className="space-y-3 rounded-2xl border border-gray-200 bg-white p-5">
            <h2 className="font-semibold text-gray-800">Subir una lista</h2>
            <div className="grid gap-3 sm:grid-cols-2">
                <Campo label="Competidor" ayuda="Si es nuevo, se crea con este nombre." error={form.errors.competidor}>
                    <input list="competidores" value={form.data.competidor} onChange={(e) => form.setData('competidor', e.target.value)} className={inputClase} />
                    <datalist id="competidores">
                        {competidores.map((c) => (
                            <option key={c.id} value={c.nombre} />
                        ))}
                    </datalist>
                </Campo>
                <Campo label="Fecha de la lista" ayuda="Vacía: hoy." error={form.errors.fecha}>
                    <input type="date" value={form.data.fecha} onChange={(e) => form.setData('fecha', e.target.value)} className={inputClase} />
                </Campo>
            </div>
            <Campo label="Texto de la lista" ayuda="Pegala tal cual. O subí el PDF abajo." error={form.errors.texto}>
                <textarea value={form.data.texto} onChange={(e) => form.setData('texto', e.target.value)} rows={5} className={inputClase} />
            </Campo>
            <Campo label="PDF de la lista" error={form.errors.archivo}>
                <input type="file" accept="application/pdf" onChange={(e) => form.setData('archivo', e.target.files?.[0] ?? null)} className="text-sm" />
            </Campo>
            <div className="flex flex-wrap items-center justify-between gap-2">
                <p className="text-xs text-gray-500">
                    Clini la lee con IA (usa una de las lecturas del día{cupo ? `: van ${cupo.hoy} de ${cupo.limite}` : ''}). Lo que no lee con seguridad queda vacío.
                </p>
                <button type="submit" disabled={form.processing} className={botonPrimario}>
                    <Upload className="size-4" aria-hidden="true" />
                    {form.processing ? 'Leyendo…' : 'Leer y comparar'}
                </button>
            </div>
        </form>
    );
}

export default function Index({ migrada, puede_cargar, cupo, competidores }: Props) {
    return (
        <AdminLayout title="Precios de la competencia">
            <div className="mx-auto max-w-5xl space-y-4">
                <section className="space-y-2 rounded-2xl border border-gray-200 bg-white p-5">
                    <h1 className="text-lg font-semibold text-gray-800">Precios de la competencia</h1>
                    <p className="text-sm text-gray-600">
                        Cada lista queda guardada con su fecha. Abrila para ver, producto por producto, su precio, el nuestro y la diferencia.
                    </p>
                    {!migrada && <p className="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">Falta una actualización de la base de datos para usar esta página.</p>}
                </section>
                {migrada && puede_cargar && <Subir competidores={competidores} cupo={cupo} />}
                <section className="overflow-hidden rounded-2xl border border-gray-200 bg-white">
                    {competidores.length === 0 ? (
                        <p className="p-5 text-sm text-gray-500">Todavía no hay listas de la competencia.</p>
                    ) : (
                        <ul className="divide-y divide-gray-100">
                            {competidores.map((c) => (
                                <li key={c.id} className="px-5 py-3">
                                    <p className="font-medium text-gray-800">{c.nombre}</p>
                                    <ul className="mt-1 space-y-1">
                                        {c.listas.map((l, i) => (
                                            <li key={l.id}>
                                                <Link href={route('panel.competencia.show', l.id)} className="text-sm text-brand-600 hover:underline">
                                                    Lista del {l.fecha}
                                                </Link>
                                                <span className="text-xs text-gray-500">
                                                    {' '}
                                                    · {l.productos} productos{l.subida_por ? ` · ${l.subida_por}` : ''}
                                                    {i === 0 ? ' · la más reciente' : ''}
                                                </span>
                                            </li>
                                        ))}
                                    </ul>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            </div>
        </AdminLayout>
    );
}
