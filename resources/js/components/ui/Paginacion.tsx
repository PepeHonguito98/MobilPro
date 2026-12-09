/**
 * Paginación común de los listados (inventario, equipos, clientes, proveedores, órdenes).
 *
 * - «desde–hasta de total», Anterior / Siguiente y números de página (con «…» si son muchas).
 * - Cantidad por página opcional.
 * - Variante «arriba» (compacta, sobre el listado) y «abajo» (completa). Desde abajo,
 *   al cambiar de página se vuelve al principio del listado (ancla).
 * Quien la usa decide cómo pedir la página (router.get con los filtros actuales): así se
 * conservan la búsqueda y los filtros entre páginas, sin recargar la página entera.
 */
import { ChevronLeft, ChevronRight } from 'lucide-react';
import type { Paginado } from '@/types/inventario';

type Props = {
    pagina: Pick<Paginado<unknown>, 'current_page' | 'last_page' | 'from' | 'to' | 'total'>;
    onIr: (pagina: number) => void;
    /** Nombre de lo que se cuenta: [singular, plural]. */
    nombre?: [string, string];
    porPagina?: { valor: number; opciones?: number[]; onCambiar: (n: number) => void };
    ubicacion?: 'arriba' | 'abajo';
    /** id del principio del listado (para volver arriba al paginar desde abajo). */
    ancla?: string;
};

const boton =
    'inline-flex h-9 min-w-9 items-center justify-center gap-1 rounded-lg border border-gray-300 bg-white px-2.5 text-sm text-gray-700 hover:bg-gray-50 disabled:pointer-events-none disabled:opacity-40';

/** Páginas a mostrar: primera, última y dos alrededor de la actual; null = «…». */
export function paginasVisibles(actual: number, ultima: number): (number | null)[] {
    const conjunto = new Set([1, ultima, actual - 1, actual, actual + 1].filter((n) => n >= 1 && n <= ultima));
    if (actual <= 3) [2, 3, 4].forEach((n) => n <= ultima && conjunto.add(n));
    if (actual >= ultima - 2) [ultima - 1, ultima - 2, ultima - 3].forEach((n) => n >= 1 && conjunto.add(n));
    const lista = [...conjunto].sort((a, b) => a - b);
    return lista.flatMap((n, i) => (i > 0 && n - lista[i - 1] > 1 ? [null, n] : [n]));
}

export default function Paginacion({ pagina, onIr, nombre = ['registro', 'registros'], porPagina, ubicacion = 'abajo', ancla }: Props) {
    const { current_page: actual, last_page: ultima, from, to, total } = pagina;
    const ir = (n: number) => {
        if (n < 1 || n > ultima || n === actual) return;
        onIr(n);
        if (ubicacion === 'abajo' && ancla) {
            document.getElementById(ancla)?.scrollIntoView({ block: 'start', behavior: 'smooth' });
        }
    };
    const contador = total === 0 ? `0 ${nombre[1]}` : `${from ?? 0}–${to ?? 0} de ${total} ${total === 1 ? nombre[0] : nombre[1]}`;

    if (ubicacion === 'arriba') {
        return (
            <div className="flex items-center justify-between gap-3 text-sm text-gray-500" aria-label="Paginación">
                <span className="tabular-nums">{contador}</span>
                {ultima > 1 && (
                    <div className="flex items-center gap-1.5">
                        <button type="button" className={boton} disabled={actual <= 1} onClick={() => ir(actual - 1)} aria-label="Página anterior">
                            <ChevronLeft className="size-4" aria-hidden="true" />
                        </button>
                        <span className="tabular-nums">
                            {actual} / {ultima}
                        </span>
                        <button
                            type="button"
                            className={boton}
                            disabled={actual >= ultima}
                            onClick={() => ir(actual + 1)}
                            aria-label="Página siguiente"
                        >
                            <ChevronRight className="size-4" aria-hidden="true" />
                        </button>
                    </div>
                )}
            </div>
        );
    }

    return (
        <nav
            aria-label="Paginación"
            className="flex flex-col items-center justify-between gap-3 border-t border-gray-200 px-4 py-3 sm:flex-row md:px-6"
        >
            <div className="flex items-center gap-2 text-sm text-gray-500">
                {porPagina && (
                    <label className="flex items-center gap-2">
                        <span>Mostrar</span>
                        <select
                            value={porPagina.valor}
                            onChange={(e) => porPagina.onCambiar(Number(e.target.value))}
                            className="h-9 rounded-lg border border-gray-300 bg-white px-2 text-sm text-gray-700 focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 focus:outline-none"
                        >
                            {(porPagina.opciones ?? [10, 25, 50, 100]).map((n) => (
                                <option key={n} value={n}>
                                    {n}
                                </option>
                            ))}
                        </select>
                    </label>
                )}
                <span className="tabular-nums">{contador}</span>
            </div>

            {ultima > 1 && (
                <div className="flex items-center gap-1">
                    <button type="button" className={boton} disabled={actual <= 1} onClick={() => ir(actual - 1)}>
                        <ChevronLeft className="size-4" aria-hidden="true" />
                        <span className="hidden sm:inline">Anterior</span>
                    </button>
                    {/* Números: desde tablet; en el celular, «actual / última». */}
                    <span className="px-2 text-sm text-gray-600 tabular-nums sm:hidden">
                        {actual} / {ultima}
                    </span>
                    {paginasVisibles(actual, ultima).map((n, i) =>
                        n === null ? (
                            <span key={`hueco-${i}`} className="hidden px-1 text-sm text-gray-400 sm:inline" aria-hidden="true">
                                …
                            </span>
                        ) : (
                            <button
                                key={n}
                                type="button"
                                onClick={() => ir(n)}
                                aria-current={n === actual ? 'page' : undefined}
                                aria-label={`Página ${n}`}
                                className={`${boton} hidden tabular-nums sm:inline-flex ${
                                    n === actual ? 'border-brand-500 bg-brand-500 font-semibold text-white hover:bg-brand-500' : ''
                                }`}
                            >
                                {n}
                            </button>
                        ),
                    )}
                    <button type="button" className={boton} disabled={actual >= ultima} onClick={() => ir(actual + 1)}>
                        <span className="hidden sm:inline">Siguiente</span>
                        <ChevronRight className="size-4" aria-hidden="true" />
                    </button>
                </div>
            )}
        </nav>
    );
}
