/** Recepción: lo que se recuerda de la última orden para cargar otra. */
import type { ClienteElegido } from '@/types/operaciones';

export type Accesorio = { nombre: string; cantidad: number; observacion: string };

/** Lo que se recuerda de la última orden para cargar otra (nunca credenciales ni accesorios). */
export type Recordado = {
    numero: string;
    cliente: ClienteElegido | null;
    tipos_trabajo: string[];
    tipos_detalle: Record<string, string>;
    falla_declarada: string;
    precio_modalidad: string;
    precio_desde: string;
    precio_hasta: string;
    fecha_estimada: string;
    medio_comunicacion: string;
    tecnico_id: string;
};

export type Inicial = Partial<Omit<Recordado, 'numero' | 'cliente'>> & { cliente?: ClienteElegido | null; copiadoDe?: string; copiados?: string };

export const CLAVE_RECORDADO = 'mobilpro.recepcion.ultima';

export function leerRecordado(numero?: string): Recordado | null {
    try {
        const r = JSON.parse(sessionStorage.getItem(CLAVE_RECORDADO) ?? 'null') as Recordado | null;
        return r && (!numero || r.numero === numero || r.numero === '') ? r : null;
    } catch {
        return null;
    }
}
