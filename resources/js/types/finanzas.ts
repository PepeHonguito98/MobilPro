/** Indicadores económicos de un período (App\Support\Finanzas\Indicadores, etapa 17A). */
export type EconomiaPeriodo = {
    presupuestado: { minimo: string; maximo: string; ordenes: number };
    cotizado: { total: string; cantidad: number };
    aprobado: { total: string; cantidad: number };
    realizado: { total: string; cantidad: number };
    facturado: { total: string; ventas: string; ventas_brutas: string; devoluciones_ventas: string; ordenes: string; cantidad_ventas: number };
    cobrado: string;
    devuelto: string;
    revertido: string;
    neto: string;
    por_medio: { medio: string; nombre: string; neto: string }[];
    sin_medio: number;
};

// ---------------------------------------------------------------- Etapa 19: finanzas y contabilidad

export type Opcion = { valor: string; texto: string };

/** Cuenta financiera activa donde puede entrar un cobro (Cuentas::paraCobro). */
export type CuentaCobro = {
    id: number;
    nombre: string;
    medio: string;
    por_defecto: boolean;
    /** «Cuenta desconocida»: recibe los cobros por transferencia sin cuenta elegida. */
    sistema?: boolean;
    alias?: string | null;
    cbu?: string | null;
    /** A nombre de quién figura la cuenta. */
    titular?: string | null;
};

/** Saldo de un medio de pago (caja). */
export type SaldoMedio = { medio: string; nombre: string; saldo: string };

export type RetiroEnCaja = {
    id: number;
    estado: 'pendiente' | 'rendido' | 'anulado';
    comprado?: string;
    devuelto?: string;
    falta?: string;
    compras?: { id: number; articulo: string; cantidad: number; importe: string; proveedor: string | null; revertida: boolean }[];
};

export type MovimientoCaja = {
    id: number;
    /** Venta de origen, si el usuario puede abrirla (el concepto lleva a ella). */
    venta?: { id: number; numero: string; eliminada: boolean; abrible: boolean } | null;
    /** Retiro del personal: lo comprado (no mueve la caja), el vuelto y lo que falta rendir. */
    retiro?: RetiroEnCaja | null;
    fecha: string;
    tipo: string;
    tipo_texto: string;
    sentido: 1 | -1;
    importe: string;
    medio: string;
    concepto: string;
    observaciones: string | null;
    usuario: string | null;
    /** Etapa 1: cuenta financiera del movimiento (null = sin asignar), con su id y color. */
    cuenta?: string | null;
    cuenta_id?: number | null;
    cuenta_color?: string | null;
    /** Divisas: movimiento de una cuenta en divisa (cantidad y cotización; el importe es su equivalente en pesos). */
    divisa?: { moneda: string; cantidad: string; cotizacion: string } | null;
    estado: 'vigente' | 'revertido' | 'reversion';
    historico: boolean;
    sin_orden: boolean;
    anulable: boolean;
    /** Solo con el MODO AVATAR activo: eliminar y recuperar (null en el bloqueo = se puede). */
    avatar: { eliminado: boolean; bloqueo_eliminar: string | null; bloqueo_recuperar: string | null;
        /** Pasar a otra cuenta del mismo medio (cobros y devoluciones de clientes). */
        bloqueo_mover?: string | null;
        medio?: string | null;
        cuenta_id?: number | null;
    } | null;
};

/** Resumen de la caja de un período (App\Support\Finanzas\ResumenCaja). */
export type GrupoResumenCaja = {
    clave: 'ingresos_reales' | 'cobros_eliminadas' | 'otros_ingresos' | 'devoluciones' | 'costos' | 'retiros' | 'otras_salidas' | 'entre_cuentas';
    texto: string;
    entradas: string;
    salidas: string;
    neto: string;
    detalle: { texto: string; neto: string }[];
};
export type ResumenCaja = { grupos: GrupoResumenCaja[]; entradas: string; salidas: string; resultado: string };

export type GastoFila = {
    id: number;
    fecha: string;
    categoria: string | null;
    proveedor: string | null;
    descripcion: string;
    importe: string;
    medio: string;
    /** Divisas: gasto pagado desde una cuenta en divisa (el importe es su equivalente en pesos). */
    divisa?: { moneda: string; cantidad: string; cotizacion: string } | null;
    comprobante: boolean;
    comprobante_numero: string | null;
    usuario: string | null;
    anulado: boolean;
    anulacion: string | null;
    /** Solo con el MODO AVATAR activo. */
    avatar: {
        bloqueo: string | null;
        recuperable: boolean;
        categoria_id: string;
        proveedor_id: string;
        medio_clave: string;
        fecha_edicion: string;
    } | null;
};

