/** Caja del día: tipos de los datos que arma CajaDelDiaController. */
import type { OrdenTaller } from '@/components/finanzas/CompraRetiro';
import type { TransferenciaFila } from '@/components/finanzas/LlegadaTransferencia';
import type { Opcion } from '@/types/finanzas';
import type { MarcaOpcion } from '@/types/inventario';

type Evento = {
    id: number;
    hora: string;
    accion: string;
    usuario: string | null;
    motivo: string | null;
};

export type Conteo = {
    hora: string;
    por: string | null;
    esperado: string | null;
    contado: string | null;
    diferencia: string | null;
    observaciones: string | null;
    /** Detalle por cuenta de efectivo y si la diferencia quedó como ajuste de caja. */
    cuentas: { id: string; nombre: string; esperado: string; contado: string; diferencia: string }[];
    ajustado: boolean;
};

/** Cuenta de efectivo que se cuenta al abrir y al cerrar («sin»: efectivo sin cuenta asignada). */
export type CuentaEfectivo = { id: string; nombre: string; saldo: string };

type Jornada = {
    id: number;
    fecha: string;
    /** false: cierre iniciado ayer que se termina pasada la medianoche. */
    de_hoy: boolean;
    estado: 'abierta' | 'cerrando' | 'cerrada';
    estado_texto: string;
    apertura: Conteo | null;
    cierre_iniciado: {
        hora: string;
        por: string | null;
        soy_yo: boolean;
    } | null;
    desbloqueo: { hora: string; por: string | null } | null;
    cierre: Conteo | null;
    /** Cancelar lo hecho por error: quien lo hizo (el mismo día) o un socio. */
    puede_anular_apertura: boolean;
    puede_cancelar_cierre: boolean;
    puede_reabrir: boolean;
    /** El cierre (iniciado o terminado) es de este usuario. */
    cierre_propio: boolean;
    con_ajuste: boolean;
    eventos: Evento[];
};

export type Devolucion = { id: number; importe: string; revertida: boolean };

export type Compra = { id: number; articulo: string; cantidad: number; importe: string; en_orden: boolean; revertida: boolean; proveedor: string | null };

export type Retiro = {
    id: number;
    fecha: string;
    responsable: string | null;
    importe: string;
    motivo: string;
    comprobante: boolean;
    estado: 'pendiente' | 'rendido' | 'anulado';
    /** Quien lo cargó, si no es el responsable. */
    cargado_por: string | null;
    comprado: string;
    devuelto: string;
    falta: string;
    puede_cargar_compra: boolean;
    compras: Compra[];
    devoluciones: Devolucion[];
};

export type MedioCierre = {
    id: number;
    nombre: string;
    esperado: string | null;
    contado: string | null;
    diferencia: string | null;
    estado: 'borrador' | 'conciliado';
};

type Reciente = {
    id: number;
    fecha: string;
    estado: Jornada['estado'];
    estado_texto: string;
    cerrada_por: string | null;
    efectivo_diferencia: string | null;
    medios: MedioCierre[];
};

export type Props = {
    migrada: boolean;
    hoy: string;
    jornada: Jornada | null;
    efectivo_esperado: string;
    cuentas_efectivo: CuentaEfectivo[];
    /** Transferencias y tarjetas: vacío para quien no supervisa la caja. */
    medios: { medio: string; nombre: string; esperado: string }[];
    retiros_hoy: Retiro[];
    pendientes: Retiro[];
    /** Transferencias que «llegan más tarde» y nadie confirmó todavía. */
    transferencias_pendientes?: TransferenciaFila[];
    recientes: Reciente[];
    categorias: Opcion[];
    ahora: string;
    demo: boolean;
    /** Sin caja.cerrar: solo «Mis retiros por rendir». */
    solo_mis_retiros: boolean;
    mis_retiros: Retiro[];
    /** La base admite compras con retiros (migración aplicada). */
    compras: boolean;
    /** La compra guarda el proveedor (migración aplicada). */
    compras_proveedor: boolean;
    personal: { id: number; nombre: string }[];
    ordenes_taller: OrdenTaller[];
    marcas: MarcaOpcion[];
    categorias_articulo: Record<string, string> | null;
};
