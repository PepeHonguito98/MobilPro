/**
 * Aviso de costo y margen de contribución (precio − costo). Solo informa: nunca impide guardar.
 * Rojo: el costo supera al precio. Verde: queda margen. Sin costo cargado: «No hay registro de coste».
 * Sin permiso para ver el costo, el servidor no envía los montos y se muestra solo el aviso.
 */
import { AlertTriangle, CheckCircle2, Info } from 'lucide-react';
import { moneda } from '@/types/clientes';
import { centavos, desdeCentavos } from '@/types/operaciones';
import type { AvisoDeMargen, OrdenDetalle } from '@/types/operaciones';

const ESTILO = {
    rojo: {
        clase: 'border-red-300 bg-red-50 text-red-800',
        Icono: AlertTriangle,
    },
    verde: {
        clase: 'border-emerald-300 bg-emerald-50 text-emerald-900',
        Icono: CheckCircle2,
    },
    justo: { clase: 'border-gray-300 bg-gray-50 text-gray-700', Icono: Info },
    sin_registro: {
        clase: 'border-gray-300 bg-gray-50 text-gray-700',
        Icono: Info,
    },
} as const;

/** Precio de una orden mientras se escribe, en centavos. Misma regla que App\Support\Finanzas\Margen::de. */
export function margenAlEscribir(
    precio: number,
    base: OrdenDetalle['margen'],
): AvisoDeMargen | null {
    if (!base || precio <= 0) return null;
    const costo = base.costo === null ? null : centavos(base.costo);
    if (costo === null || (costo <= precio && base.faltan.length > 0))
        return {
            estado: 'sin_registro',
            costo: null,
            margen: null,
            faltan: base.faltan,
        };
    return {
        estado: costo > precio ? 'rojo' : costo === precio ? 'justo' : 'verde',
        costo: base.costo,
        margen: desdeCentavos(precio - costo),
        faltan: base.faltan,
    };
}

function texto({ estado, costo, margen, faltan }: AvisoDeMargen): string {
    const conMontos = costo !== null && margen !== null;
    if (estado === 'rojo') {
        return conMontos
            ? `El costo (${moneda(costo)}) supera al precio por ${moneda(desdeCentavos(-centavos(margen)))}`
            : 'El costo supera al precio';
    }
    if (estado === 'verde')
        return conMontos
            ? `Margen de contribución: ${moneda(margen)}`
            : 'El precio cubre el costo';
    if (estado === 'justo') return 'El precio cubre justo el costo';
    return `No hay registro de coste${faltan.length > 0 ? `: ${faltan.join(', ')}` : ''}`;
}

export default function AvisoMargen({
    margen,
    className = '',
}: {
    margen: AvisoDeMargen | null | undefined;
    className?: string;
}) {
    if (!margen) return null;
    const { clase, Icono } = ESTILO[margen.estado];
    return (
        <div
            role="status"
            data-margen={margen.estado}
            className={`flex items-start gap-2 rounded-lg border px-3 py-2 text-sm font-semibold ${clase} ${className}`}
        >
            <Icono className="mt-0.5 size-4 shrink-0" aria-hidden />
            <span className="min-w-0">
                {texto(margen)}
                {margen.estado === 'rojo' && margen.faltan.length > 0 && (
                    <span className="block text-xs font-normal">
                        Además, no hay registro de coste de:{' '}
                        {margen.faltan.join(', ')}
                    </span>
                )}
            </span>
        </div>
    );
}
