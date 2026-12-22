/**
 * I3: mensaje con los equipos disponibles (stock mayor a 0) y su precio de venta, armado en el servidor, para copiar o
 * mandar por WhatsApp. Se puede retocar antes de enviarlo; no se guarda.
 */
import { ClipboardCopy, MessageCircle } from 'lucide-react';
import { useEffect, useState } from 'react';
import { route } from 'ziggy-js';
import { Modal, botonPrimario, botonSecundario, inputClase } from '@/components/clientes/ui';

export default function MensajeDisponibles({ abierto, onClose }: { abierto: boolean; onClose: () => void }) {
    const [texto, setTexto] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [copiado, setCopiado] = useState(false);

    useEffect(() => {
        if (!abierto) return;
        let vigente = true;
        setTexto('');
        setError(null);
        setCopiado(false);
        fetch(route('panel.equipos.mensaje'), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(async (r) => {
                if (!vigente) return;
                if (!r.ok) throw new Error();
                setTexto(((await r.json()) as { texto: string }).texto);
            })
            .catch(() => vigente && setError('No se pudo armar el mensaje.'));
        return () => {
            vigente = false;
        };
    }, [abierto]);

    const copiar = async () => {
        await navigator.clipboard.writeText(texto);
        setCopiado(true);
    };

    return (
        <Modal abierto={abierto} titulo="Mensaje de equipos disponibles" onClose={onClose}>
            <div className="space-y-3">
                <p className="text-sm text-gray-600">Los equipos con stock y su precio de venta. Podés retocarlo antes de mandarlo.</p>
                {error && <p className="text-sm text-red-600">{error}</p>}
                <textarea
                    aria-label="Mensaje"
                    value={texto}
                    onChange={(e) => {
                        setTexto(e.target.value);
                        setCopiado(false);
                    }}
                    rows={14}
                    className={`${inputClase} font-mono text-sm`}
                    placeholder={error ? '' : 'Armando el mensaje…'}
                />
                <div className="flex flex-wrap justify-end gap-2">
                    <button type="button" onClick={copiar} disabled={!texto} className={botonSecundario}>
                        <ClipboardCopy className="size-4" aria-hidden /> {copiado ? 'Copiado' : 'Copiar'}
                    </button>
                    <a
                        href={texto ? `https://wa.me/?text=${encodeURIComponent(texto)}` : undefined}
                        target="_blank"
                        rel="noopener noreferrer"
                        aria-disabled={!texto}
                        className={botonPrimario}
                    >
                        <MessageCircle className="size-4" aria-hidden /> Enviar por WhatsApp
                    </a>
                </div>
            </div>
        </Modal>
    );
}
