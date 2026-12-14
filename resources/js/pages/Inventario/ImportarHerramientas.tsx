/**
 * Importación del catálogo de herramientas (/panel/inventario/importar-herramientas).
 *
 * La renderiza ImportacionHerramientasController. Muestra cada artículo con su foto, precio y
 * duplicados detectados; permite corregir nombre y precio, cambiar la foto y decidir qué hacer con
 * los duplicados. Nada se guarda en el inventario hasta confirmar. El stock nunca se modifica.
 */
import { Link, router, usePage } from '@inertiajs/react';
import { AlertTriangle, ArrowLeft, ImagePlus, RotateCcw, Trash2 } from 'lucide-react';
import { useRef, useState } from 'react';
import { route } from 'ziggy-js';
import { AvisoExito, botonPrimario, botonSecundario, inputClase } from '@/components/clientes/ui';
import AdminLayout from '@/layouts/AdminLayout';
import { moneda } from '@/types/clientes';

type Duplicado = { id: number; nombre: string; categoria: string; precio: string; activo: boolean; tipo: 'exacto' | 'similar' };
type Item = {
    id: string;
    fila: number | null;
    nombre: string;
    nombre_origen: string;
    precio: string | null;
    precio_origen: string;
    precio_modificado: boolean;
    unidad: string | null;
    disponibilidad: string;
    observacion: string | null;
    foto: { origen: 'lote' | 'subida'; distancia: number | null; hash: string | null } | null;
    foto_quitada: boolean;
    decision: 'crear' | 'omitir' | null;
    importado_id: number | null;
    duplicados: Duplicado[];
    problemas: string[];
    avisos: string[];
    accion: 'crear' | 'omitir' | 'pendiente';
};
type Previa = {
    items: Item[];
    resumen: Record<'total' | 'crear' | 'omitir' | 'pendientes' | 'con_duplicados' | 'sin_foto' | 'con_problemas' | 'ya_importados', number>;
    puede_confirmar: boolean;
    bloqueos: string[];
};
type Props = {
    disponible: boolean;
    error: string | null;
    previa: Previa | null;
    categorias: { valor: string; texto: string }[];
    categoria_inicial: string;
    base: 'real' | 'demo';
    nombre_base: string;
};

const ETIQUETA = {
    crear: { texto: 'Se crea', clase: 'bg-green-50 text-green-700 border-green-200' },
    omitir: { texto: 'Se omite', clase: 'bg-gray-100 text-gray-600 border-gray-200' },
    pendiente: { texto: 'Decidir', clase: 'bg-amber-50 text-amber-800 border-amber-300' },
} as const;

const rutaItem = (nombre: string, id: string) => route(`panel.inventario.importar-herramientas.${nombre}`, { id });

