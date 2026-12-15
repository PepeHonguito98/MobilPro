/**
 * Fotos opcionales de un artículo (hasta `maximo`, con una principal que se ve en el listado).
 *
 * - CargaFotos: sección del formulario. En un artículo existente cada cambio se guarda al momento; en uno nuevo las
 *   fotos se eligen acá y viajan con el formulario.
 * - GaleriaArticulo: las fotos en la ficha de consulta.
 */
import { router } from '@inertiajs/react';
import { ImagePlus, Star, Trash2 } from 'lucide-react';
import { useEffect, useState } from 'react';
import { route } from 'ziggy-js';
import { achicarFoto } from '@/lib/achicarFoto';
import type { FotoArticulo } from '@/types/inventario';

type PropsCarga = {
    maximo: number;
    /** null = artículo nuevo: las fotos quedan en `nuevas` hasta guardar. */
    articuloId: number | null;
    fotos: FotoArticulo[];
    nuevas: File[];
    onNuevas: (fotos: File[]) => void;
    error?: string;
};

const botonIcono = 'flex size-9 items-center justify-center rounded-lg border border-gray-300 bg-white text-gray-600 hover:bg-gray-50 disabled:opacity-50';

/** Miniatura de un archivo todavía no subido (libera la dirección temporal al desmontarse). */
function VistaPrevia({ archivo, alt }: { archivo: File; alt: string }) {
    const [url, setUrl] = useState<string | null>(null);
    useEffect(() => {
        const temporal = URL.createObjectURL(archivo);
        setUrl(temporal);
        return () => URL.revokeObjectURL(temporal);
    }, [archivo]);
    return url ? <img src={url} alt={alt} className="size-full object-cover" /> : null;
}

