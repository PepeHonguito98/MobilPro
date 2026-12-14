/**
 * Preferencias → botones flotantes. «Admin programador» (solo Programador) y el selector de roles
 * están ocultos por defecto; cada uno se activa por separado. Es solo de interfaz: no cambia
 * permisos ni funciones.
 */
import { router, usePage } from '@inertiajs/react';
import { route } from 'ziggy-js';
import { NEON } from '@/components/avatar/Avatar';

function Interruptor({ clave, titulo, detalle, encendido }: { clave: 'boton_programador' | 'selector_roles'; titulo: string; detalle: string; encendido: boolean }) {
    return (
        <div className="space-y-1">
            <button
                type="button"
                role="switch"
                aria-checked={encendido}
                onClick={() => router.put(route('panel.preferencias.vista-botones'), { [clave]: !encendido }, { preserveScroll: true })}
                className={`flex w-full items-center justify-between gap-4 rounded-xl p-4 text-left font-bold ${
                    encendido ? NEON : 'border border-gray-300 bg-white text-gray-700 hover:bg-gray-50'
                }`}
            >
                <span>{titulo}</span>
                <span>{encendido ? 'Ocultar' : 'Mostrar'}</span>
            </button>
            <p className="text-sm text-gray-600">{detalle}</p>
        </div>
    );
}

export default function BotonesFlotantes() {
    const { vista_rol: datos } = usePage().props;
    if (!datos) return null;
    return (
        <div className="space-y-4">
            {datos.propio === 'admin_programador' && (
                <Interruptor
                    clave="boton_programador"
                    titulo="Botón «Admin programador»"
                    encendido={datos.botones.programador}
                    detalle="Alterna entre tu vista completa y la vista estándar. Solo cambia lo que se muestra: tus permisos son siempre los mismos."
                />
            )}
            <Interruptor
                clave="selector_roles"
                titulo="Selector de roles"
                encendido={datos.botones.selector}
                detalle="Muestra el botón para ver el sistema como otro rol. Solo cambia lo que se muestra, no tus permisos."
            />
        </div>
    );
}
