/**
 * K1: «Avisarle cuando haya nuevo ingreso». Lista de avisos (ficha del cliente o «Clientes para avisar» del Inicio) y
 * formulario para anotar uno: cualquier ingreso, un artículo del inventario o un modelo de equipo.
 * El sistema no manda el WhatsApp solo: abre el chat con el mensaje armado y después se marca «Avisado».
 */
import { Link, router, useForm } from '@inertiajs/react';
import { BellPlus, Check, MessageCircle, X } from 'lucide-react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import { route } from 'ziggy-js';
import { botonPrimario, botonSecundario, inputClase } from '@/components/clientes/ui';
import BuscadorCliente from '@/components/operaciones/BuscadorCliente';
import BuscadorProducto from '@/components/operaciones/BuscadorProducto';
import SelectorDispositivo from '@/components/operaciones/SelectorDispositivo';
import { enlaceChat } from '@/components/ordenes/recepcion/ImagenWhatsApp';
import type { DispositivoOpcion } from '@/types/inventario';
import type { ClienteElegido } from '@/types/operaciones';
import { usePuede } from '@/lib/permisos';

export type AvisoIngreso = {
    id: number;
    cliente: { id: number; nombre: string } | null;
    tipo: 'general' | 'articulo' | 'equipo';
    espera: string;
    /** Inventario o equipos, buscando lo que espera (null para «cualquier ingreso»). */
    espera_enlace?: string | null;
    nota: string | null;
    estado: 'esperando' | 'llego' | 'avisado' | 'cancelado';
    estado_texto: string;
    llego: string | null;
    llego_el: string | null;
    anotado_el: string | null;
    abierto: boolean;
    mensaje: string | null;
    whatsapp?: string | null;
};

const CLASE_ESTADO: Record<AvisoIngreso['estado'], string> = {
    esperando: 'bg-gray-100 text-gray-700',
    llego: 'bg-emerald-100 text-emerald-800',
    avisado: 'bg-sky-50 text-sky-800',
    cancelado: 'bg-gray-50 text-gray-500',
};

export function ListaAvisos({
    avisos,
    conCliente = false,
    puedeCancelar = false,
}: {
    avisos: AvisoIngreso[];
    /** En el Inicio se muestra de qué cliente es cada uno. */
    conCliente?: boolean;
    puedeCancelar?: boolean;
}) {
    const puede = usePuede();
    const accion = (nombre: 'panel.avisos_ingreso.avisado' | 'panel.avisos_ingreso.cancelar', id: number) =>
        router.post(route(nombre, id), {}, { preserveScroll: true });

    if (avisos.length === 0) {
        return <p className="text-sm text-gray-500">{conCliente ? 'No hay clientes para avisar.' : 'Sin avisos anotados.'}</p>;
    }

    return (
        <ul className="divide-y divide-gray-100">
            {avisos.map((a) => (
                <li key={a.id} className="flex flex-wrap items-start justify-between gap-3 py-3 text-sm">
                    <div className="min-w-0">
                        {conCliente && a.cliente && (
                            <a href={route('panel.clientes.show', a.cliente.id)} className="font-semibold text-brand-700 hover:underline">
                                {a.cliente.nombre}
                            </a>
                        )}
                        <p className="text-gray-800">
                            Espera:{' '}
                            {a.espera_enlace && puede(a.tipo === 'equipo' ? 'equipos.ver' : 'inventario.ver') ? (
                                <Link href={a.espera_enlace} className="text-brand-700 hover:underline">
                                    {a.espera}
                                </Link>
                            ) : (
                                a.espera
                            )}
                            {a.nota && <span className="text-gray-500"> · {a.nota}</span>}
                        </p>
                        {a.llego && (
                            <p className="font-medium text-emerald-800">
                                Entró: {a.llego}
                                {a.llego_el && <span className="font-normal text-gray-500"> ({a.llego_el})</span>}
                            </p>
                        )}
                        {!conCliente && (
                            <span className={`mt-1 inline-block rounded-full px-2 py-0.5 text-xs font-medium ${CLASE_ESTADO[a.estado]}`}>{a.estado_texto}</span>
                        )}
                    </div>
                    {a.abierto && (
                        <div className="flex flex-wrap gap-2">
                            {a.estado === 'llego' && a.mensaje && (
                                <a
                                    href={enlaceChat(a.whatsapp ?? null, a.mensaje)}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className={`${botonPrimario} bg-emerald-600 hover:bg-emerald-700`}
                                >
                                    <MessageCircle className="size-4" aria-hidden /> Avisar por WhatsApp
                                </a>
                            )}
                            {a.estado === 'llego' && (
                                <button type="button" onClick={() => accion('panel.avisos_ingreso.avisado', a.id)} className={botonSecundario}>
                                    <Check className="size-4" aria-hidden /> Avisado
                                </button>
                            )}
                            {puedeCancelar && (
                                <button
                                    type="button"
                                    onClick={() => accion('panel.avisos_ingreso.cancelar', a.id)}
                                    className={botonSecundario}
                                    title="Ya no lo espera"
                                >
                                    <X className="size-4" aria-hidden /> Quitar
                                </button>
                            )}
                        </div>
                    )}
                </li>
            ))}
        </ul>
    );
}

