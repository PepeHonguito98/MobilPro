/** Ganancia en pesos y porcentaje sobre el costo (en rojo si es negativa); «—» sin costo o sin precio. */
import { moneda } from '@/types/clientes';

export default function Ganancia({ ganancia, pct }: { ganancia?: string | null; pct?: string | null }) {
    if (!ganancia) {
        return <span className="text-gray-400">—</span>;
    }
    const negativa = Number(ganancia) < 0;
    return (
        <span className={negativa ? 'text-red-600' : 'text-green-700'}>
            {moneda(ganancia)}
            {pct !== null && pct !== undefined && <span className="ml-1 text-xs">({pct.replace('.', ',')} %)</span>}
        </span>
    );
}
