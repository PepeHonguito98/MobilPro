/** Pestañas de Historial de ventas: las ventas confirmadas y los pedidos (encargos con seña). */
import { Link } from '@inertiajs/react';
import { route } from 'ziggy-js';

export default function PestanasVentas({
    activa,
    pedidosAbiertos,
}: {
    activa: 'ventas' | 'pedidos';
    pedidosAbiertos: number;
}) {
    const clase = (si: boolean) =>
        `inline-flex items-center gap-2 border-b-2 px-4 py-2 text-sm font-medium ${si ? 'border-brand-600 text-brand-700' : 'border-transparent text-gray-600 hover:text-gray-800'}`;

    return (
        <nav
            className="mb-4 flex border-b border-gray-200"
            aria-label="Ventas y pedidos"
        >
            <Link
                href={route('panel.ventas.index')}
                className={clase(activa === 'ventas')}
                aria-current={activa === 'ventas' ? 'page' : undefined}
            >
                Ventas
            </Link>
            <Link
                href={route('panel.pedidos.index')}
                className={clase(activa === 'pedidos')}
                aria-current={activa === 'pedidos' ? 'page' : undefined}
            >
                Pedidos
                {pedidosAbiertos > 0 && (
                    <span className="rounded-full bg-amber-100 px-2 text-xs font-semibold text-amber-800">
                        {pedidosAbiertos}
                    </span>
                )}
            </Link>
        </nav>
    );
}
