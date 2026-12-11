/** MODO AVATAR (/panel/avatar): papelera e historial de intervenciones de este entorno. */
import { Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { AvisoExito, Campo, Modal, botonPrimario, botonSecundario, inputClase } from '@/components/clientes/ui';
import { FilaIntervencion, PanelNeon } from '@/components/avatar/Avatar';
import AdminLayout from '@/layouts/AdminLayout';
import type { Intervencion, Modulo } from '@/types/avatar';

type Eliminada = { modulo: Modulo; id: number; numero: string; cliente: string | null; eliminada: string };
type Props = {
    papelera: Eliminada[];
    intervenciones: { data: Intervencion[]; prev_page_url: string | null; next_page_url: string | null };
};

export default function Index({ papelera, intervenciones }: Props) {
    const [recuperando, setRecuperando] = useState<Eliminada | null>(null);
    return (
        <AdminLayout title="MODO AVATAR">
            <AvisoExito />
            <div className="space-y-4">
                <PanelNeon titulo="Papelera">
                    {papelera.length === 0 && <p className="text-sm text-gray-500">No hay nada en la papelera.</p>}
                    <ul className="divide-y divide-gray-100">
                        {papelera.map((p) => (
                            <li key={`${p.modulo}-${p.id}`} className="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
                                <span>
                                    <Link href={route('panel.avatar.show', [p.modulo, p.id])} className="font-mono font-semibold text-brand-700 hover:underline">
                                        {p.numero}
                                    </Link>{' '}
                                    · {p.modulo === 'orden' ? 'Orden' : 'Venta'} · {p.cliente ?? 'Sin cliente'} · eliminada el {p.eliminada}
                                </span>
                                <button type="button" className={botonSecundario} onClick={() => setRecuperando(p)}>
                                    Recuperar
                                </button>
                            </li>
                        ))}
                    </ul>
                </PanelNeon>
                <PanelNeon titulo="Historial de intervenciones">
                    {intervenciones.data.length === 0 && <p className="text-sm text-gray-500">Todavía no hay intervenciones.</p>}
                    <ul className="divide-y divide-gray-100">
                        {intervenciones.data.map((x) => (
                            <li key={x.id} className="py-2 text-sm text-gray-700">
                                <FilaIntervencion x={x} />
                            </li>
                        ))}
                    </ul>
                    <div className="mt-3 flex gap-2">
                        {intervenciones.prev_page_url && (
                            <Link href={intervenciones.prev_page_url} className={botonSecundario}>
                                Más nuevas
                            </Link>
                        )}
                        {intervenciones.next_page_url && (
                            <Link href={intervenciones.next_page_url} className={botonSecundario}>
                                Más viejas
                            </Link>
                        )}
                    </div>
                </PanelNeon>
            </div>
            {recuperando && <ModalRecuperar eliminada={recuperando} onClose={() => setRecuperando(null)} />}
        </AdminLayout>
    );
}

function ModalRecuperar({ eliminada, onClose }: { eliminada: Eliminada; onClose: () => void }) {
    const { data, setData, post, processing, errors } = useForm({ motivo: '' });
    const enviar = (e: FormEvent) => {
        e.preventDefault();
        post(route('panel.avatar.restaurar', [eliminada.modulo, eliminada.id]), { preserveScroll: true, onSuccess: onClose });
    };
    return (
        <Modal abierto titulo={`Recuperar ${eliminada.numero}`} onClose={onClose}>
            <form onSubmit={enviar} className="space-y-4">
                <p className="text-sm text-gray-700">Vuelve a verse como estaba. No se crea ni se duplica ningún movimiento.</p>
                <Campo label="Motivo" error={errors.motivo}>
                    <input value={data.motivo} onChange={(e) => setData('motivo', e.target.value)} className={inputClase} autoFocus />
                </Campo>
                <button type="submit" disabled={processing} className={botonPrimario}>
                    Recuperar
                </button>
            </form>
        </Modal>
    );
}
