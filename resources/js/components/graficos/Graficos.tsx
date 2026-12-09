/**
 * Piezas de gráficos y cifras reutilizables (etapas 17E y 19F), con el mismo estilo que
 * Análisis: una sola serie por gráfico (color de marca), barras finas con esquinas
 * superiores redondeadas sobre la línea base, eje y cuadrícula tenues, detalle al pasar el
 * mouse o tocar y una tabla con los mismos datos. Nunca dos ejes en un gráfico.
 */
import type { ReactNode } from 'react';
import { useState } from 'react';

export function Panel({ titulo, ayuda, acciones, children }: { titulo: string; ayuda?: string; acciones?: ReactNode; children: ReactNode }) {
    return (
        <section className="rounded-2xl border border-gray-200 bg-white p-4 md:p-5">
            <div className="flex flex-wrap items-start justify-between gap-2">
                <h3 className="text-sm font-semibold text-gray-800">{titulo}</h3>
                {acciones}
            </div>
            {ayuda && <p className="mb-3 text-xs text-gray-500">{ayuda}</p>}
            {children}
        </section>
    );
}

/**
 * Cifra con comparación opcional contra el período anterior. La variación se muestra en
 * texto (con signo) y un color de apoyo: verde si mejora, rojo si empeora (para «menos es
 * mejor», pasar inverso).
 */
export function Cifra({
    titulo,
    valor,
    detalle,
    actual,
    anterior,
    inverso = false,
    tono,
}: {
    titulo: string;
    valor: string;
    detalle?: string;
    actual?: number;
    anterior?: number;
    inverso?: boolean;
    tono?: 'bien' | 'alerta' | 'mal';
}) {
    const variacion = actual !== undefined && anterior !== undefined && anterior !== 0 ? ((actual - anterior) / Math.abs(anterior)) * 100 : null;
    const mejora = variacion === null ? null : inverso ? variacion < 0 : variacion > 0;
    const borde =
        tono === 'mal' ? 'border-red-200' : tono === 'alerta' ? 'border-amber-200' : tono === 'bien' ? 'border-emerald-200' : 'border-gray-200';
    return (
        <div className={`rounded-2xl border ${borde} bg-white p-4`}>
            <p className="text-xs font-medium text-gray-600">{titulo}</p>
            <p className="mt-1 text-2xl font-semibold text-gray-800 tabular-nums">{valor}</p>
            {detalle && <p className="mt-0.5 text-xs text-gray-500">{detalle}</p>}
            {actual !== undefined && anterior !== undefined && (
                <p
                    className={`mt-1 text-xs tabular-nums ${mejora === null || variacion === 0 ? 'text-gray-500' : mejora ? 'text-emerald-700' : 'text-red-700'}`}
                >
                    {variacion === null
                        ? anterior === 0 && actual > 0
                            ? 'Sin datos en el período anterior'
                            : 'Igual que el período anterior'
                        : `${variacion > 0 ? '▲ +' : variacion < 0 ? '▼ ' : ''}${variacion.toFixed(1).replace('.', ',')} % vs. período anterior`}
                </p>
            )}
        </div>
    );
}

export type Punto = { clave: string; etiqueta: string; valor: number; detalle?: string };

