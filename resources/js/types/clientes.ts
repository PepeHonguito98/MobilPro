/**
 * Tipos del módulo Clientes (ClienteController y CuentaCorriente).
 * Los importes llegan como texto decimal exacto ("15000.00"); acá solo se formatean para mostrar.
 */

export type EstadoCuenta = 'a_favor' | 'deuda' | 'al_dia' | 'sin_movimientos';

export type Cuenta = {
    saldo: string; // > 0 a favor · < 0 deuda
    a_favor: string;
    deuda: string;
    estado: EstadoCuenta;
    movimientos: number;
};

/** Cuenta separada (Billetera::resumen): lo que tiene a favor y lo que debe, sin descontar uno del otro. */
export type ResumenBilletera = { a_favor: string; debe: string; senas: string };

export type AccionContacto = { tipo: 'llamar' | 'whatsapp' | 'email' | 'enlace'; texto: string; url: string };

export type Contacto = {
    id: number;
    tipo: string;
    tipo_texto: string;
    valor: string;
    etiqueta: string | null;
    principal: boolean;
    observaciones: string | null;
    acciones: AccionContacto[];
    aviso: string | null;
    /** Correcciones funcionales: formato internacional (+549…) o null si no es válido. */
    normalizado?: string | null;
    normalizacion?: 'valido' | 'incompleto' | 'invalido' | 'manual' | null;
    normalizacion_texto?: string | null;
};

export type ClienteListado = {
    id: number;
    nombre_completo: string;
    contacto: Contacto | null;
    /** null sin la capacidad "cuentas.ver" (etapa 16A). */
    cuenta: Cuenta | null;
    /** La cuenta separada (a favor / debe); null sin «cuentas.ver» o sin movimientos. */
    billetera?: ResumenBilletera | null;
    dado_de_baja: boolean;
};

export type Opcion = { valor: string; texto: string };

export type Opciones = {
    tipos_contacto: Opcion[];
    tipos_identificacion: Opcion[];
    condiciones_iva: Opcion[];
    tipos_movimiento: (Opcion & { signo: 1 | -1 | null })[];
};

export type DatosFiscales = {
    tipo_identificacion: string | null;
    numero_identificacion: string | null;
    razon_social: string | null;
    nombre_fiscal: string | null;
    domicilio_fiscal: string | null;
    localidad: string | null;
    provincia: string | null;
    codigo_postal: string | null;
    pais: string | null;
    condicion_iva: string | null;
    email_facturacion: string | null;
};

export type Movimiento = {
    id: number;
    fecha: string;
    tipo: string;
    tipo_texto: string;
    concepto: string;
    observaciones: string | null;
    importe: string;
    signo: 1 | -1;
    saldo_resultante: string;
    usuario: string | null;
    registrado: string;
    revierte_a: number | null;
    revertido_por: number | null;
    origen: string | null;
    /** Orden, venta o pedido de origen, con su enlace (null si no tiene o no se puede ver). */
    origen_texto?: string | null;
    origen_enlace?: string | null;
    puede_revertir: boolean;
};

export const ESTADOS_CUENTA: Record<EstadoCuenta, { texto: string; clase: string }> = {
    a_favor: { texto: 'Dinero a favor', clase: 'bg-green-50 text-green-700' },
    deuda: { texto: 'Con deuda', clase: 'bg-red-50 text-red-700' },
    al_dia: { texto: 'Al día', clase: 'bg-gray-100 text-gray-600' },
    sin_movimientos: { texto: 'Sin movimientos', clase: 'bg-gray-50 text-gray-400' },
};

const formato = new Intl.NumberFormat('es-AR', { style: 'currency', currency: 'ARS' });

/** "15000.50" → "$ 15.000,50" (solo para mostrar). */
export const moneda = (importe: string | number): string => formato.format(Number(importe));

/** Texto del saldo: "$ 15.000 a favor", "Debe $ 20.000" o "$ 0". */
export const textoSaldo = (c: Cuenta): string =>
    c.estado === 'a_favor' ? `${moneda(c.a_favor)} a favor` : c.estado === 'deuda' ? `Debe ${moneda(c.deuda)}` : moneda('0');

export const claseSaldo = (c: Cuenta): string =>
    c.estado === 'a_favor' ? 'text-green-700' : c.estado === 'deuda' ? 'text-red-600' : 'text-gray-400';
