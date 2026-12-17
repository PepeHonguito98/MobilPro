/**
 * Administración → Reseteo de datos (/panel/reseteo-datos). Solo admin_programador.
 *
 * Paso 1: elegir los conjuntos (clientes arrastra órdenes y ventas) y ver cuántos registros
 * se borrarían, tabla por tabla. Paso 2: confirmar en una ventana que repite el entorno y los
 * módulos, escribiendo la palabra de seguridad. El servidor vuelve a controlar todo
 * (rol, entorno, palabra, base y token de un solo uso). Ver ReseteoDatos.php.
 */
import { router, usePage } from '@inertiajs/react';
import { DatabaseZap, ShieldAlert } from 'lucide-react';
import { useMemo, useState } from 'react';
import { route } from 'ziggy-js';
import { AvisoExito, Modal, botonPeligro, botonSecundario, inputClase } from '@/components/clientes/ui';
import AdminLayout from '@/layouts/AdminLayout';

type Tabla = { tabla: string; cantidad: number };
type Conjunto = { clave: string; nombre: string; borra: string; arrastra: string[]; tablas: Tabla[] };
type Entorno = { tipo: 'demo' | 'prueba' | 'real'; nombre: string; base: string; app_env: string; permitido: boolean; bloqueo: string | null };
type Resultado = { base: string; conjuntos: string[]; borrados: Record<string, number>; stock: number } | null;

type Props = {
    entorno: Entorno;
    conjuntos: Conjunto[];
    conserva: string[];
    palabra: string;
    token: string;
    resultado: Resultado;
};