export function CargaFotos({ maximo, articuloId, fotos, nuevas, onNuevas, error }: PropsCarga) {
    const [ocupado, setOcupado] = useState(false);
    const [aviso, setAviso] = useState<string | null>(null);
    const cantidad = articuloId === null ? nuevas.length : fotos.length;
    const libres = maximo - cantidad;

    const opciones = {
        preserveScroll: true,
        preserveState: true, // no se pierde lo escrito en el formulario
        onError: (e: Record<string, string>) => setAviso(Object.values(e)[0] ?? 'No se pudo guardar el cambio.'),
        onFinish: () => setOcupado(false),
    };

    const elegir = async (lista: FileList | null) => {
        const elegidos = [...(lista ?? [])];
        if (elegidos.length === 0) {
            return;
        }
        if (elegidos.length > libres) {
            setAviso(`Podés agregar ${libres === 1 ? 'una foto más' : `${libres} fotos más`}.`);
            return;
        }
        setAviso(null);
        setOcupado(true);
        try {
            const listas = await Promise.all(elegidos.map(achicarFoto));
            if (articuloId === null) {
                onNuevas([...nuevas, ...listas]);
                setOcupado(false);
            } else {
                router.post(route('panel.inventario.fotos.store', articuloId), { fotos: listas }, { ...opciones, forceFormData: true });
            }
        } catch (e) {
            setAviso(e instanceof Error ? e.message : 'No se pudo preparar la foto.');
            setOcupado(false);
        }
    };

    const hacerPrincipal = (i: number) => {
        setAviso(null);
        if (articuloId === null) {
            onNuevas([nuevas[i], ...nuevas.filter((_, j) => j !== i)]);
            return;
        }
        setOcupado(true);
        router.put(route('panel.inventario.fotos.principal', { articulo: articuloId, foto: fotos[i].id }), {}, opciones);
    };

    const quitar = (i: number) => {
        setAviso(null);
        if (articuloId === null) {
            onNuevas(nuevas.filter((_, j) => j !== i));
            return;
        }
        if (!window.confirm('¿Quitar esta foto del artículo?')) {
            return;
        }
        setOcupado(true);
        router.delete(route('panel.inventario.fotos.destroy', { articulo: articuloId, foto: fotos[i].id }), opciones);
    };

    const imagenes =
        articuloId === null
            ? nuevas.map((f, i) => ({ clave: `${f.name}-${f.lastModified}-${i}`, principal: i === 0, vista: <VistaPrevia archivo={f} alt={`Foto ${i + 1}`} /> }))
            : fotos.map((f, i) => ({ clave: String(f.id), principal: f.principal, vista: <img src={f.url} alt={`Foto ${i + 1}`} loading="lazy" className="size-full object-cover" /> }));

    return (
        <div className="space-y-3">
            {imagenes.length > 0 && (
                <ul className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5">
                    {imagenes.map((f, i) => (
                        <li key={f.clave} className="overflow-hidden rounded-lg border border-gray-200">
                            <div className="relative aspect-square bg-gray-100">
                                {f.vista}
                                {f.principal && (
                                    <span className="absolute top-1.5 left-1.5 rounded-full bg-brand-500 px-2 py-0.5 text-[11px] font-medium text-white">Principal</span>
                                )}
                            </div>
                            <div className="flex justify-end gap-2 p-2">
                                {!f.principal && (
                                    <button type="button" disabled={ocupado} onClick={() => hacerPrincipal(i)} className={botonIcono} title="Usar como principal" aria-label={`Usar la foto ${i + 1} como principal`}>
                                        <Star className="size-4" />
                                    </button>
                                )}
                                <button type="button" disabled={ocupado} onClick={() => quitar(i)} className={`${botonIcono} hover:text-red-600`} title="Quitar foto" aria-label={`Quitar la foto ${i + 1}`}>
                                    <Trash2 className="size-4" />
                                </button>
                            </div>
                        </li>
                    ))}
                </ul>
            )}
            <div className="flex flex-wrap items-center gap-3">
                {libres > 0 && (
                    <label
                        className={`inline-flex items-center gap-2 rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-700 focus-within:ring-2 focus-within:ring-brand-500/30 ${ocupado ? 'opacity-50' : 'cursor-pointer hover:bg-gray-50'}`}
                    >
                        <ImagePlus className="size-4" />
                        {ocupado ? 'Procesando…' : 'Agregar fotos'}
                        <input
                            type="file"
                            accept="image/*"
                            multiple
                            className="sr-only"
                            disabled={ocupado}
                            onChange={(e) => {
                                void elegir(e.target.files);
                                e.target.value = ''; // permite volver a elegir el mismo archivo
                            }}
                        />
                    </label>
                )}
                <span className="text-xs text-gray-500">
                    Opcional. Hasta {maximo} fotos. {articuloId === null ? 'Se guardan con el artículo.' : 'Los cambios se guardan al momento.'}
                </span>
            </div>
            {(aviso ?? error) && (
                <p role="alert" className="text-sm text-red-600">
                    {aviso ?? error}
                </p>
            )}
        </div>
    );
}

/** Fotos en la ficha: una grande y, si hay más, las miniaturas para cambiarla. */
export function GaleriaArticulo({ fotos, alt }: { fotos: FotoArticulo[]; alt: string }) {
    const [elegida, setElegida] = useState(fotos[0]?.id);
    const actual = fotos.find((f) => f.id === elegida) ?? fotos[0];
    if (!actual) {
        return null;
    }
    return (
        <div className="space-y-2">
            <a href={actual.url} target="_blank" rel="noreferrer" title="Ver en tamaño completo" className="block overflow-hidden rounded-xl border border-gray-200 bg-gray-50">
                <img src={actual.url} alt={alt} className="mx-auto h-56 w-full object-contain sm:h-72" />
            </a>
            {fotos.length > 1 && (
                <div className="flex flex-wrap gap-2">
                    {fotos.map((f, i) => (
                        <button
                            key={f.id}
                            type="button"
                            onClick={() => setElegida(f.id)}
                            aria-label={`Ver la foto ${i + 1}`}
                            aria-pressed={f.id === actual.id}
                            className={`size-14 overflow-hidden rounded-lg border-2 ${f.id === actual.id ? 'border-brand-500' : 'border-gray-200 hover:border-gray-300'}`}
                        >
                            <img src={f.url} alt="" loading="lazy" className="size-full object-cover" />
                        </button>
                    ))}
                </div>
            )}
        </div>
    );
}
