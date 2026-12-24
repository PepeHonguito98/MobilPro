/**
 * Piezas comunes de las estadísticas por persona (Inicio y Estadísticas del equipo): tipos, colores de serie en orden
 * fijo (variables --serie-N de admin.css) y formato de cada indicador.
 */
import { duracion } from '@/lib/reloj';
import { moneda } from '@/types/clientes';

export type Indicador =
    | 'reparadas'
    | 'no_reparadas'
    | 'cotizadas'
    | 'tomadas'
    | 'entregadas'
    | 'segundos'
    | 'ventas'
    | 'vendido'
    | 'cobrado'
    | 'recibidas'
    | 'aceptados'
    | 'devoluciones'
    | 'acciones'
    | 'unidades'
    | 'facturado_ordenes';

/** Estado actual del taller por técnico (sin comparación con el período anterior). */
export type IndicadorEstado = 'pendientes' | 'pendientes_periodo' | 'listas_hoy';

/** Totales de una persona. Los importes no llegan si quien mira no los puede ver. */
export type Totales = Record<Exclude<Indicador, 'vendido' | 'cobrado' | 'facturado_ordenes'>, number> & {
    vendido?: string;
    cobrado?: string;
    facturado_ordenes?: string;
    ticket?: string;
};

export type PuntoSerie = { clave: string; etiqueta: string; valores: Partial<Record<Indicador, Record<string, number | string>>> };

export const NOMBRES: Record<Indicador, string> = {
    reparadas: 'Reparadas',
    no_reparadas: 'No reparadas',
    cotizadas: 'Cotizadas',
    tomadas: 'Tomadas',
    entregadas: 'Entregadas',
    segundos: 'Horas trabajadas',
    ventas: 'Ventas',
    vendido: 'Importe vendido',
    cobrado: 'Importe cobrado',
    recibidas: 'Órdenes recibidas',
    aceptados: 'Presupuestos aceptados',
    devoluciones: 'Devoluciones',
    acciones: 'Acciones registradas',
    unidades: 'Unidades vendidas',
    facturado_ordenes: 'Órdenes facturadas',
};

export const NOMBRES_ESTADO: Record<IndicadorEstado, string> = {
    pendientes: 'Pendientes (todas)',
    pendientes_periodo: 'Pendientes del período',
    listas_hoy: 'Listas hoy',
};

export const IMPORTES: Indicador[] = ['vendido', 'cobrado', 'facturado_ordenes'];

/** Color de la serie n (0 a 7); desde la 8.ª, el gris de «Otros». */
export const color = (n: number) => (n >= 0 && n < 8 ? `var(--serie-${n + 1})` : 'var(--serie-otros)');

/** Valor numérico de un indicador (importes y segundos incluidos). */
export const numero = (v: number | string | null | undefined) => (v === null || v === undefined ? 0 : Number(v));

/** Texto de un indicador con su unidad. */
export function formato(ind: Indicador, v: number | string | null | undefined): string {
    if (v === null || v === undefined) {
        return '—';
    }
    if (IMPORTES.includes(ind)) {
        return moneda(String(v));
    }
    if (ind === 'segundos') {
        return Number(v) === 0 ? '0 h' : duracion(Number(v));
    }
    return Number(v).toLocaleString('es-AR');
}

/** Variación en % contra el período anterior (null si antes era 0). */
export function variacion(actual: number, anterior: number): number | null {
    return anterior === 0 ? null : Math.round(((actual - anterior) / Math.abs(anterior)) * 100);
}

/** Estilo del cuadro de detalle de Recharts, con los colores del tema. */
export const tooltipEstilo = {
    contentStyle: { borderRadius: 12, border: '1px solid var(--color-gray-200)', background: 'var(--color-gray-50)', fontSize: 12 },
    labelStyle: { color: 'var(--color-gray-800)', fontWeight: 600 },
    itemStyle: { color: 'var(--color-gray-700)' },
};

/** Ejes y cuadrícula tenues. */
export const ejeEstilo = { stroke: 'var(--color-gray-300)', tick: { fill: 'var(--color-gray-500)', fontSize: 11 } };
