/**
 * Botón flotante del programador (solo el superadministrador: la prop compartida «programador»
 * es null para cualquier otro usuario y el servidor rechaza sus acciones igual).
 *
 * Es distinto de Ajustes: reúne herramientas especiales. Para agregar una herramienta nueva, sumar
 * un elemento a HERRAMIENTAS (id, título, descripción, ícono y su componente); el botón y el panel
 * no cambian.
 */
import { router, usePage } from '@inertiajs/react';
import { Eye, Settings2, X } from 'lucide-react';
import type { ComponentType } from 'react';
import { useEffect, useRef, useState } from 'react';
import { route } from 'ziggy-js';

type Programador = NonNullable<ReturnType<typeof usePage>['props']['programador']>;

type Herramienta = {
    id: string;
    titulo: string;
    descripcion: string;
    icono: ComponentType<{ className?: string }>;
    Contenido: ComponentType<{ programador: Programador; cerrar: () => void }>;
};

const HERRAMIENTAS: Herramienta[] = [
    {
        id: 'vista-previa-roles',
        titulo: 'Vista previa de roles',
        descripcion: 'Mirá el sistema como lo ve otro rol. Tus permisos reales no cambian.',
        icono: Eye,
        Contenido: VistaPreviaRoles,
    },
];

/** Cambia o termina la vista previa (solo escribe en la sesión). */
export function cambiarVistaPrevia(rol: string | null) {
    router.put(route('panel.vista-previa-rol'), { rol }, { preserveScroll: true });
}

export default function PanelProgramador() {
    const { programador } = usePage().props;
    const [abierto, setAbierto] = useState(false);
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

    if (!programador) {
        return null;
    }

    return (
        // Abajo a la derecha, por encima de las barras de acciones fijas (no tapa «Guardar» ni «Revisar y crear»).
        <div ref={caja} className="fixed right-4 bottom-24 z-40 print:hidden">
            {abierto && (
                <div
                    role="dialog"
                    aria-label="Herramientas del programador"
                    className="absolute right-0 bottom-14 w-[min(22rem,calc(100vw-2rem))] rounded-2xl border border-gray-200 bg-white p-4 shadow-theme-lg"
                >
                    <div className="mb-3 flex items-start justify-between gap-2">
                        <div>
                            <p className="text-sm font-semibold text-gray-800">Herramientas del programador</p>
                            <p className="text-xs text-gray-500">Solo las ve tu usuario. No son los Ajustes del sistema.</p>
                        </div>
                        <button type="button" onClick={() => setAbierto(false)} aria-label="Cerrar" className="rounded-lg p-1 text-gray-500 hover:bg-gray-100">
                            <X className="size-4" />
                        </button>
                    </div>
                    <div className="space-y-3">
                        {HERRAMIENTAS.map(({ id, titulo, descripcion, icono: Icono, Contenido }) => (
                            <section key={id} aria-labelledby={`herr-${id}`} className="rounded-xl border border-gray-100 bg-gray-50 p-3">
                                <h3 id={`herr-${id}`} className="flex items-center gap-1.5 text-sm font-medium text-gray-800">
                                    <Icono className="size-4 text-brand-500" />
                                    {titulo}
                                </h3>
                                <p className="mt-0.5 mb-2 text-xs text-gray-500">{descripcion}</p>
                                <Contenido programador={programador} cerrar={() => setAbierto(false)} />
                            </section>
                        ))}
                    </div>
                </div>
            )}
            <button
                type="button"
                onClick={() => setAbierto(!abierto)}
                aria-expanded={abierto}
                aria-label="Herramientas del programador"
                title="Herramientas del programador"
                className={`relative inline-flex size-12 items-center justify-center rounded-full border shadow-theme-md transition-opacity ${
                    abierto ? 'border-brand-500 bg-brand-500 text-white' : 'border-gray-200 bg-white text-gray-600 opacity-80 hover:opacity-100'
                }`}
            >
                <Settings2 className="size-5" />
                {programador.vista_previa && <span className="absolute -top-0.5 -right-0.5 size-3 rounded-full border-2 border-white bg-amber-500" aria-hidden />}
            </button>
        </div>
    );
}

function VistaPreviaRoles({ programador, cerrar }: { programador: Programador; cerrar: () => void }) {
    const actual = programador.vista_previa?.clave ?? '';
    return (
        <div className="space-y-2">
            <div className="flex flex-wrap gap-1.5" role="radiogroup" aria-label="Rol a previsualizar">
                {programador.roles.map((r) => (
                    <button
                        key={r.valor}
                        type="button"
                        role="radio"
                        aria-checked={actual === r.valor}
                        title={r.descripcion}
                        onClick={() => {
                            cerrar();
                            cambiarVistaPrevia(r.valor);
                        }}
                        className={`rounded-full border px-3 py-1.5 text-xs font-medium ${
                            actual === r.valor ? 'border-amber-500 bg-amber-500 text-white' : 'border-gray-300 bg-white text-gray-700 hover:border-brand-300 hover:bg-brand-50'
                        }`}
                    >
                        {r.texto}
                    </button>
                ))}
            </div>
            {programador.vista_previa && (
                <button
                    type="button"
                    onClick={() => {
                        cerrar();
                        cambiarVistaPrevia(null);
                    }}
                    className="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-100"
                >
                    Salir de la vista previa
                </button>
            )}
        </div>
    );
}

/** Aviso fijo arriba mientras la vista previa está activa (con salida visible). */
export function AvisoVistaPrevia() {
    const { programador } = usePage().props;
    if (!programador?.vista_previa) {
        return null;
    }
    return (
        <div role="status" className="flex flex-wrap items-center justify-center gap-x-3 gap-y-1 bg-amber-500 px-4 py-1.5 text-center text-sm text-white">
            <span>
                <Eye className="mr-1 inline size-4 align-[-3px]" />
                Vista previa como <strong>{programador.vista_previa.nombre}</strong>: ves y podés hacer solo lo de ese rol. Tus permisos reales no cambiaron.
            </span>
            <button type="button" onClick={() => cambiarVistaPrevia(null)} className="rounded-md bg-white/20 px-2 py-0.5 font-medium underline-offset-2 hover:bg-white/30">
                Salir de la vista previa
            </button>
        </div>
    );
}
