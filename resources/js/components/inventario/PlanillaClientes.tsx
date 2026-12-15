/**
 * Botón «Planillas»: listas de precios de Google para clientes (Sincronizador::resumen). Enciende o apaga la actualización
 * automática, las envía en el momento y muestra el estado de cada documento. Solo se ve con «inventario.editar».
 */
import { router } from '@inertiajs/react';
import { ExternalLink, RefreshCw, Sheet } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { route } from 'ziggy-js';
import { botonSecundario } from '@/components/clientes/ui';

export type EstadoPlanillas = {
    encendida: boolean;
    /** El proceso que las actualiza está en marcha. */
    activa: boolean;
    documentos: { clave: string; nombre: string; url: string | null; enviado: string | null; error: string | null }[];
};

const SEGUNDOS_ESTADO = 5;

export default function PlanillaClientes({ planilla }: { planilla: EstadoPlanillas }) {
    const [abierto, setAbierto] = useState(false);
    const [ocupado, setOcupado] = useState<'enviar' | 'automatica' | null>(null);
    const contenedor = useRef<HTMLDivElement>(null);

    useEffect(() => {
        if (!abierto) {
            return;
        }
        const clicAfuera = (e: MouseEvent) => {
            if (!contenedor.current?.contains(e.target as Node)) {
                setAbierto(false);
            }
        };
        const escape = (e: KeyboardEvent) => e.key === 'Escape' && setAbierto(false);
        document.addEventListener('mousedown', clicAfuera);
        document.addEventListener('keydown', escape);
        return () => {
            document.removeEventListener('mousedown', clicAfuera);
            document.removeEventListener('keydown', escape);
        };
    }, [abierto]);

    // Con el panel abierto, el último envío se ve al día.
    useEffect(() => {
        if (!abierto || ocupado) {
            return;
        }
        const reloj = setInterval(() => router.reload({ only: ['planilla'] }), SEGUNDOS_ESTADO * 1000);
        return () => clearInterval(reloj);
    }, [abierto, ocupado]);

    const opciones = { preserveScroll: true, preserveState: true, onFinish: () => setOcupado(null) };
    const enviar = () => {
        setOcupado('enviar');
        router.post(route('panel.inventario.planilla.enviar'), {}, opciones);
    };
    const alternar = () => {
        setOcupado('automatica');
        router.put(route('panel.inventario.planilla.automatica'), { encendida: !planilla.encendida }, opciones);
    };

    const conError = planilla.documentos.some((d) => d.error) || (planilla.encendida && !planilla.activa);
    const estado = conError ? 'con avisos' : planilla.encendida ? 'actualización automática encendida' : 'actualización automática apagada';

    return (
        <div ref={contenedor} className="relative">
            <button
                type="button"
                onClick={() => setAbierto(!abierto)}
                aria-haspopup="true"
                aria-expanded={abierto}
                aria-label={`Planillas para clientes: ${estado}`}
                title={`Planillas para clientes: ${estado}`}
                className={botonSecundario}
            >
                <Sheet className="size-4" aria-hidden="true" />
                <span className="hidden sm:inline">Planillas</span>
                <span aria-hidden="true" className={`size-2 rounded-full ${conError ? 'bg-amber-500' : planilla.encendida ? 'bg-green-500' : 'bg-gray-300'}`} />
            </button>

            {abierto && (
                <div className="fixed inset-x-4 z-30 mt-2 max-h-[75dvh] space-y-3 overflow-y-auto rounded-xl border border-gray-200 bg-white p-4 shadow-theme-lg sm:absolute sm:inset-x-auto sm:right-0 sm:w-80">
                    <button
                        type="button"
                        role="switch"
                        aria-checked={planilla.encendida}
                        onClick={alternar}
                        disabled={ocupado !== null}
                        className="flex w-full items-center justify-between gap-3 text-left disabled:opacity-60"
                    >
                        <span className="text-sm font-medium text-gray-800">
                            Actualización automática
                            <span className="block text-xs font-normal text-gray-500">
                                {ocupado === 'automatica'
                                    ? planilla.encendida
                                        ? 'Apagando…'
                                        : 'Encendiendo…'
                                    : !planilla.encendida
                                      ? 'Apagada'
                                      : planilla.activa
                                        ? 'Encendida: se actualiza sola cuando cambia el inventario'
                                        : 'Encendida, pero todavía no está en marcha'}
                            </span>
                        </span>
                        <span
                            aria-hidden="true"
                            className={`inline-flex h-6 w-11 shrink-0 items-center rounded-full p-0.5 transition-colors ${planilla.encendida ? 'bg-brand-500' : 'bg-gray-300'}`}
                        >
                            <span className={`size-5 rounded-full bg-white shadow transition-transform ${planilla.encendida ? 'translate-x-5' : ''}`} />
                        </span>
                    </button>

                    <button type="button" onClick={enviar} disabled={ocupado !== null} className={`${botonSecundario} w-full justify-center disabled:opacity-60`}>
                        <RefreshCw className={`size-4 ${ocupado === 'enviar' ? 'animate-spin' : ''}`} aria-hidden="true" />
                        {ocupado === 'enviar' ? 'Actualizando…' : 'Actualizar ahora'}
                    </button>

                    <ul className="space-y-2 border-t border-gray-100 pt-3">
                        {planilla.documentos.map((d) => (
                            <li key={d.clave} className="text-xs text-gray-500">
                                {d.url ? (
                                    <a href={d.url} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1.5 text-sm font-medium text-brand-600 hover:underline">
                                        {d.nombre}
                                        <ExternalLink className="size-3.5" aria-hidden="true" />
                                    </a>
                                ) : (
                                    <span className="text-sm font-medium text-gray-700">{d.nombre}</span>
                                )}
                                {d.url && <p>{d.enviado ? `Último envío: ${d.enviado}` : 'Todavía no se envió.'}</p>}
                                {d.error && <p className="break-words text-red-600">{d.error}</p>}
                            </li>
                        ))}
                    </ul>
                </div>
            )}
        </div>
    );
}
