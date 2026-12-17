/**
 * Eliminar un artículo: antes de confirmar, el servidor dice si se borra (nunca se usó) o queda de baja (tiene historial).
 * Las reglas están en App\Support\Inventario\EliminarArticulo.
 */
import { router } from '@inertiajs/react';
import { Trash2 } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { Modal, botonPeligro, botonSecundario } from '@/components/clientes/ui';
import { usePuede } from '@/lib/permisos';

type Plan = {
    nombre: string;
    se_borra: boolean;
    stock: number;
    usos: string[];
    impedimento: string | null;
};

export default function BotonEliminarArticulo({
    id,
    nombre,
    volver,
    className = '',
}: {
    id: number;
    nombre: string;
    volver: string;
    className?: string;
}) {
    const puede = usePuede()('inventario.eliminar');
    const [abierto, setAbierto] = useState(false);
    const [plan, setPlan] = useState<Plan | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [enviando, setEnviando] = useState(false);
    if (!puede) return null;

    const abrir = async () => {
        setPlan(null);
        setError(null);
        setAbierto(true);
        try {
            const r = await fetch(route('panel.inventario.eliminar', id), {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });
            if (!r.ok) throw new Error();
            setPlan((await r.json()) as Plan);
        } catch {
            setError('No se pudo consultar el artículo. Probá de nuevo.');
        }
    };
    const eliminar = () =>
        router.delete(route('panel.inventario.destroy', id), {
            data: { volver },
            preserveScroll: true,
            onStart: () => setEnviando(true),
            onSuccess: () => setAbierto(false),
            onError: (e) =>
                setError(Object.values(e)[0] ?? 'No se pudo eliminar.'),
            onFinish: () => setEnviando(false),
        });

    return (
        <>
            <button
                type="button"
                onClick={() => void abrir()}
                aria-label={`Eliminar ${nombre}`}
                className={
                    className ||
                    'inline-flex items-center gap-1 rounded-lg border border-red-200 px-3 py-1 text-xs font-medium text-red-700 hover:bg-red-50'
                }
            >
                <Trash2 className="size-3.5" aria-hidden /> Eliminar
            </button>
            {abierto && (
                <Modal
                    abierto
                    titulo="Eliminar artículo"
                    onClose={() => setAbierto(false)}
                >
                    <div className="space-y-4 text-left text-sm whitespace-normal text-gray-700">
                        <p className="font-semibold text-gray-900">
                            {plan?.nombre ?? nombre}{' '}
                            <span className="font-normal text-gray-500">
                                (n.º {id})
                            </span>
                        </p>
                        {!plan && !error && (
                            <p className="text-gray-500">
                                Revisando si se usó…
                            </p>
                        )}
                        {plan?.impedimento && (
                            <p className="rounded-lg bg-amber-50 px-3 py-2 text-amber-900">
                                {plan.impedimento}
                            </p>
                        )}
                        {plan && !plan.impedimento && plan.se_borra && (
                            <p>
                                Nunca se usó: se borra por completo. No se puede
                                deshacer.
                            </p>
                        )}
                        {plan && !plan.impedimento && !plan.se_borra && (
                            <div className="space-y-2">
                                <p>
                                    Deja de aparecer en el inventario, pero se
                                    conserva su historial porque tiene:{' '}
                                    {plan.usos.join(', ')}. Lo vas a encontrar
                                    en el filtro «Inactivos».
                                </p>
                                {plan.stock !== 0 && (
                                    <p className="font-semibold text-red-700">
                                        Su stock ({plan.stock}{' '}
                                        {plan.stock === 1
                                            ? 'unidad'
                                            : 'unidades'}
                                        ) sale del inventario.
                                    </p>
                                )}
                            </div>
                        )}
                        {error && (
                            <p role="alert" className="text-red-600">
                                {error}
                            </p>
                        )}
                        <div className="flex justify-end gap-2">
                            <button
                                type="button"
                                onClick={() => setAbierto(false)}
                                className={botonSecundario}
                            >
                                Cancelar
                            </button>
                            {plan && !plan.impedimento && (
                                <button
                                    type="button"
                                    disabled={enviando}
                                    onClick={eliminar}
                                    className={botonPeligro}
                                >
                                    {plan.se_borra ? 'Borrar' : 'Dar de baja'}
                                </button>
                            )}
                        </div>
                    </div>
                </Modal>
            )}
        </>
    );
}
