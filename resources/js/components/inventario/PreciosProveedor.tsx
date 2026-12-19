/**
 * Precio del artículo en el listado del inventario, con el desplegable de precios por proveedor.
 *
 * - Muestra el precio del proveedor preferido (el del artículo).
 * - Con más de un renglón (proveedores o «Sin proveedor»), una flecha abre la lista: proveedor, stock y precio (y costo
 *   si se puede ver). Elegir uno (con «inventario.editar») lo vuelve el preferido y el artículo pasa a tener su precio.
 * - El servidor decide todo (ValoresArticulo::elegirProveedor); acá solo se muestra y se pide el cambio.
 */
import { Popover, PopoverButton, PopoverPanel } from '@headlessui/react';
import { router } from '@inertiajs/react';
import { ChevronDown, Star } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { usePuede } from '@/lib/permisos';
import type { PorProveedor } from '@/types/inventario';

type Props = {
    articuloId: number;
    filas: PorProveedor[];
    /** Texto del precio del artículo, ya formateado. */
    precio: string;
    moneda: (valor: number) => string;
};

export default function PreciosProveedor({ articuloId, filas, precio, moneda }: Props) {
    const puedeElegir = usePuede()('inventario.editar');
    const [guardando, setGuardando] = useState(false);
    const [error, setError] = useState<string | null>(null);
    if (filas.length < 2) {
        return <>{precio}</>;
    }
    const elegir = (proveedorId: number, cerrar: () => void) => {
        router.put(
            route('panel.inventario.proveedor', articuloId),
            { proveedor_id: proveedorId },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => {
                    setGuardando(true);
                    setError(null);
                },
                onSuccess: () => cerrar(),
                onError: (e) => setError(e.proveedor_id ?? 'No se pudo elegir el proveedor.'),
                onFinish: () => setGuardando(false),
            },
        );
    };

    return (
        <Popover className="inline-block">
            <PopoverButton
                aria-label="Precios por proveedor"
                className="inline-flex items-center gap-1 rounded-md px-1 hover:bg-gray-100 focus-visible:ring-2 focus-visible:ring-brand-300 focus-visible:outline-none"
            >
                {precio}
                <ChevronDown className="size-3.5 text-gray-400" aria-hidden="true" />
            </PopoverButton>
            <PopoverPanel anchor="bottom end" className="z-50 mt-1 w-72 rounded-xl border border-gray-200 bg-white p-2 text-left shadow-theme-lg">
                {({ close }) => (
                    <>
                        <p className="px-2 pt-1 pb-2 text-xs font-semibold tracking-wide text-gray-500 uppercase">Precios por proveedor</p>
                        <ul className="space-y-1">
                            {filas.map((f) => {
                                const elegible = puedeElegir && f.id !== null && !f.preferido;
                                const contenido = (
                                    <>
                                        <span className="flex min-w-0 items-center gap-1">
                                            {f.preferido && (
                                                <Star className="size-3.5 shrink-0 fill-amber-400 text-amber-400" aria-label="Preferido" />
                                            )}
                                            <span className={`truncate ${f.preferido ? 'font-semibold text-gray-900' : 'text-gray-700'}`}>
                                                {f.nombre}
                                            </span>
                                        </span>
                                        <span className="text-xs text-gray-500">Stock {f.stock}</span>
                                        <span className="text-right font-medium text-gray-900 tabular-nums">
                                            {f.precio === undefined ? (
                                                ''
                                            ) : f.precio === null ? (
                                                <span className="text-xs text-gray-400">Sin precio</span>
                                            ) : (
                                                moneda(Number(f.precio))
                                            )}
                                            {f.costo != null && f.costo.pesos !== null && (
                                                <span className="block text-[11px] font-normal text-gray-500">
                                                    Costo {moneda(Number(f.costo.pesos))}
                                                </span>
                                            )}
                                        </span>
                                    </>
                                );
                                const clase = 'grid w-full grid-cols-[1fr_auto_6rem] items-center gap-2 rounded-lg px-2 py-1.5 text-sm';
                                return (
                                    <li key={f.id ?? 'sin'}>
                                        {elegible ? (
                                            <button
                                                type="button"
                                                disabled={guardando}
                                                onClick={() => elegir(f.id as number, close)}
                                                title="Elegir este proveedor: el artículo pasa a tener su precio"
                                                className={`${clase} hover:bg-brand-50 disabled:opacity-50`}
                                            >
                                                {contenido}
                                            </button>
                                        ) : (
                                            <div className={`${clase} ${f.preferido ? 'bg-amber-50' : ''}`}>{contenido}</div>
                                        )}
                                    </li>
                                );
                            })}
                        </ul>
                        {puedeElegir && <p className="px-2 pt-2 text-[11px] text-gray-500">Tocá un proveedor para que sea el preferido.</p>}
                        {error && <p className="px-2 pt-1 text-xs text-error-600">{error}</p>}
                    </>
                )}
            </PopoverPanel>
        </Popover>
    );
}
