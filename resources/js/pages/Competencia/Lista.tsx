/**
 * Una lista de precios de la competencia, comparada con nuestros precios. Quien usa Clini corrige con qué artículo se
 * compara cada producto (o marca que no lo tenemos) y puede eliminar la lista.
 */
import { Link, router } from '@inertiajs/react';
import { ArrowLeft, Trash2 } from 'lucide-react';
import { useMemo, useState } from 'react';
import { route } from 'ziggy-js';
import { botonPeligro, botonSecundario, ModalConfirmar } from '@/components/clientes/ui';
import BuscadorProducto from '@/components/operaciones/BuscadorProducto';
import AdminLayout from '@/layouts/AdminLayout';
import { moneda } from '@/types/clientes';

type Precio = {
    id: number;
    descripcion: string;
    precio: string | null;
    moneda: string;
    coincidencia: 'encontrado' | 'dudoso' | 'nuevo' | 'manual';
    coincidencia_texto: string;
    articulo: { id: number; nombre: string; precio: string | null; stock: number } | null;
    /** % de su precio sobre el nuestro: positivo = ellos más caros. */
    diferencia: string | null;
};

type Props = {
    lista: { id: number; competidor: string; fecha: string; archivo: string | null; aviso: string | null };
    puede_editar: boolean;
    precios: Precio[];
};

type Filtro = 'todos' | 'mas_baratos' | 'mas_caros' | 'revisar' | 'no_tenemos';

const FILTROS: Record<Filtro, string> = { todos: 'Todos', mas_baratos: 'Más baratos que nosotros', mas_caros: 'Más caros', revisar: 'A revisar', no_tenemos: 'No lo tenemos' };

function Articulo({ p, editable }: { p: Precio; editable: boolean }) {
    const [cambiando, setCambiando] = useState(false);
    const elegir = (articulo_id: number | null) =>
        router.put(route('panel.competencia.elegir', p.id), { articulo_id }, { preserveScroll: true, onSuccess: () => setCambiando(false) });
    if (cambiando) {
        return (
            <div className="space-y-1">
                <BuscadorProducto tipo="articulo" permitirSinStock placeholder="Buscar nuestro artículo…" onElegir={(a) => elegir(a.id)} />
                <div className="flex gap-3 text-xs">
                    <button type="button" onClick={() => elegir(null)} className="text-gray-600 hover:underline">
                        No lo tenemos
                    </button>
                    <button type="button" onClick={() => setCambiando(false)} className="text-gray-600 hover:underline">
                        Volver
                    </button>
                </div>
            </div>
        );
    }
    return (
        <div>
            {p.articulo ? (
                <p className="text-gray-800">
                    {p.articulo.nombre}
                    <span className="block text-xs text-gray-500">
                        {p.articulo.precio !== null ? moneda(p.articulo.precio) : 'sin precio'} · stock {p.articulo.stock}
                    </span>
                </p>
            ) : (
                <p className="text-gray-500">—</p>
            )}
            <p className="text-xs">
                <span className={p.coincidencia === 'dudoso' ? 'font-medium text-amber-700' : 'text-gray-500'}>{p.coincidencia_texto}</span>
                {editable && (
                    <button type="button" onClick={() => setCambiando(true)} className="ml-2 text-brand-600 hover:underline">
                        {p.articulo ? 'Cambiar' : 'Elegir'}
                    </button>
                )}
            </p>
        </div>
    );
}

export default function Lista({ lista, puede_editar, precios }: Props) {
    const [filtro, setFiltro] = useState<Filtro>('todos');
    const [eliminar, setEliminar] = useState(false);
    const visibles = useMemo(
        () =>
            precios.filter((p) => {
                const d = p.diferencia === null ? null : Number(p.diferencia);
                return {
                    todos: true,
                    mas_baratos: d !== null && d < 0,
                    mas_caros: d !== null && d > 0,
                    revisar: p.coincidencia === 'dudoso',
                    no_tenemos: p.articulo === null,
                }[filtro];
            }),
        [precios, filtro],
    );

    return (
        <AdminLayout title={`Lista de ${lista.competidor}`}>
            <div className="mx-auto max-w-6xl space-y-4">
                <section className="space-y-2 rounded-2xl border border-gray-200 bg-white p-5">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <h1 className="text-lg font-semibold text-gray-800">
                            {lista.competidor} · lista del {lista.fecha}
                        </h1>
                        <div className="flex gap-2">
                            {puede_editar && (
                                <button type="button" onClick={() => setEliminar(true)} className={botonPeligro}>
                                    <Trash2 className="size-4" aria-hidden="true" />
                                    Eliminar
                                </button>
                            )}
                            <Link href={route('panel.competencia.index')} className={botonSecundario}>
                                <ArrowLeft className="size-4" aria-hidden="true" />
                                Competencia
                            </Link>
                        </div>
                    </div>
                    {lista.aviso && <p className="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">{lista.aviso}</p>}
                    <p className="text-sm text-gray-600">La diferencia se calcula solo con los dos precios en pesos. Positiva: ellos están más caros.</p>
                    <div className="flex flex-wrap gap-2">
                        {(Object.keys(FILTROS) as Filtro[]).map((f) => (
                            <button
                                key={f}
                                type="button"
                                onClick={() => setFiltro(f)}
                                className={`rounded-full px-3 py-1 text-sm ${filtro === f ? 'bg-brand-500 text-white' : 'bg-gray-100 text-gray-700'}`}
                            >
                                {FILTROS[f]}
                            </button>
                        ))}
                    </div>
                </section>
                <section className="overflow-x-auto rounded-2xl border border-gray-200 bg-white">
                    <table className="w-full text-sm">
                        <thead className="bg-gray-50 text-left text-xs text-gray-500">
                            <tr>
                                <th className="px-4 py-2">Su producto</th>
                                <th className="px-4 py-2 text-right">Su precio</th>
                                <th className="px-4 py-2">Nuestro artículo</th>
                                <th className="px-4 py-2 text-right">Diferencia</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-gray-100">
                            {visibles.map((p) => {
                                const d = p.diferencia === null ? null : Number(p.diferencia);
                                return (
                                    <tr key={p.id} className="align-top">
                                        <td className="px-4 py-2 text-gray-800">{p.descripcion}</td>
                                        <td className="px-4 py-2 text-right tabular-nums">
                                            {p.precio === null ? <span className="text-gray-400">no se leyó</span> : p.moneda === 'ARS' ? moneda(p.precio) : `${p.moneda} ${p.precio}`}
                                        </td>
                                        <td className="px-4 py-2">
                                            <Articulo p={p} editable={puede_editar} />
                                        </td>
                                        <td className={`px-4 py-2 text-right font-medium tabular-nums ${d === null ? 'text-gray-400' : d < 0 ? 'text-red-600' : d > 0 ? 'text-green-700' : 'text-gray-700'}`}>
                                            {d === null ? '—' : `${d > 0 ? '+' : ''}${p.diferencia} %`}
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                    {visibles.length === 0 && <p className="p-5 text-sm text-gray-500">No hay productos con este filtro.</p>}
                </section>
            </div>
            <ModalConfirmar
                abierto={eliminar}
                titulo="Eliminar la lista"
                onClose={() => setEliminar(false)}
                onConfirmar={() => router.delete(route('panel.competencia.destroy', lista.id))}
                textoBoton="Eliminar"
                peligro
            >
                <p className="text-sm text-gray-600">Se borra esta lista con sus precios. No cambia nada del inventario.</p>
            </ModalConfirmar>
        </AdminLayout>
    );
}
