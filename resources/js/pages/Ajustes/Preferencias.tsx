/**
 * Preferencias (/panel/ajustes/preferencias): modo simple / avanzado, sonido y, para el
 * Programador, el entorno de trabajo (PRODUCCIÓN o DEMO) y el MODO AVATAR.
 */
import { usePage } from '@inertiajs/react';
import { AvisoExito } from '@/components/clientes/ui';
import { InterruptorLocal } from '@/components/ajustes/LocalCerrado';
import { InterruptorAvatar } from '@/components/avatar/Avatar';
import { SelectorEntorno } from '@/components/entorno/Entorno';
import PreferenciasSonido from '@/components/notificaciones/PreferenciasSonido';
import BotonesFlotantes from '@/components/ui/BotonesFlotantes';
import Seccion from '@/components/ui/Seccion';
import AdminLayout from '@/layouts/AdminLayout';
import { DETALLE_AVANZADO, InterruptorModo, RESUMEN_MODO, useModo } from '@/lib/modo';

type Props = {
    modo_simulacion: { activa: boolean; disponible: boolean; migraciones_pendientes: number };
};

export default function Preferencias({ modo_simulacion }: Props) {
    const { entorno, avatar, vista_rol, local } = usePage().props;
    const modo = useModo();

    return (
        <AdminLayout title="Preferencias">
            <AvisoExito />
            <div className="mx-auto max-w-3xl space-y-4">
                {local && (
                    <Seccion titulo="Local" resumen={local.cerrado ? 'Cerrado' : 'Abierto'}>
                        <InterruptorLocal />
                    </Seccion>
                )}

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

                {vista_rol && (
                    <Seccion titulo="Botones flotantes">
                        <BotonesFlotantes />
                    </Seccion>
                )}

                {entorno?.puede_cambiar && (
                    <Seccion titulo="Entorno de trabajo" resumen={entorno.clave === 'demo' ? 'DEMO' : 'PRODUCCIÓN'}>
                        <SelectorEntorno disponible={modo_simulacion.disponible} migracionesPendientes={modo_simulacion.migraciones_pendientes} />
                    </Seccion>
                )}

                {avatar?.puede && (
                    <Seccion titulo="Modo avatar" resumen={avatar.encendido ? 'Encendido' : 'Apagado'}>
                        <InterruptorAvatar />
                    </Seccion>
                )}
            </div>
        </AdminLayout>
    );
}
