/**
 * Complemento P01: proveedor de un repuesto de la orden. Opcional: si no se sabe, se deja vacío.
 *
 * Se escribe el nombre y aparecen los proveedores del registro general que lo contienen. Si no está,
 * «Agregar …» lo da de alta ahí mismo (panel.proveedores.rapido): el servidor normaliza el nombre
 * y, si ya existía con otra escritura («byte» = «BYTE»), devuelve el existente en lugar de duplicarlo.
 * Caja del día lo usa con sus propias rutas (urlBuscar y urlCrear), para quien carga lo comprado con un retiro.
 */
import { X } from 'lucide-react';
import { useEffect, useId, useState } from 'react';
import { route } from 'ziggy-js';
import { enviarJson } from '@/lib/http';

export type ProveedorElegido = { id: number; nombre: string };

const normalizar = (t: string) => t.trim().replace(/\s+/g, ' ').toUpperCase();

export default function SelectorProveedor({
    valor,
    onChange,
    error,
    urlBuscar = 'panel.proveedores.opciones',
    urlCrear = 'panel.proveedores.rapido',
    soloLocales = false,
}: {
    valor: ProveedorElegido | null;
    onChange: (p: ProveedorElegido | null) => void;
    error?: string;
    /** Nombres de ruta para buscar y dar de alta (por defecto, los de la orden). */
    urlBuscar?: string;
    urlCrear?: string;
    /** Lista de compras: busca solo proveedores locales (no importadores). */
    soloLocales?: boolean;
}) {
    const id = useId();
    const [texto, setTexto] = useState('');
    const [abierto, setAbierto] = useState(false);
    const [opciones, setOpciones] = useState<ProveedorElegido[]>([]);
    const [creando, setCreando] = useState(false);
    const [falla, setFalla] = useState<string | null>(null);

    useEffect(() => {
        if (!abierto) return;
        const control = new AbortController();
        const t = setTimeout(async () => {
            try {
                const r = await fetch(route(urlBuscar, { q: texto.trim(), ...(soloLocales ? { locales: 1 } : {}) }), {
                    headers: { Accept: 'application/json' },
                    signal: control.signal,
                });
                setOpciones(r.ok ? await r.json() : []);
            } catch {
                // cancelada
            }
        }, 200);
        return () => {
            clearTimeout(t);
            control.abort();
        };
    }, [texto, abierto, urlBuscar, soloLocales]);

    const elegir = (p: ProveedorElegido) => {
        onChange(p);
        setTexto('');
        setAbierto(false);
        setFalla(null);
    };

    const crear = async () => {
        setCreando(true);
        setFalla(null);
        const r = await enviarJson<ProveedorElegido & { creado: boolean; errors?: Record<string, string[]> }>(
            route(urlCrear),
            'POST',
            {
                nombre: texto,
            },
        );
        setCreando(false);
        if (r.ok) {
            elegir({ id: r.datos.id, nombre: r.datos.nombre });
        } else {
            setFalla(r.datos.errors?.nombre?.[0] ?? r.datos.message ?? 'No se pudo agregar el proveedor.');
        }
    };

    if (valor) {
        return (
            <div>
                <span className="mb-0.5 block text-xs font-medium text-gray-700">Proveedor (opcional)</span>
                <span className="inline-flex h-10 items-center gap-1 rounded-lg border border-gray-300 bg-white pr-1 pl-3 text-sm text-gray-800">
                    {valor.nombre}
                    <button
                        type="button"
                        onClick={() => onChange(null)}
                        aria-label={`Quitar el proveedor ${valor.nombre}`}
                        className="flex size-8 items-center justify-center rounded-md text-gray-500 hover:bg-gray-100"
                    >
                        <X className="size-4" aria-hidden />
                    </button>
                </span>
                {error && <span className="mt-0.5 block text-xs text-red-700">{error}</span>}
            </div>
        );
    }

    const nombre = normalizar(texto);
    const exacto = opciones.some((p) => normalizar(p.nombre) === nombre);

    return (
        <div className="relative">
            <label htmlFor={id} className="mb-0.5 block text-xs font-medium text-gray-700">
                Proveedor (opcional)
            </label>
            <input
                id={id}
                value={texto}
                onChange={(e) => {
                    setTexto(e.target.value);
                    setAbierto(true);
                }}
                onFocus={() => setAbierto(true)}
                onBlur={() => setTimeout(() => setAbierto(false), 150)}
                maxLength={100}
                placeholder="Buscar o agregar proveedor"
                autoComplete="off"
                role="combobox"
                aria-expanded={abierto}
                aria-controls={`${id}-lista`}
                className="h-10 w-full rounded-lg border border-gray-300 bg-white px-3 text-sm text-gray-800 focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 focus:outline-none"
            />
            {abierto && (opciones.length > 0 || nombre !== '') && (
                <ul
                    id={`${id}-lista`}
                    role="listbox"
                    className="absolute z-20 mt-1 max-h-56 w-full overflow-y-auto rounded-lg border border-gray-200 bg-white shadow-lg"
                >
                    {opciones.map((p) => (
                        <li key={p.id} role="option" aria-selected={false}>
                            <button
                                type="button"
                                onMouseDown={(e) => e.preventDefault()}
                                onClick={() => elegir(p)}
                                className="block w-full px-3 py-2 text-left text-sm hover:bg-gray-50"
                            >
                                {p.nombre}
                            </button>
                        </li>
                    ))}
                    {nombre !== '' && !exacto && (
                        <li role="option" aria-selected={false}>
                            <button
                                type="button"
                                onMouseDown={(e) => e.preventDefault()}
                                onClick={crear}
                                disabled={creando}
                                className="block w-full border-t border-gray-100 px-3 py-2 text-left text-sm font-medium text-brand-700 hover:bg-brand-50"
                            >
                                {creando ? 'Agregando…' : `+ Agregar «${nombre}» a proveedores`}
                            </button>
                        </li>
                    )}
                </ul>
            )}
            {(falla || error) && <span className="mt-0.5 block text-xs text-red-700">{falla ?? error}</span>}
        </div>
    );
}
