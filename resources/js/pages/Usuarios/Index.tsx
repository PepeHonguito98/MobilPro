/**
 * Administración → Usuarios (/panel/usuarios) — etapa 16A.
 *
 * Solo para quien tiene "usuarios.administrar" (Laravel lo controla en cada ruta).
 * - Listado: nombre, email, rol, estado, última actividad, fecha de alta y sesiones.
 * - Alta: nombre, email y rol. Nadie escribe contraseñas: la persona recibe un correo
 *   con un enlace para elegir la suya (vence en `expira_minutos`).
 * - Edición: nombre, email, rol y permisos individuales extra.
 * - Activar / desactivar (con motivo; cierra sus sesiones), cerrar sesiones y reenviar
 *   el enlace.
 * - Matriz de roles y capacidades, y registro de auditoría de cuentas.
 *
 * Reglas que valida el backend (acá solo se reflejan): nadie cambia su propio rol ni
 * sus permisos ni se desactiva; la cuenta del superadministrador principal no se
 * modifica; solo él asigna "Admin programador".
 */
import { Link, router, useForm, usePage } from '@inertiajs/react';
import { Check, KeyRound, LogOut, Mail, Pencil, Plus, Power, Settings2, ShieldCheck, Trash2 } from 'lucide-react';
import type { FormEvent } from 'react';
import { useEffect, useMemo, useState } from 'react';
import { route } from 'ziggy-js';
import { AvisoExito, Campo, Modal, ModalConfirmar, botonPeligro, botonPrimario, botonSecundario, inputClase } from '@/components/clientes/ui';
import Seccion from '@/components/ui/Seccion';
import AdminLayout from '@/layouts/AdminLayout';

type Usuario = {
    id: number;
    nombre: string;
    email: string;
    /** WhatsApp (+549…), para mandarle la lista de compras; false si la base todavía no tiene la columna. */
    whatsapp?: string | false | null;
    rol: string | null;
    activo: boolean;
    verificado: boolean;
    desactivado_at: string | null;
    creado_at: string | null;
    ultima_actividad: string | null;
    sesiones: number;
    permisos: string[];
    yo: boolean;
    protegido: boolean;
    gestionable: boolean;
    /** Etapa 22: nivel de autoridad (del rol o ajuste individual). */
    nivel?: number;
    nivel_ajustado?: boolean;
};
type Rol = { clave: string; nombre: string; descripcion: string; capacidades: string[]; asignable: boolean };
type Capacidad = { clave: string; modulo: string; accion: string; texto: string };
type PermisoIndividual = { clave: string; texto: string; capacidades: string[] };
type EventoAuditoria = {
    id: number;
    fecha: string;
    actor: string | null;
    accion: string;
    usuario_id: number | null;
    antes: Record<string, unknown> | null;
    despues: Record<string, unknown> | null;
    motivo: string | null;
};

type Props = {
    usuarios: Usuario[];
    roles: Rol[];
    /** Catálogo de capacidades (no confundir con la prop compartida "capacidades" del usuario). */
    catalogo_capacidades: Capacidad[];
    acciones: Record<string, string>;
    permisos_individuales: PermisoIndividual[];
    auditoria: EventoAuditoria[];
    expira_minutos: number;
    niveles?: Record<string, number>;
    mi_nivel?: number;
};

const fechaHora = new Intl.DateTimeFormat('es-AR', { dateStyle: 'short', timeStyle: 'short' });
const fecha = new Intl.DateTimeFormat('es-AR', { dateStyle: 'medium' });
const formatear = (iso: string | null, f = fechaHora) => (iso ? f.format(new Date(iso)) : '—');

const areaClase =
    'w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-800 shadow-theme-xs focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 focus:outline-none';

