/**
 * Modelo principal del artículo: un dispositivo del catálogo de la marca elegida.
 *
 * - Se habilita después de elegir la marca.
 * - Busca mientras se escribe (modelo comercial o código técnico), solo en esa marca.
 * - Si no existe, ofrece "Crear modelo «X» en MARCA" y pide confirmación. Laravel no
 *   duplica: "Galaxy A13", "A13" y "a-13" son el mismo modelo (si existe, usa ese).
 */
import { useState } from 'react';
import { route } from 'ziggy-js';
import Confirmacion from '@/components/inventario/Confirmacion';
import { enviarJson, inputClase, mensajeError, useBusquedaDispositivos } from '@/components/inventario/catalogo';
import type { DispositivoCreado } from '@/components/inventario/catalogo';
import type { DispositivoOpcion, MarcaOpcion } from '@/types/inventario';

type Props = {
    marca: MarcaOpcion | null;
    valor: DispositivoOpcion | null;
    onChange: (dispositivo: DispositivoOpcion | null) => void;
    error?: string;
    /** Búsqueda ya escrita al abrir (ej. el modelo que leyó Clini). */
    textoInicial?: string | null;
};

export default function SelectorModelo({ marca, valor, onChange, error, textoInicial }: Props) {
    const [texto, setTexto] = useState(textoInicial ?? '');
    const [confirmando, setConfirmando] = useState(false);
    const [procesando, setProcesando] = useState(false);
    const [aviso, setAviso] = useState<string | null>(null);
    const [errorAlta, setErrorAlta] = useState<string | null>(null);
    const { resultados, buscando, buscado } = useBusquedaDispositivos(texto, marca?.id);

    const elegir = (d: DispositivoOpcion) => {
        onChange(d);
        setTexto('');
    };

    const crear = async () => {
        if (!marca) {
            return;
        }
        setProcesando(true);
        setErrorAlta(null);
        try {
            const { ok, cuerpo } = await enviarJson<DispositivoCreado>(route('panel.dispositivos.rapido'), {
                marca_id: marca.id,
                modelo: texto.trim(),
            });
            if (!ok) {
                setErrorAlta(mensajeError(cuerpo));
                return;
            }
            setAviso(cuerpo.creado ? null : `«${cuerpo.modelo}» ya existía en ${cuerpo.marca}: se usó el existente.`);
            setConfirmando(false);
            elegir({ id: cuerpo.id, marca: cuerpo.marca, modelo: cuerpo.modelo });
        } finally {
            setProcesando(false);
        }
    };

    if (valor) {
        return (
            <div>
                <div className={`${inputClase} flex items-center justify-between`}>
                    <span className="font-medium">{valor.modelo}</span>
                    <button
                        type="button"
                        onClick={() => {
                            onChange(null);
                            setAviso(null);
                        }}
                        className="text-sm text-brand-500 hover:text-brand-600"
                    >
                        Cambiar
                    </button>
                </div>
                {aviso && <span className="mt-1 block text-xs text-gray-500">{aviso}</span>}
                {error && <span className="mt-1 block text-xs text-red-500">{error}</span>}
            </div>
        );
    }

    return (
        <div className="relative space-y-2">
            <input
                type="search"
                role="combobox"
                aria-expanded={texto.trim() !== ''}
                aria-label="Buscar modelo principal"
                value={texto}
                disabled={!marca}
                onChange={(e) => {
                    setTexto(e.target.value);
                    setConfirmando(false);
                }}
                onKeyDown={(e) => {
                    if (e.key === 'Enter') {
                        e.preventDefault();
                        if (resultados[0]) {
                            elegir(resultados[0]);
                        }
                    }
                }}
                placeholder={marca ? `Buscar modelo de ${marca.nombre} (nombre o código técnico)…` : 'Primero elegí la marca'}
                className={inputClase}
            />
            {texto.trim() !== '' && !confirmando && (
                <div className="absolute z-20 max-h-64 w-full overflow-y-auto rounded-lg border border-gray-200 bg-white shadow-theme-lg">
                    {buscando && <p className="px-3 py-2 text-sm text-gray-500">Buscando…</p>}
                    {!buscando &&
                        resultados.map((d) => (
                            <button
                                key={d.id}
                                type="button"
                                onClick={() => elegir(d)}
                                className="block w-full px-3 py-2 text-left text-sm font-medium text-gray-800 hover:bg-gray-50"
                            >
                                {d.modelo}
                            </button>
                        ))}
                    {!buscando && buscado && resultados.length === 0 && (
                        <p className="px-3 py-2 text-sm text-gray-500">No existe en el catálogo de {marca?.nombre}.</p>
                    )}
                    {!buscando && buscado && (
                        <button
                            type="button"
                            onClick={() => setConfirmando(true)}
                            className="block w-full border-t border-gray-100 px-3 py-2 text-left text-sm text-brand-600 hover:bg-brand-50"
                        >
                            + Crear modelo «{texto.trim()}» en {marca?.nombre}
                        </button>
                    )}
                </div>
            )}
            {confirmando && (
                <Confirmacion
                    texto={`¿Crear el modelo «${texto.trim()}» en ${marca?.nombre}?`}
                    detalle="Escribilo con su nombre comercial (ej. Galaxy A13). Si ya existe escrito de otra forma, se usa el existente."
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
