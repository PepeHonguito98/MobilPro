/**
 * Administración → Usuarios → Configuración de roles (/panel/usuarios/configuracion).
 *
 * 1. Vistas por rol: qué vistas de trabajo ofrece el selector a cada rol (solo presentación).
 * 2. Notificaciones por rol: cuáles se generan, quién las recibe y si suenan.
 * 3. Sonidos y preferencias: el sonido del propio usuario.
 *
 * Solo con "usuarios.administrar". El backend valida todo otra vez y lo deja en la auditoría.
 */
import { Link, useForm } from '@inertiajs/react';
import { ArrowLeft, ChevronDown, Lock } from 'lucide-react';
import type { FormEvent, ReactNode } from 'react';
import { route } from 'ziggy-js';
import { AvisoExito, botonPrimario, botonSecundario } from '@/components/clientes/ui';
import PreferenciasSonido from '@/components/notificaciones/PreferenciasSonido';
import Seccion from '@/components/ui/Seccion';
import AdminLayout from '@/layouts/AdminLayout';

type Opcion = { valor: string; texto: string };
type Vistas = Record<string, string[]>;
type Notificaciones = Record<string, { activa: boolean; roles: string[]; sonido: boolean }>;

type Props = {
    /** inferiores: vistas que el nivel del rol permite, además de la propia. */
    roles: (Opcion & { inferiores: string[] })[];
    /** Solo los roles que se pueden modificar. */
    vistas: Vistas;
    tipos: (Opcion & { descripcion: string })[];
    destinatarios: Opcion[];
    notificaciones: Notificaciones;
};

const alternar = (lista: string[], valor: string, orden: string[]) =>
    orden.filter((v) => (v === valor ? !lista.includes(v) : lista.includes(v)));

const igual = (a: unknown, b: unknown) => JSON.stringify(a) === JSON.stringify(b);

export default function Configuracion({ roles, vistas, tipos, destinatarios, notificaciones }: Props) {
    const activas = tipos.filter((t) => notificaciones[t.valor].activa).length;

    return (
        <AdminLayout title="Configuración de roles">
            <AvisoExito />
            <div className="mx-auto max-w-4xl space-y-4">
                <Link href={route('panel.usuarios.index')} className={botonSecundario}>
                    <ArrowLeft className="size-4" aria-hidden />
                    Usuarios
                </Link>
                <Seccion titulo="Vistas por rol" resumen={`${roles.length} roles`}>
                    <VistasPorRol roles={roles} vistas={vistas} />
                </Seccion>
                <Seccion titulo="Notificaciones por rol" resumen={`${activas} de ${tipos.length} activas`}>
                    <NotificacionesPorRol tipos={tipos} destinatarios={destinatarios} notificaciones={notificaciones} />
                </Seccion>
                <Seccion titulo="Sonidos y preferencias">
                    <PreferenciasSonido />
                </Seccion>
            </div>
        </AdminLayout>
    );
}

function VistasPorRol({ roles, vistas }: Pick<Props, 'roles' | 'vistas'>) {
    const { data, setData, put, processing, errors } = useForm<{ vistas: Vistas }>({ vistas });
    const nombre = (clave: string) => roles.find((r) => r.valor === clave)?.texto ?? clave;

    const enviar = (e: FormEvent) => {
        e.preventDefault();
        put(route('panel.usuarios.configuracion.vistas'), { preserveScroll: true });
    };

    return (
        <form onSubmit={enviar} className="space-y-4">
            <p className="text-sm text-gray-600">
                Qué pantallas puede elegir cada rol en el botón de vista. Solo cambia lo que se muestra: los permisos de cada persona no cambian.
            </p>
            <ul className="divide-y divide-gray-100">
                {roles.map((r) => {
                    const elegidas = data.vistas[r.valor]; // sin dato: no se puede modificar
                    return (
                        <li key={r.valor} className="py-3 first:pt-0">
                            <fieldset className="flex flex-col gap-2 sm:flex-row sm:items-center">
                                <legend className="float-left text-sm font-medium text-gray-800 sm:w-44 sm:shrink-0">{r.texto}</legend>
                                <div className="flex flex-wrap items-center gap-2">
                                    <Ficha fija>{r.texto}</Ficha>
                                    {r.inferiores.map((v) =>
                                        elegidas ? (
                                            <Ficha
                                                key={v}
                                                marcada={elegidas.includes(v)}
                                                onCambiar={() => setData('vistas', { ...data.vistas, [r.valor]: alternar(elegidas, v, r.inferiores) })}
                                            >
                                                {nombre(v)}
                                            </Ficha>
                                        ) : (
                                            <Ficha key={v} fija>
                                                {nombre(v)}
                                            </Ficha>
                                        ),
                                    )}
                                </div>
                            </fieldset>
                        </li>
                    );
                })}
            </ul>
            <p className="text-xs text-gray-500">
                El candado marca lo que no se quita: la vista propia de cada rol y todas las del Programador. Las vistas de un rol superior no se
                pueden habilitar.
            </p>
            <Guardar cambios={!igual(data.vistas, vistas)} procesando={processing} error={Object.values(errors)[0]} />
        </form>
    );
}

