/**
 * Elegir el cliente de una orden o una venta: busca mientras se escribe (nombre,
 * teléfono, DNI…) y, si no existe, permite crearlo en el momento (nombre, apellido y
 * teléfono) sin salir del formulario: lo ya cargado no se pierde.
 */
import { useEffect, useRef, useState } from 'react';
import { route } from 'ziggy-js';
import { Campo, Modal, botonPrimario, botonSecundario, inputClase } from '@/components/clientes/ui';
import { enviarJson, mensajeError } from '@/components/inventario/catalogo';
import { claseSaldo, textoSaldo } from '@/types/clientes';
import type { ClienteElegido } from '@/types/operaciones';

type Props = {
    valor: ClienteElegido | null;
    onChange: (cliente: ClienteElegido | null) => void;
    error?: string;
    opcional?: boolean;
};

export default function BuscadorCliente({ valor, onChange, error, opcional = false }: Props) {
    const [texto, setTexto] = useState('');
    const [resultados, setResultados] = useState<ClienteElegido[]>([]);
    const [buscando, setBuscando] = useState(false);
    const [buscado, setBuscado] = useState(false);
    const [alta, setAlta] = useState(false);

    useEffect(() => {
        const termino = texto.trim();
        if (termino.length < 2) {
            setResultados([]);
            setBuscado(false);
            return;
        }
        const control = new AbortController();
        const t = setTimeout(async () => {
            setBuscando(true);
            try {
                const r = await fetch(route('panel.buscar.clientes', { q: termino }), {
                    headers: { Accept: 'application/json' },
                    signal: control.signal,
                });
                setResultados(r.ok ? await r.json() : []);
                setBuscado(true);
            } catch {
                // cancelada por una tecla nueva
            } finally {
                setBuscando(false);
            }
        }, 300);
        return () => {
            clearTimeout(t);
            control.abort();
        };
    }, [texto]);

    if (valor) {
        const principal = valor.contactos.find((c) => c.principal) ?? valor.contactos[0];
        return (
            <div className="flex items-start justify-between gap-3 rounded-xl border border-brand-200 bg-brand-50/40 p-3">
                <div className="min-w-0 text-sm">
                    <p className="font-semibold text-gray-800">
                        {valor.nombre} <InsigniaCategoria categoria={valor.categoria} />
                    </p>
                    {principal && (
                        <p className="text-gray-600">
                            {principal.tipo_texto}: {principal.valor}
                        </p>
                    )}
                    {valor.cuenta && valor.cuenta.estado !== 'sin_movimientos' && (
                        <p className={`text-xs font-medium ${claseSaldo(valor.cuenta)}`}>Cuenta corriente: {textoSaldo(valor.cuenta)}</p>
                    )}
                </div>
                <button type="button" onClick={() => onChange(null)} className={botonSecundario}>
                    Cambiar
                </button>
            </div>
        );
    }

    return (
        <div>
            <div className="flex gap-2">
                <input
                    type="search"
                    value={texto}
                    onChange={(e) => setTexto(e.target.value)}
                    placeholder="Buscar por nombre, teléfono, DNI o CUIT…"
                    aria-label="Buscar cliente"
                    className={`${inputClase} min-w-0 flex-1`}
                />
                <button type="button" onClick={() => setAlta(true)} className={`${botonSecundario} shrink-0`}>
                    + Cliente nuevo
                </button>
            </div>
            {opcional && texto.trim() === '' && (
                <p className="mt-1 text-xs text-gray-500">Opcional: sin cliente, la venta se cobra completa en el momento.</p>
            )}
            {buscando && <p className="mt-2 text-xs text-gray-500">Buscando…</p>}
            {resultados.length > 0 && (
                <ul className="mt-2 max-h-64 divide-y divide-gray-100 overflow-y-auto rounded-lg border border-gray-200">
                    {resultados.map((c) => {
                        const principal = c.contactos.find((x) => x.principal) ?? c.contactos[0];
                        return (
                            <li key={c.id}>
                                <button
                                    type="button"
                                    onClick={() => {
                                        onChange(c);
                                        setTexto('');
                                    }}
                                    className="flex w-full items-center justify-between gap-3 px-3 py-2 text-left text-sm hover:bg-gray-50"
                                >
                                    <span>
                                        <span className="font-medium text-gray-800">{c.nombre}</span> <InsigniaCategoria categoria={c.categoria} />
                                        {principal && <span className="block text-xs text-gray-500">{principal.valor}</span>}
                                    </span>
                                    {c.cuenta && c.cuenta.estado !== 'sin_movimientos' && (
                                        <span className={`text-xs font-medium ${claseSaldo(c.cuenta)}`}>{textoSaldo(c.cuenta)}</span>
                                    )}
                                </button>
                            </li>
                        );
                    })}
                </ul>
            )}
            {buscado && !buscando && resultados.length === 0 && (
                <p className="mt-2 text-sm text-gray-600">
                    No se encontró «{texto.trim()}».{' '}
                    <button type="button" onClick={() => setAlta(true)} className="font-medium text-brand-600 underline">
                        Crear cliente nuevo
                    </button>
                </p>
            )}
            {error && <p className="mt-1 text-xs text-red-500">{error}</p>}

            <AltaRapida
                abierto={alta}
                sugerido={texto}
                onClose={() => setAlta(false)}
                onCreado={(c) => {
                    setAlta(false);
                    setTexto('');
                    onChange(c);
                }}
            />
        </div>
    );
}

