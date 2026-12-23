/**
 * Finanzas › Cuentas: cuenta preferida para cobrar cada categoría del inventario con cada medio de pago (por ejemplo,
 * Módulos en efectivo → «Efectivo módulos»). Solo en las ventas, y solo cuando el pago no eligió una cuenta a mano. Una
 * venta que mezcla categorías reparte cada pago según lo vendido de cada una. Lo guarda CuentasPorCategoria (Laravel).
 */
import { router } from '@inertiajs/react';
import { route } from 'ziggy-js';
import { inputClase } from '@/components/clientes/ui';
import type { Cuenta } from '@/components/finanzas/cuentas/tipos';

export type CategoriaCuentas = {
    categoria: string;
    texto: string;
    medios: Record<string, number>;
};

type Props = {
    categorias: CategoriaCuentas[];
    medios: { clave: string; texto: string }[];
    /** Cuentas activas en pesos. */
    cuentas: Cuenta[];
};

export default function CuentasPorCategoria({
    categorias,
    medios,
    cuentas,
}: Props) {
    // Solo los medios que tienen alguna cuenta para elegir.
    const conCuentas = medios.filter((m) =>
        cuentas.some((c) => c.medio === m.clave),
    );
    if (categorias.length === 0 || conCuentas.length === 0) {
        return null;
    }
    const guardar = (categoria: string, medio: string, cuentaId: string) =>
        router.put(
            route('panel.finanzas.cuentas.categoria'),
            { categoria, medio, cuenta_id: cuentaId || null },
            { preserveScroll: true },
        );
    const configuradas = categorias.filter(
        (c) => Object.keys(c.medios).length > 0,
    ).length;

    return (
        <details
            className="mb-4 rounded-2xl border border-gray-200 bg-white"
            open={configuradas > 0}
        >
            <summary className="cursor-pointer px-4 py-3 text-sm font-semibold text-gray-800">
                Cuenta para cobrar cada categoría (ventas)
                <span className="ml-2 font-normal text-gray-500">
                    {configuradas > 0
                        ? `${configuradas} con cuenta propia`
                        : 'todas a la cuenta por defecto'}
                </span>
            </summary>
            <div className="border-t border-gray-100 px-4 py-3">
                <p className="mb-3 text-xs text-gray-500">
                    Al vender, si no elegís la cuenta a mano, lo de cada
                    categoría entra en su cuenta. Si la venta mezcla categorías,
                    cada pago se divide según lo vendido de cada una. Vacío: la
                    cuenta por defecto del medio.
                </p>
                <div className="overflow-x-auto">
                    <table className="w-full min-w-[32rem] text-sm">
                        <thead>
                            <tr className="text-left text-xs text-gray-500">
                                <th className="py-1 pr-3 font-medium">
                                    Categoría
                                </th>
                                {conCuentas.map((m) => (
                                    <th
                                        key={m.clave}
                                        className="py-1 pr-3 font-medium"
                                    >
                                        {m.texto}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-gray-100">
                            {categorias.map((c) => (
                                <tr key={c.categoria}>
                                    <td className="py-1.5 pr-3 text-gray-700">
                                        {c.texto}
                                    </td>
                                    {conCuentas.map((m) => (
                                        <td
                                            key={m.clave}
                                            className="py-1.5 pr-3"
                                        >
                                            <select
                                                aria-label={`Cuenta para cobrar ${c.texto} con ${m.texto}`}
                                                className={`${inputClase} min-w-36`}
                                                value={
                                                    c.medios[m.clave]
                                                        ? String(
                                                              c.medios[m.clave],
                                                          )
                                                        : ''
                                                }
                                                onChange={(e) =>
                                                    guardar(
                                                        c.categoria,
                                                        m.clave,
                                                        e.target.value,
                                                    )
                                                }
                                            >
                                                <option value="">
                                                    Por defecto
                                                </option>
                                                {cuentas
                                                    .filter(
                                                        (x) =>
                                                            x.medio === m.clave,
                                                    )
                                                    .map((x) => (
                                                        <option
                                                            key={x.id}
                                                            value={String(x.id)}
                                                        >
                                                            {x.nombre}
                                                        </option>
                                                    ))}
                                            </select>
                                        </td>
                                    ))}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>
        </details>
    );
}
