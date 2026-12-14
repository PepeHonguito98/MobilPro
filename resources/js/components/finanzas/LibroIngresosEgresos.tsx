/**
 * Informes: tabla de flujo de efectivo (cantidad, promedios y total) y libro de ingresos y egresos por categoría, con
 * la variación contra el período anterior de igual duración. Los egresos llegan en negativo.
 */
import { moneda } from '@/types/clientes';

type FilaFlujo = { cantidad: number; por_dia: string; por_movimiento: string; total: string };
export type TablaFlujoDatos = { dias: number; ingresos: FilaFlujo; egresos: FilaFlujo; neto: string };
type Categoria = { clave: string; texto: string; importe: string; anterior: string; variacion: string | null };
type Grupo = { total: string; anterior: string; variacion: string | null; categorias: Categoria[] };
export type LibroDatos = { ingresos: Grupo; egresos: Grupo; neto: string; neto_anterior: string; variacion: string | null };

const signo = (v: string) => (v.startsWith('-') ? 'text-red-700' : Number(v) > 0 ? 'text-green-700' : 'text-gray-500');

/** % contra el período anterior; en egresos gastar menos es bueno (verde). */
function Variacion({ valor, egreso = false }: { valor: string | null; egreso?: boolean }) {
    if (valor === null) {
        return <span className="text-gray-400">—</span>;
    }
    const n = Number(valor);
    const bueno = egreso ? n < 0 : n > 0;
    return (
        <span className={n === 0 ? 'text-gray-500' : bueno ? 'text-green-700' : 'text-red-700'}>
            {n > 0 ? '+' : ''}
            {valor}%
        </span>
    );
}

export function TablaFlujo({ datos }: { datos: TablaFlujoDatos }) {
    const filas: [string, FilaFlujo, string][] = [
        ['Ingresos', datos.ingresos, 'text-green-700'],
        ['Egresos', datos.egresos, 'text-red-700'],
    ];
    return (
        <section className="mb-4 rounded-2xl border border-gray-200 bg-white p-4">
            <h2 className="text-sm font-semibold text-gray-800">Tabla de flujo de efectivo</h2>
            <p className="mb-3 text-xs text-gray-500">
                Movimientos de dinero de las cuentas marcadas, sin transferencias entre cuentas. Promedio por día sobre {datos.dias} día(s); los anulados no cuentan.
            </p>
            <div className="overflow-x-auto">
                <table className="min-w-full text-sm">
                    <thead>
                        <tr className="text-left text-xs text-gray-500">
                            <th className="py-1 pr-3 font-medium"></th>
                            <th className="py-1 pr-3 text-right font-medium">Cantidad</th>
                            <th className="py-1 pr-3 text-right font-medium">Promedio por día</th>
                            <th className="py-1 pr-3 text-right font-medium">Promedio por movimiento</th>
                            <th className="py-1 text-right font-medium">Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        {filas.map(([t, f, c]) => (
                            <tr key={t} className="border-t border-gray-100">
                                <td className="py-1.5 pr-3 font-medium text-gray-800">{t}</td>
                                <td className="py-1.5 pr-3 text-right tabular-nums">{f.cantidad}</td>
                                <td className={`py-1.5 pr-3 text-right tabular-nums ${c}`}>{moneda(f.por_dia)}</td>
                                <td className={`py-1.5 pr-3 text-right tabular-nums ${c}`}>{moneda(f.por_movimiento)}</td>
                                <td className={`py-1.5 text-right font-semibold tabular-nums ${c}`}>{moneda(f.total)}</td>
                            </tr>
                        ))}
                        <tr className="border-t border-gray-200">
                            <td className="py-1.5 pr-3 font-semibold text-gray-800">Flujo de efectivo</td>
                            <td colSpan={3}></td>
                            <td className={`py-1.5 text-right font-semibold tabular-nums ${signo(datos.neto)}`}>{moneda(datos.neto)}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    );
}

function BloqueGrupo({ titulo, grupo, egreso = false }: { titulo: string; grupo: Grupo; egreso?: boolean }) {
    const max = Math.max(1, ...grupo.categorias.map((c) => Math.abs(Number(c.importe))));
    return (
        <div>
            <h3 className="flex items-baseline justify-between gap-2 border-b border-gray-200 pb-1 text-sm font-semibold text-gray-800">
                <span>{titulo}</span>
                <span className="flex items-baseline gap-3">
                    <span className="text-xs font-normal">
                        <Variacion valor={grupo.variacion} egreso={egreso} />
                    </span>
                    <span className={`tabular-nums ${egreso ? 'text-red-700' : 'text-green-700'}`}>{moneda(grupo.total)}</span>
                </span>
            </h3>
            <ul className="mt-1 divide-y divide-gray-100">
                {grupo.categorias.map((c) => (
                    <li key={c.clave} className="py-1.5">
                        <div className="flex items-baseline justify-between gap-2 text-sm">
                            <span className="text-gray-700">{c.texto}</span>
                            <span className="flex items-baseline gap-3">
                                <span className="text-xs" title={`Período anterior: ${moneda(c.anterior)}`}>
                                    <Variacion valor={c.variacion} egreso={egreso} />
                                </span>
                                <span className="w-28 text-right tabular-nums text-gray-900">{moneda(c.importe)}</span>
                            </span>
                        </div>
                        <div className="mt-1 h-1.5 rounded-full bg-gray-100">
                            <div
                                className={`h-1.5 rounded-full ${egreso ? 'bg-red-400' : 'bg-green-500'}`}
                                style={{ width: `${(Math.abs(Number(c.importe)) / max) * 100}%` }}
                            />
                        </div>
                    </li>
                ))}
            </ul>
        </div>
    );
}

export default function LibroIngresosEgresos({ libro }: { libro: LibroDatos }) {
    return (
        <section className="mb-4 rounded-2xl border border-gray-200 bg-white p-4">
            <div className="mb-3 flex flex-wrap items-baseline justify-between gap-2">
                <div>
                    <h2 className="text-sm font-semibold text-gray-800">Libro de ingresos y egresos</h2>
                    <p className="text-xs text-gray-500">
                        Dinero por categoría. Cada venta se reparte entre equipos, módulos y repuestos, y otros productos según sus líneas; las anulaciones se descuentan de su categoría.
                    </p>
                </div>
                <p className="text-sm">
                    Neto <span className={`font-semibold tabular-nums ${signo(libro.neto)}`}>{moneda(libro.neto)}</span>{' '}
                    <span className="text-xs">
                        <Variacion valor={libro.variacion} />
                    </span>
                </p>
            </div>
            <div className="grid gap-6 md:grid-cols-2">
                <BloqueGrupo titulo="Ingresos" grupo={libro.ingresos} />
                <BloqueGrupo titulo="Egresos" grupo={libro.egresos} egreso />
            </div>
        </section>
    );
}
