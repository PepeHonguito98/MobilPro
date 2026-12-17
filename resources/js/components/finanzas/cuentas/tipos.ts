/** Finanzas › Cuentas: tipos de los datos que arma CuentasController. */

export type Op = { valor: string; texto: string };

export type Entidad = { id: number; nombre: string; tipo: string; activa: boolean };

export type Cuenta = {
    id: number;
    nombre: string;
    tipo: string;
    tipo_texto: string;
    medio: string;
    medio_texto: string;
    entidad_id: number | null;
    entidad: string | null;
    identificador: string | null;
    orden: number;
    activa: boolean;
    /** En la moneda de la cuenta: pesos o la cantidad en su divisa. */
    saldo: string;
    /** ARS o el código de la divisa en que se lleva la cuenta. */
    moneda?: string;
    /** Cuenta en divisa: pesos de su libro (lo que costó lo que tiene). */
    saldo_pesos_libro?: string | null;
    /** Con movimientos, la moneda no se cambia. */
    con_movimientos?: boolean;
    cuenta_contable: string | null;
    alias?: string | null;
    cbu?: string | null;
    titular?: string | null;
    /** Color para tarjetas y gráficos: el elegido o el de la paleta según el orden. */
    color: string;
    /** El elegido (null = el de la paleta). */
    color_elegido?: string | null;
    /** «Cuenta desconocida»: cuenta del sistema (no se renombra, desactiva ni elimina). */
    sistema?: boolean;
    /** Solo con el MODO AVATAR: qué uso tiene (null = nunca se usó; eliminarla pide a qué cuenta pasar lo suyo). */
    en_uso?: string | null;
};

/** movimientos: solo con el MODO AVATAR (aportes y retiros a su nombre; eliminarlo pide a qué socio pasarlos). */
export type Socio = { id: number; nombre: string; activo: boolean;
    movimientos?: number };

/** Lo que el negocio le debe a un socio por plata que puso de su bolsillo. */
export type DeudaSocio = { id: number; nombre: string; importe: string };

export type Medio = { clave: string; texto: string; cuenta_id: number | null };

export type Acreditacion = {
    id: number;
    fecha: string;
    origen: string;
    destino: string;
    bruto: string;
    comision: string;
    retenciones: string;
    neto: string;
    anulable: boolean;
    caja_id: number | null;
};

export type MovSocio = { id: number; fecha: string; tipo: string; socio: string; importe: string; contrapartida: string; cuenta: string; anulable: boolean };

export type Cierre = { id: number; fecha: string; cuenta: string; sistema: string; contado: string; diferencia: string; observaciones: string | null };

export type SinAsignar = { medio: string; texto: string; cuenta: string; saldo: string; movimientos: number };