/** Columnas de una sola serie con detalle al pasar el mouse y vista de tabla. */
export function BarrasSerie({ puntos, formato, vacio, nombre }: { puntos: Punto[]; formato: (n: number) => string; vacio: string; nombre: string }) {
    const [activo, setActivo] = useState<number | null>(null);
    const [verTabla, setVerTabla] = useState(false);
    const maximo = Math.max(...puntos.map((p) => p.valor), 0);
    const minimo = Math.min(...puntos.map((p) => p.valor), 0);
    if (puntos.length === 0 || (maximo === 0 && minimo === 0)) {
        return <p className="text-sm text-gray-500">{vacio}</p>;
    }
    const tope = escalaRedonda(Math.max(maximo, 1));
    const sel = activo !== null ? puntos[activo] : null;
    const cada = Math.max(1, Math.ceil(puntos.length / 8));

    return (
        <div>
            <div className="mb-1 h-5 text-xs text-gray-600" aria-live="polite">
                {sel ? (
                    <span>
                        <strong className="text-gray-800">{sel.etiqueta}</strong> · {formato(sel.valor)}
                        {sel.detalle && ` · ${sel.detalle}`}
                    </span>
                ) : (
                    <span className="text-gray-400">Pasá el mouse o tocá una barra para ver el detalle.</span>
                )}
            </div>
            <div className="flex gap-2">
                <div className="flex h-40 w-16 shrink-0 flex-col justify-between text-right text-[10px] text-gray-400 tabular-nums" aria-hidden>
                    <span>{formato(tope)}</span>
                    <span>{formato(tope / 2)}</span>
                    <span>{formato(0)}</span>
                </div>
                <div className="relative h-40 min-w-0 flex-1 border-b border-gray-300" role="img" aria-label={`${nombre}: máximo ${formato(maximo)}`}>
                    <div className="pointer-events-none absolute inset-x-0 top-0 border-t border-dashed border-gray-100" aria-hidden />
                    <div className="pointer-events-none absolute inset-x-0 top-1/2 border-t border-dashed border-gray-100" aria-hidden />
                    <div className="absolute inset-0 flex items-end gap-0.5" onMouseLeave={() => setActivo(null)}>
                        {puntos.map((p, i) => {
                            const alto = (Math.max(p.valor, 0) / tope) * 100;
                            return (
                                <button
                                    key={p.clave}
                                    type="button"
                                    onMouseEnter={() => setActivo(i)}
                                    onFocus={() => setActivo(i)}
                                    onClick={() => setActivo(i)}
                                    className="flex h-full min-w-0 flex-1 items-end focus:outline-none"
                                    aria-label={`${p.etiqueta}: ${formato(p.valor)}`}
                                >
                                    <span
                                        className={`block w-full rounded-t-[4px] ${activo === i ? 'bg-brand-600' : 'bg-brand-500'} ${p.valor <= 0 ? 'opacity-0' : ''}`}
                                        style={{ height: `${Math.max(alto, p.valor > 0 ? 1.5 : 0)}%` }}
                                    />
                                </button>
                            );
                        })}
                    </div>
                </div>
            </div>
            <div className="ml-[4.5rem] flex gap-0.5 pt-1 text-[10px] text-gray-400" aria-hidden>
                {puntos.map((p, i) => (
                    <span key={p.clave} className="min-w-0 flex-1 text-center whitespace-nowrap">
                        {i % cada === 0 && <span className={(i / cada) % 2 === 1 ? 'max-sm:hidden' : ''}>{p.etiqueta}</span>}
                    </span>
                ))}
            </div>
            <button type="button" onClick={() => setVerTabla(!verTabla)} className="mt-3 text-xs font-medium text-brand-600 hover:underline">
                {verTabla ? 'Ocultar tabla' : 'Ver como tabla'}
            </button>
            {verTabla && (
                <table className="mt-2 w-full text-sm">
                    <tbody className="divide-y divide-gray-100">
                        {puntos.map((p) => (
                            <tr key={p.clave}>
                                <td className="py-1">{p.etiqueta}</td>
                                <td className="py-1 text-right tabular-nums">{formato(p.valor)}</td>
                                {p.detalle !== undefined && <td className="py-1 text-right text-gray-500">{p.detalle}</td>}
                            </tr>
                        ))}
                    </tbody>
                </table>
            )}
        </div>
    );
}

/** Barras horizontales de una sola serie, con el valor al lado. */
export function BarrasHorizontales({
    filas,
    formato = String,
}: {
    filas: { clave: string; texto: string; valor: number }[];
    formato?: (n: number) => string;
}) {
    const maximo = Math.max(...filas.map((f) => Math.abs(f.valor)), 1);
    return (
        <ul className="space-y-2">
            {filas.map((f) => (
                <li key={f.clave}>
                    <span className="flex items-center justify-between gap-2 text-sm">
                        <span className="truncate text-gray-700">{f.texto}</span>
                        <span className="shrink-0 font-medium text-gray-800 tabular-nums">{formato(f.valor)}</span>
                    </span>
                    <span className="mt-1 block h-2 rounded-full bg-gray-100">
                        <span
                            className={`block h-2 rounded-full ${f.valor < 0 ? 'bg-red-400' : 'bg-brand-500'}`}
                            style={{ width: `${(Math.abs(f.valor) / maximo) * 100}%` }}
                        />
                    </span>
                </li>
            ))}
        </ul>
    );
}

/** Tope del eje: el máximo redondeado hacia arriba a un número "lindo". */
export function escalaRedonda(maximo: number): number {
    const potencia = 10 ** Math.floor(Math.log10(maximo));
    for (const m of [1, 1.5, 2, 2.5, 3, 4, 5, 6, 8, 10]) {
        if (m * potencia >= maximo) return m * potencia;
    }
    return 10 * potencia;
}

