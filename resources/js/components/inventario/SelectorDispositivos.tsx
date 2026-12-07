/**
 * Compatibles adicionales del artículo (de cualquier marca).
 *
 * 1. El usuario escribe (modelo comercial o código técnico, ej. "G84", "SM-A135F").
 * 2. Laravel busca en el catálogo (route panel.dispositivos.buscar) mientras se escribe.
 * 3. Al elegir un resultado se agrega a la lista; los ya agregados (y el principal) no se ofrecen.
 * 4. Cada compatibilidad se puede quitar.
 * 5. Si el modelo no existe, ofrece crearlo en la marca que se elija, con confirmación
 *    (Laravel no duplica: si ya existe escrito de otra forma, usa el existente).
 */
import { useState } from 'react';
import { route } from 'ziggy-js';
import Confirmacion from '@/components/inventario/Confirmacion';
import { enviarJson, inputClase, mensajeError, useBusquedaDispositivos } from '@/components/inventario/catalogo';
import type { DispositivoCreado } from '@/components/inventario/catalogo';
import type { DispositivoOpcion, MarcaOpcion } from '@/types/inventario';
import { marcaEnModelo } from '@/lib/nombreEquipo';

type Props = {
    seleccionados: DispositivoOpcion[];
    onChange: (dispositivos: DispositivoOpcion[]) => void;
    /** Modelo principal: no se ofrece como adicional. */
    principalId?: number | null;
    /** Marcas para crear un modelo nuevo; la del artículo viene elegida. */
    marcas: MarcaOpcion[];
    marcaArticulo: MarcaOpcion | null;
    error?: string;
};

