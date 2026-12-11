/**
 * Piezas visuales del módulo Clientes (mismo estilo que Equipos y Módulos):
 * campo con etiqueta y error, modal y aviso de éxito.
 */
import { Dialog, DialogBackdrop, DialogPanel, DialogTitle } from '@headlessui/react';
import { usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { useState } from 'react';

export const inputClase =
    'h-10 w-full rounded-lg border border-gray-300 bg-white px-3 text-sm text-gray-700 shadow-theme-xs focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 focus:outline-none';

/** El mismo campo sin ancho completo, para los filtros de los listados. */
export const inputFiltro =
    'h-10 rounded-lg border border-gray-300 bg-white px-3 text-sm text-gray-700 shadow-theme-xs focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 focus:outline-none';

export const botonPrimario =
    'inline-flex items-center justify-center gap-1.5 rounded-lg bg-brand-500 px-4 py-2 text-sm font-medium text-white shadow-theme-xs hover:bg-brand-600 disabled:opacity-50';

export const botonSecundario =
    'inline-flex items-center justify-center gap-1.5 rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-700 shadow-theme-xs hover:bg-gray-50 disabled:opacity-50';

export const botonPeligro =
    'inline-flex items-center justify-center gap-1.5 rounded-lg bg-red-600 px-4 py-2 text-sm font-medium text-white shadow-theme-xs hover:bg-red-700 disabled:opacity-50';

export function Campo({
    label,
    ayuda,
    error,
    children,
    className = '',
}: {
    label: string;
    ayuda?: string;
    error?: string;
    children: ReactNode;
    className?: string;
}) {
    return (
        <label className={`block ${className}`}>
            <span className="mb-1.5 block text-sm font-medium text-gray-700">{label}</span>
            {children}
            {ayuda && !error && <span className="mt-1 block text-xs text-gray-500">{ayuda}</span>}
            {error && <span className="mt-1 block text-xs text-red-500">{error}</span>}
        </label>
    );
}

export function Modal({ abierto, titulo, onClose, children }: { abierto: boolean; titulo: string; onClose: () => void; children: ReactNode }) {
    return (
        <Dialog open={abierto} onClose={onClose} className="relative z-[60]">
            <DialogBackdrop className="fixed inset-0 bg-gray-900/50" />
            <div className="fixed inset-0 w-screen overflow-y-auto">
                <div className="flex min-h-full items-start justify-center p-2 sm:items-center sm:p-6">
                    <DialogPanel className="flex max-h-[calc(100dvh-1rem)] w-full max-w-lg flex-col overflow-hidden rounded-2xl bg-white shadow-theme-lg sm:max-h-[calc(100dvh-3rem)]">
                        <div className="flex items-start justify-between gap-3 border-b border-gray-200 px-4 py-4 sm:px-6">
                            <DialogTitle className="text-base font-semibold text-gray-800 sm:text-lg">{titulo}</DialogTitle>
                            <button
                                type="button"
                                onClick={onClose}
                                aria-label="Cerrar"
                                className="flex size-9 shrink-0 items-center justify-center rounded-full bg-gray-100 text-gray-500 hover:bg-gray-200 hover:text-gray-700"
                            >
                                ✕
                            </button>
                        </div>
                        <div className="overflow-y-auto px-4 py-4 sm:px-6">{children}</div>
                    </DialogPanel>
                </div>
            </div>
        </Dialog>
    );
}

/** Aviso verde con el mensaje de éxito que manda Laravel (flash "success"). */
export function AvisoExito() {
    const { props } = usePage();
    const exito = (props.flash as { success?: string | null } | undefined)?.success ?? null;
    const [cerrado, setCerrado] = useState<string | null>(null);
    if (!exito || exito === cerrado) {
        return null;
    }

    return (
        <div
            role="status"
            className="mb-4 flex items-start justify-between gap-3 rounded-xl border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800"
        >
            <p>
                <span className="mr-1.5 font-semibold">✓</span>
                {exito}
            </p>
            <button type="button" onClick={() => setCerrado(exito)} className="text-green-700 hover:text-green-900" aria-label="Cerrar aviso">
                ✕
            </button>
        </div>
    );
}

/** Confirmación antes de una operación importante (dar de baja, eliminar contacto…). */
export function ModalConfirmar({
    abierto,
    titulo,
    children,
    textoBoton,
    peligro = false,
    procesando = false,
    onConfirmar,
    onClose,
}: {
    abierto: boolean;
    titulo: string;
    children: ReactNode;
    textoBoton: string;
    peligro?: boolean;
    procesando?: boolean;
    onConfirmar: () => void;
    onClose: () => void;
}) {
    return (
        <Modal abierto={abierto} titulo={titulo} onClose={onClose}>
            <div className="space-y-4 text-sm text-gray-700">
                {children}
                <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="button" onClick={onConfirmar} disabled={procesando} className={peligro ? botonPeligro : botonPrimario}>
                        {procesando ? 'Procesando…' : textoBoton}
                    </button>
                </div>
            </div>
        </Modal>
    );
}

/** Etiqueta y valor de una ficha (va dentro de un <dl>). */
export function Dato({ etiqueta, children }: { etiqueta: string; children: ReactNode }) {
    return (
        <div className="min-w-0">
            <dt className="text-xs text-gray-500">{etiqueta}</dt>
            <dd className="text-sm font-medium break-words text-gray-800">{children}</dd>
        </div>
    );
}
