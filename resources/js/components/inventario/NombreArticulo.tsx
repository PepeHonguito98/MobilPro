/**
 * Nombre visible de un artículo, en una sola línea, armado con los datos
 * del catálogo de dispositivos (marca + modelo comercial):
 *
 *   SAMSUNG Galaxy A13 / Galaxy A23 OLED C/M Azul · ITECNICO
 *
 * Solo dibuja: el orden de los modelos, cuándo se escribe la marca y cuál
 * coincide con la búsqueda vienen calculados desde Laravel
 * (App\Support\Inventario\NombreArticulo).
 *
 * - La marca se escribe una vez por grupo y no se repite si el modelo ya la dice.
 * - Con búsqueda activa, los modelos que no coinciden van en gris (pero visibles).
 * - "C/M" = con marco. No muestra "sin marco", "negro" ni proveedor vacío.
 * - Sin compatibilidades cargadas, muestra la marca y el nombre interno original.
 */
import { Fragment } from 'react';
import type { NombreArticuloDatos } from '@/types/inventario';

type Props = {
    nombre: NombreArticuloDatos;
};

export default function NombreArticulo({ nombre }: Props) {
    // Calidad, C/M y color ya vienen depurados desde Laravel (no repite lo que dice el texto original).
    const extras = nombre.extras;

    return (
        <span className="text-sm font-medium text-gray-800" title={nombre.texto}>
            {nombre.compatibles.length === 0 ? (
                <span>
                    {nombre.mostrar_marca && `${nombre.marca} `}
                    {nombre.modelo_original}
                </span>
            ) : (
                nombre.compatibles.map((c, i) => (
                    <Fragment key={c.id}>
                        {i > 0 && <span className="text-gray-400"> / </span>}
                        <span className={nombre.hay_busqueda && !c.coincide ? 'font-normal text-gray-400' : undefined}>
                            {c.mostrar_marca && `${c.marca} `}
                            {c.modelo}
                        </span>
                    </Fragment>
                ))
            )}
            {extras.length > 0 && <span className="font-normal text-gray-600"> {extras.join(' ')}</span>}
            {nombre.proveedor && (
                <span className="font-normal text-gray-500">
                    {' · '}
                    {nombre.proveedor}
                </span>
            )}
        </span>
    );
}
