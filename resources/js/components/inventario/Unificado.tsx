/**
 * Inventario unificado (etapa 14): pestañas «Módulos» y «Equipos a la venta» (cada una
 * con sus datos y reglas, en sus páginas de siempre) y las fotos ilustrativas de la demo.
 */
import { Link } from '@inertiajs/react';
import { Package, Store } from 'lucide-react';
import { route } from 'ziggy-js';

export type FotoDemo = { url: string; credito: string } | null | undefined;

export function PestanasInventario({ actual }: { actual: 'modulos' | 'equipos' }) {
    const pestanas = [
        { clave: 'modulos', texto: 'Módulos', href: route('panel.inventario'), icono: <Package className="size-4" aria-hidden /> },
        { clave: 'equipos', texto: 'Equipos a la venta', href: route('panel.equipos.index'), icono: <Store className="size-4" aria-hidden /> },
    ] as const;

    return (
        <nav aria-label="Inventario" className="mb-4 flex gap-1 rounded-xl border border-gray-200 bg-white p-1 sm:w-fit">
            {pestanas.map((p) => (
                <Link
                    key={p.clave}
                    href={p.href}
                    aria-current={actual === p.clave ? 'page' : undefined}
                    className={`inline-flex flex-1 items-center justify-center gap-2 rounded-lg px-4 py-2 text-sm font-medium sm:flex-none ${
                        actual === p.clave ? 'bg-brand-500 text-white shadow-theme-xs' : 'text-gray-600 hover:bg-gray-100'
                    }`}
                >
                    {p.icono}
                    {p.texto}
                </Link>
            ))}
        </nav>
    );
}

/** Miniatura de listado (solo si hay foto: en la demo). */
export function Miniatura({ foto, alt }: { foto: FotoDemo; alt: string }) {
    if (!foto) {
        return null;
    }
    return (
        <span className="relative block size-11 shrink-0 overflow-hidden rounded-lg border border-gray-200 bg-gray-100">
            <img src={foto.url} alt={`${alt} (imagen ilustrativa)`} loading="lazy" decoding="async" className="size-full object-cover" />
        </span>
    );
}

/** Foto grande de una ficha, con la aclaración de que es ilustrativa y el crédito. */
export function FotoFicha({ foto, alt }: { foto: FotoDemo; alt: string }) {
    if (!foto) {
        return null;
    }
    return (
        <figure className="overflow-hidden rounded-xl border border-gray-200 bg-gray-50">
            <div className="relative">
                <img src={foto.url} alt={`${alt} (imagen ilustrativa)`} loading="lazy" className="mx-auto max-h-56 w-full object-contain" />
                <span className="absolute top-2 left-2 rounded bg-amber-400 px-1.5 py-0.5 text-[10px] font-bold tracking-wide text-amber-950">
                    IMAGEN ILUSTRATIVA
                </span>
            </div>
            <figcaption className="border-t border-gray-200 px-3 py-2 text-[11px] text-gray-500">
                Foto de demostración: no muestra el estado real de ningún equipo. {foto.credito}
            </figcaption>
        </figure>
    );
}