export default function Index({
    usuarios,
    roles,
    catalogo_capacidades: capacidades,
    acciones,
    permisos_individuales,
    auditoria,
    expira_minutos,
    niveles = {},
    mi_nivel = 0,
}: Props) {
    const errores = usePage().props.errors as Record<string, string | undefined>;
    const [creando, setCreando] = useState(false);
    const [editando, setEditando] = useState<Usuario | null>(null);
    const [desactivando, setDesactivando] = useState<Usuario | null>(null);
    const [cerrando, setCerrando] = useState<Usuario | null>(null);
    const [procesando, setProcesando] = useState(false);
    const [ajustandoNivel, setAjustandoNivel] = useState<Usuario | null>(null);
    // MODO AVATAR: eliminar cuentas (por ejemplo, las de pruebas viejas); sus registros pasan a otra cuenta.
    const avatarActivo = Boolean(usePage().props.avatar?.activo);
    const [eliminando, setEliminando] = useState<Usuario | null>(null);

    const nombreRol = (clave: string | null) => roles.find((r) => r.clave === clave)?.nombre ?? null;
    const nombreUsuario = (id: number | null) => usuarios.find((u) => u.id === id)?.nombre ?? `#${id}`;
    // Errores de acciones sin formulario propio (activar, cerrar sesiones, reenviar enlace…).
    const errorGeneral = errores.activo ?? errores.sesiones ?? errores.invitacion ?? errores.permiso ?? (editando ? undefined : errores.rol);

    const accion = (metodo: 'post' | 'patch', url: string, datos: Record<string, boolean | string> = {}, alTerminar?: () => void) => {
        setProcesando(true);
        router[metodo](url, datos, {
            preserveScroll: true,
            onFinish: () => setProcesando(false),
            onSuccess: () => alTerminar?.(),
        });
    };

    return (
        <AdminLayout title="Usuarios">
            <AvisoExito />
            <div className="mx-auto max-w-6xl space-y-4">
                <div className="rounded-2xl border border-gray-200 bg-white p-5 md:p-6">
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <h2 className="text-lg font-semibold text-gray-800">Usuarios</h2>
                            <p className="text-sm text-gray-500">
                                {usuarios.length} {usuarios.length === 1 ? 'cuenta' : 'cuentas'} · las cuentas nuevas eligen su contraseña con un
                                enlace que vence en {expira_minutos} minutos.
                            </p>
                        </div>
                        <div className="flex flex-wrap gap-2">
                            <Link href={route('panel.usuarios.configuracion')} className={botonSecundario}>
                                <Settings2 className="size-4" aria-hidden="true" />
                                Configuración de roles
                            </Link>
                            <button type="button" onClick={() => setCreando(true)} className={botonPrimario}>
                                <Plus className="size-4" aria-hidden="true" />
                                Nuevo usuario
                            </button>
                        </div>
                    </div>
                    {errorGeneral && (
                        <p role="alert" className="mt-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                            {errorGeneral}
                        </p>
                    )}
                </div>

                <ul className="space-y-3">
                    {usuarios.map((u) => (
                        <li key={u.id} className="rounded-2xl border border-gray-200 bg-white p-4 md:p-5">
                            <div className="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
                                <div className="min-w-0">
                                    <p className="flex flex-wrap items-center gap-2 font-semibold break-words text-gray-800">
                                        {u.nombre}
                                        {u.yo && <span className="rounded-full bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-600">Vos</span>}
                                        {u.protegido && (
                                            <span className="inline-flex items-center gap-1 rounded-full bg-brand-50 px-2 py-0.5 text-xs font-medium text-brand-700">
                                                <ShieldCheck className="size-3.5" aria-hidden="true" />
                                                Superadministrador
                                            </span>
                                        )}
                                    </p>
                                    <p className="text-sm break-all text-gray-600">{u.email}</p>
                                    <p className="mt-2 flex flex-wrap items-center gap-2 text-xs">
                                        <span
                                            className={`rounded-full px-2 py-0.5 font-medium ${u.rol ? 'bg-indigo-50 text-indigo-700' : 'bg-amber-50 text-amber-800'}`}
                                        >
                                            {nombreRol(u.rol) ?? 'Sin rol (sin acceso)'}
                                        </span>
                                        <span
                                            className={`rounded-full px-2 py-0.5 font-medium ${u.activo ? 'bg-green-50 text-green-700' : 'bg-gray-100 text-gray-600'}`}
                                        >
                                            {u.activo ? 'Activa' : `Desactivada ${formatear(u.desactivado_at, fecha)}`}
                                        </span>
                                        {!u.verificado && (
                                            <span className="rounded-full bg-amber-50 px-2 py-0.5 font-medium text-amber-800">
                                                Email sin confirmar
                                            </span>
                                        )}
                                        {u.nivel !== undefined && u.rol && (
                                            <span
                                                className={`rounded-full px-2 py-0.5 font-medium ${u.nivel_ajustado ? 'bg-blue-50 text-blue-700' : 'bg-gray-100 text-gray-600'}`}
                                                title="Nivel de autoridad: decide a quién puede asignar y qué datos puede cambiar sin pedir aprobación"
                                            >
                                                Nivel {u.nivel}
                                                {u.nivel_ajustado && ' (ajustado)'}
                                            </span>
                                        )}
                                        {u.permisos.length > 0 && (
                                            <span className="rounded-full bg-gray-100 px-2 py-0.5 font-medium text-gray-600">
                                                + {u.permisos.length} {u.permisos.length === 1 ? 'permiso extra' : 'permisos extra'}
                                            </span>
                                        )}
                                    </p>
                                    <dl className="mt-2 grid grid-cols-1 gap-x-6 gap-y-0.5 text-xs text-gray-500 sm:grid-cols-3">
                                        <div>
                                            <dt className="inline">Última actividad: </dt>
                                            <dd className="inline text-gray-700">{formatear(u.ultima_actividad)}</dd>
                                        </div>
                                        <div>
                                            <dt className="inline">Sesiones abiertas: </dt>
                                            <dd className="inline text-gray-700">{u.sesiones}</dd>
                                        </div>
                                        <div>
                                            <dt className="inline">Alta: </dt>
                                            <dd className="inline text-gray-700">{formatear(u.creado_at, fecha)}</dd>
                                        </div>
                                    </dl>
                                </div>
                                <div className="flex flex-wrap gap-2 lg:justify-end">
                                    {(u.gestionable || u.yo) && (
                                        <button type="button" onClick={() => setEditando(u)} className={botonSecundario}>
                                            <Pencil className="size-4" aria-hidden="true" />
                                            Editar
                                        </button>
                                    )}
                                    {u.activo && (u.gestionable || u.yo || u.protegido) && (
                                        <button
                                            type="button"
                                            disabled={procesando}
                                            onClick={() => accion('post', route('panel.usuarios.invitacion', u.id))}
                                            className={botonSecundario}
                                            title={u.verificado ? 'Enviar un enlace para restablecer la contraseña' : 'Reenviar la invitación'}
                                        >
                                            <Mail className="size-4" aria-hidden="true" />
                                            {u.verificado ? 'Enviar enlace de contraseña' : 'Reenviar invitación'}
                                        </button>
                                    )}
                                    {u.gestionable && !u.yo && !u.protegido && u.rol && u.nivel !== undefined && (
                                        <button type="button" onClick={() => setAjustandoNivel(u)} className={botonSecundario}>
                                            Nivel de autoridad
                                        </button>
                                    )}
                                    {u.gestionable && u.sesiones > 0 && (
                                        <button type="button" disabled={procesando} onClick={() => setCerrando(u)} className={botonSecundario}>
                                            <LogOut className="size-4" aria-hidden="true" />
                                            Cerrar sesiones
                                        </button>
                                    )}
                                    {u.gestionable &&
                                        (u.activo ? (
                                            <button
                                                type="button"
                                                onClick={() => setDesactivando(u)}
                                                className={`${botonSecundario} text-red-600 hover:bg-red-50`}
                                            >
                                                <Power className="size-4" aria-hidden="true" />
                                                Desactivar
                                            </button>
                                        ) : (
                                            <button
                                                type="button"
                                                disabled={procesando}
                                                onClick={() => accion('patch', route('panel.usuarios.estado', u.id), { activo: true })}
                                                className={botonPrimario}
                                            >
                                                <Power className="size-4" aria-hidden="true" />
                                                Activar
                                            </button>
                                        ))}
                                    {avatarActivo && u.gestionable && (
                                        <button
                                            type="button"
                                            onClick={() => setEliminando(u)}
                                            className={`${botonSecundario} text-red-600 hover:bg-red-50`}
                                        >
                                            <Trash2 className="size-4" aria-hidden="true" />
                                            Eliminar
                                        </button>
                                    )}
                                </div>
                            </div>
                        </li>
                    ))}
                </ul>

                <MatrizRoles roles={roles} capacidades={capacidades} acciones={acciones} individuales={permisos_individuales} />

                {auditoria.length > 0 && (
                    <Seccion titulo="Auditoría de cuentas" abierta={false} resumen={`Últimos ${auditoria.length} cambios`}>
                        <ul className="divide-y divide-gray-100 text-sm">
                            {auditoria.map((a) => (
                                <li key={a.id} className="py-2">
                                    <p className="text-gray-800">
                                        <span className="font-medium">{a.accion}</span> · {nombreUsuario(a.usuario_id)}
                                    </p>
                                    <p className="text-xs text-gray-500">
                                        {formatear(a.fecha)} · por {a.actor ?? 'Sistema'}
                                        {a.motivo && ` · Motivo: ${a.motivo}`}
                                    </p>
                                    {(a.antes || a.despues) && (
                                        <p className="mt-0.5 text-xs break-words text-gray-500">
                                            {a.antes && `Antes: ${resumir(a.antes)}`}
                                            {a.antes && a.despues && ' → '}
                                            {a.despues && `Después: ${resumir(a.despues)}`}
                                        </p>
                                    )}
                                </li>
                            ))}
                        </ul>
                    </Seccion>
                )}
            </div>

            <ModalNuevo abierto={creando} roles={roles} expira={expira_minutos} onClose={() => setCreando(false)} />
            {editando && (
                <ModalEditar
                    key={editando.id}
                    usuario={usuarios.find((u) => u.id === editando.id) ?? editando}
                    roles={roles}
                    individuales={permisos_individuales}
                    onClose={() => setEditando(null)}
                />
            )}
            {desactivando && <ModalDesactivar usuario={desactivando} onClose={() => setDesactivando(null)} />}
            {eliminando && (
                <ModalEliminar
                    usuario={eliminando}
                    destinos={usuarios.filter((x) => x.id !== eliminando.id && x.activo)}
                    onClose={() => setEliminando(null)}
                />
            )}
            {ajustandoNivel && (
                <ModalNivel
                    usuario={ajustandoNivel}
                    nivelRol={ajustandoNivel.rol ? (niveles[ajustandoNivel.rol] ?? 0) : 0}
                    miNivel={mi_nivel}
                    niveles={niveles}
                    nombreRol={nombreRol}
                    onClose={() => setAjustandoNivel(null)}
                />
            )}
            <ModalConfirmar
                abierto={cerrando !== null}
                titulo={`Cerrar las sesiones de ${cerrando?.nombre ?? ''}`}
                textoBoton="Cerrar sesiones"
                peligro
                procesando={procesando}
                onConfirmar={() => cerrando && accion('post', route('panel.usuarios.sesiones', cerrando.id), {}, () => setCerrando(null))}
                onClose={() => setCerrando(null)}
            >
                <p>
                    Se cierran todas sus sesiones abiertas (también las de «Mantener la sesión iniciada»). Va a tener que volver a iniciar sesión. Las
                    sesiones de las demás personas no cambian.
                </p>
            </ModalConfirmar>
        </AdminLayout>
    );
}

