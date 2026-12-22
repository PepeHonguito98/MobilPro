/**
 * Códigos de caja de los módulos desde la página de etiquetas (solo Programador): «Generar faltantes» numera los que
 * no tienen código; «Regenerar todo» borra todos y numera desde cero. Cada uno simula primero (no guarda nada) y se
 * aplica recién al confirmar. Regenerar exige escribir REGENERAR: cambian las etiquetas ya pegadas.
 */
import { router } from '@inertiajs/react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { AvisoExito, botonPeligro, botonPrimario, botonSecundario, Campo, inputClase, Modal } from '@/components/clientes/ui';
import { enviarJson } from '@/lib/http';

type ModoCodigos = 'faltantes' | 'todo';
type Resultado = {
    modo: ModoCodigos;
    asignados: number;
    borrados: number;
    por_marca: { marca: string; prefijo: string; cantidad: number; desde: string; hasta: string }[];
    con_agregado: { id: number; codigo: string; modelo: string }[];
    sin_modelo: { id: number; marca: string; texto: string }[];
};

export default function GenerarCodigosCaja() {
    const [simulando, setSimulando] = useState<ModoCodigos | null>(null);
    const [resultado, setResultado] = useState<Resultado | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [confirmar, setConfirmar] = useState('');
    const [errorAplicar, setErrorAplicar] = useState<string | null>(null);
    const [aplicando, setAplicando] = useState(false);

    const simular = async (modo: ModoCodigos) => {
        setSimulando(modo);
        setError(null);
        const r = await enviarJson<Resultado>(route('panel.inventario.etiquetas.codigos.simular'), 'POST', { modo });
        setSimulando(null);
        if (!r.ok) {
            setError(r.datos.message ?? 'No se pudo simular.');
            return;
        }
        setConfirmar('');
        setErrorAplicar(null);
        setResultado(r.datos);
    };

    const aplicar = () => {
        if (!resultado) return;
        router.post(
            route('panel.inventario.etiquetas.codigos.generar'),
            { modo: resultado.modo, confirmar },
            {
                preserveScroll: true,
                onStart: () => setAplicando(true),
                onFinish: () => setAplicando(false),
                onSuccess: () => setResultado(null),
                onError: (e) => setErrorAplicar(Object.values(e)[0] ?? 'No se aplicó.'),
            },
        );
    };

    const todo = resultado?.modo === 'todo';

    return (
        <section className="space-y-2 rounded-xl border border-gray-200 bg-white p-4">
            <AvisoExito />
            <h2 className="text-sm font-semibold text-gray-800">Códigos de caja de los módulos</h2>
            <p className="text-xs text-gray-500">
                «Generar faltantes» numera los módulos activos que todavía no tienen código (los que ya tienen no cambian). «Regenerar todo» borra
                todos los códigos y numera desde 001 por marca y modelo. Antes de aplicar se ve una simulación.
            </p>
            <div className="flex flex-wrap gap-2">
                <button type="button" className={botonPrimario} disabled={simulando !== null} onClick={() => simular('faltantes')}>
                    {simulando === 'faltantes' ? 'Simulando…' : 'Generar faltantes'}
                </button>
                <button type="button" className={botonSecundario} disabled={simulando !== null} onClick={() => simular('todo')}>
                    {simulando === 'todo' ? 'Simulando…' : 'Regenerar todo'}
                </button>
            </div>
            {error && (
                <p role="alert" className="text-sm text-red-600">
                    {error}
                </p>
            )}

            <Modal abierto={resultado !== null} titulo={todo ? 'Regenerar todos los códigos' : 'Generar los códigos faltantes'} onClose={() => setResultado(null)}>
                {resultado && (
                    <div className="space-y-3 text-sm">
                        <p className="text-xs font-medium text-gray-500">Simulación: todavía no se guardó nada.</p>
                        {todo && (
                            <p role="alert" className="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-red-800">
                                Se borran los {resultado.borrados} códigos actuales, también los escritos a mano, y se numera desde cero. Las etiquetas ya
                                pegadas en las cajas dejan de coincidir: hay que volver a imprimirlas.
                            </p>
                        )}
                        {resultado.asignados === 0 ? (
                            <p className="text-gray-700">Todos los módulos activos con marca y modelo ya tienen código: no hay nada para numerar.</p>
                        ) : (
                            <>
                                <p className="text-gray-700">
                                    Se asignarían <strong>{resultado.asignados}</strong> códigos.
                                </p>
                                <div className="max-h-56 overflow-y-auto rounded-lg border border-gray-100">
                                    <table className="w-full text-left text-xs">
                                        <thead className="bg-gray-50 text-gray-500">
                                            <tr>
                                                <th className="px-2 py-1">Marca</th>
                                                <th className="px-2 py-1">Cantidad</th>
                                                <th className="px-2 py-1">Desde</th>
                                                <th className="px-2 py-1">Hasta</th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-gray-100">
                                            {resultado.por_marca.map((m) => (
                                                <tr key={m.marca}>
                                                    <td className="px-2 py-1">
                                                        {m.marca} ({m.prefijo})
                                                    </td>
                                                    <td className="px-2 py-1 tabular-nums">{m.cantidad}</td>
                                                    <td className="px-2 py-1">{m.desde}</td>
                                                    <td className="px-2 py-1">{m.hasta}</td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            </>
                        )}
                        {resultado.con_agregado.length > 0 && (
                            <p className="text-xs text-amber-800">
                                Con agregado (mismo modelo y variante, otro color): {resultado.con_agregado.map((a) => a.codigo).join(', ')}.
                            </p>
                        )}
                        {resultado.sin_modelo.length > 0 && (
                            <p className="text-xs text-amber-800">
                                Quedan sin código por no tener marca o modelo principal (se asignan a mano desde la ficha):{' '}
                                {resultado.sin_modelo.map((a) => a.texto || `#${a.id}`).join(', ')}.
                            </p>
                        )}
                        {todo && (
                            <Campo label="Para confirmar, escribí REGENERAR" error={errorAplicar ?? undefined}>
                                <input value={confirmar} onChange={(e) => setConfirmar(e.target.value)} className={inputClase} autoComplete="off" />
                            </Campo>
                        )}
                        {!todo && errorAplicar && <p className="text-sm text-red-600">{errorAplicar}</p>}
                        <div className="flex justify-end gap-2">
                            <button type="button" className={botonSecundario} onClick={() => setResultado(null)}>
                                Cancelar
                            </button>
                            <button
                                type="button"
                                className={todo ? botonPeligro : botonPrimario}
                                disabled={aplicando || resultado.asignados === 0 || (todo && confirmar.trim().toUpperCase() !== 'REGENERAR')}
                                onClick={aplicar}
                            >
                                {aplicando ? 'Aplicando…' : 'Aplicar'}
                            </button>
                        </div>
                    </div>
                )}
            </Modal>
        </section>
    );
}
