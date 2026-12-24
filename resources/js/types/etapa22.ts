/** Etapa 22: responsabilidades, jerarquías, datos protegidos, fallas, solicitudes y devoluciones. */

export type Opcion = { valor: string; texto: string };

export type ClaseDato = 'libre' | 'historial' | 'jerarquia' | 'aprobacion';

export type DatoProtegido = {
    campo: string;
    etiqueta: string;
    clase: ClaseDato;
    clase_texto: string;
    valor: string | null;
    editable: string | null | { modalidad: string | null; desde: string | null; hasta: string | null };
    autor: string | null;
    autor_nivel: number;
    autor_origen: string;
    /** directo = se aplica con historial; solicitud = queda como pedido de aprobación; null = sin permiso. */
    modo: 'directo' | 'solicitud' | null;
};

export type Participante = {
    id: number;
    nombre: string;
    rol: string | null;
    nivel: number;
    roles_orden: string[];
    cantidad: number;
    ultima: string | null;
    primera: string | null;
};

export type CambioOrden = {
    id: number;
    campo: string;
    clave: string;
    anterior: string | null;
    nuevo: string | null;
    usuario: string | null;
    nivel: number;
    motivo: string | null;
    solicitud_id: number | null;
    fecha: string;
};

export type NotaOrden = { id: number; texto: string; usuario: string | null; fecha: string };

export type Etapa22Orden = {
    participantes: { personas: Participante[]; linea: { usuario: string; tipo: string; texto: string; fecha: string }[] };
    datos: DatoProtegido[];
    mi_nivel: number;
    cambios: CambioOrden[];
    notas: NotaOrden[];
    puede_nota: boolean;
    fallas: Opcion[];
    fallas_opciones: Opcion[];
    identificacion: 'imei' | 'serie';
    responsables: Opcion[];
};

export type TipoEquipoOpcion = Opcion & { identificacion: 'imei' | 'serie'; fallas: Opcion[] };

export type SolicitudFila = {
    id: number;
    orden_id: number;
    numero: string | null;
    ambito: 'pacto' | 'dato';
    tipo: string;
    tipo_texto: string;
    valor_texto: string | null;
    valor_anterior: string | null;
    clase: string | null;
    autor_original: string | null;
    autor_nivel: number | null;
    solicitante_nivel: number | null;
    motivo: string | null;
    estado: string;
    estado_texto: string;
    respuesta: string | null;
    aclaracion_respuesta: string | null;
    usuario: string | null;
    resolvio: string | null;
    mia: boolean;
    puede_resolver: boolean;
    fecha: string;
    resuelto: string | null;
};

export type CargoClave = 'sin_asignar' | 'mias' | 'otros' | 'intervencion';

export type BloqueACargo = {
    cantidad: number;
    tarjetas: import('./tablero').TarjetaOrden[];
    intervencion: number;
    supervisa: boolean;
    /** «Mis órdenes» separadas (solo para quien toma órdenes). */
    mis?: {
        pendientes: import('./tablero').TarjetaOrden[];
        en_pausa: import('./tablero').TarjetaOrden[];
        listas: import('./tablero').TarjetaOrden[];
        entregadas: import('./tablero').TarjetaOrden[];
        cantidades: { tomadas: number; asignadas: number; todas: number; en_pausa: number; listas: number; entregadas: number };
    } | null;
};