export default function SelectorDispositivos({ seleccionados, onChange, principalId, marcas, marcaArticulo, error }: Props) {
    const [texto, setTexto] = useState('');
    const [confirmando, setConfirmando] = useState(false);
    const [marcaNueva, setMarcaNueva] = useState<number | ''>('');
    const [procesando, setProcesando] = useState(false);
    const [errorAlta, setErrorAlta] = useState<string | null>(null);
    const [aviso, setAviso] = useState<string | null>(null);
    const { resultados, buscando, buscado } = useBusquedaDispositivos(texto);

    const ids = new Set(seleccionados.map((d) => d.id));
    const disponibles = resultados.filter((r) => !ids.has(r.id) && r.id !== principalId);

    const agregar = (d: DispositivoOpcion) => {
        if (ids.has(d.id) || d.id === principalId) {
            return; // nunca duplicar una compatibilidad
        }
        onChange([...seleccionados, d]);
        setTexto('');
    };

    const quitar = (id: number) => onChange(seleccionados.filter((d) => d.id !== id));

    const abrirAlta = () => {
        setMarcaNueva(marcaArticulo?.id ?? '');
        setErrorAlta(null);
        setConfirmando(true);
    };

    const crear = async () => {
        if (marcaNueva === '') {
            setErrorAlta('Elegí la marca del modelo.');
            return;
        }
        setProcesando(true);
        setErrorAlta(null);
        try {
            const { ok, cuerpo } = await enviarJson<DispositivoCreado>(route('panel.dispositivos.rapido'), {
                marca_id: marcaNueva,
                modelo: texto.trim(),
            });
            if (!ok) {
                setErrorAlta(mensajeError(cuerpo));
                return;
            }
            setAviso(cuerpo.creado ? null : `«${cuerpo.modelo}» ya existía en ${cuerpo.marca}: se usó el existente.`);
            setConfirmando(false);
            agregar({ id: cuerpo.id, marca: cuerpo.marca, modelo: cuerpo.modelo });
        } finally {
            setProcesando(false);
        }
    };

    return (
        <div className="space-y-3">
            {/* Compatibles adicionales actuales */}
            <div className="flex flex-wrap gap-2">
                {seleccionados.length === 0 && <p className="text-sm text-gray-500">Sin compatibles adicionales.</p>}
                {seleccionados.map((d) => (
                    <span
                        key={d.id}
                        className="inline-flex items-center gap-1.5 rounded-full bg-brand-50 py-1 pr-1.5 pl-3 text-sm text-brand-700"
                    >
                        {!marcaEnModelo(d.marca, d.modelo) && <span className="text-xs text-brand-500">{d.marca}</span>}
                        {d.modelo}
                        <button
                            type="button"
                            onClick={() => quitar(d.id)}
                            aria-label={`Quitar ${d.modelo}`}
                            className="rounded-full px-1.5 text-brand-500 hover:bg-brand-100 hover:text-brand-700"
                        >
                            ×
                        </button>
                    </span>
                ))}
            </div>

            {/* Buscador */}
            <div className="relative">
                <input
                    type="search"
                    value={texto}
                    aria-label="Buscar compatible"
                    onChange={(e) => {
                        setTexto(e.target.value);
                        setConfirmando(false);
                        setAviso(null);
                    }}
                    onKeyDown={(e) => {
                        // Enter agrega el primer resultado y no envía el formulario.
                        if (e.key === 'Enter') {
                            e.preventDefault();
                            if (disponibles[0]) {
                                agregar(disponibles[0]);
                            }
                        }
                    }}
                    placeholder="Agregar compatible: modelo o código técnico, de cualquier marca (ej. G84, SM-A135F)…"
                    className={inputClase}
                />

                {texto.trim() !== '' && !confirmando && (
                    <div className="absolute z-10 mt-1 max-h-72 w-full overflow-y-auto rounded-lg border border-gray-200 bg-white shadow-theme-lg">
                        {buscando && <p className="px-3 py-2 text-sm text-gray-500">Buscando…</p>}
                        {!buscando &&
                            disponibles.map((d) => (
                                <button
                                    key={d.id}
                                    type="button"
                                    onClick={() => agregar(d)}
                                    className="flex w-full items-center gap-2 px-3 py-2 text-left text-sm hover:bg-gray-50"
                                >
                                    {!marcaEnModelo(d.marca, d.modelo) && <span className="text-gray-500">{d.marca}</span>}
                                    <span className="font-medium text-gray-800">{d.modelo}</span>
                                </button>
                            ))}
                        {!buscando && buscado && disponibles.length === 0 && (
                            <p className="px-3 py-2 text-sm text-gray-600">
                                {resultados.length > 0 ? 'Los dispositivos encontrados ya están agregados.' : 'No existe en el catálogo.'}
                            </p>
                        )}
                        {!buscando && buscado && (
                            <button
                                type="button"
                                onClick={abrirAlta}
                                className="block w-full border-t border-gray-100 px-3 py-2 text-left text-sm text-brand-600 hover:bg-brand-50"
                            >
                                + Crear modelo «{texto.trim()}»
                            </button>
                        )}
                    </div>
                )}
            </div>

            {confirmando && (
                <div className="space-y-2">
                    <label className="flex items-center gap-2 text-sm text-gray-700">
                        Marca del modelo nuevo:
                        <select
                            value={marcaNueva}
                            onChange={(e) => setMarcaNueva(e.target.value === '' ? '' : Number(e.target.value))}
                            className={`${inputClase} w-auto`}
                        >
                            <option value="">Elegir…</option>
                            {marcas.map((m) => (
                                <option key={m.id} value={m.id}>
                                    {m.nombre}
                                </option>
                            ))}
                        </select>
                    </label>
                    <Confirmacion
                        texto={`¿Crear el modelo «${texto.trim()}»${marcaNueva !== '' ? ` en ${marcas.find((m) => m.id === marcaNueva)?.nombre}` : ''}?`}
                        detalle="Escribilo con su nombre comercial. Si ya existe escrito de otra forma, se usa el existente."
                        procesando={procesando}
                        error={errorAlta}
                        onConfirmar={crear}
                        onCancelar={() => setConfirmando(false)}
                    />
                </div>
            )}

            {aviso && <p className="text-xs text-gray-500">{aviso}</p>}
            {error && <p className="text-xs text-red-500">{error}</p>}
        </div>
    );
}