/** Etapa 22: ajuste individual del nivel de autoridad, con motivo (queda en la auditoría). */
function ModalNivel({
    usuario,
    nivelRol,
    miNivel,
    niveles,
    nombreRol,
    onClose,
}: {
    usuario: Usuario;
    nivelRol: number;
    miNivel: number;
    niveles: Record<string, number>;
    nombreRol: (clave: string | null) => string | null;
    onClose: () => void;
}) {
    const { data, setData, put, transform, processing, errors } = useForm({
        usar_rol: !usuario.nivel_ajustado,
        nivel: String(usuario.nivel ?? nivelRol),
        motivo: '',
    });
    const enviar = (e: FormEvent) => {
        e.preventDefault();
        transform((d) => ({ nivel: d.usar_rol ? null : Number(d.nivel), motivo: d.motivo }));
        put(route('panel.usuarios.nivel', usuario.id), { preserveScroll: true, onSuccess: onClose });
    };

    return (
        <Modal abierto titulo={`Nivel de autoridad de ${usuario.nombre}`} onClose={onClose}>
            <form onSubmit={enviar} className="space-y-4 text-sm">
                <p className="text-gray-600">
                    El nivel decide a quién puede asignar órdenes (a su nivel o inferior) y qué datos fijados por otros puede cambiar sin pedir aprobación.
                    Su rol ({nombreRol(usuario.rol) ?? 'sin rol'}) tiene nivel {nivelRol}. Tu nivel es {miNivel}.
                </p>
                <ul className="flex flex-wrap gap-1.5 text-xs text-gray-500" aria-label="Niveles de los roles">
                    {Object.entries(niveles).map(([rol, n]) => (
                        <li key={rol} className="rounded-full bg-gray-100 px-2 py-0.5">
                            {nombreRol(rol) ?? rol}: {n}
                        </li>
                    ))}
                </ul>
                <label className="flex items-center gap-2">
                    <input type="checkbox" checked={data.usar_rol} onChange={(e) => setData('usar_rol', e.target.checked)} />
                    Usar el nivel de su rol ({nivelRol})
                </label>
                {!data.usar_rol && (
                    <Campo label="Nivel individual" ayuda="De 1 a 100. Solo podés asignar niveles menores al tuyo." error={errors.nivel}>
                        <input type="number" min={1} max={100} value={data.nivel} onChange={(e) => setData('nivel', e.target.value)} className={inputClase} />
                    </Campo>
                )}
                {data.usar_rol && errors.nivel && <p className="text-xs text-red-500">{errors.nivel}</p>}
                <Campo label="Motivo" ayuda="Queda registrado en la auditoría de cuentas." error={errors.motivo}>
                    <input value={data.motivo} onChange={(e) => setData('motivo', e.target.value)} className={inputClase} required minLength={5} />
                </Campo>
                <div className="flex justify-end gap-2">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="submit" disabled={processing} className={botonPrimario}>
                        Guardar nivel
                    </button>
                </div>
            </form>
        </Modal>
    );
}

