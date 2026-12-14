export type Modulo = 'orden' | 'venta';

export type Intervencion = {
    id: number;
    fecha: string;
    usuario: string;
    entorno: string;
    modulo: Modulo | 'gasto' | 'caja' | 'cuenta';
    modulo_id: number;
    referencia: string;
    operacion: string;
    campo: string | null;
    anterior: string | null;
    nuevo: string | null;
    motivo: string;
    recupera_id: number | null;
};

export type IntervencionDeFicha = Intervencion & { recuperable: boolean; cambio: boolean };

export type Valor = string | number | boolean | null;

export type CampoAvatar = {
    campo: string;
    etiqueta: string;
    tipo: 'texto' | 'largo' | 'numero' | 'importe' | 'fecha' | 'dia' | 'booleano' | 'opcion' | 'usuario' | 'cliente' | 'dispositivo';
    obligatorio: boolean;
    valor: Valor;
    texto: string | null;
    opciones: Record<string, string> | null;
};

export type GrupoAvatar = { entidad: string; id: number; titulo: string; campos: CampoAvatar[] };

export type DocumentoAvatar = {
    id: number;
    titulo: string;
    descuento: string;
    total: string;
    lineas: { id: number; descripcion: string; cantidad: string; precio: string }[];
};

export type MovimientoAvatar = {
    id: number;
    fecha: string;
    tipo: string;
    concepto: string;
    cliente: string | null;
    importe: string;
    signo: number;
    revertido: boolean;
    reversible: boolean;
};
