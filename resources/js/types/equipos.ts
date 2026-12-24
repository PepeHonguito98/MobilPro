/**
 * Tipos del inventario comercial de equipos (EquipoVentaController).
 * Independiente de los módulos: nada de esto sale de articulos_inventario.
 */
import { moneda } from '@/types/clientes';

/** sin_cargar = stock todavía no informado (≠ sin_stock, que es 0 confirmado). */
export type EstadoStockEquipo = 'disponible' | 'bajo' | 'sin_stock' | 'sin_cargar';

export type EquipoListado = {
    id: number;
    foto?: { url: string; credito: string } | null; // etapa 14: solo en la demo
    dispositivo_id: number;
    marca: string;
    modelo: string;
    nombre: string; // modelo con su marca
    variante: string; // "256 GB · 8 GB RAM · Usado" (solo lo informado)
    condicion: 'nuevo' | 'usado' | null;
    ram_gb: number | null;
    almacenamiento_gb: number | null;
    precio: number | null; // null = "A definir"
    /** Solo con «inventario.costos»: costo actual en pesos, ganancia y % sobre el costo (null sin costo o sin precio). */
    costo?: string | null;
    ganancia?: string | null;
    ganancia_pct?: string | null;
    stock: number | null; // null = sin cargar
    stock_minimo: number | null;
    estado: EstadoStockEquipo;
    estado_fisico: string | null;
    bateria: number | null;
    accesorios: string | null;
    descripcion: string | null;
    observaciones: string | null;
    requiere_revision: boolean;
    /** O3: prestado al cliente de una orden (null = no). */
    prestado?: { orden_id: number; orden: string; desde: string | null } | null;
    motivo_revision: string | null;
    origen: string | null;
    /** Proveedor del equipo (null sin cargar o sin la migración). */
    proveedor?: string | null;
};

export const ESTADOS_STOCK_EQUIPO: Record<EstadoStockEquipo, { texto: string; punto: string }> = {
    disponible: { texto: 'Stock disponible', punto: 'bg-green-500' },
    bajo: { texto: 'Stock bajo', punto: 'bg-yellow-400' },
    sin_stock: { texto: 'Sin stock', punto: 'bg-red-500' },
    sin_cargar: { texto: 'Stock sin cargar', punto: 'border-2 border-gray-300 bg-gray-100' },
};

export const precioEquipo = (precio: number | null): string =>
    precio === null ? 'A definir' : moneda(precio);

export const capacidad = (gb: number | null): string => (gb === null ? '—' : gb >= 1024 && gb % 1024 === 0 ? `${gb / 1024} TB` : `${gb} GB`);
