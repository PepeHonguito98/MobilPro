/**
 * Tipos de Ajustes (etapa 13, P02): apariencia (logos, colores y configuraciones de marca),
 * simulación y permisos. HandleInertiaRequests::share() comparte la apariencia activa.
 */
import type { Colores } from '@/lib/tema';

export type TipoLogo = 'menu' | 'compacto' | 'comprobante';

/** Logo de un lugar: oficial de la marca o imagen subida, con su versión para fondo oscuro. */
export type LogoMarca = {
    fuente: 'oficial' | 'archivo';
    /** Marca del logo oficial (mobil-xpress, la-clinica…); null en imágenes propias. */
    marca: string | null;
    forma: string | null;
    variante: string | null;
    /** URL para fondo claro (y para imprimir). */
    claro: string;
    /** URL para modo oscuro (en comprobantes, la misma que claro). */
    oscuro: string;
    /** Porcentaje del tamaño base del lugar (60–140). */
    tamano: number;
};

export type Apariencia = {
    colores: Colores;
    originales: Colores;
    logos: Record<TipoLogo, LogoMarca>;
    perfil: { id: string; nombre: string };
    /** Nombre comercial vigente: el de la configuración activa o el de Ajustes → Negocio. */
    nombre_comercial: string;
};

export type MarcaOficial = {
    nombre: string;
    formas: Record<string, string>;
    variantes: Record<string, string>;
    urls: Record<string, Record<string, { claro: string; oscuro: string }>>;
};

export type VersionMarca = { id: string; fecha: string; usuario: string; motivo: string; colores: Colores };

export type PerfilMarca = {
    id: string;
    nombre: string;
    colores: Colores;
    /** Nombre comercial propio (null: se usa el de Ajustes → Negocio). */
    nombre_comercial: string | null;
    /** Plantilla de la que se creó (solo informativo); null en las demás. */
    plantilla: string | null;
    logos: Record<TipoLogo, LogoMarca>;
    actualizado: string | null;
    activo: boolean;
    historial: VersionMarca[];
};

/** Lo que recibe Ajustes → Apariencia. */
export type AparienciaAjustes = Apariencia & {
    descripciones_logos: Record<TipoLogo, string>;
    marca: Colores;
    formas: Record<string, string>;
    variantes: Record<string, string>;
    oficiales: Record<string, Record<string, { claro: string; oscuro: string }>>;
    marcas_oficiales: Record<string, MarcaOficial>;
    plantillas: Record<string, string>;
    /** Identidades predeterminadas del sistema (siempre disponibles), con su vista previa. */
    catalogo_plantillas: PlantillaMarca[];
    nombre_comercial_negocio: string;
    predeterminados: Record<TipoLogo, { fuente: 'oficial'; forma: string; variante: string }>;
    tamano: { minimo: number; maximo: number };
    activo: string;
    perfiles: PerfilMarca[];
};

export type EstadoSimulacion = {
    /** Este pedido trabaja sobre la base de demostración o la de prueba. */
    activa: boolean;
    /** Es la base elegida (en Ajustes se ven siempre los datos reales). */
    solicitada: boolean;
    /** Fecha de la copia, si se trabaja en PRUEBA. */
    copia: string | null;
};

export type Permiso = 'ver_credenciales' | 'administrar' | 'finanzas';

/** Identidad comercial predeterminada (Apariencia::PLANTILLAS). */
export type PlantillaMarca = {
    clave: string;
    nombre: string;
    descripcion: string;
    nombre_comercial: string | null;
    colores: { principal: string; secundario: string; acento: string };
    logo_menu: { claro: string; oscuro: string };
    logo_compacto: { claro: string; oscuro: string };
    /** Configuraciones guardadas creadas desde esta plantilla. */
    creadas: { id: string; nombre: string; activo: boolean }[];
};