/** Solo se marca el mayorista: el minorista es el caso normal. */
export function InsigniaCategoria({ categoria }: { categoria?: string }) {
    if (categoria !== 'mayorista') {
        return null;
    }
    return <span className="ml-1 rounded-full bg-indigo-50 px-2 py-0.5 align-middle text-[11px] font-semibold text-indigo-700">Mayorista</span>;
}

function AltaRapida({
    abierto,
    sugerido,
    onClose,
    onCreado,
}: {
    abierto: boolean;
    sugerido: string;
    onClose: () => void;
    onCreado: (c: ClienteElegido) => void;
}) {
    // Correcciones funcionales: la clasificación se elige al crear el cliente (sin predeterminada).
    const [datos, setDatos] = useState({ nombre: '', apellido: '', telefono: '', tipo_contacto: 'whatsapp', categoria: '' });
    const [errores, setErrores] = useState<Record<string, string>>({});
    const [general, setGeneral] = useState('');
    const [procesando, setProcesando] = useState(false);
    // Bloqueo inmediato (el estado tarda un render): dos toques seguidos no crean dos clientes.
    const enviando = useRef(false);

    useEffect(() => {
        if (abierto) {
            // Si lo buscado parece un nombre, se precarga; si son números, el teléfono.
            const s = sugerido.trim();
            const esTelefono = /^[\d\s+\-()]{6,}$/.test(s);
            const [nombre, ...resto] = esTelefono ? [''] : s.split(/\s+/);
            setDatos({
                nombre: nombre ?? '',
                apellido: resto.join(' '),
                telefono: esTelefono ? s : '',
                tipo_contacto: 'whatsapp',
                categoria: '',
            });
            setErrores({});
            setGeneral('');
        }
    }, [abierto, sugerido]);

    const guardar = async () => {
        if (enviando.current) {
            return;
        }
        enviando.current = true;
        setProcesando(true);
        setGeneral('');
        try {
            const { ok, cuerpo } = await enviarJson<ClienteElegido & { errors?: Record<string, string[]> }>(route('panel.clientes.rapido'), datos);
            if (!ok) {
                // Se muestra el motivo real: el error de cada campo junto al campo y,
                // si no es de un campo (sesión, permiso, servidor), arriba del botón.
                const e = cuerpo.errors ?? {};
                const deCampo = Object.fromEntries(Object.entries(e).map(([k, v]) => [k.replace(/\..*$/, ''), v[0]]));
                setErrores(deCampo);
                const conocidos = ['nombre', 'apellido', 'telefono', 'tipo_contacto', 'categoria'];
                const otros = Object.entries(deCampo).filter(([k]) => !conocidos.includes(k));
                setGeneral(Object.keys(deCampo).length === 0 ? mensajeError(cuerpo) : (otros[0]?.[1] ?? ''));
                return;
            }
            onCreado(cuerpo);
        } finally {
            enviando.current = false;
            setProcesando(false);
        }
    };

    return (
        <Modal abierto={abierto} titulo="Cliente nuevo" onClose={onClose}>
            <div className="space-y-4">
                <p className="text-sm text-gray-600">
                    Alta rápida. Los demás datos (correo, datos fiscales…) se completan después desde la ficha del cliente.
                </p>
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <Campo label="Nombre" error={errores.nombre}>
                        <input
                            value={datos.nombre}
                            onChange={(e) => setDatos({ ...datos, nombre: e.target.value })}
                            className={inputClase}
                            autoFocus
                        />
                    </Campo>
                    <Campo label="Apellido" error={errores.apellido}>
                        <input value={datos.apellido} onChange={(e) => setDatos({ ...datos, apellido: e.target.value })} className={inputClase} />
                    </Campo>
                </div>
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-[1fr_auto]">
                    <Campo label="Teléfono (opcional)" error={errores.telefono}>
                        <input
                            value={datos.telefono}
                            onChange={(e) => setDatos({ ...datos, telefono: e.target.value })}
                            inputMode="tel"
                            placeholder="11 2345-6789"
                            className={inputClase}
                        />
                    </Campo>
                    <Campo label="Tipo">
                        <select
                            value={datos.tipo_contacto}
                            onChange={(e) => setDatos({ ...datos, tipo_contacto: e.target.value })}
                            className={inputClase}
                        >
                            <option value="whatsapp">WhatsApp</option>
                            <option value="telefono">Teléfono</option>
                        </select>
                    </Campo>
                </div>
                <Campo label="Clasificación *" ayuda="Se aplica sola a sus órdenes. Después se cambia desde la ficha." error={errores.categoria}>
                    <div className="flex gap-2" role="radiogroup" aria-label="Categoría del cliente">
                        {[
                            ['minorista', 'Minorista'],
                            ['mayorista', 'Mayorista'],
                        ].map(([v, t]) => (
                            <button
                                key={v}
                                type="button"
                                role="radio"
                                aria-checked={datos.categoria === v}
                                onClick={() => setDatos({ ...datos, categoria: v })}
                                className={`h-9 rounded-lg border px-3 text-sm font-medium ${
                                    datos.categoria === v ? 'border-brand-500 bg-brand-50 text-brand-700' : 'border-gray-300 bg-white text-gray-700'
                                }`}
                            >
                                {t}
                            </button>
                        ))}
                    </div>
                </Campo>
                {general && (
                    <p role="alert" className="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700">
                        {general}
                    </p>
                )}
                <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="button" onClick={guardar} disabled={procesando} className={botonPrimario}>
                        {procesando ? 'Guardando…' : 'Crear y elegir'}
                    </button>
                </div>
            </div>
        </Modal>
    );
}
