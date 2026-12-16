/** Recepción: panel de la orden recién recibida. */
import { Link, router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { route } from 'ziggy-js';
import { botonPrimario, botonSecundario } from '@/components/clientes/ui';
import ImagenWhatsApp from '@/components/ordenes/recepcion/ImagenWhatsApp';
import type { Negocio, OrdenParaCliente } from '@/components/ordenes/recepcion/ImagenWhatsApp';

export function PanelRecibida({
    orden,
    negocio,
    onSeguir,
}: {
    orden: OrdenParaCliente;
    negocio: Negocio;
    onSeguir: (como: 'cliente' | 'equipo' | 'comunes') => void;
}) {
    const [whatsapp, setWhatsapp] = useState(false);

    // Atajos: 1, 2, 3 = otra orden; W = WhatsApp; V = ver la orden.
    useEffect(() => {
        const tecla = (e: KeyboardEvent) => {
            if (whatsapp || e.ctrlKey || e.metaKey || e.altKey || (e.target as HTMLElement).closest('input, textarea, select')) {
                return;
            }
            const k = e.key.toLowerCase();
            if (k === '1') onSeguir('cliente');
            if (k === '2') onSeguir('equipo');
            if (k === '3') onSeguir('comunes');
            if (k === 'w') setWhatsapp(true);
            if (k === 'v') router.visit(route('panel.ordenes.show', orden.id));
        };
        window.addEventListener('keydown', tecla);
        return () => window.removeEventListener('keydown', tecla);
    }, [whatsapp, onSeguir, orden.id]);

    const opcion =
        'flex w-full items-center gap-3 rounded-xl border border-gray-200 bg-white px-4 py-3 text-left text-sm hover:border-brand-300 hover:bg-brand-50';
    const tecla = 'flex size-7 shrink-0 items-center justify-center rounded-md border border-gray-300 bg-gray-50 font-mono text-xs text-gray-600';

    return (
        <div className="mx-auto max-w-2xl space-y-4">
            <div className="rounded-2xl border border-green-200 bg-green-50 px-5 py-4">
                <p className="text-sm text-green-800">Orden creada</p>
                <p className="text-2xl font-bold text-green-900">{orden.numero}</p>
                <p className="mt-1 text-sm text-green-900">
                    {orden.cliente} · {orden.equipo}
                </p>
                {orden.precio && <p className="text-sm font-semibold text-green-900">{orden.precio}</p>}
            </div>

            <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                <button type="button" onClick={() => setWhatsapp(true)} className={`${botonPrimario} py-3`} autoFocus>
                    Enviar orden por WhatsApp
                </button>
                <Link href={route('panel.ordenes.show', orden.id)} className={`${botonSecundario} py-3`}>
                    Ver la orden
                </Link>
            </div>

            <div>
                <p className="mb-2 text-sm font-semibold text-gray-700">¿Recibís otro equipo?</p>
                <div className="space-y-2">
                    <button type="button" onClick={() => onSeguir('cliente')} className={opcion}>
                        <span className={tecla}>1</span>
                        <span>
                            <span className="block font-medium text-gray-800">Otra orden para el mismo cliente</span>
                            <span className="block text-xs text-gray-500">Solo se conserva el cliente.</span>
                        </span>
                    </button>
                    <button type="button" onClick={() => onSeguir('equipo')} className={opcion}>
                        <span className={tecla}>2</span>
                        <span>
                            <span className="block font-medium text-gray-800">Otra cambiando solo el equipo</span>
                            <span className="block text-xs text-gray-500">Se conservan cliente, falla, tipo de trabajo, precio y entrega.</span>
                        </span>
                    </button>
                    <button type="button" onClick={() => onSeguir('comunes')} className={opcion}>
                        <span className={tecla}>3</span>
                        <span>
                            <span className="block font-medium text-gray-800">Otra conservando los datos comunes</span>
                            <span className="block text-xs text-gray-500">Cliente, precio, entrega, medio de aviso y técnico.</span>
                        </span>
                    </button>
                </div>
                <p className="mt-2 text-xs text-gray-500">
                    Siempre se vuelven a cargar: equipo, IMEI, color, ¿enciende?, elementos recibidos, acceso y observaciones. Cada equipo lleva su
                    propia orden y su propio número.
                </p>
            </div>

            <div className="flex justify-end">
                <Link href={route('panel.ordenes.index')} className={botonSecundario}>
                    Finalizar
                </Link>
            </div>

            <ImagenWhatsApp abierto={whatsapp} onClose={() => setWhatsapp(false)} orden={orden} negocio={negocio} />
        </div>
    );
}
