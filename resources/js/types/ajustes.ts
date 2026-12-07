/**
 * Tipos de Ajustes (etapa 13): apariencia (logos y colores), simulación y permisos.
 * Los comparte HandleInertiaRequests::share() en todas las páginas.
 */
import type { Colores } from '@/lib/tema';

export type TipoLogo = 'menu' | 'compacto' | 'comprobante';

export type Apariencia = {
    colores: Colores;
    originales: Colores;
    /** URL del logo subido (privado, sirve solo con sesión) o null si se usa el predeterminado. */
    logos: Record<TipoLogo, string | null>;
};

export type EstadoSimulacion = {
    /** Este pedido trabaja sobre la base de demostración. */
    activa: boolean;
    /** El usuario activó la simulación (en Ajustes se ven siempre los datos reales). */
    solicitada: boolean;
};

export type Permiso = 'ver_credenciales' | 'administrar' | 'finanzas';