function valorTexto(v: unknown): string {
    if (Array.isArray(v)) return v.length > 0 ? v.map(valorTexto).join(', ') : 'ninguno';
    if (v !== null && typeof v === 'object') return `(${resumir(v as Record<string, unknown>)})`;
    if (typeof v === 'boolean') return v ? 'sí' : 'no';
    return typeof v === 'string' || typeof v === 'number' ? String(v) : '—';
}

function resumir(datos: Record<string, unknown>): string {
    return Object.entries(datos)
        .map(([k, v]) => `${k}: ${valorTexto(v)}`)
        .join(', ');
}

// ------------------------------------------------------------------ Alta

function SelectRol({ valor, roles, onChange, disabled }: { valor: string; roles: Rol[]; onChange: (v: string) => void; disabled?: boolean }) {
    const elegido = roles.find((r) => r.clave === valor);
    return (
        <>
            <select value={valor} onChange={(e) => onChange(e.target.value)} disabled={disabled} className={inputClase} aria-label="Rol">
                <option value="">Elegí un rol…</option>
                {roles
                    .filter((r) => r.asignable || r.clave === valor)
                    .map((r) => (
                        <option key={r.clave} value={r.clave} disabled={!r.asignable}>
                            {r.nombre}
                        </option>
                    ))}
            </select>
            {elegido && <p className="mt-1 text-xs text-gray-500">{elegido.descripcion}</p>}
        </>
    );
}

