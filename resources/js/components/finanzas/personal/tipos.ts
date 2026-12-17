/** Finanzas › Personal: tipos de los datos que arma NominaController. */
import type { CuentaPagoOpcion } from '@/components/finanzas/CuentaPago';
import type { DivisaOpcion } from '@/components/finanzas/Divisa';
import type { Plata } from '@/components/finanzas/OrigenPlata';

export type Op = { valor: string; texto: string };

export type Persona = {
    id: number;
    nombre: string;
    puesto: string | null;
    activo: boolean;
    user_id: number | null;
    tipo: 'empleado' | 'socio';
    precio_hora: string | null;
    sueldo_mensual: string | null;
    /** Null: sin precio por hora ni sueldo cargado. */
    costos: { jornada: string; semana: string; mes: string } | null;
    /** Solo con el MODO AVATAR: costos y horas a su nombre (eliminarla pide a quién pasarlos). */
    registros?: number;
};

export type Hora = {
    id: number;
    personal_id: number;
    persona: string | null;
    fecha: string;
    /** AAAA-MM */
    periodo: string;
    horas: string;
    precio_hora: string;
    importe: string;
    nota: string | null;
    costo_id: number | null;
};

export type Costo = {
    id: number;
    personal_id: number;
    persona: string | null;
    periodo: string;
    concepto: string;
    importe: string;
    anulado: boolean;
    motivo: string | null;
};

export type PropsPersonal = {
    disponible: boolean;
    filtros: { desde: string; hasta: string };
    resumen: { filas: { id: number; nombre: string; puesto: string | null; total: string; periodos: Record<string, string> }[]; periodos: string[]; total: string };
    personal: Persona[];
    /** Null: la base no tiene la migración de horas. */
    horas: { pendientes: Hora[]; pagadas: Hora[] } | null;
    plata: Plata | null;
    jornada: { dia: number; semana: number; mes: number };
    costos: Costo[];
    usuarios: Op[];
    categorias: Op[];
    medios: Op[];
    cuentas: CuentaPagoOpcion[];
    divisas: DivisaOpcion[];
    periodo_actual: string;
    hoy: string;
    demo: boolean;
};
