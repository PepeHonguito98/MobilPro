/**
 * Preferencias (/panel/ajustes/preferencias): modo simple / avanzado, sonido y, para el
 * Programador, la base de datos (PRODUCCIÓN, DEMO o PRUEBA) y el MODO AVATAR.
 */
import { usePage } from '@inertiajs/react';
import { AvisoExito } from '@/components/clientes/ui';
import { InterruptorLocal } from '@/components/ajustes/LocalCerrado';
import { InterruptorAvatar } from '@/components/avatar/Avatar';
import { type Bases, SelectorEntorno } from '@/components/entorno/Entorno';
import PreferenciasSonido from '@/components/notificaciones/PreferenciasSonido';
import BotonesFlotantes from '@/components/ui/BotonesFlotantes';
import Seccion from '@/components/ui/Seccion';
import AdminLayout from '@/layouts/AdminLayout';
import { DETALLE_AVANZADO, InterruptorModo, RESUMEN_MODO, useModo } from '@/lib/modo';

/** bases: solo para el Programador. */
type Props = { bases: Bases | null };

export default function Preferencias({ bases }: Props) {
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

                {bases && (
                    <Seccion titulo="Base de datos" resumen={bases.opciones.find((o) => o.clave === entorno.clave)?.nombre}>
                        <SelectorEntorno bases={bases} />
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
