/** Menú de acciones y columnas del listado de inventario (ver MenuTabla), con el importador de herramientas. */
import { Link } from '@inertiajs/react';
import MenuTabla from '@/components/ui/MenuTabla';
import type { ColumnasMenu } from '@/components/ui/MenuTabla';

export type { ColumnaDisponible } from '@/components/ui/MenuTabla';

/** urlImportarHerramientas y urlEtiquetas: solo quien edita inventario; null: no se muestran. */
export default function MenuInventario({
    urlImportarHerramientas,
    urlEtiquetas,
    ...menu
}: ColumnasMenu & { urlImportarHerramientas?: string | null; urlEtiquetas?: string | null }) {
    return (
        <MenuTabla
            {...menu}
            textoNuevo="Nuevo artículo"
            nombreVista="Tabla"
            className="ml-auto sm:ml-0"
            acciones={
                (urlImportarHerramientas || urlEtiquetas) && (
                    <>
                        {urlEtiquetas && (
                            <Link href={urlEtiquetas} className="flex items-center gap-2 rounded-lg px-2.5 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                                Etiquetas de cajas
                            </Link>
                        )}
                        {urlImportarHerramientas && (
                            <Link
                                href={urlImportarHerramientas}
                                className="flex items-center gap-2 rounded-lg px-2.5 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50"
                            >
                                Importar herramientas
                            </Link>
                        )}
                    </>
                )
            }
        />
    );
}
