/**
 * Ajustes → Novedades: las novedades que escribe Claude con cada cambio (app/Support/Novedades/Catalogo.php).
 * Activada, se muestra una vez a cada persona que usa ese sector. Para que vuelva a aparecer: desactivar y activar.
 * Solo con «ajustes.sistema» (Laravel vuelve a controlarlo).
 */
import { router } from '@inertiajs/react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { botonSecundario } from '@/components/clientes/ui';
import ModalNovedades from '@/components/novedades/ModalNovedades';
import Seccion from '@/components/ui/Seccion';
import type { NovedadAjuste } from '@/types/novedades';

export default function NovedadesAjustes({ novedades }: { novedades: NovedadAjuste[] }) {
    const [vista, setVista] = useState<NovedadAjuste | null>(null);
    const activas = novedades.filter((n) => n.activa).length;

    return (
        <Seccion titulo="Novedades" abierta={false} resumen={`${activas} activas de ${novedades.length}`}>
            <p className="mb-3 text-sm text-gray-600">
                Capturas de lo que cambió en el sistema. Activada, se muestra una vez a cada persona que usa ese sector (las del menú, en Inicio). Para
                mostrarla de nuevo, desactivala y volvé a activarla.
            </p>
            {novedades.length === 0 ? (
                <p className="text-sm text-gray-500">Todavía no hay novedades.</p>
            ) : (
                <ul className="divide-y divide-gray-100 rounded-xl border border-gray-200">
                    {novedades.map((n) => (
                        <li key={n.clave} className="flex flex-wrap items-center gap-3 px-4 py-3">
                            <div className="min-w-0 flex-1">
                                <p className="font-medium text-gray-800">{n.titulo}</p>
                                <p className="text-xs text-gray-500">
                                    {n.fecha.split('-').reverse().join('/')} · {n.sector_texto} · {n.pasos.length} capturas
                                    {n.activa && ` · la vieron ${n.vieron}`}
                                </p>
                            </div>
                            <button type="button" onClick={() => setVista(n)} className={botonSecundario}>
                                Vista previa
                            </button>
                            <label className="flex items-center gap-2 text-sm text-gray-700">
                                <input
                                    type="checkbox"
                                    role="switch"
                                    checked={n.activa}
                                    onChange={(e) => router.put(route('panel.ajustes.novedades', n.clave), { activa: e.target.checked }, { preserveScroll: true })}
                                    className="size-4 accent-brand-500"
                                />
                                Activa
                            </label>
                        </li>
                    ))}
                </ul>
            )}
            <ModalNovedades novedades={vista ? [vista] : []} abierto={vista !== null} onCerrar={() => setVista(null)} />
        </Seccion>
    );
}
