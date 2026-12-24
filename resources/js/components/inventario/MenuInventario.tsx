/** Menú de acciones y columnas del listado de inventario (ver MenuTabla): recuento, garantía, exportar, etiquetas e importador. */
import { Link } from '@inertiajs/react';
import { ClipboardCheck, FileSpreadsheet, PackageX, Printer, Tags, Upload } from 'lucide-react';
import type { ReactNode } from 'react';
import MenuTabla from '@/components/ui/MenuTabla';
import type { ColumnasMenu } from '@/components/ui/MenuTabla';

export type { ColumnaDisponible } from '@/components/ui/MenuTabla';

const claseAccion = 'flex w-full items-center gap-2 rounded-lg px-2.5 py-2 text-left text-sm font-medium text-gray-700 hover:bg-gray-50';

/** Cada acción es opcional: null (o sin pasar) no se muestra. urlImportarHerramientas y urlEtiquetas: solo quien edita inventario. */
type Props = ColumnasMenu & {
    urlImportarHerramientas?: string | null;
    urlEtiquetas?: string | null;
    /** Abre el alta de un recuento de stock. */
    onRecuento?: (() => void) | null;
    /** Abre el apartado de un artículo para devolver al proveedor por garantía. */
    onGarantia?: (() => void) | null;
    /** Todo lo filtrado, para imprimir o guardar como PDF / para abrir en Excel. */
    urlImprimir?: string | null;
    urlExcel?: string | null;
};

export default function MenuInventario({ urlImportarHerramientas, urlEtiquetas, onRecuento, onGarantia, urlImprimir, urlExcel, ...menu }: Props) {
    const icono = (nodo: ReactNode) => <span className="text-gray-500 [&>svg]:size-4">{nodo}</span>;
    const hay = onRecuento || onGarantia || urlImprimir || urlExcel || urlEtiquetas || urlImportarHerramientas;

    return (
        <MenuTabla
            {...menu}
            textoNuevo="Nuevo artículo"
            nombreVista="Tabla"
            className="ml-auto sm:ml-0"
            acciones={
                hay && (
                    <>
                        {onRecuento && (
                            <button type="button" onClick={onRecuento} className={claseAccion}>
                                {icono(<ClipboardCheck aria-hidden="true" />)} Recuento de stock
                            </button>
                        )}
                        {onGarantia && (
                            <button type="button" onClick={onGarantia} className={claseAccion}>
                                {icono(<PackageX aria-hidden="true" />)} Garantía al proveedor
                            </button>
                        )}
                        {urlImprimir && (
                            <a href={urlImprimir} target="_blank" rel="noopener" className={claseAccion} title="Todo lo filtrado, para imprimir o guardar como PDF">
                                {icono(<Printer aria-hidden="true" />)} Imprimir / PDF
                            </a>
                        )}
                        {urlExcel && (
                            <a href={urlExcel} className={claseAccion} title="Todo lo filtrado, para abrir en Excel">
                                {icono(<FileSpreadsheet aria-hidden="true" />)} Excel
                            </a>
                        )}
                        {urlEtiquetas && (
                            <Link href={urlEtiquetas} className={claseAccion}>
                                {icono(<Tags aria-hidden="true" />)} Etiquetas de cajas
                            </Link>
                        )}
                        {urlImportarHerramientas && (
                            <Link href={urlImportarHerramientas} className={claseAccion}>
                                {icono(<Upload aria-hidden="true" />)} Importar herramientas
                            </Link>
                        )}
                    </>
                )
            }
        />
    );
}