function ModalNuevo({ abierto, roles, expira, onClose }: { abierto: boolean; roles: Rol[]; expira: number; onClose: () => void }) {
    const { data, setData, post, processing, errors, reset, clearErrors } = useForm({ nombre: '', email: '', rol: '' });
    const cerrar = () => {
        reset();
        clearErrors();
        onClose();
    };
    const enviar = (e: FormEvent) => {
        e.preventDefault();
        post(route('panel.usuarios.store'), { preserveScroll: true, onSuccess: cerrar });
    };

    return (
        <Modal abierto={abierto} titulo="Nuevo usuario" onClose={cerrar}>
            <form onSubmit={enviar} className="space-y-4" noValidate>
                <Campo label="Nombre y apellido" error={errors.nombre}>
                    <input value={data.nombre} onChange={(e) => setData('nombre', e.target.value)} className={inputClase} autoComplete="off" />
                </Campo>
                <Campo label="Email" error={errors.email}>
                    <input
                        type="email"
                        value={data.email}
                        onChange={(e) => setData('email', e.target.value)}
                        className={inputClase}
                        autoComplete="off"
                    />
                </Campo>
                <Campo label="Rol" error={errors.rol}>
                    <SelectRol valor={data.rol} roles={roles} onChange={(v) => setData('rol', v)} />
                </Campo>
                <p className="rounded-lg bg-gray-50 px-3 py-2 text-xs text-gray-600">
                    No se escribe ninguna contraseña: la persona recibe un correo con un enlace para elegir la suya (vence en {expira} minutos). Al
                    usarlo, su email queda confirmado. Si vence, se puede reenviar desde el listado.
                </p>
                <div className="flex justify-end gap-2">
                    <button type="button" onClick={cerrar} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="submit" disabled={processing} className={botonPrimario}>
                        {processing ? 'Creando…' : 'Crear y enviar enlace'}
                    </button>
                </div>
            </form>
        </Modal>
    );
}

