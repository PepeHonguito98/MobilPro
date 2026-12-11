/**
 * Entorno de trabajo: indicadores permanentes (DEMO en violeta) y selector de Preferencias.
 */
import { Link, useForm, usePage } from '@inertiajs/react';
import { Database, FlaskConical } from 'lucide-react';
import { route } from 'ziggy-js';

/** Aviso fijo y marco de toda la pantalla en DEMO. */
export function AvisoDemo() {
    const { entorno, simulacion } = usePage().props;
    if (entorno?.clave !== 'demo') return null;
    return (
        <>
            <div
                role="status"
                className="flex flex-wrap items-center justify-center gap-x-3 gap-y-1 bg-fuchsia-700 px-4 py-1.5 text-center text-sm text-white print:hidden"
            >
                <strong className="tracking-widest">ENTORNO DEMO</strong>
                <span>
                    {simulacion?.activa
                        ? 'Datos ficticios: nada de lo que hagas acá cambia los datos reales.'
                        : 'Esta pantalla muestra la configuración real del negocio.'}
                </span>
                <Link href={route('panel.ajustes.preferencias')} className="font-semibold underline">
                    Volver a PRODUCCIÓN
                </Link>
            </div>
            <div aria-hidden className="pointer-events-none fixed inset-0 z-[60] border-4 border-fuchsia-700 print:hidden" />
        </>
    );
}

/** Para las pantallas sin menú (comprobantes): también sale impresa. */
export function MarcaDemo() {
    if (usePage().props.entorno?.clave !== 'demo') return null;
    return <p className="mx-auto mb-3 max-w-3xl border-2 border-fuchsia-700 p-1 text-center font-bold text-fuchsia-700">DEMO · DATOS FICTICIOS · SIN VALIDEZ</p>;
}

/** En la barra superior, para quien puede cambiar de entorno. */
export function EtiquetaEntorno() {
    const { entorno } = usePage().props;
    if (!entorno?.puede_cambiar) return null;
    const demo = entorno.clave === 'demo';
    return (
        <Link
            href={route('panel.ajustes.preferencias')}
            title="Entorno de trabajo"
            className={`rounded-full px-2.5 py-1 text-xs font-bold ${demo ? 'bg-fuchsia-700 text-white' : 'bg-green-100 text-green-800'}`}
        >
            {demo ? 'DEMO' : 'PRODUCCIÓN'}
        </Link>
    );
}

const OPCIONES = [
    { clave: 'produccion', titulo: 'PRODUCCIÓN', texto: 'Los datos reales del negocio.', icono: Database, elegida: 'border-green-600 bg-green-50 text-green-900' },
    { clave: 'demo', titulo: 'DEMO', texto: 'Datos ficticios para probar sin riesgo.', icono: FlaskConical, elegida: 'border-fuchsia-700 bg-fuchsia-50 text-fuchsia-900' },
];

export function SelectorEntorno({ disponible }: { disponible: boolean }) {
    const { entorno } = usePage().props;
    const { put, processing, errors, transform } = useForm({ activa: false });

    const elegir = (clave: string) => {
        transform(() => ({ activa: clave === 'demo' }));
        put(route('panel.ajustes.simulacion'));
    };

    return (
        <div className="space-y-3 text-sm text-gray-700">
            <div role="group" aria-label="Entorno de trabajo" className="grid gap-3 sm:grid-cols-2">
                {OPCIONES.map(({ clave, titulo, texto, icono: Icono, elegida }) => {
                    const actual = entorno.clave === clave;
                    return (
                        <button
                            key={clave}
                            type="button"
                            aria-pressed={actual}
                            disabled={processing || actual || (clave === 'demo' && !disponible)}
                            onClick={() => elegir(clave)}
                            className={`flex min-h-20 items-center gap-3 rounded-xl border-2 p-4 text-left ${
                                actual ? elegida : 'border-gray-200 bg-white hover:bg-gray-50 disabled:opacity-50'
                            }`}
                        >
                            <Icono className="size-6 shrink-0" aria-hidden />
                            <span>
                                <span className="block font-bold">
                                    {titulo}
                                    {actual && ' · en uso'}
                                </span>
                                {texto}
                            </span>
                        </button>
                    );
                })}
            </div>
            {errors.activa && <p className="text-red-600">{errors.activa}</p>}
            {!disponible && (
                <p className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-amber-800">
                    La base DEMO no está disponible. Se prepara con <code>php artisan demo:preparar</code> y <code>php artisan demo:cargar</code>.
                </p>
            )}
            <p className="text-xs text-gray-500">
                Vale para toda la aplicación y para tu cuenta en todos tus equipos: al cambiar, MobilPro se recarga. Los demás usuarios no se ven
                afectados.
            </p>
        </div>
    );
}