/** «05/12» desde «2026-12-05»; «12/2026» desde «2026-12». */
export function etiquetaFecha(clave: string): string {
    const p = clave.split('-');
    return p.length === 2 ? `${p[1]}/${p[0]}` : `${p[2]}/${p[1]}`;
}

/**
 * Tabla simple: primera columna de texto, el resto numéricas alineadas a la derecha.
 * En celulares (< sm) cada fila es una tarjeta compacta: el nombre y las dos primeras cifras a la
 * vista, el resto al desplegar. Desde sm se ve la tabla completa (con desplazamiento propio si no entra).
 */
export function Tabla({ columnas, filas, vacio }: { columnas: string[]; filas: (string | number)[][]; vacio: string }) {
    if (filas.length === 0) return <p className="text-sm text-gray-500">{vacio}</p>;
    return (
        <>
            <ul className="divide-y divide-gray-100 sm:hidden">
                {filas.map((f, i) => (
                    <FilaMovil key={i} columnas={columnas} fila={f} />
                ))}
            </ul>
            <TablaEscritorio columnas={columnas} filas={filas} />
        </>
    );
}

/** Fila de Tabla en celulares: principales a la vista, secundarias al tocar «Más». */
function FilaMovil({ columnas, fila }: { columnas: string[]; fila: (string | number)[] }) {
    const [abierta, setAbierta] = useState(false);
    const principales = fila.slice(1, 3);
    const secundarias = fila.slice(3);
    return (
        <li className="py-2 text-sm">
            <div className="flex items-start justify-between gap-3">
                <span className="min-w-0 font-medium wrap-break-word text-gray-800">{fila[0]}</span>
                {secundarias.length > 0 && (
                    <button
                        type="button"
                        onClick={() => setAbierta(!abierta)}
                        aria-expanded={abierta}
                        className="shrink-0 text-xs font-medium text-brand-600 hover:underline"
                    >
                        {abierta ? 'Menos' : 'Más'}
                    </button>
                )}
            </div>
            <dl className="mt-1 grid grid-cols-2 gap-x-3 gap-y-1">
                {[...principales, ...(abierta ? secundarias : [])].map((v, j) => (
                    <div key={j} className="min-w-0">
                        <dt className="truncate text-xs text-gray-500">{columnas[j + 1]}</dt>
                        <dd className="font-medium wrap-break-word text-gray-800 tabular-nums">{v}</dd>
                    </div>
                ))}
            </dl>
        </li>
    );
}