// ------------------------------------------------------------------ Edición

function ModalEditar({
    usuario,
    roles,
    individuales,
    onClose,
}: {
    usuario: Usuario;
    roles: Rol[];
    individuales: PermisoIndividual[];
    onClose: () => void;
}) {
    const { data, setData, put, processing, errors } = useForm({ nombre: usuario.nombre, email: usuario.email, rol: usuario.rol ?? '', whatsapp: usuario.whatsapp || '' });
    const [cambiandoPermiso, setCambiandoPermiso] = useState<string | null>(null);
    const rolFijo = usuario.yo || usuario.protegido;
    const enviar = (e: FormEvent) => {
        e.preventDefault();
        put(route('panel.usuarios.update', usuario.id), { preserveScroll: true, onSuccess: onClose });
    };
    const permiso = (clave: string, otorgar: boolean) => {
        setCambiandoPermiso(clave);
        router.put(
            route('panel.usuarios.permisos', usuario.id),
            { permiso: clave, otorgar },
            { preserveScroll: true, onFinish: () => setCambiandoPermiso(null) },
        );
    };

    return (
        <Modal abierto titulo={`Editar ${usuario.nombre}`} onClose={onClose}>
            <form onSubmit={enviar} className="space-y-4" noValidate>
                <Campo label="Nombre y apellido" error={errors.nombre}>
                    <input value={data.nombre} onChange={(e) => setData('nombre', e.target.value)} className={inputClase} />
                </Campo>
                <Campo label="Email" error={errors.email} ayuda="Si cambia, la persona tiene que confirmar el email nuevo.">
                    <input type="email" value={data.email} onChange={(e) => setData('email', e.target.value)} className={inputClase} />
                </Campo>
                {usuario.whatsapp !== false && (
                    <Campo label="WhatsApp (opcional)" error={errors.whatsapp} ayuda="Celular con código de área. Sirve para mandarle la lista de compras.">
                        <input
                            type="tel"
                            inputMode="tel"
                            value={data.whatsapp}
                            onChange={(e) => setData('whatsapp', e.target.value)}
                            className={inputClase}
                            placeholder="Ej.: 261 635-0112"
                        />
                    </Campo>
                )}
                <Campo
                    label="Rol"
                    error={errors.rol}
                    ayuda={
                        usuario.protegido
                            ? 'El rol del superadministrador principal no se cambia.'
                            : usuario.yo
                              ? 'No podés cambiar tu propio rol.'
                              : undefined
                    }
                >
                    <SelectRol valor={data.rol} roles={roles} onChange={(v) => setData('rol', v)} disabled={rolFijo} />
                </Campo>
                <div className="flex justify-end gap-2">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="submit" disabled={processing} className={botonPrimario}>
                        {processing ? 'Guardando…' : 'Guardar'}
                    </button>
                </div>
            </form>

            {usuario.gestionable && (
                <div className="mt-5 border-t border-gray-200 pt-4">
                    <p className="flex items-center gap-1.5 text-sm font-semibold text-gray-800">
                        <KeyRound className="size-4" aria-hidden="true" />
                        Permisos extra
                    </p>
                    <p className="mb-2 text-xs text-gray-500">Se suman a los del rol. Cada cambio queda registrado en la auditoría.</p>
                    <ul className="space-y-2">
                        {individuales.map((p) => {
                            const tiene = usuario.permisos.includes(p.clave);
                            return (
                                <li key={p.clave}>
                                    <label className="flex items-start gap-2 text-sm text-gray-700">
                                        <input
                                            type="checkbox"
                                            checked={tiene}
                                            disabled={cambiandoPermiso !== null}
                                            onChange={() => permiso(p.clave, !tiene)}
                                            className="mt-0.5 size-4 rounded border-gray-300"
                                        />
                                        <span>{p.texto}</span>
                                    </label>
                                </li>
                            );
                        })}
                    </ul>
                </div>
            )}
        </Modal>
    );
}

