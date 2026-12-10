/**
 * Preferencias (/panel/ajustes/preferencias) — etapa 13: modo simulación; etapa 20: modo
 * simple / avanzado.
 *
 * Es por usuario: al activarlo, el panel de ESTE usuario muestra la base de
 * demostración (clientes, órdenes y ventas de prueba, stock de demostración). Los
 * datos reales no se tocan y nadie más lo ve. Ajustes y Preferencias muestran siempre
 * la configuración real.
 */
import { Link, useForm } from '@inertiajs/react';
import { FlaskConical } from 'lucide-react';
import { route } from 'ziggy-js';
import { AvisoExito, botonPrimario, botonSecundario } from '@/components/clientes/ui';
import PreferenciasSonido from '@/components/notificaciones/PreferenciasSonido';
import Seccion from '@/components/ui/Seccion';
import AdminLayout from '@/layouts/AdminLayout';
import { DETALLE_AVANZADO, InterruptorModo, RESUMEN_MODO, useModo } from '@/lib/modo';
import { usePuede } from '@/lib/permisos';

type Props = {
    modo_simulacion: { activa: boolean; disponible: boolean };
    escenarios: { valor: string; texto: string; descripcion: string }[];
};

export default function Preferencias({ modo_simulacion, escenarios }: Props) {
    const { put, processing, errors, transform } = useForm({ activa: !modo_simulacion.activa });
    const activa = modo_simulacion.activa;
    // Etapa 16A: el modo simulación exige "simulacion.usar".
    const puedeSimular = usePuede()('simulacion.usar');
    const modo = useModo();

    const cambiar = () => {
        transform(() => ({ activa: !activa }));
        put(route('panel.ajustes.simulacion'), { preserveScroll: true });
    };

    return (
        <AdminLayout title="Preferencias">
            <AvisoExito />
            <div className="mx-auto max-w-3xl space-y-4">
                {/* Etapa 20: modo simple / avanzado. */}
                <Seccion titulo="Modo de la interfaz" resumen={modo === 'simple' ? 'Simple' : 'Avanzado'}>
                    <div className="space-y-3 text-sm text-gray-700">
                        <InterruptorModo />
                        <p>{RESUMEN_MODO}</p>
                        <p>
                            <strong>Simple</strong>: cada pantalla muestra lo esencial para el trabajo del día. <strong>Avanzado</strong> agrega:
                        </p>
                        <ul className="list-disc space-y-1 pl-5">
                            {DETALLE_AVANZADO.map((d) => (
                                <li key={d}>{d}</li>
                            ))}
                        </ul>
                        <p className="text-xs text-gray-500">
                            Es solo una forma de ver: no borra ni cambia datos, y no cambia lo que tu usuario puede hacer (eso lo define tu rol, igual
                            en los dos modos). Se guarda para tu usuario; cada persona elige el suyo.
                        </p>
                    </div>
                </Seccion>

                <Seccion titulo="Sonido de las notificaciones">
                    <PreferenciasSonido />
                </Seccion>

                <Seccion titulo="Modo simulación" resumen={activa ? 'Activo' : 'Desactivado'}>
                    <div className="flex flex-col gap-4 sm:flex-row sm:items-start">
                        <span
                            className={`flex size-12 shrink-0 items-center justify-center rounded-xl ${activa ? 'bg-amber-100 text-amber-700' : 'bg-gray-100 text-gray-500'}`}
                        >
                            <FlaskConical className="size-6" />
                        </span>
                        <div className="flex-1 space-y-3 text-sm text-gray-700">
                            <p>
                                Practicá o mostrá el sistema con <strong>datos de demostración</strong>: unos 100 clientes, 20 órdenes y 20 ventas de
                                prueba, con un stock propio. Todo pasa en una base separada: <strong>tus datos reales no cambian</strong> y los demás
                                usuarios siguen viendo lo real.
                            </p>
                            <p>
                                Con el modo activo aparece el aviso{' '}
                                <span className="rounded bg-amber-400 px-1.5 py-0.5 text-xs font-semibold text-amber-950">SIMULACIÓN ACTIVA</span> y
                                el botón «Eventos de simulación», donde podés ver a los actores de prueba (Técnico 1, Vendedor 1, Recepción…)
                                trabajando.
                            </p>
                            {!modo_simulacion.disponible && (
                                <p className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-amber-800">
                                    La base de demostración todavía no está preparada. Un administrador tiene que ejecutar{' '}
                                    <code>php artisan demo:preparar</code> y <code>php artisan demo:cargar</code>.
                                </p>
                            )}
                            {errors.activa && <p className="text-red-600">{errors.activa}</p>}
                            {!puedeSimular && (
                                <p className="rounded-lg border border-gray-200 bg-gray-50 px-3 py-2 text-gray-600">
                                    Tu rol no incluye el modo simulación. Si lo necesitás, pedíselo al administrador.
                                </p>
                            )}
                            {puedeSimular && (
                                <div className="flex flex-wrap gap-2">
                                    <button
                                        type="button"
                                        onClick={cambiar}
                                        disabled={processing || (!activa && !modo_simulacion.disponible)}
                                        className={activa ? botonSecundario : botonPrimario}
                                    >
                                        {activa ? 'Desactivar y volver a los datos reales' : 'Activar modo simulación'}
                                    </button>
                                    {activa && (
                                        <Link href={route('panel.ordenes.index')} className={botonSecundario}>
                                            Ir a las órdenes de demostración
                                        </Link>
                                    )}
                                </div>
                            )}
                        </div>
                    </div>
                </Seccion>

                <Seccion titulo="Escenarios disponibles" abierta={false} resumen={`${escenarios.length}`}>
                    <ul className="space-y-2 text-sm">
                        {escenarios.map((e) => (
                            <li key={e.valor}>
                                <span className="font-medium text-gray-800">{e.texto}:</span> <span className="text-gray-600">{e.descripcion}</span>
                            </li>
                        ))}
                    </ul>
                    <p className="mt-3 text-xs text-gray-500">
                        El escenario, la velocidad (×1, ×2, ×4) y la pausa se manejan desde el panel «Eventos de simulación».
                    </p>
                </Seccion>
            </div>
        </AdminLayout>
    );
}