export type CategoriaGasto = { id: number; nombre: string; activo: boolean };

/** Margen de una venta o reparación (costo null = sin costo registrado). */
export type Margen = { ingreso: string; costo: string | null; margen: string | null; completo: boolean };
export type MargenAcumulado = { ingreso: string; costo: string; margen: string; cantidad: number; sin_costo: number };

export type ItemCosto = {
    clave: string;
    tipo: 'articulo' | 'equipo';
    id: number;
    nombre: string;
    precio: string | null;
    costo: string | null;
    stock: number | null;
};
export type CostoRegistrado = {
    id: number;
    fecha: string;
    item: string;
    tipo: string;
    costo: string;
    origen: string;
    observaciones: string | null;
    usuario: string | null;
};

/** Costos asignados a una orden (ficha de la orden, etapa 19C). */
export type CostosOrden = {
    lineas: { id: number; tipo: string; descripcion: string; importe: string; usuario: string | null; fecha: string; revierte_id: number | null }[];
    margen: Margen;
    entregada: boolean;
    tipos: Opcion[];
};

export type SaldoProveedor = { deuda: string; vencido: string; compras: string; pagos: string };
export type ProveedorSaldo = SaldoProveedor & { id: number; nombre: string; activo: boolean };
export type LineaCompra = { tipo: string; id: number; descripcion: string; cantidad: number; costo_unitario: string };
export type MovimientoProveedor = {
    id: number;
    fecha: string;
    tipo: string;
    tipo_texto: string;
    efecto: 1 | -1;
    importe: string;
    descripcion: string;
    comprobante: string | null;
    vencimiento: string | null;
    vencido: boolean;
    medio: string | null;
    lineas: LineaCompra[];
    usuario: string | null;
    revertido: boolean;
    revertible: boolean;
    /** Caja, etapa C: compras ↔ pagos que las cancelan. */
    vinculos?: { id: number; fecha: string; tipo: string; importe: string }[];
    compra?: { pagado: string; pendiente: string; estado: 'pendiente' | 'parcial' | 'pagada' } | null;
    sin_aplicar?: string | null;
    stock_ingresado?: boolean;
};

/** Caja, etapa C: compra con saldo pendiente, para elegir a qué compras se aplica un pago. */
export type CompraPendiente = { id: number; fecha: string; importe: string; pagado: string; pendiente: string; estado: string; descripcion: string; vencimiento: string | null };

export type CuentaContable = {
    id: number;
    codigo: string;
    nombre: string;
    tipo: string;
    tipo_texto: string;
    imputable: boolean;
    activa: boolean;
    sistema: boolean;
};
export type AsientoFila = {
    id: number;
    numero: number;
    fecha: string;
    descripcion: string;
    tipo: string;
    tipo_texto: string;
    total: string;
    usuario: string | null;
    revertido_por: number | null;
    revierte: number | null;
    revertible: boolean;
    lineas: { cuenta: string; debe: string; haber: string; detalle: string | null }[];
};
export type FilaBalance = { id: number; codigo: string; nombre: string; tipo: string; debe: string; haber: string; saldo: string };
export type LibroMayor = {
    cuenta: { id: number; codigo: string; nombre: string; tipo: string };
    anterior: string;
    lineas: { asiento_id: number; numero: number; fecha: string; descripcion: string; debe: string; haber: string; saldo: string }[];
    final: string;
    recortado: boolean;
};
export type Resultado = {
    ingresos_operativos: string;
    costos: string;
    resultado_bruto: string;
    otros_ingresos: string;
    gastos: string;
    resultado_neto: string;
    detalle: FilaBalance[];
};
export type PeriodoContable = {
    periodo: string;
    estado: 'abierto' | 'cerrado';
    asientos: number;
    en_curso: boolean;
    cerrado_por: string | null;
    cerrado_at: string | null;
    observaciones: string | null;
};
export type Flujo = { entradas: string; salidas: string; neto: string; por_tipo: { tipo: string; texto: string; neto: string }[] };
export type Deudas = {
    clientes_deben: string;
    clientes_cantidad: number;
    clientes_a_favor: string;
    proveedores: (SaldoProveedor & { id: number; nombre: string })[];
    proveedores_total: string;
    proveedores_vencido: string;
};
