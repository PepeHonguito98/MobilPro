/**
 * Inventario unificado: barra de clasificación comercial (Repuestos · Equipos · Insumos ·
 * Accesorios · Otros), los íconos de cada clasificación y categoría, y las fotos
 * ilustrativas de la demo. Equipos tiene su propia página (equipos a la venta); las demás
 * son la misma página de artículos filtrada por clasificación.
 */
import { Link } from '@inertiajs/react';
import { BatteryFull, Boxes, CircuitBoard, Cpu, Droplets, Headphones, Layers, MonitorSmartphone, PanelTop, Recycle, Smartphone } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { route } from 'ziggy-js';

export type FotoDemo = { url: string; credito: string } | null | undefined;

export type Clasificacion = { clave: 'repuestos' | 'equipos' | 'insumos' | 'accesorios' | 'otros'; texto: string; cantidad: number };

/** Ícono de cada clasificación (los mismos en la barra y en los listados). */
export const ICONO_CLASIFICACION: Record<Clasificacion['clave'], LucideIcon> = {
    repuestos: Cpu,
    equipos: Smartphone,
    insumos: Droplets,
    accesorios: Headphones,
    otros: Boxes,
};

/** Ícono de cada categoría de artículo (las de Repuestos tienen el suyo). */
export const ICONO_CATEGORIA: Record<string, LucideIcon> = {
    modulo: MonitorSmartphone,
    glass: PanelTop,
    bateria: BatteryFull,
    subplaca: CircuitBoard,
    tapa: Layers,
    refaccionado: Recycle,
    insumo: Droplets,
    accesorio: Headphones,
    otro: Boxes,
};

export function IconoCategoria({ categoria, className = 'size-5' }: { categoria?: string | null; className?: string }) {
    const Icono = ICONO_CATEGORIA[categoria ?? 'modulo'] ?? Cpu;
    return <Icono className={className} aria-hidden="true" />;
}

export function PestanasInventario({ actual, clasificaciones }: { actual: Clasificacion['clave']; clasificaciones: Clasificacion[] }) {
    return (
        <nav aria-label="Clasificación del inventario" className="custom-scrollbar mb-4 overflow-x-auto">
            <div className="flex w-max min-w-full gap-1 rounded-xl border border-gray-200 bg-white p-1 sm:min-w-0">
                {clasificaciones.map((c) => {
                    const Icono = ICONO_CLASIFICACION[c.clave];
                    const activa = actual === c.clave;
                    return (
                        <Link
                            key={c.clave}
                            href={
                                c.clave === 'equipos'
                                    ? route('panel.equipos.index')
                                    : route('panel.inventario', c.clave === 'repuestos' ? {} : { clasificacion: c.clave })
                            }
                            aria-current={activa ? 'page' : undefined}
                            className={`inline-flex flex-1 items-center justify-center gap-2 rounded-lg px-3.5 py-2 text-sm font-medium whitespace-nowrap sm:flex-none ${
                                activa ? 'bg-brand-500 text-white shadow-theme-xs' : 'text-gray-600 hover:bg-gray-100'
                            }`}
                        >
                            <Icono className="size-4" aria-hidden="true" />
                            {c.texto}
                            <span
                                className={`rounded-full px-1.5 text-xs tabular-nums ${activa ? 'bg-white/20 text-white' : 'bg-gray-100 text-gray-500'}`}
                            >
                                {c.cantidad}
                            </span>
                        </Link>
                    );
                })}
            </div>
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
