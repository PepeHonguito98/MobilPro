/**
 * Estrellas del taller: quien pacta las órdenes (Programador, socio y vendedor) marca las que quiere priorizar, con una
 * fecha interna opcional. Las reglas (límite por persona, órdenes en el taller) las controla el servidor:
 * App\Support\Ordenes\Estrellas.
 */
import { router, usePage } from '@inertiajs/react';
import { Star } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { botonPrimario, botonSecundario, inputClase, Modal } from '@/components/clientes/ui';
import { usePuede } from '@/lib/permisos';

export type EstrellaOrden = { user_id: number; nombre: string; fecha: string | null; fecha_iso: string | null };

/** Quiénes marcaron la orden y para cuándo. */
export function ListaEstrellas({ estrellas }: { estrellas: EstrellaOrden[] }) {
    if (estrellas.length === 0) return null;
    return (
        <p className="flex flex-wrap items-center gap-1 text-xs font-medium text-amber-900">
            <Star className="size-3.5 fill-amber-400 text-amber-500" aria-hidden />
            <span className="sr-only">Estrellas:</span>
            {estrellas.map((e, i) => (
                <span key={e.user_id}>
                    {e.nombre}
                    {e.fecha && <strong> · para el {e.fecha}</strong>}
                    {i < estrellas.length - 1 && ','}
                </span>
            ))}
        </p>
    );
}

/** Botón para poner, cambiar la fecha o quitar la estrella propia. Solo con «ordenes.pactar». */
export function BotonEstrella({ ordenId, numero, estrellas, compacto = false }: { ordenId: number; numero: string; estrellas: EstrellaOrden[]; compacto?: boolean }) {
    const puede = usePuede();
    const { auth } = usePage().props as { auth?: { user?: { id: number } | null } };
    const yo = auth?.user?.id;
    const mia = estrellas.find((e) => e.user_id === yo);
    const [abierto, setAbierto] = useState(false);
    const [fecha, setFecha] = useState(mia?.fecha_iso ?? '');
    const [error, setError] = useState<string | null>(null);
    const [enviando, setEnviando] = useState(false);
    if (!puede('ordenes.pactar')) return null;

    const opciones = {
        preserveScroll: true,
        onStart: () => setEnviando(true),
        onFinish: () => setEnviando(false),
        onSuccess: () => setAbierto(false),
        onError: (e: Record<string, string>) => setError(e.estrella ?? e.fecha ?? 'No se pudo guardar.'),
    };
    const hoy = new Date().toLocaleDateString('en-CA', { timeZone: 'America/Argentina/Buenos_Aires' });

    return (
        <>
            <button
                type="button"
                onClick={() => {
                    setFecha(mia?.fecha_iso ?? '');
                    setError(null);
                    setAbierto(true);
                }}
                aria-label={mia ? `Tu estrella en ${numero}: cambiar o quitar` : `Marcar ${numero} con tu estrella`}
                title={mia ? 'Tu estrella' : 'Marcar con estrella'}
                className={`inline-flex items-center justify-center gap-1 rounded-full ${compacto ? 'size-8' : 'h-9 px-3 text-sm font-medium ring-1 ring-amber-300'} ${mia ? 'text-amber-500' : 'text-gray-400 hover:text-amber-500'}`}
            >
                <Star className={`size-5 ${mia ? 'fill-amber-400' : ''}`} aria-hidden />
                {!compacto && (mia ? 'Tu estrella' : 'Marcar con estrella')}
            </button>
            <Modal abierto={abierto} titulo={mia ? `Tu estrella en ${numero}` : `Estrella en ${numero}`} onClose={() => setAbierto(false)}>
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        setError(null);
                        router.post(route('panel.ordenes.estrella', ordenId), { fecha: fecha || null }, opciones);
                    }}
                    className="space-y-4"
                >
                    <p className="text-sm text-gray-600">
                        La orden va primero en el taller. La fecha es interna: no cambia la que se le dijo al cliente.
                    </p>
                    <label className="block text-sm font-medium text-gray-700">
                        ¿Para cuándo la necesitás? <span className="font-normal text-gray-500">(opcional)</span>
                        <input type="date" value={fecha} min={hoy} onChange={(e) => setFecha(e.target.value)} className={`${inputClase} mt-1`} />
                    </label>
                    {error && (
                        <p role="alert" className="text-sm text-red-600">
                            {error}
                        </p>
                    )}
                    <div className="flex flex-wrap justify-end gap-2">
                        {mia && (
                            <button
                                type="button"
                                disabled={enviando}
                                onClick={() => router.delete(route('panel.ordenes.estrella.quitar', ordenId), opciones)}
                                className={botonSecundario}
                            >
                                Quitar mi estrella
                            </button>
                        )}
                        <button type="submit" disabled={enviando} className={botonPrimario}>
                            {mia ? 'Guardar' : 'Poner estrella'}
                        </button>
                    </div>
                </form>
            </Modal>
        </>
    );
}