function TablaEscritorio({ columnas, filas }: { columnas: string[]; filas: (string | number)[][] }) {
    return (
        <div className="-mx-4 hidden overflow-x-auto px-4 sm:block">
            <table className="w-full min-w-[34rem] text-sm">
                <thead>
                    <tr className="text-left text-xs text-gray-500">
                        {columnas.map((c, i) => (
                            <th key={c} className={`py-1.5 font-medium ${i > 0 ? 'pl-3 text-right whitespace-nowrap' : ''}`}>
                                {c}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody className="divide-y divide-gray-100">
                    {filas.map((f, i) => (
                        <tr key={i}>
                            {f.map((v, j) => (
                                <td
                                    key={j}
                                    className={`py-1.5 ${j > 0 ? 'pl-3 text-right whitespace-nowrap tabular-nums' : 'font-medium text-gray-800'}`}
                                >
                                    {v}
                                </td>
                            ))}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

/**
 * Etapa 19F: barras de una serie que puede ser negativa (resultado, flujo neto). Línea base en
 * cero; arriba en el color de marca, abajo en rojo (pérdida). Detalle al pasar el mouse o
 * tocar y tabla con los mismos datos.
 */
export function BarrasConSigno({
    puntos,
    formato,
    vacio,
    nombre,
}: {
    puntos: Punto[];
    formato: (n: number) => string;
    vacio: string;
    nombre: string;
}) {
    const [activo, setActivo] = useState<number | null>(null);
    const [verTabla, setVerTabla] = useState(false);
    const maximo = Math.max(...puntos.map((p) => p.valor), 0);
    const minimo = Math.min(...puntos.map((p) => p.valor), 0);
    if (puntos.length === 0 || (maximo === 0 && minimo === 0)) {
        return <p className="text-sm text-gray-500">{vacio}</p>;
    }
    const arriba = maximo > 0 ? escalaRedonda(maximo) : 0;
    const abajo = minimo < 0 ? escalaRedonda(-minimo) : 0;
    const rango = arriba + abajo;
    const cero = (arriba / rango) * 100;
    const sel = activo !== null ? puntos[activo] : null;
    const cada = Math.max(1, Math.ceil(puntos.length / 8));

    return (
        <div>
            <div className="mb-1 h-5 text-xs text-gray-600" aria-live="polite">
                {sel ? (
                    <span>
                        <strong className="text-gray-800">{sel.etiqueta}</strong> · {formato(sel.valor)}
                        {sel.detalle && ` · ${sel.detalle}`}
                    </span>
                ) : (
                    <span className="text-gray-400">Pasá el mouse o tocá una barra para ver el detalle.</span>
                )}
            </div>
            <div className="flex gap-2">
                <div className="relative h-44 w-16 shrink-0 text-right text-[10px] text-gray-400 tabular-nums" aria-hidden>
                    {arriba > 0 && <span className="absolute top-0 right-0">{formato(arriba)}</span>}
                    <span className="absolute right-0 -translate-y-1/2" style={{ top: `${cero}%` }}>
                        {formato(0)}
                    </span>
                    {abajo > 0 && <span className="absolute right-0 bottom-0">{formato(-abajo)}</span>}
                </div>
                <div className="relative h-44 min-w-0 flex-1" role="img" aria-label={`${nombre}: entre ${formato(minimo)} y ${formato(maximo)}`}>
                    <div className="pointer-events-none absolute inset-x-0 border-t border-gray-300" style={{ top: `${cero}%` }} aria-hidden />
                    <div className="absolute inset-0 flex gap-0.5" onMouseLeave={() => setActivo(null)}>
                        {puntos.map((p, i) => {
                            const alto = (Math.abs(p.valor) / rango) * 100;
                            const positivo = p.valor >= 0;
                            return (
                                <button
                                    key={p.clave}
                                    type="button"
                                    onMouseEnter={() => setActivo(i)}
                                    onFocus={() => setActivo(i)}
                                    onClick={() => setActivo(i)}
                                    className="relative h-full min-w-0 flex-1 focus:outline-none"
                                    aria-label={`${p.etiqueta}: ${formato(p.valor)}`}
                                >
                                    {p.valor !== 0 && (
                                        <span
                                            className={`absolute inset-x-0 ${
                                                positivo
                                                    ? `rounded-t-[4px] ${activo === i ? 'bg-brand-600' : 'bg-brand-500'}`
                                                    : `rounded-b-[4px] ${activo === i ? 'bg-red-600' : 'bg-red-400'}`
                                            }`}
                                            style={
                                                positivo
                                                    ? { bottom: `${100 - cero}%`, height: `${Math.max(alto, 1)}%` }
                                                    : { top: `${cero}%`, height: `${Math.max(alto, 1)}%` }
                                            }
                                        />
                                    )}
                                </button>
                            );
                        })}
                    </div>
                </div>
            </div>
            <div className="ml-[4.5rem] flex gap-0.5 pt-1 text-[10px] text-gray-400" aria-hidden>
                {puntos.map((p, i) => (
                    <span key={p.clave} className="min-w-0 flex-1 text-center whitespace-nowrap">
                        {i % cada === 0 && <span className={(i / cada) % 2 === 1 ? 'max-sm:hidden' : ''}>{p.etiqueta}</span>}
                    </span>
                ))}
            </div>
            <button type="button" onClick={() => setVerTabla(!verTabla)} className="mt-3 text-xs font-medium text-brand-600 hover:underline">
                {verTabla ? 'Ocultar tabla' : 'Ver como tabla'}
            </button>
            {verTabla && (
                <table className="mt-2 w-full text-sm">
                    <tbody className="divide-y divide-gray-100">
                        {puntos.map((p) => (
                            <tr key={p.clave}>
                                <td className="py-1">{p.etiqueta}</td>
                                <td className={`py-1 text-right tabular-nums ${p.valor < 0 ? 'text-red-700' : ''}`}>{formato(p.valor)}</td>
                                {p.detalle !== undefined && <td className="py-1 text-right text-gray-500">{p.detalle}</td>}
                            </tr>
                        ))}
                    </tbody>
                </table>
            )}
        </div>
    );
}
