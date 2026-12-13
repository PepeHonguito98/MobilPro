/**
 * Extractos y conciliación (/panel/finanzas/conciliacion) — plan maestro económico, etapa 1.
 *
 * Importador CSV genérico: se elige el archivo, se indica qué columna es cada dato, se mira la vista
 * previa y recién entonces se importa. La conciliación es siempre manual: el sistema sugiere los
 * movimientos de la misma cuenta con el mismo importe y quien concilia confirma.
 */
import { router, useForm } from '@inertiajs/react';
import { Upload } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { AvisoExito, botonPrimario, botonSecundario, Campo, inputClase } from '@/components/clientes/ui';
import { AvisoDemo, Opciones, PestanasFinanzas } from '@/components/finanzas/Comun';
import AdminLayout from '@/layouts/AdminLayout';
import { moneda } from '@/types/clientes';
import type { Paginado } from '@/types/inventario';

type Op = { valor: string; texto: string };
type Candidato = { id: number; fecha: string; tipo: string; concepto: string; importe: string; dias: number };
type Linea = {
    id: number;
    fecha: string;
    descripcion: string;
    referencia: string | null;
    importe: string;
    saldo: string | null;
    conciliada: boolean;
    movimiento_id: number | null;
    candidatos: Candidato[];
};
type Resumen = {
    libro: string;
    extracto: string | null;
    extracto_fecha: string | null;
    diferencia: string | null;
    lineas_sin_conciliar: number;
    importe_sin_conciliar: string;
    movimientos_sin_conciliar: number;
};
type VistaPrevia = {
    encabezado: string[] | null;
    filas: { fecha: string; descripcion: string; referencia: string | null; importe: string; saldo: string | null }[];
    total: number;
    errores: string[];
    columnas: number;
};
type Props = {
    disponible: boolean;
    cuentas: Op[];
    cuenta: number | null;
    estado: string;
    lineas: Paginado<Linea> | null;
    resumen: Resumen | null;
    extractos: { id: number; archivo: string; lineas: number; desde: string | null; hasta: string | null; fecha: string | null }[];
    vista_previa: VistaPrevia | null;
    formatos_fecha: Op[];
    delimitadores: Op[];
    demo: boolean;
};

type Mapeo = {
    delimitador: string;
    tiene_encabezado: boolean;
    col_fecha: string;
    formato_fecha: string;
    col_descripcion: string;
    col_referencia: string;
    col_importe: string;
    col_debito: string;
    col_credito: string;
    col_saldo: string;
    decimales: string;
};

