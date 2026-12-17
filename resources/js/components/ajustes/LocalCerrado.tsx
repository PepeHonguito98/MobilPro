/**
 * «Local cerrado»: solo socios y programadores usan el sistema hasta que se abra. La sección de
 * Preferencias y el aviso fijo de arriba los ven solo ellos; el servidor controla cada pedido.
 */
import { Link, useForm, usePage } from '@inertiajs/react';
import { Lock, LockOpen } from 'lucide-react';
import { route } from 'ziggy-js';
import { botonPeligro, botonPrimario } from '@/components/clientes/ui';

export function AvisoLocalCerrado() {
    const { local } = usePage().props;
    if (!local?.cerrado) return null;
    return (
        <div
            role="status"
            className="flex flex-wrap items-center justify-center gap-x-3 gap-y-1 bg-red-700 px-4 py-1.5 text-center text-sm text-white print:hidden"
        >
            <strong>LOCAL CERRADO</strong>
            <span>Solo entran socios y programadores.</span>
            <Link href={route('panel.ajustes.preferencias')} className="font-semibold underline">
                Abrir el local
            </Link>
        </div>
    );
}

export function InterruptorLocal() {
    const { local, entorno } = usePage().props;
    const { put, processing, transform, errors } = useForm({ cerrado: false });
    if (!local) return null;
    const cambiar = () => {
        if (
            !local.cerrado &&
            !window.confirm(
                '¿Cerrar el local?\n\nNadie más que los socios y programadores va a poder usar el sistema hasta que lo abras. Si alguien está cargando algo sin guardar, lo pierde.',
            )
        ) {
            return;
        }
        transform(() => ({ cerrado: !local.cerrado }));
        put(route('panel.ajustes.local'), { preserveScroll: true });
    };
    const Icono = local.cerrado ? LockOpen : Lock;
    return (
        <div className="space-y-3 text-sm text-gray-700">
            <p>
                {local.cerrado
                    ? `Lo cerró ${local.por ?? 'alguien'}${local.desde ? ` el ${local.desde}` : ''}. Solo entran socios y programadores.`
                    : 'Al cerrarlo, solo socios y programadores pueden usar el sistema. Los demás ven un cartel y vuelven solos cuando lo abras.'}
            </p>
            {errors.cerrado && <p className="text-red-700">{errors.cerrado}</p>}
            {entorno && entorno.clave !== 'produccion' ? (
                <p className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-amber-800">Para cambiarlo, volvé a PRODUCCIÓN: rige para todo el negocio.</p>
            ) : (
                <button type="button" disabled={processing} onClick={cambiar} className={local.cerrado ? botonPrimario : botonPeligro}>
                    <Icono className="size-4" aria-hidden />
                    {local.cerrado ? 'Abrir el local' : 'Cerrar el local'}
                </button>
            )}
        </div>
    );
}