export default function ReseteoDatos({ entorno, conjuntos, conserva, palabra, token, resultado }: Props) {
    const { props } = usePage();
    const errores = props.errors as Record<string, string | undefined>;
    const errorFlash = (props.flash as { error?: string | null } | undefined)?.error ?? null;

    const [elegidos, setElegidos] = useState<string[]>([]);
    const [confirmando, setConfirmando] = useState(false);
    const [texto, setTexto] = useState('');
    const [enviando, setEnviando] = useState(false);

    // Conjuntos efectivos: los elegidos más los que arrastran (clientes ⇒ órdenes y ventas).
    const efectivos = useMemo(() => {
        const todos = new Set<string>();
        for (const c of conjuntos) {
            if (elegidos.includes(c.clave)) {
                todos.add(c.clave);
                c.arrastra.forEach((a) => todos.add(a));
            }
        }
        return conjuntos.filter((c) => todos.has(c.clave));
    }, [elegidos, conjuntos]);
    const arrastrados = new Set(conjuntos.filter((c) => elegidos.includes(c.clave)).flatMap((c) => c.arrastra));

    // Vista previa combinada (la de clientes ya incluye todo lo de órdenes y ventas).
    const previa = useMemo(() => {
        const porTabla = new Map<string, number>();
        for (const c of efectivos) {
            for (const t of c.tablas) {
                porTabla.set(t.tabla, Math.max(porTabla.get(t.tabla) ?? 0, t.cantidad));
            }
        }
        return [...porTabla.entries()].map(([tabla, cantidad]) => ({ tabla, cantidad }));
    }, [efectivos]);
    const total = previa.reduce((s, t) => s + t.cantidad, 0);

    const alternar = (clave: string) =>
        setElegidos((e) => (e.includes(clave) ? e.filter((x) => x !== clave) : [...e, clave]));

    const ejecutar = () => {
        if (enviando || texto !== palabra) {
            return;
        }
        setEnviando(true);
        router.post(
            route('panel.reseteo.ejecutar'),
            { conjuntos: efectivos.map((c) => c.clave), confirmacion: texto, base: entorno.base, token },
            {
                preserveScroll: true,
                onFinish: () => {
                    setEnviando(false);
                    setConfirmando(false);
                    setTexto('');
                    setElegidos([]);
                },
            },
        );
    };

    const real = entorno.tipo === 'real';

    return (
        <AdminLayout title="Reseteo de datos">
            <AvisoExito />
            <div className="mx-auto max-w-5xl space-y-4">
                <div className="rounded-2xl border border-gray-200 bg-white p-5 md:p-6">
                    <div className="flex items-start gap-3">
                        <DatabaseZap className="mt-0.5 size-6 shrink-0 text-red-500" aria-hidden="true" />
                        <div>
                            <h2 className="text-lg font-semibold text-gray-800">Reseteo de datos</h2>
                            <p className="text-sm text-gray-500">
                                Borra por completo los conjuntos elegidos y lo que generaron (caja, cuenta corriente, stock y asientos). No se puede
                                deshacer: hacé un respaldo de la base antes.
                            </p>
                        </div>
                    </div>

                    {/* Entorno: siempre visible y destacado */}
                    <div
                        className={`mt-4 rounded-xl border px-4 py-3 text-sm ${real ? 'border-red-300 bg-red-50 text-red-800' : 'border-amber-300 bg-amber-50 text-amber-900'}`}
                    >
                        <p className="font-semibold">
                            Entorno: {entorno.nombre} — base <code className="font-mono">{entorno.base}</code> (aplicación: {entorno.app_env})
                        </p>
                        {entorno.bloqueo ? (
                            <p className="mt-1 flex items-start gap-2">
                                <ShieldAlert className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                                {entorno.bloqueo}
                            </p>
                        ) : (
                            <p className="mt-1">El reseteo se aplicará sobre esta base.</p>
                        )}
                    </div>

                    {errorFlash && (
                        <div role="alert" className="mt-4 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                            {errorFlash}
                        </div>
                    )}
                    {Object.values(errores).some(Boolean) && (
                        <div role="alert" className="mt-4 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                            {Object.values(errores).filter(Boolean).map((e) => (
                                <p key={e}>{e}</p>
                            ))}
                        </div>
                    )}
                </div>

                {/* Paso 1: elegir */}
                <div className="rounded-2xl border border-gray-200 bg-white p-5 md:p-6">
                    <h3 className="mb-3 font-semibold text-gray-800">1. Elegí qué datos resetear</h3>
                    <div className="space-y-3">
                        {conjuntos.map((c) => {
                            const forzado = arrastrados.has(c.clave) && !elegidos.includes(c.clave);
                            const marcado = elegidos.includes(c.clave) || forzado;
                            const cantidad = c.tablas.reduce((s, t) => s + t.cantidad, 0);
                            return (
                                <label
                                    key={c.clave}
                                    className={`flex cursor-pointer gap-3 rounded-xl border p-4 ${marcado ? 'border-red-300 bg-red-50/40' : 'border-gray-200'} ${forzado ? 'cursor-not-allowed opacity-80' : ''}`}
                                >
                                    <input
                                        type="checkbox"
                                        className="mt-1 size-4 accent-red-600"
                                        checked={marcado}
                                        disabled={forzado || !entorno.permitido}
                                        onChange={() => alternar(c.clave)}
                                    />
                                    <span className="text-sm">
                                        <span className="font-medium text-gray-800">{c.nombre}</span>
                                        <span className="ml-2 text-gray-500">{cantidad} registros en esta base</span>
                                        {forzado && <span className="ml-2 text-red-700">(incluido por Clientes)</span>}
                                        <span className="mt-1 block text-gray-600">{c.borra}</span>
                                    </span>
                                </label>
                            );
                        })}
                    </div>

                    <details className="mt-4 text-sm text-gray-600">
                        <summary className="cursor-pointer font-medium text-gray-700">Qué NO se borra nunca</summary>
                        <ul className="mt-2 list-disc space-y-1 pl-5">
                            {conserva.map((t) => (
                                <li key={t}>{t}</li>
                            ))}
                        </ul>
                    </details>

                    {efectivos.length > 0 && (
                        <div className="mt-4">
                            <p className="mb-2 text-sm font-medium text-gray-700">
                                Se borrarían {total} registros de {previa.length} tablas:
                            </p>
                            <TablaCantidades filas={previa} />
                        </div>
                    )}

                    <div className="mt-5 flex justify-end">
                        <button
                            type="button"
                            className={botonPeligro}
                            disabled={!entorno.permitido || efectivos.length === 0}
                            onClick={() => setConfirmando(true)}
                        >
                            Resetear los datos elegidos…
                        </button>
                    </div>
                </div>

                {resultado && (
                    <div className="rounded-2xl border border-gray-200 bg-white p-5 md:p-6">
                        <h3 className="mb-2 font-semibold text-gray-800">Último reseteo (base {resultado.base})</h3>
                        <p className="mb-2 text-sm text-gray-600">
                            Stock corregido en {resultado.stock} {resultado.stock === 1 ? 'producto' : 'productos'}. Quedó registrado en la auditoría.
                        </p>
                        <TablaCantidades filas={Object.entries(resultado.borrados).map(([tabla, cantidad]) => ({ tabla, cantidad }))} />
                    </div>
                )}
            </div>

            {/* Paso 2: confirmar con la palabra de seguridad */}
            <Modal abierto={confirmando} titulo="Confirmar el reseteo" onClose={() => !enviando && setConfirmando(false)}>
                <div className="space-y-4 text-sm text-gray-700">
                    <div className={`rounded-lg border px-3 py-2 ${real ? 'border-red-300 bg-red-50 text-red-800' : 'border-amber-300 bg-amber-50 text-amber-900'}`}>
                        Vas a borrar en la base <strong className="font-mono">{entorno.base}</strong> ({entorno.nombre}):
                        <ul className="mt-1 list-disc pl-5 font-medium">
                            {efectivos.map((c) => (
                                <li key={c.clave}>{c.nombre}</li>
                            ))}
                        </ul>
                        <p className="mt-1">{total} registros en total. No se puede deshacer.</p>
                    </div>
                    <label className="block">
                        Para confirmar, escribí <strong className="font-mono">{palabra}</strong>:
                        <input
                            className={`${inputClase} mt-1 font-mono`}
                            value={texto}
                            autoComplete="off"
                            onChange={(e) => setTexto(e.target.value)}
                            aria-label="Palabra de seguridad"
                        />
                    </label>
                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <button type="button" className={botonSecundario} disabled={enviando} onClick={() => setConfirmando(false)}>
                            Cancelar
                        </button>
                        <button type="button" className={botonPeligro} disabled={enviando || texto !== palabra} onClick={ejecutar}>
                            {enviando ? 'Reseteando…' : 'Resetear definitivamente'}
                        </button>
                    </div>
                </div>
            </Modal>
        </AdminLayout>
    );
}

function TablaCantidades({ filas }: { filas: Tabla[] }) {
    if (filas.length === 0) {
        return <p className="text-sm text-gray-500">No hay registros.</p>;
    }
    return (
        <div className="overflow-x-auto rounded-lg border border-gray-200">
            <table className="w-full text-sm">
                <thead className="bg-gray-50 text-left text-gray-600">
                    <tr>
                        <th className="px-3 py-2 font-medium">Tabla</th>
                        <th className="px-3 py-2 text-right font-medium">Registros</th>
                    </tr>
                </thead>
                <tbody>
                    {filas.map((f) => (
                        <tr key={f.tabla} className="border-t border-gray-100">
                            <td className="px-3 py-1.5 font-mono text-gray-700">{f.tabla}</td>
                            <td className="px-3 py-1.5 text-right text-gray-800">{f.cantidad}</td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
