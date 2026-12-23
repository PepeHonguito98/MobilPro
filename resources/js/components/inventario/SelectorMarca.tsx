/**
 * Marca del artículo, elegida de la tabla `marcas` del catálogo.
 *
 * - Se escribe para buscar; los resultados aparecen mientras se escribe.
 * - Si lo escrito no es una marca existente, ofrece "Crear marca «X»" y pide
 *   confirmación antes de crearla (Laravel no la duplica: "samsung" = "SAMSUNG").
 */
import { useState } from 'react';
import { route } from 'ziggy-js';
import Confirmacion from '@/components/inventario/Confirmacion';
import { enviarJson, inputClase, mensajeError } from '@/components/inventario/catalogo';
import type { MarcaCreada } from '@/components/inventario/catalogo';
import type { MarcaOpcion } from '@/types/inventario';
import { sinAcentos } from '@/lib/busqueda';

type Props = {
    marcas: MarcaOpcion[];
    valor: MarcaOpcion | null;
    onChange: (marca: MarcaOpcion | null) => void;
    /** Avisa la marca recién creada para sumarla a la lista. */
    onCreada: (marca: MarcaOpcion) => void;
    error?: string;
};

const normalizar = (t: string) => t.trim().replace(/\s+/g, ' ').toUpperCase();

export default function SelectorMarca({ marcas, valor, onChange, onCreada, error }: Props) {
    const [texto, setTexto] = useState('');
    const [abierto, setAbierto] = useState(false);
    const [confirmando, setConfirmando] = useState(false);
    const [procesando, setProcesando] = useState(false);
    const [errorAlta, setErrorAlta] = useState<string | null>(null);

    const buscado = normalizar(texto);
    const coincidencias = buscado === '' ? marcas : marcas.filter((m) => sinAcentos(m.nombre).includes(sinAcentos(buscado)));
    const existe = marcas.some((m) => m.nombre === buscado);

    const elegir = (m: MarcaOpcion) => {
        onChange(m);
        setTexto('');
        setAbierto(false);
    };

    const crear = async () => {
        setProcesando(true);
        setErrorAlta(null);
        try {
            const { ok, cuerpo } = await enviarJson<MarcaCreada>(route('panel.marcas.rapida'), { nombre: buscado });
            if (!ok) {
                setErrorAlta(mensajeError(cuerpo));
                return;
            }
            const marca = { id: cuerpo.id, nombre: cuerpo.nombre };
            if (cuerpo.creado) {
                onCreada(marca);
            }
            setConfirmando(false);
            elegir(marca);
        } finally {
            setProcesando(false);
        }
    };

    if (valor && !abierto) {
        return (
            <div>
                <div className={`${inputClase} flex items-center justify-between`}>
                    <span className="font-medium">{valor.nombre}</span>
                    <button
                        type="button"
                        onClick={() => setAbierto(true)}
                        className="text-sm text-brand-500 hover:text-brand-600"
                    >
                        Cambiar
                    </button>
                </div>
                {error && <span className="mt-1 block text-xs text-red-500">{error}</span>}
            </div>
        );
    }

    return (
        <div className="relative space-y-2">
            <input
                type="search"
                role="combobox"
                aria-expanded={abierto}
                aria-label="Buscar marca"
                value={texto}
                autoFocus={valor !== null}
                onFocus={() => setAbierto(true)}
                onChange={(e) => {
                    setTexto(e.target.value);
                    setAbierto(true);
                    setConfirmando(false);
                }}
                onKeyDown={(e) => {
                    if (e.key === 'Enter') {
                        e.preventDefault();
                        if (coincidencias[0]) {
                            elegir(coincidencias[0]);
                        }
                    }
                    if (e.key === 'Escape' && valor) {
                        setAbierto(false);
                    }
                }}
                placeholder="Escribí para buscar la marca…"
                className={inputClase}
            />
            {abierto && !confirmando && (
                <div className="absolute z-20 max-h-64 w-full overflow-y-auto rounded-lg border border-gray-200 bg-white shadow-theme-lg">
                    {coincidencias.slice(0, 30).map((m) => (
                        <button
                            key={m.id}
                            type="button"
                            onClick={() => elegir(m)}
                            className="block w-full px-3 py-2 text-left text-sm text-gray-800 hover:bg-gray-50"
                        >
                            {m.nombre}
                        </button>
                    ))}
                    {buscado !== '' && !existe && (
                        <button
                            type="button"
                            onClick={() => setConfirmando(true)}
                            className="block w-full border-t border-gray-100 px-3 py-2 text-left text-sm text-brand-600 hover:bg-brand-50"
                        >
                            + Crear marca «{buscado}»
                        </button>
                    )}
                    {valor && (
                        <button
                            type="button"
                            onClick={() => setAbierto(false)}
                            className="block w-full border-t border-gray-100 px-3 py-2 text-left text-xs text-gray-500 hover:bg-gray-50"
                        >
                            Mantener {valor.nombre}
                        </button>
                    )}
                </div>
            )}
            {confirmando && (
                <Confirmacion
                    texto={`¿Crear la marca «${buscado}»?`}
                    detalle="Se agrega al catálogo de marcas. Si ya existe escrita de otra forma, se usa la existente."
                    procesando={procesando}
                    error={errorAlta}
                    onConfirmar={crear}
                    onCancelar={() => setConfirmando(false)}
                />
            )}
            {error && <span className="block text-xs text-red-500">{error}</span>}
        </div>
    );
}
