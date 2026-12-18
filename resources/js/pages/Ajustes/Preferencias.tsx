/**
 * Preferencias (/panel/ajustes/preferencias): modo simple / avanzado, sonido y, para el
 * Programador, la base de datos (PRODUCCIÓN, DEMO o PRUEBA) y el MODO AVATAR.
 */
import { useForm, usePage } from '@inertiajs/react';
import { route } from 'ziggy-js';
import { AvisoExito, botonPrimario, inputClase } from '@/components/clientes/ui';
import { InterruptorLocal } from '@/components/ajustes/LocalCerrado';
import { InterruptorAvatar } from '@/components/avatar/Avatar';
import { type Bases, SelectorEntorno } from '@/components/entorno/Entorno';
import PreferenciasSonido from '@/components/notificaciones/PreferenciasSonido';
import BotonesFlotantes from '@/components/ui/BotonesFlotantes';
import Seccion from '@/components/ui/Seccion';
import AdminLayout from '@/layouts/AdminLayout';
import { DETALLE_AVANZADO, InterruptorModo, RESUMEN_MODO, useModo } from '@/lib/modo';

/** bases y estrellas: solo para el Programador. */
type Props = { bases: Bases | null; estrellas?: { limite: number; maximo: number } | null };

export default function Preferencias({ bases, estrellas = null }: Props) {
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

                {estrellas && (
                    <Seccion titulo="Estrellas del taller" resumen={`Hasta ${estrellas.limite} por persona`}>
                        <LimiteEstrellas estrellas={estrellas} />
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

/** Cuántas órdenes puede marcar con estrella cada socio o vendedor a la vez (solo el Programador lo cambia). */
function LimiteEstrellas({ estrellas }: { estrellas: { limite: number; maximo: number } }) {
    const form = useForm({ limite: estrellas.limite });
    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                form.put(route('panel.ajustes.estrellas'), { preserveScroll: true });
            }}
            className="space-y-3 text-sm text-gray-700"
        >
            <p>
                Socios y vendedores marcan con su estrella las órdenes que quieren priorizar (van primeras en el taller). Cada persona puede tener
                a la vez, como máximo:
            </p>
            <div className="flex flex-wrap items-center gap-2">
                <input
                    type="number"
                    min={1}
                    max={estrellas.maximo}
                    value={form.data.limite}
                    onChange={(e) => form.setData('limite', Number(e.target.value))}
                    aria-label="Estrellas por persona"
                    className={`${inputClase} w-24`}
                />
                <span>órdenes con estrella</span>
                <button type="submit" disabled={form.processing} className={botonPrimario}>
                    Guardar
                </button>
            </div>
            {form.errors.limite && (
                <p role="alert" className="text-red-600">
                    {form.errors.limite}
                </p>
            )}
        </form>
    );
}
