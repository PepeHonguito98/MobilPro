/** Aviso verde de «Cambios guardados» arriba de un listado, con botón para cerrarlo. */
import { useState } from 'react';

export default function AvisoGuardado({ mensaje }: { mensaje?: string | null }) {
    // Se recuerda cuál se cerró: un aviso nuevo vuelve a mostrarse.
    const [cerrado, setCerrado] = useState<string | null>(null);
    if (!mensaje || mensaje === cerrado) {
        return null;
    }
    return (
        <div
            role="status"
            className="mb-4 flex items-start justify-between gap-3 rounded-xl border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800"
        >
            <p>
                <span className="mr-1.5 font-semibold">✓ Cambios guardados.</span>
                {mensaje}
            </p>
            <button type="button" onClick={() => setCerrado(mensaje)} className="text-green-700 hover:text-green-900" aria-label="Cerrar aviso">
                ✕
            </button>
        </div>
    );
}