export default function Conciliacion(p: Props) {
    const [importando, setImportando] = useState(false);

    if (!p.disponible) {
        return (
            <AdminLayout title="Conciliación">
                <PestanasFinanzas actual="panel.finanzas.conciliacion" />
                <p className="rounded-2xl border border-gray-200 bg-white p-6 text-sm text-gray-600">Esta base todavía no tiene la tesorería preparada.</p>
            </AdminLayout>
        );
    }

    const ir = (c: Partial<{ cuenta: string; estado: string; page: number }>) =>
        router.get(route('panel.finanzas.conciliacion'), { cuenta: p.cuenta ?? '', estado: p.estado, ...c }, { preserveScroll: true, replace: true });

    return (
        <AdminLayout title="Conciliación">
            <PestanasFinanzas actual="panel.finanzas.conciliacion" />
            <AvisoDemo demo={p.demo} />
            <AvisoExito />

            {p.cuentas.length === 0 ? (
                <p className="rounded-2xl border border-gray-200 bg-white p-6 text-center text-sm text-gray-500">
                    Primero hay que crear una cuenta financiera en la pestaña «Cuentas».
                </p>
            ) : (
                <>
                    <div className="mb-4 flex flex-wrap items-end gap-3">
                        <label className="text-xs text-gray-600">
                            Cuenta
                            <select value={p.cuenta ?? ''} onChange={(e) => ir({ cuenta: e.target.value, page: 1 })} className={inputClase}>
                                <Opciones opciones={p.cuentas} />
                            </select>
                        </label>
                        <label className="text-xs text-gray-600">
                            Mostrar
                            <select value={p.estado} onChange={(e) => ir({ estado: e.target.value, page: 1 })} className={inputClase}>
                                <option value="pendientes">Pendientes</option>
                                <option value="conciliadas">Conciliadas</option>
                                <option value="todas">Todas</option>
                            </select>
                        </label>
                        <button type="button" className={botonPrimario} onClick={() => setImportando((v) => !v)}>
                            <Upload className="size-4" aria-hidden /> Importar extracto
                        </button>
                    </div>

                    {importando && p.cuenta !== null && (
                        <Importador cuenta={p.cuenta} previa={p.vista_previa} formatos={p.formatos_fecha} delimitadores={p.delimitadores} onListo={() => setImportando(false)} />
                    )}

                    {p.resumen && (
                        <section className="mb-4 grid gap-3 rounded-2xl border border-gray-200 bg-white p-4 text-sm sm:grid-cols-4">
                            <Dato titulo="Saldo según el sistema" valor={moneda(p.resumen.libro)} />
                            <Dato
                                titulo={p.resumen.extracto_fecha ? `Saldo del extracto (${p.resumen.extracto_fecha})` : 'Saldo del extracto'}
                                valor={p.resumen.extracto === null ? 'Sin dato' : moneda(p.resumen.extracto)}
                            />
                            <Dato titulo="Diferencia (extracto − sistema)" valor={p.resumen.diferencia === null ? '—' : moneda(p.resumen.diferencia)} />
                            <Dato
                                titulo="Sin conciliar"
                                valor={`${p.resumen.lineas_sin_conciliar} del extracto · ${p.resumen.movimientos_sin_conciliar} del sistema`}
                            />
                        </section>
                    )}

                    <section className="mb-4 rounded-2xl border border-gray-200 bg-white">
                        <h2 className="border-b border-gray-100 px-4 py-3 text-sm font-semibold text-gray-800">Líneas del extracto</h2>
                        {!p.lineas || p.lineas.data.length === 0 ? (
                            <p className="p-6 text-center text-sm text-gray-500">No hay líneas con este filtro. Importá un extracto CSV.</p>
                        ) : (
                            <ul className="divide-y divide-gray-100">
                                {p.lineas.data.map((l) => (
                                    <li key={l.id} className="px-4 py-3">
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <div className="min-w-0">
                                                <p className="text-sm text-gray-800">{l.descripcion}</p>
                                                <p className="text-xs text-gray-500">
                                                    {l.fecha}
                                                    {l.referencia && ` · ${l.referencia}`}
                                                    {l.saldo !== null && ` · saldo ${moneda(l.saldo)}`}
                                                </p>
                                            </div>
                                            <div className="flex items-center gap-3">
                                                <span className={`text-sm font-semibold tabular-nums ${l.importe.startsWith('-') ? 'text-red-700' : 'text-green-700'}`}>{moneda(l.importe)}</span>
                                                {l.conciliada && (
                                                    <button
                                                        type="button"
                                                        className="text-xs font-medium text-gray-600 hover:underline"
                                                        onClick={() => router.post(route('panel.finanzas.conciliacion.deshacer', l.id), {}, { preserveScroll: true })}
                                                    >
                                                        Deshacer
                                                    </button>
                                                )}
                                            </div>
                                        </div>
                                        {!l.conciliada && (
                                            <div className="mt-2 text-xs text-gray-600">
                                                {l.candidatos.length === 0 ? (
                                                    <span>Sin movimientos candidatos en la cuenta (mismo importe, ±7 días).</span>
                                                ) : (
                                                    <ul className="space-y-1">
                                                        {l.candidatos.map((c) => (
                                                            <li key={c.id} className="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-gray-50 px-3 py-1.5">
                                                                <span>
                                                                    {c.fecha} · {c.concepto} · {moneda(c.importe)}
                                                                </span>
                                                                <button
                                                                    type="button"
                                                                    className="font-medium text-brand-600 hover:underline"
                                                                    onClick={() => router.post(route('panel.finanzas.conciliacion.conciliar', l.id), { movimiento_id: c.id }, { preserveScroll: true })}
                                                                >
                                                                    Conciliar
                                                                </button>
                                                            </li>
                                                        ))}
                                                    </ul>
                                                )}
                                            </div>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>

                    {p.extractos.length > 0 && (
                        <section className="mb-4 rounded-2xl border border-gray-200 bg-white">
                            <h2 className="border-b border-gray-100 px-4 py-3 text-sm font-semibold text-gray-800">Extractos importados</h2>
                            <ul className="divide-y divide-gray-100 text-sm">
                                {p.extractos.map((e) => (
                                    <li key={e.id} className="px-4 py-2 text-gray-700">
                                        {e.archivo} · {e.lineas} líneas · {e.desde} a {e.hasta}
                                        <span className="text-xs text-gray-500"> · importado el {e.fecha}</span>
                                    </li>
                                ))}
                            </ul>
                        </section>
                    )}
                </>
            )}
        </AdminLayout>
    );
}

function Dato({ titulo, valor }: { titulo: string; valor: string }) {
    return (
        <div>
            <p className="text-xs text-gray-500">{titulo}</p>
            <p className="font-semibold text-gray-800 tabular-nums">{valor}</p>
        </div>
    );
}

function Importador({
    cuenta,
    previa,
    formatos,
    delimitadores,
    onListo,
}: {
    cuenta: number;
    previa: VistaPrevia | null;
    formatos: Op[];
    delimitadores: Op[];
    onListo: () => void;
}) {
    const f = useForm<{ cuenta_financiera_id: string; archivo: File | null; observaciones: string; mapeo: Mapeo }>({
        cuenta_financiera_id: String(cuenta),
        archivo: null,
        observaciones: '',
        mapeo: {
            delimitador: 'auto',
            tiene_encabezado: true,
            col_fecha: '1',
            formato_fecha: formatos[0]?.valor ?? 'd/m/Y',
            col_descripcion: '2',
            col_referencia: '',
            col_importe: '3',
            col_debito: '',
            col_credito: '',
            col_saldo: '',
            decimales: 'coma',
        },
    });
    const m = f.data.mapeo;
    const poner = (k: keyof Mapeo, v: string | boolean) => f.setData('mapeo', { ...m, [k]: v });
    // El usuario piensa en columnas desde 1; el servidor las cuenta desde 0.
    const aServidor = () => ({
        ...f.data,
        mapeo: {
            ...m,
            col_fecha: m.col_fecha === '' ? '' : String(Number(m.col_fecha) - 1),
            col_descripcion: m.col_descripcion === '' ? '' : String(Number(m.col_descripcion) - 1),
            col_referencia: m.col_referencia === '' ? '' : String(Number(m.col_referencia) - 1),
            col_importe: m.col_importe === '' ? '' : String(Number(m.col_importe) - 1),
            col_debito: m.col_debito === '' ? '' : String(Number(m.col_debito) - 1),
            col_credito: m.col_credito === '' ? '' : String(Number(m.col_credito) - 1),
            col_saldo: m.col_saldo === '' ? '' : String(Number(m.col_saldo) - 1),
        },
    });
    const columna = (k: keyof Mapeo, label: string, opcional = true) => (
        <Campo label={`${label}${opcional ? ' (opcional)' : ''}`} error={f.errors[`mapeo.${k}` as keyof typeof f.errors]}>
            <input inputMode="numeric" value={String(m[k])} onChange={(e) => poner(k, e.target.value.replace(/\D/g, ''))} className={inputClase} placeholder="N.º de columna" />
        </Campo>
    );
    const enviar = (ruta: string, alExito?: () => void) =>
        router.post(route(ruta), aServidor() as never, { forceFormData: true, preserveScroll: true, onSuccess: alExito });

    return (
        <section className="mb-4 space-y-3 rounded-2xl border border-gray-200 bg-white p-4">
            <p className="text-xs text-gray-500">
                Elegí el archivo CSV del banco o de la billetera e indicá en qué número de columna (1, 2, 3…) está cada dato. Después mirá la vista previa: no se guarda nada hasta confirmar.
            </p>
            <div className="grid gap-3 sm:grid-cols-3">
                <Campo label="Archivo CSV" error={f.errors.archivo}>
                    <input type="file" accept=".csv,.txt" onChange={(e) => f.setData('archivo', e.target.files?.[0] ?? null)} className={inputClase} />
                </Campo>
                <Campo label="Separador de columnas">
                    <select value={m.delimitador} onChange={(e) => poner('delimitador', e.target.value)} className={inputClase}>
                        <Opciones opciones={delimitadores} />
                    </select>
                </Campo>
                <label className="flex items-end gap-2 pb-2 text-sm text-gray-700">
                    <input type="checkbox" checked={m.tiene_encabezado} onChange={(e) => poner('tiene_encabezado', e.target.checked)} />
                    La primera fila es el encabezado
                </label>
                {columna('col_fecha', 'Columna de la fecha', false)}
                <Campo label="Formato de la fecha">
                    <select value={m.formato_fecha} onChange={(e) => poner('formato_fecha', e.target.value)} className={inputClase}>
                        <Opciones opciones={formatos} />
                    </select>
                </Campo>
                {columna('col_descripcion', 'Columna de la descripción', false)}
                {columna('col_importe', 'Columna del importe con signo')}
                {columna('col_debito', 'Columna de débitos')}
                {columna('col_credito', 'Columna de créditos')}
                {columna('col_referencia', 'Columna de la referencia')}
                {columna('col_saldo', 'Columna del saldo')}
                <Campo label="Decimales">
                    <select value={m.decimales} onChange={(e) => poner('decimales', e.target.value)} className={inputClase}>
                        <option value="coma">Coma (1.234,56)</option>
                        <option value="punto">Punto (1,234.56)</option>
                    </select>
                </Campo>
            </div>
            <Campo label="Observaciones (opcional)" error={f.errors.observaciones}>
                <input value={f.data.observaciones} onChange={(e) => f.setData('observaciones', e.target.value)} className={inputClase} maxLength={500} />
            </Campo>
            <div className="flex flex-wrap gap-2">
                <button type="button" className={botonSecundario} disabled={!f.data.archivo} onClick={() => enviar('panel.finanzas.conciliacion.previsualizar')}>
                    Ver vista previa
                </button>
                <button
                    type="button"
                    className={botonPrimario}
                    disabled={!f.data.archivo || !previa || previa.errores.length > 0}
                    onClick={() => enviar('panel.finanzas.conciliacion.importar', onListo)}
                >
                    Importar
                </button>
            </div>
            {previa && (
                <div className="text-sm">
                    {previa.errores.length > 0 ? (
                        <ul className="list-disc space-y-1 pl-5 text-red-700">
                            {previa.errores.map((e) => (
                                <li key={e}>{e}</li>
                            ))}
                        </ul>
                    ) : (
                        <p className="text-green-700">Se leyeron {previa.total} líneas sin errores.</p>
                    )}
                    {previa.filas.length > 0 && (
                        <div className="mt-2 overflow-x-auto">
                            <table className="min-w-full text-xs">
                                <thead>
                                    <tr className="text-left text-gray-500">
                                        <th className="pr-3">Fecha</th>
                                        <th className="pr-3">Descripción</th>
                                        <th className="pr-3">Referencia</th>
                                        <th className="pr-3 text-right">Importe</th>
                                        <th className="text-right">Saldo</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {previa.filas.map((r, i) => (
                                        <tr key={i} className="border-t border-gray-100">
                                            <td className="pr-3">{r.fecha}</td>
                                            <td className="pr-3">{r.descripcion}</td>
                                            <td className="pr-3">{r.referencia}</td>
                                            <td className="pr-3 text-right tabular-nums">{moneda(r.importe)}</td>
                                            <td className="text-right tabular-nums">{r.saldo === null ? '' : moneda(r.saldo)}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </div>
            )}
        </section>
    );
}