// ------------------------------------------------------------------ Desactivar

function ModalDesactivar({ usuario, onClose }: { usuario: Usuario; onClose: () => void }) {
    const { data, setData, patch, processing, errors } = useForm({ activo: false, motivo: '' });
    const enviar = (e: FormEvent) => {
        e.preventDefault();
        patch(route('panel.usuarios.estado', usuario.id), { preserveScroll: true, onSuccess: onClose });
    };

    return (
        <Modal abierto titulo={`Desactivar a ${usuario.nombre}`} onClose={onClose}>
            <form onSubmit={enviar} className="space-y-4" noValidate>
                <p className="text-sm text-gray-700">
                    No va a poder iniciar sesión y se cierran sus sesiones abiertas. No se borra nada: su historial queda intacto y se puede volver a
                    activar.
                </p>
                <Campo label="Motivo" error={errors.motivo ?? errors.activo}>
                    <textarea value={data.motivo} onChange={(e) => setData('motivo', e.target.value)} rows={3} className={areaClase} />
                </Campo>
                <div className="flex justify-end gap-2">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="submit" disabled={processing} className={botonPeligro}>
                        {processing ? 'Desactivando…' : 'Desactivar'}
                    </button>
                </div>
            </form>
        </Modal>
    );
}

// ------------------------------------------------------------------ Eliminar (MODO AVATAR)

type Uso = { tabla: string; columna: string; cantidad: number; regla: 'pasar' | 'nulo' | 'borrar'; texto: string };
const BASES: Record<string, string> = { produccion: 'Base real', demo: 'DEMO', prueba: 'PRUEBA' };