function NotificacionesPorRol({ tipos, destinatarios, notificaciones }: Pick<Props, 'tipos' | 'destinatarios' | 'notificaciones'>) {
    const { data, setData, put, processing, errors } = useForm<{ tipos: Notificaciones }>({ tipos: notificaciones });
    const orden = destinatarios.map((d) => d.valor);

    const cambiar = (tipo: string, cambio: Partial<Notificaciones[string]>) =>
        setData('tipos', { ...data.tipos, [tipo]: { ...data.tipos[tipo], ...cambio } });

    const enviar = (e: FormEvent) => {
        e.preventDefault();
        put(route('panel.usuarios.configuracion.notificaciones'), { preserveScroll: true });
    };

    return (
        <form onSubmit={enviar} className="space-y-4">
            <p className="text-sm text-gray-600">
                Cada persona recibe las de su rol real, aunque use la vista de otro. Los cambios valen para las próximas: las ya recibidas se conservan.
            </p>
            <ul className="divide-y divide-gray-100 rounded-xl border border-gray-200">
                {tipos.map((t) => {
                    const c = data.tipos[t.valor];
                    const resumen = c.activa
                        ? `${['Programador', ...destinatarios.filter((d) => c.roles.includes(d.valor)).map((d) => d.texto)].join(', ')} · ${c.sonido ? 'con sonido' : 'sin sonido'}`
                        : 'Desactivada';
                    return (
                        <li key={t.valor} className="flex items-start gap-3 px-3 py-1 sm:px-4">
                            <label className="flex size-11 shrink-0 cursor-pointer items-center justify-center">
                                <input
                                    type="checkbox"
                                    checked={c.activa}
                                    onChange={(e) => cambiar(t.valor, { activa: e.target.checked })}
                                    aria-label={`Activar «${t.texto}»`}
                                    className="accent-brand-500 size-5"
                                />
                            </label>
                            <details className="group min-w-0 flex-1">
                                <summary className="flex min-h-11 cursor-pointer list-none items-center gap-2 py-1.5 [&::-webkit-details-marker]:hidden">
                                    <span className="min-w-0 flex-1 text-sm">
                                        <span className="block font-medium text-gray-800">{t.texto}</span>
                                        <span className="block text-xs text-gray-500">{resumen}</span>
                                    </span>
                                    <ChevronDown className="size-5 shrink-0 text-gray-400 transition-transform group-open:rotate-180" aria-hidden />
                                </summary>
                                <div className="space-y-3 pt-1 pb-3 text-sm text-gray-600">
                                    <p>{t.descripcion}</p>
                                    <fieldset disabled={!c.activa} className="space-y-3 disabled:opacity-50">
                                        <legend className="sr-only">Quiénes reciben «{t.texto}»</legend>
                                        <div className="flex flex-wrap gap-2">
                                            <Ficha fija>Programador</Ficha>
                                            {destinatarios.map((d) => (
                                                <Ficha
                                                    key={d.valor}
                                                    marcada={c.roles.includes(d.valor)}
                                                    onCambiar={() => cambiar(t.valor, { roles: alternar(c.roles, d.valor, orden) })}
                                                >
                                                    {d.texto}
                                                </Ficha>
                                            ))}
                                        </div>
                                        <label className="flex min-h-11 w-fit cursor-pointer items-center gap-3">
                                            <input
                                                type="checkbox"
                                                checked={c.sonido}
                                                onChange={(e) => cambiar(t.valor, { sonido: e.target.checked })}
                                                className="accent-brand-500 size-5"
                                            />
                                            Con sonido
                                        </label>
                                    </fieldset>
                                </div>
                            </details>
                        </li>
                    );
                })}
            </ul>
            <p className="text-xs text-gray-500">
                El Técnico recibe solo las de órdenes en las que participa; una orden nueva sin técnico les llega a todos los técnicos. Quien hace el
                cambio no se avisa a sí mismo, salvo el Programador.
            </p>
            <Guardar cambios={!igual(data.tipos, notificaciones)} procesando={processing} error={Object.values(errors)[0]} />
        </form>
    );
}

/** Opción en forma de ficha; con `fija`, siempre habilitada y sin poder cambiarse. */
function Ficha({ children, marcada, fija, onCambiar }: { children: ReactNode; marcada?: boolean; fija?: boolean; onCambiar?: () => void }) {
    if (fija) {
        return (
            <span className="inline-flex min-h-10 items-center gap-2 rounded-lg bg-gray-100 px-3 text-sm text-gray-600">
                <Lock className="size-3.5" aria-hidden />
                {children}
            </span>
        );
    }
    return (
        <label
            className={`inline-flex min-h-10 cursor-pointer items-center gap-2 rounded-lg border px-3 text-sm ${marcada ? 'border-brand-300 bg-brand-50 text-brand-700' : 'border-gray-300 text-gray-600 hover:bg-gray-50'}`}
        >
            <input type="checkbox" checked={marcada} onChange={onCambiar} className="accent-brand-500 size-4" />
            {children}
        </label>
    );
}

function Guardar({ cambios, procesando, error }: { cambios: boolean; procesando: boolean; error?: string }) {
    return (
        <div className="flex flex-wrap items-center justify-end gap-3">
            {error && (
                <p role="alert" className="mr-auto text-sm text-red-600">
                    {error}
                </p>
            )}
            {cambios && !error && <p className="mr-auto text-sm text-amber-700">Hay cambios sin guardar.</p>}
            <button type="submit" disabled={!cambios || procesando} className={`${botonPrimario} min-h-11 w-full sm:w-auto`}>
                {procesando ? 'Guardando…' : 'Guardar cambios'}
            </button>
        </div>
    );
}
