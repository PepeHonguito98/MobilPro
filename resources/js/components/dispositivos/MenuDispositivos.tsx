/**
 * Menú de acciones y columnas del catálogo de dispositivos y de los equipos a la venta (ver MenuTabla).
 * Vista: "Compacta" (estado del stock, modelo y precio; para celulares) o "Extendida" (tabla técnica del catálogo).
 */
import MenuTabla from '@/components/ui/MenuTabla';
import type { ColumnasMenu } from '@/components/ui/MenuTabla';

export type { ColumnaDisponible } from '@/components/ui/MenuTabla';
export type VistaDispositivos = 'compacta' | 'extendida';

type Props = ColumnasMenu & {
    /** Opcional: equipos a la venta usa el botón «Ver» común (VistaRegistros). */
    vista?: VistaDispositivos;
    onCambiarVista?: (vista: VistaDispositivos) => void;
    /** Texto de la acción de alta (también se usa en Equipos para la venta). */
    textoNuevo?: string;
};

const VISTAS: { valor: VistaDispositivos; texto: string }[] = [
    { valor: 'compacta', texto: 'Compacta' },
    { valor: 'extendida', texto: 'Extendida' },
];

export default function MenuDispositivos({ vista, onCambiarVista, textoNuevo = 'Nuevo dispositivo', ...menu }: Props) {
    return (
        <MenuTabla
            {...menu}
            textoNuevo={textoNuevo}
            nombreVista="Extendida"
            vista={vista && onCambiarVista && { etiqueta: 'Vista del catálogo', opciones: VISTAS, valor: vista, onCambiar: onCambiarVista }}
        />
    );
}