function ModalEliminar({ usuario, destinos, onClose }: { usuario: Usuario; destinos: Usuario[]; onClose: () => void }) {
    const form = useForm({ destino_id: '', motivo: '', confirmacion: '' });
    const errores = form.errors as Record<string, string | undefined>;
    const [usos, setUsos] = useState<Record<string, Uso[]> | null>(null);
    const [falla, setFalla] = useState<string | null>(null);
    useEffect(() => {
        const control = new AbortController();
        fetch(route('panel.avatar.usuarios.usos', usuario.id), { headers: { Accept: 'application/json' }, signal: control.signal })
            .then(async (r) => (r.ok ? setUsos(await r.json()) : setFalla('No se pudo ver qué registros tiene esta cuenta.')))
            .catch(() => undefined);
        return () => control.abort();
    }, [usuario.id]);
    const aPasar = usos
        ? Object.values(usos)
              .flat()
              .some((u) => u.regla === 'pasar')
        : false;
    const enviar = (e: FormEvent) => {
        e.preventDefault();
        form.delete(route('panel.avatar.usuarios.eliminar', usuario.id), { preserveScroll: true, onSuccess: onClose });
    };

    return (
        <Modal abierto titulo={`Eliminar a ${usuario.nombre}`} onClose={onClose}>
            <form onSubmit={enviar} className="space-y-4" noValidate>
                <p className="text-sm text-gray-700">
                    MODO AVATAR. La cuenta se borra en la base real y en la demo y la prueba. Lo que registró pasa a la cuenta que elijas; queda constancia
                    en las intervenciones con el motivo. No se puede deshacer.
                </p>
                {falla && <p className="text-sm text-red-600">{falla}</p>}
                {usos === null && !falla && <p className="text-sm text-gray-500">Revisando sus registros…</p>}
                {usos !== null && (
                    <div className="max-h-56 space-y-2 overflow-y-auto rounded-lg bg-gray-50 p-3 text-xs text-gray-700">
                        {Object.entries(usos).map(([base, filas]) => (
                            <div key={base}>
                                <p className="font-semibold text-gray-800">{BASES[base] ?? base}</p>
                                {filas.length === 0 ? (
                                    <p>Sin registros.</p>
                                ) : (
                                    <ul className="space-y-0.5">
                                        {filas.map((f) => (
                                            <li key={`${f.tabla}.${f.columna}`} className="flex justify-between gap-3">
                                                <span className="min-w-0 truncate">
                                                    {f.tabla}.{f.columna}
                                                </span>
                                                <span className="shrink-0 tabular-nums">
                                                    {f.cantidad} · {f.texto}
                                                </span>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </div>
                        ))}
                    </div>
                )}
                <Campo label={aPasar ? 'Pasar sus registros a' : 'Pasar sus registros a (no tiene)'} error={errores.destino_id ?? errores.usuario}>
                    <select value={form.data.destino_id} onChange={(e) => form.setData('destino_id', e.target.value)} className={inputClase}>
                        <option value="">Elegí una cuenta</option>
                        {destinos.map((d) => (
                            <option key={d.id} value={d.id}>
                                {d.nombre}
                            </option>
                        ))}
                    </select>
                </Campo>
                <Campo label="Motivo" error={errores.motivo}>
                    <textarea value={form.data.motivo} onChange={(e) => form.setData('motivo', e.target.value)} rows={2} className={areaClase} />
                </Campo>
                <Campo label={`Escribí «${usuario.nombre}» para confirmar`} error={errores.confirmacion}>
                    <input value={form.data.confirmacion} onChange={(e) => form.setData('confirmacion', e.target.value)} className={inputClase} />
                </Campo>
                <div className="flex justify-end gap-2">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="submit" disabled={form.processing || usos === null} className={botonPeligro}>
                        {form.processing ? 'Eliminando…' : 'Eliminar la cuenta'}
                    </button>
                </div>
            </form>
        </Modal>
    );
}

// ------------------------------------------------------------------ Matriz

function MatrizRoles({
    roles,
    capacidades,
    acciones,
    individuales,
}: {
    roles: Rol[];
    capacidades: Capacidad[];
    acciones: Record<string, string>;
    individuales: PermisoIndividual[];
}) {
    const modulos = useMemo(() => {
        const m = new Map<string, Capacidad[]>();
        capacidades.forEach((c) => m.set(c.modulo, [...(m.get(c.modulo) ?? []), c]));
        return [...m.entries()];
    }, [capacidades]);

    return (
        <Seccion titulo="Roles y permisos" abierta={false} resumen={`${roles.length} roles · ${capacidades.length} permisos`}>
            <p className="mb-3 text-sm text-gray-600">
                Lo que puede hacer cada rol. Todo lo que no está marcado queda denegado, también si se entra por la dirección directa.
            </p>
            <div className="custom-scrollbar overflow-x-auto">
                <table className="w-full min-w-[720px] text-sm">
                    <thead className="border-b border-gray-200 bg-gray-50">
                        <tr>
                            <th scope="col" className="px-3 py-2 text-left text-xs font-medium text-gray-500">
                                Permiso
                            </th>
                            {roles.map((r) => (
                                <th key={r.clave} scope="col" className="px-2 py-2 text-center text-xs font-medium text-gray-500">
                                    {r.nombre}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    {modulos.map(([modulo, lista]) => (
                        <tbody key={modulo} className="divide-y divide-gray-100">
                            <tr className="bg-gray-50/60">
                                <th colSpan={roles.length + 1} scope="colgroup" className="px-3 py-1.5 text-left text-xs font-semibold text-gray-700">
                                    {modulo}
                                </th>
                            </tr>
                            {lista.map((c) => (
                                <tr key={c.clave}>
                                    <th scope="row" className="px-3 py-1.5 text-left font-normal text-gray-700">
                                        {c.texto}
                                        <span className="ml-1 text-xs text-gray-400">({acciones[c.accion] ?? c.accion})</span>
                                    </th>
                                    {roles.map((r) => {
                                        const tiene = r.capacidades.includes(c.clave);
                                        return (
                                            <td key={r.clave} className="px-2 py-1.5 text-center">
                                                {tiene ? (
                                                    <Check className="mx-auto size-4 text-green-600" aria-label="Sí" />
                                                ) : (
                                                    <span className="text-gray-300" aria-label="No">
                                                        —
                                                    </span>
                                                )}
                                            </td>
                                        );
                                    })}
                                </tr>
                            ))}
                        </tbody>
                    ))}
                </table>
            </div>
            {individuales.length > 0 && (
                <div className="mt-4 text-sm text-gray-600">
                    <p className="font-medium text-gray-800">Permisos extra (por persona)</p>
                    <ul className="mt-1 list-disc pl-5">
                        {individuales.map((p) => (
                            <li key={p.clave}>
                                {p.texto}: suma {p.capacidades.map((c) => capacidades.find((x) => x.clave === c)?.texto ?? c).join(', ') || 'nada'}.
                            </li>
                        ))}
                    </ul>
                </div>
            )}
        </Seccion>
    );
}