export default function ImportarHerramientas(p: Props) {
    const errores = usePage().props.errors as Record<string, string>;
    const [categoria, setCategoria] = useState(p.categoria_inicial);
    const [confirmo, setConfirmo] = useState(false);
    const [enviando, setEnviando] = useState(false);

    const confirmar = () => {
        setEnviando(true);
        router.post(route('panel.inventario.importar-herramientas.confirmar'), { categoria, confirmo }, { onFinish: () => setEnviando(false), preserveScroll: true });
    };

    return (
        <AdminLayout title="Importar herramientas">
            <Link href={route('panel.inventario')} className="mb-3 inline-flex items-center gap-1 text-sm text-gray-600 hover:text-gray-900">
                <ArrowLeft className="size-4" aria-hidden /> Volver al inventario
            </Link>
            <AvisoExito />
            {errores.importacion && (
                <p role="alert" className="mb-4 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                    {errores.importacion}
                </p>
            )}
            {Object.entries(errores)
                .filter(([k]) => k !== 'importacion')
                .map(([k, m]) => (
                    <p key={k} role="alert" className="mb-2 rounded-xl border border-red-200 bg-red-50 px-4 py-2 text-sm text-red-800">
                        {m}
                    </p>
                ))}

            <p
                className={`mb-4 rounded-xl border px-4 py-2 text-sm ${p.base === 'real' ? 'border-red-200 bg-red-50 text-red-900' : 'border-amber-200 bg-amber-50 text-amber-900'}`}
                role="note"
            >
                {p.base === 'real' ? (
                    <>
                        <strong>Base REAL</strong> ({p.nombre_base}): al confirmar se crean artículos en el negocio.
                    </>
                ) : (
                    <>
                        <strong>Base de demostración</strong> ({p.nombre_base}): lo que se importe acá no afecta al negocio real.
                    </>
                )}
            </p>

            {!p.disponible && (
                <p className="rounded-2xl border border-gray-200 bg-white p-6 text-sm text-gray-600">
                    No se encontraron los archivos de origen en <code>storage/app/importaciones/herramientas</code>.
                </p>
            )}
            {p.error && <p className="rounded-2xl border border-red-200 bg-red-50 p-6 text-sm text-red-800">Los archivos de origen no son válidos: {p.error}</p>}

            {p.previa && (
                <>
                    <section className="mb-4 rounded-2xl border border-gray-200 bg-white p-4">
                        <h2 className="text-base font-semibold text-gray-900">Catálogo de herramientas · vista previa</h2>
                        <p className="mt-1 text-sm text-gray-600">
                            Revisá cada artículo antes de confirmar. Solo se <strong>crean artículos nuevos</strong>: no se modifica ni se duplica ninguno existente, y el{' '}
                            <strong>stock no se actualiza</strong> (se crean con 0 unidades; la «disponibilidad» del Excel queda como texto informativo).
                        </p>
                        <dl className="mt-3 grid grid-cols-2 gap-2 text-sm sm:grid-cols-4 lg:grid-cols-7">
                            <Dato t="En la lista" v={p.previa.resumen.total} />
                            <Dato t="Se crean" v={p.previa.resumen.crear} fuerte />
                            <Dato t="Se omiten" v={p.previa.resumen.omitir} />
                            <Dato t="Por decidir" v={p.previa.resumen.pendientes} alerta={p.previa.resumen.pendientes > 0} />
                            <Dato t="Con duplicados" v={p.previa.resumen.con_duplicados} />
                            <Dato t="A crear sin foto" v={p.previa.resumen.sin_foto} />
                            <Dato t="Datos por corregir" v={p.previa.resumen.con_problemas} alerta={p.previa.resumen.con_problemas > 0} />
                        </dl>
                        <button
                            type="button"
                            className={`${botonSecundario} mt-3`}
                            onClick={() => window.confirm('¿Descartar todas las correcciones del borrador? No deshace lo ya importado.') && router.post(route('panel.inventario.importar-herramientas.restablecer'), {}, { preserveScroll: true })}
                        >
                            <RotateCcw className="size-4" aria-hidden /> Descartar correcciones
                        </button>
                    </section>

                    <ul className="mb-24 grid gap-3 lg:grid-cols-2">
                        {p.previa.items.map((i) => (
                            <Fila key={`${i.id}|${i.nombre}|${i.precio}|${i.foto?.hash ?? ''}`} item={i} />
                        ))}
                    </ul>

                    <section className="fixed inset-x-0 bottom-0 z-30 border-t border-gray-200 bg-white/95 px-4 py-3 backdrop-blur lg:pl-[300px]">
                        <div className="mx-auto flex max-w-7xl flex-wrap items-center gap-3">
                            <label className="text-xs text-gray-600">
                                Categoría de inventario
                                <select value={categoria} onChange={(e) => setCategoria(e.target.value)} className={`${inputClase} w-44`}>
                                    {p.categorias.map((c) => (
                                        <option key={c.valor} value={c.valor}>
                                            {c.texto}
                                        </option>
                                    ))}
                                </select>
                            </label>
                            <label className="flex max-w-md items-start gap-2 text-sm text-gray-700">
                                <input type="checkbox" checked={confirmo} onChange={(e) => setConfirmo(e.target.checked)} className="mt-1" />
                                <span>
                                    Revisé la vista previa y confirmo crear {p.previa.resumen.crear} artículo/s en la base <strong>{p.base === 'real' ? 'REAL' : 'de demostración'}</strong>, con stock 0.
                                </span>
                            </label>
                            <button type="button" className={botonPrimario} disabled={!p.previa.puede_confirmar || !confirmo || enviando} onClick={confirmar}>
                                Importar {p.previa.resumen.crear} artículo/s
                            </button>
                            {p.previa.bloqueos.length > 0 && (
                                <ul className="text-xs text-amber-800">
                                    {p.previa.bloqueos.map((b) => (
                                        <li key={b}>• {b}</li>
                                    ))}
                                </ul>
                            )}
                        </div>
                    </section>
                </>
            )}
        </AdminLayout>
    );
}