/** Anotar un aviso. Sin `clienteId` (Inicio) se elige el cliente. */
export function AnotarAviso({ clienteId = null }: { clienteId?: number | null }) {
    const [abierto, setAbierto] = useState(false);
    const [cliente, setCliente] = useState<ClienteElegido | null>(null);
    const [articulo, setArticulo] = useState<string | null>(null);
    const [modelo, setModelo] = useState<DispositivoOpcion | null>(null);
    const form = useForm<{ cliente_id: number | null; tipo: 'general' | 'articulo' | 'equipo'; articulo_inventario_id: number | null; dispositivo_id: number | null; nota: string }>({
        cliente_id: clienteId,
        tipo: 'general',
        articulo_inventario_id: null,
        dispositivo_id: null,
        nota: '',
    });

    const cerrar = () => {
        form.reset();
        setCliente(null);
        setArticulo(null);
        setModelo(null);
        setAbierto(false);
    };
    const enviar = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('panel.avisos_ingreso.store'), { preserveScroll: true, onSuccess: cerrar });
    };

    if (!abierto) {
        return (
            <button type="button" onClick={() => setAbierto(true)} className="inline-flex items-center gap-1.5 text-sm font-medium text-brand-600 hover:underline">
                <BellPlus className="size-4" aria-hidden /> Avisarle cuando entre…
            </button>
        );
    }

    return (
        <form onSubmit={enviar} className="space-y-3 rounded-xl border border-gray-200 bg-gray-50 p-3">
            {clienteId === null && (
                <BuscadorCliente
                    valor={cliente}
                    onChange={(c) => {
                        setCliente(c);
                        form.setData('cliente_id', c?.id ?? null);
                    }}
                    error={form.errors.cliente_id}
                />
            )}
            <fieldset>
                <legend className="mb-1 text-sm font-medium text-gray-700">¿Qué espera?</legend>
                <div className="flex flex-wrap gap-3 text-sm">
                    {(
                        [
                            ['general', 'Cualquier ingreso'],
                            ['articulo', 'Un artículo'],
                            ['equipo', 'Un modelo de equipo'],
                        ] as const
                    ).map(([valor, texto]) => (
                        <label key={valor} className="inline-flex items-center gap-1.5">
                            <input type="radio" checked={form.data.tipo === valor} onChange={() => form.setData('tipo', valor)} />
                            {texto}
                        </label>
                    ))}
                </div>
            </fieldset>
            {form.data.tipo === 'articulo' &&
                (articulo ? (
                    <p className="text-sm text-gray-800">
                        {articulo}{' '}
                        <button
                            type="button"
                            className="ml-1 text-xs text-brand-700 hover:underline"
                            onClick={() => {
                                setArticulo(null);
                                form.setData('articulo_inventario_id', null);
                            }}
                        >
                            cambiar
                        </button>
                    </p>
                ) : (
                    <>
                        <BuscadorProducto
                            tipo="articulo"
                            permitirSinStock
                            placeholder="Buscar el artículo que espera (aunque no haya stock)…"
                            onElegir={(p) => {
                                setArticulo(p.nombre);
                                form.setData('articulo_inventario_id', p.id);
                            }}
                        />
                        {form.errors.articulo_inventario_id && <p className="text-xs text-red-600">{form.errors.articulo_inventario_id}</p>}
                    </>
                ))}
            {form.data.tipo === 'equipo' && (
                <SelectorDispositivo
                    valor={modelo}
                    onChange={(d) => {
                        setModelo(d);
                        form.setData('dispositivo_id', d?.id ?? null);
                    }}
                    error={form.errors.dispositivo_id}
                />
            )}
            <label className="block text-sm">
                <span className="mb-1 block font-medium text-gray-700">Nota (opcional)</span>
                <input value={form.data.nota} onChange={(e) => form.setData('nota', e.target.value)} maxLength={300} className={inputClase} placeholder="Color, capacidad, presupuesto…" />
            </label>
            <div className="flex justify-end gap-2">
                <button type="button" onClick={cerrar} className={botonSecundario}>
                    Cancelar
                </button>
                <button type="submit" disabled={form.processing} className={botonPrimario}>
                    Anotar
                </button>
            </div>
        </form>
    );
}
