/**
 * Sonido de las notificaciones del propio usuario: activar, volumen y prueba. Se usa en
 * Preferencias (todos) y en Configuración de roles. Se guarda al cambiar cada opción.
 */
import { router, usePage } from '@inertiajs/react';
import { Volume2 } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { botonSecundario } from '@/components/clientes/ui';
import { probarSonido, type Melodia, type PreferenciaSonido } from '@/lib/sonido';

const SONIDOS: [Melodia, string][] = [
    ['aviso', 'Notificación'],
    ['aprobado', 'Presupuesto aprobado'],
    ['rechazado', 'Presupuesto rechazado'],
];

export default function PreferenciasSonido() {
    const guardado = usePage().props.sonido;
    const [actual, setActual] = useState<PreferenciaSonido>(guardado);
    const [aviso, setAviso] = useState<string | null>(null);

    const guardar = (nuevo: PreferenciaSonido) => {
        setActual(nuevo);
        if (nuevo.activo === guardado.activo && nuevo.volumen === guardado.volumen) {
            return;
        }
        router.put(route('panel.preferencias.sonido'), nuevo, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => setAviso(null),
            onError: () => {
                setActual(guardado);
                setAviso('No se pudo guardar. Probá de nuevo.');
            },
        });
    };
    const confirmarVolumen = () => guardar(actual);

    const probar = async (melodia: Melodia) =>
        setAviso((await probarSonido(actual.volumen, melodia)) ? null : 'El navegador no permitió reproducir el sonido. Tocá la página y probá otra vez.');

    return (
        <div className="space-y-4 text-sm text-gray-700">
            <label className="flex min-h-11 cursor-pointer items-center gap-3">
                <input
                    type="checkbox"
                    checked={actual.activo}
                    onChange={(e) => guardar({ ...actual, activo: e.target.checked })}
                    className="accent-brand-500 size-5"
                />
                <span className="font-medium text-gray-800">Reproducir un sonido cuando llega una notificación</span>
            </label>

            <div className="flex flex-col gap-3 sm:flex-row sm:items-center">
                <label className="flex min-h-11 flex-1 items-center gap-3">
                    <span className="shrink-0">Volumen</span>
                    <input
                        type="range"
                        min={0}
                        max={100}
                        step={5}
                        value={actual.volumen}
                        disabled={!actual.activo}
                        onChange={(e) => setActual({ ...actual, volumen: Number(e.target.value) })}
                        onPointerUp={confirmarVolumen}
                        onKeyUp={confirmarVolumen}
                        onBlur={confirmarVolumen}
                        className="accent-brand-500 h-11 min-w-0 flex-1 disabled:opacity-50"
                    />
                    <span className="w-11 shrink-0 text-right tabular-nums">{actual.volumen} %</span>
                </label>
            </div>

            <div className="flex flex-wrap items-center gap-2">
                <span className="w-full sm:w-auto">Probar:</span>
                {SONIDOS.map(([melodia, texto]) => (
                    <button key={melodia} type="button" onClick={() => void probar(melodia)} className={`${botonSecundario} min-h-11`}>
                        <Volume2 className="size-4" aria-hidden />
                        {texto}
                    </button>
                ))}
            </div>

            {aviso && (
                <p role="alert" className="text-red-600">
                    {aviso}
                </p>
            )}
            <p className="text-xs text-gray-500">
                Es solo para tu usuario: las notificaciones te llegan igual. El navegador permite el sonido después de que tocás la página una vez; en
                el celular, MobilPro tiene que estar abierto en pantalla y el teléfono sin silenciar.
            </p>
        </div>
    );
}
