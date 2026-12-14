/**
 * Selector de vista de trabajo (botón flotante, para todos los usuarios con rol).
 *
 * Adapta la interfaz a lo que usa cada rol (menú, tarjetas, botones, importes). Es solo visual:
 * los permisos no cambian. El servidor manda solo los roles que la persona puede elegir (el suyo
 * y los inferiores) y rechaza los demás. La vista se guarda en la sesión: se mantiene al navegar
 * y al recargar.
 *
 * Para el Programador suma el botón «Admin programador»: encendido es su vista completa; apagado,
 * la vista estándar (la de mayor nivel entre las inferiores). Es solo de interfaz: sus permisos
 * son siempre todos y el servidor no consulta este botón para autorizar nada.
 */
import { router, usePage } from '@inertiajs/react';
import { Check, Eye } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { route } from 'ziggy-js';
import { NEON } from '@/components/avatar/Avatar';

export default function SelectorVista() {
    const { vista_rol: datos } = usePage().props;
    const [abierto, setAbierto] = useState(false);
    const [cambiando, setCambiando] = useState(false);
    const caja = useRef<HTMLDivElement>(null);

    useEffect(() => {
        if (!abierto) return;
        const tecla = (e: KeyboardEvent) => e.key === 'Escape' && setAbierto(false);
        const clic = (e: MouseEvent) => !caja.current?.contains(e.target as Node) && setAbierto(false);
        document.addEventListener('keydown', tecla);
        document.addEventListener('mousedown', clic);
        return () => {
            document.removeEventListener('keydown', tecla);
            document.removeEventListener('mousedown', clic);
        };
    }, [abierto]);

    if (!datos) {
        return null;
    }

    const { propio, activa: actual, roles, botones } = datos;
    if (!botones.programador && !botones.selector) {
        return null;
    }
    const otra = actual !== propio;
    const nombre = roles.find((r) => r.valor === actual)?.texto ?? actual;

    const esProgramador = propio === 'admin_programador';
    const modoProgramador = actual === propio;
    const alternarModo = () => {
        const destino = modoProgramador ? datos.estandar : propio;
        if (destino) elegir(destino);
    };

    const elegir = (rol: string) => {
        setAbierto(false);
        if (rol === actual) return;
        router.put(
            route('panel.vista-previa-rol'),
            { rol },
            { preserveScroll: true, onStart: () => setCambiando(true), onFinish: () => setCambiando(false) },
        );
    };

    return (
        // Abajo a la derecha, por encima de las barras de acciones fijas (no tapa «Guardar» ni «Revisar y crear»).
        <div ref={caja} className="fixed right-4 bottom-24 z-40 flex items-center gap-2 print:hidden">
            {abierto && botones.selector && (
                <div
                    id="selector-vista"
                    className="absolute right-0 bottom-14 max-h-[60vh] w-[min(17rem,calc(100vw-2rem))] overflow-y-auto rounded-2xl border border-gray-200 bg-white p-2 shadow-theme-lg"
                >
                    <p className="px-2 pt-1 text-sm font-semibold text-gray-800">Ver el sistema como</p>
                    <p className="px-2 pb-2 text-xs text-gray-500">Solo cambia lo que se muestra. Tus permisos siguen siendo los de siempre.</p>
                    <ul className="space-y-0.5">
                        {roles.map((r) => {
                            const activa = r.valor === actual;
                            return (
                                <li key={r.valor}>
                                    <button
                                        type="button"
                                        aria-pressed={activa}
                                        title={r.descripcion}
                                        onClick={() => elegir(r.valor)}
                                        className={`flex min-h-11 w-full items-center justify-between gap-2 rounded-lg px-3 py-2 text-left text-sm font-medium ${
                                            activa ? 'bg-brand-50 text-brand-500' : 'text-gray-700 hover:bg-gray-100'
                                        }`}
                                    >
                                        <span>
                                            {r.texto}
                                            {r.valor === propio && <span className="block text-xs font-normal text-gray-500">Tu rol: vista completa</span>}
                                        </span>
                                        {activa && <Check className="size-4 shrink-0" aria-hidden />}
                                    </button>
                                </li>
                            );
                        })}
                    </ul>
                </div>
            )}
            {esProgramador && botones.programador && datos.estandar && (
                <button
                    type="button"
                    role="switch"
                    aria-checked={modoProgramador}
                    onClick={alternarModo}
                    disabled={cambiando}
                    title={
                        modoProgramador
                            ? 'Modo Admin programador encendido: vista completa. Tocá para ver el sistema como un rol estándar (tus permisos no cambian).'
                            : 'Modo Admin programador apagado: solo cambia lo que se muestra. Tocá para volver a la vista completa (tus permisos no cambian).'
                    }
                    className={`inline-flex h-11 items-center justify-center rounded-full px-4 text-sm font-bold transition-opacity disabled:opacity-50 ${
                        modoProgramador ? NEON : 'bg-gray-200 text-gray-600 hover:bg-gray-300'
                    }`}
                >
                    Admin programador
                </button>
            )}
            {botones.selector && (
            <button
                type="button"
                onClick={() => setAbierto(!abierto)}
                disabled={cambiando}
                aria-expanded={abierto}
                aria-controls="selector-vista"
                aria-label={`Vista de ${nombre}. Cambiar vista`}
                title="Cambiar vista de rol"
                className={`inline-flex h-11 items-center justify-center gap-2 rounded-full border px-4 text-sm font-medium shadow-theme-md transition-opacity disabled:opacity-50 ${
                    otra ? 'border-amber-600 bg-amber-600 text-white' : 'border-gray-200 bg-white text-gray-600 opacity-90 hover:opacity-100'
                }`}
            >
                <Eye className="size-5 shrink-0" aria-hidden />
                {(!esProgramador || otra) && <span>{nombre}</span>}
            </button>
            )}
        </div>
    );
}