function Dato({ t, v, fuerte, alerta }: { t: string; v: number; fuerte?: boolean; alerta?: boolean }) {
    return (
        <div className={`rounded-lg border px-3 py-2 ${alerta ? 'border-amber-300 bg-amber-50' : 'border-gray-200 bg-gray-50'}`}>
            <dt className="text-xs text-gray-500">{t}</dt>
            <dd className={`text-lg ${fuerte ? 'font-bold text-gray-900' : 'font-semibold text-gray-700'}`}>{v}</dd>
        </div>
    );
}

function Fila({ item: i }: { item: Item }) {
    const [nombre, setNombre] = useState(i.nombre);
    const [precio, setPrecio] = useState(i.precio ? String(Number(i.precio)).replace('.', ',') : '');
    const archivo = useRef<HTMLInputElement>(null);
    const etiqueta = ETIQUETA[i.accion];
    const guardar = (datos: Record<string, string | null>) => router.put(rutaItem('corregir', i.id), datos, { preserveScroll: true });
    const importado = i.importado_id !== null;

    return (
        <li className={`rounded-2xl border bg-white p-3 ${i.problemas.length > 0 || i.accion === 'pendiente' ? 'border-amber-300' : 'border-gray-200'}`}>
            <div className="flex gap-3">
                <div className="w-28 shrink-0">
                    {i.foto ? (
                        <a href={`${rutaItem('foto', i.id)}?v=${(i.foto.hash ?? '').slice(0, 8)}`} target="_blank" rel="noreferrer">
                            <img
                                src={`${rutaItem('foto', i.id)}?v=${(i.foto.hash ?? '').slice(0, 8)}`}
                                alt={`Foto de ${i.nombre}`}
                                className="size-28 rounded-lg border border-gray-200 object-contain"
                                loading="lazy"
                            />
                        </a>
                    ) : (
                        <div className="flex size-28 items-center justify-center rounded-lg border border-dashed border-gray-300 bg-gray-50 px-2 text-center text-xs text-gray-500">
                            Sin fotografía
                        </div>
                    )}
                    <div className="mt-1.5 flex flex-wrap gap-1">
                        <input
                            ref={archivo}
                            type="file"
                            accept="image/jpeg,image/png,image/webp"
                            className="hidden"
                            onChange={(e) => {
                                const f = e.target.files?.[0];
                                if (f) router.post(rutaItem('foto.subir', i.id), { foto: f }, { forceFormData: true, preserveScroll: true });
                                e.target.value = '';
                            }}
                        />
                        <button type="button" className="rounded border border-gray-300 p-1 text-gray-600 hover:bg-gray-50" title={i.foto ? 'Cambiar foto' : 'Subir foto'} onClick={() => archivo.current?.click()}>
                            <ImagePlus className="size-4" aria-hidden />
                        </button>
                        {i.foto && (
                            <button type="button" className="rounded border border-gray-300 p-1 text-gray-600 hover:bg-gray-50" title="Quitar foto" onClick={() => router.delete(rutaItem('foto.quitar', i.id), { preserveScroll: true })}>
                                <Trash2 className="size-4" aria-hidden />
                            </button>
                        )}
                        {(i.foto_quitada || i.foto?.origen === 'subida') && (
                            <button type="button" className="rounded border border-gray-300 p-1 text-gray-600 hover:bg-gray-50" title="Volver a la foto original" onClick={() => router.post(rutaItem('foto.restaurar', i.id), {}, { preserveScroll: true })}>
                                <RotateCcw className="size-4" aria-hidden />
                            </button>
                        )}
                    </div>
                </div>

                <div className="min-w-0 flex-1">
                    <div className="mb-2 flex items-center justify-between gap-2">
                        <span className="text-xs text-gray-500">Fila {i.fila ?? '—'} del Excel</span>
                        <span className={`rounded-full border px-2 py-0.5 text-xs font-medium ${etiqueta.clase}`}>{importado ? 'Ya importado' : etiqueta.texto}</span>
                    </div>
                    <label className="block text-xs text-gray-600">
                        Nombre
                        <input
                            className={inputClase}
                            value={nombre}
                            maxLength={120}
                            disabled={importado}
                            onChange={(e) => setNombre(e.target.value)}
                            onBlur={() => nombre.trim() !== i.nombre && nombre.trim() !== '' && guardar({ nombre })}
                        />
                    </label>
                    <div className="mt-2 flex items-end gap-3">
                        <label className="block w-36 text-xs text-gray-600">
                            Precio de venta ($)
                            <input
                                className={inputClase}
                                inputMode="decimal"
                                value={precio}
                                disabled={importado}
                                placeholder="Sin precio"
                                onChange={(e) => setPrecio(e.target.value)}
                                onBlur={() => precio.trim() !== '' && precio.trim() !== (i.precio ? String(Number(i.precio)).replace('.', ',') : '') && guardar({ precio })}
                            />
                        </label>
                        <p className="pb-2 text-xs text-gray-500">
                            Original: {i.precio_origen || '—'}
                            {i.unidad ? ` (por ${i.unidad})` : ''}
                            {i.precio_modificado && i.precio ? ` · corregido a ${moneda(i.precio)}` : ''}
                        </p>
                    </div>
                    <p className="mt-1.5 text-xs text-gray-500">
                        Disponibilidad original: <strong>{i.disponibilidad || '—'}</strong> (texto informativo; no es stock).
                    </p>
                    {i.observacion && <p className="mt-1 text-xs text-gray-500">Nota del origen: {i.observacion}</p>}
                </div>
            </div>

            {i.problemas.map((m) => (
                <p key={m} role="alert" className="mt-2 flex items-start gap-1.5 rounded-lg bg-red-50 px-3 py-1.5 text-xs text-red-800">
                    <AlertTriangle className="mt-0.5 size-3.5 shrink-0" aria-hidden /> {m}
                </p>
            ))}
            {i.avisos.map((m) => (
                <p key={m} className="mt-2 rounded-lg bg-amber-50 px-3 py-1.5 text-xs text-amber-900">
                    {m}
                </p>
            ))}
            {i.duplicados.length > 0 && !importado && (
                <div className="mt-2 rounded-lg border border-amber-300 bg-amber-50 p-2 text-xs text-amber-900">
                    <p className="font-semibold">Posible duplicado en el inventario:</p>
                    <ul className="mt-1 space-y-0.5">
                        {i.duplicados.map((d) => (
                            <li key={d.id}>
                                {d.tipo === 'exacto' ? 'Mismo nombre' : 'Parecido'}: «{d.nombre}» · {d.categoria} · {moneda(d.precio)}
                                {d.activo ? '' : ' · inactivo'}
                            </li>
                        ))}
                    </ul>
                    <div className="mt-2 flex gap-2">
                        <button type="button" className={`${botonSecundario} !py-1 text-xs ${i.accion === 'omitir' ? 'ring-2 ring-gray-400' : ''}`} onClick={() => guardar({ decision: 'omitir' })}>
                            Omitir (no crear)
                        </button>
                        <button type="button" className={`${botonSecundario} !py-1 text-xs ${i.accion === 'crear' ? 'ring-2 ring-green-500' : ''}`} onClick={() => guardar({ decision: 'crear' })}>
                            Crear de todos modos
                        </button>
                    </div>
                </div>
            )}
            {i.duplicados.length === 0 && !importado && i.decision === 'omitir' && (
                <button type="button" className="mt-2 text-xs text-gray-600 underline" onClick={() => guardar({ decision: null })}>
                    Omitido a mano — volver a incluir
                </button>
            )}
            {i.duplicados.length === 0 && !importado && i.decision !== 'omitir' && (
                <button type="button" className="mt-2 text-xs text-gray-500 underline" onClick={() => guardar({ decision: 'omitir' })}>
                    No importar este artículo
                </button>
            )}
        </li>
    );
}
