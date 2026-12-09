/**
 * Ajustes → Apariencia (etapa 13, P02): configuraciones de marca guardadas, logos de cada
 * lugar (oficiales de Mobil Xpress o imagen propia, con tamaño) y colores con vista previa.
 *
 * - Siempre hay una configuración activa: es la que ve todo el sistema. Se puede editar
 *   cualquier otra sin afectar a nadie hasta activarla.
 * - Cada cambio guarda la versión anterior: se puede volver atrás desde «Versiones anteriores».
 * - La vista previa de colores se aplica solo a los paneles de muestra (modo claro y oscuro);
 *   el sistema cambia recién al guardar la configuración activa.
 * Laravel vuelve a validar todo (IdentidadController, AjustesController).
 */
import { router, useForm, usePage } from '@inertiajs/react';
import { Check, Copy, History, ImageUp, Pencil, Plus, RotateCcw, Sparkles, Star, Trash2 } from 'lucide-react';
import type { CSSProperties, FormEvent, ReactNode } from 'react';
import { useEffect, useMemo, useState } from 'react';
import { route } from 'ziggy-js';
import { Campo, Modal, ModalConfirmar, botonPrimario, botonSecundario, inputClase } from '@/components/clientes/ui';
import LogoMarca from '@/components/marca/LogoMarca';
import Seccion from '@/components/ui/Seccion';
import type { Colores } from '@/lib/tema';
import { contraste, esColor, textoLegible, SUPERFICIE_OSCURA, variablesTema } from '@/lib/tema';
import type { AparienciaAjustes, LogoMarca as Logo, PerfilMarca, PlantillaMarca, TipoLogo } from '@/types/ajustes';

type Props = { apariencia: AparienciaAjustes; puede: boolean };

const fecha = (iso: string | null) =>
    iso ? new Date(iso).toLocaleString('es-AR', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '—';

export default function IdentidadVisual({ apariencia, puede }: Props) {
    const [editandoId, setEditandoId] = useState(apariencia.activo);
    const perfil = apariencia.perfiles.find((p) => p.id === editandoId) ?? apariencia.perfiles.find((p) => p.activo)!;

    return (
        <>
            <Perfiles apariencia={apariencia} puede={puede} editando={perfil} onEditar={setEditandoId} />
            {!perfil.activo && (
                <p className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                    Estás editando «{perfil.nombre}». El sistema sigue usando «{apariencia.perfil.nombre}» hasta que actives esta configuración.
                </p>
            )}
            <NombreComercial key={`nombre-${perfil.id}`} apariencia={apariencia} perfil={perfil} puede={puede} />
            <Logos key={`logos-${perfil.id}`} apariencia={apariencia} perfil={perfil} puede={puede} />
            <ColoresPerfil key={`colores-${perfil.id}`} apariencia={apariencia} perfil={perfil} puede={puede} />
        </>
    );
}

// ------------------------------------------------------------------ Identidades predeterminadas

/** Nombre libre para una configuración nueva: el de la plantilla, o «… 2», «… 3» si ya existe. */
export function nombreLibre(base: string, usados: string[]): string {
    const ocupados = new Set(usados.map((n) => n.trim().toLocaleLowerCase('es')));
    if (!ocupados.has(base.toLocaleLowerCase('es'))) return base;
    let n = 2;
    while (ocupados.has(`${base} ${n}`.toLocaleLowerCase('es'))) n++;
    return `${base} ${n}`;
}

/**
 * Mobil Xpress y La clínica del Celular: siempre disponibles (vienen con el sistema).
 * «Crear configuración» guarda una copia propia y editable, sin activarla, y la abre para editar.
 */
function Plantillas({ apariencia, puede, onEditar }: Props & { onEditar: (id: string) => void }) {
    const [creando, setCreando] = useState<string | null>(null);
    const antes = apariencia.perfiles.map((p) => p.id);

    const crear = (pl: PlantillaMarca) => {
        setCreando(pl.clave);
        router.post(
            route('panel.ajustes.marcas.store'),
            {
                nombre: nombreLibre(
                    pl.nombre,
                    apariencia.perfiles.map((p) => p.nombre),
                ),
                plantilla: pl.clave,
            },
            {
                preserveScroll: true,
                onSuccess: (pagina) => {
                    const nuevos = ((pagina.props.apariencia as AparienciaAjustes | undefined)?.perfiles ?? []).filter((p) => !antes.includes(p.id));
                    if (nuevos[0]) onEditar(nuevos[0].id);
                },
                onFinish: () => setCreando(null),
            },
        );
    };

    return (
        <div>
            <h4 className="mb-1 flex items-center gap-1.5 text-sm font-semibold text-gray-700">
                <Sparkles className="size-4 text-brand-500" aria-hidden /> Identidades predeterminadas
            </h4>
            <p className="mb-3 text-xs text-gray-500">
                Vienen con el sistema y no se pueden borrar. Al crear una configuración desde una de ellas se guarda una copia propia que podés
                editar; no se activa sola.
            </p>
            <ul className="grid grid-cols-1 gap-3 md:grid-cols-2">
                {apariencia.catalogo_plantillas.map((pl) => (
                    <li key={pl.clave} className="flex flex-col overflow-hidden rounded-xl border border-gray-200 bg-white">
                        {/* Vista previa: el logo del menú sobre fondo claro y sobre el color principal. */}
                        <div className="grid grid-cols-2">
                            <span className="flex h-20 items-center justify-center bg-white px-3">
                                <img src={pl.logo_menu.claro} alt={`Logo de ${pl.nombre}`} className="max-h-12 max-w-full object-contain" />
                            </span>
                            <span className="flex h-20 items-center justify-center px-3" style={{ backgroundColor: pl.colores.principal }}>
                                <img src={pl.logo_menu.oscuro} alt="" className="max-h-12 max-w-full object-contain" />
                            </span>
                        </div>
                        <div className="flex flex-1 flex-col gap-2 border-t border-gray-200 p-4">
                            <div className="flex items-center gap-2">
                                <span className="font-semibold text-gray-800">{pl.nombre}</span>
                                <Muestras colores={pl.colores} />
                            </div>
                            <p className="text-xs text-gray-500">{pl.descripcion}</p>
                            <p className="text-xs text-gray-600">
                                Nombre comercial:{' '}
                                <span className="font-medium text-gray-800">
                                    {pl.nombre_comercial ?? `el de Negocio (${apariencia.nombre_comercial_negocio})`}
                                </span>
                            </p>
                            {pl.creadas.length > 0 && (
                                <p className="flex flex-wrap items-center gap-1.5 text-xs text-gray-600">
                                    Creadas:
                                    {pl.creadas.map((c) => (
                                        <button
                                            key={c.id}
                                            type="button"
                                            onClick={() => onEditar(c.id)}
                                            className="rounded-full bg-gray-100 px-2 py-0.5 font-medium text-gray-700 hover:bg-brand-50 hover:text-brand-700"
                                        >
                                            {c.nombre}
                                            {c.activo && ' · activa'}
                                        </button>
                                    ))}
                                </p>
                            )}
                            {puede && (
                                <button
                                    type="button"
                                    onClick={() => crear(pl)}
                                    disabled={creando !== null}
                                    className={`${pl.creadas.length > 0 ? botonSecundario : botonPrimario} mt-auto self-start`}
                                >
                                    <Plus className="size-4" aria-hidden />{' '}
                                    {pl.creadas.length > 0 ? 'Crear otra configuración' : 'Crear configuración'}
                                </button>
                            )}
                        </div>
                    </li>
                ))}
            </ul>
        </div>
    );
}

// ------------------------------------------------------------------ Configuraciones guardadas

type Dialogo = { modo: 'crear' | 'duplicar' | 'renombrar'; perfil?: PerfilMarca } | null;

function Muestras({ colores }: { colores: Colores }) {
    return (
        <span className="flex shrink-0 -space-x-1" aria-hidden>
            {(['principal', 'secundario', 'acento'] as const).map((k) => (
                <span key={k} className="size-4 rounded-full ring-2 ring-white" style={{ backgroundColor: colores[k] }} />
            ))}
        </span>
    );
}

function Perfiles({ apariencia, puede, editando, onEditar }: Props & { editando: PerfilMarca; onEditar: (id: string) => void }) {
    const [dialogo, setDialogo] = useState<Dialogo>(null);
    const [borrar, setBorrar] = useState<PerfilMarca | null>(null);
    const [volver, setVolver] = useState<string | null>(null);
    const [procesando, setProcesando] = useState(false);

    const activar = (p: PerfilMarca) =>
        router.put(route('panel.ajustes.marcas.activar', p.id), {}, { preserveScroll: true, onSuccess: () => onEditar(p.id) });

    return (
        <Seccion
            titulo="Configuraciones de marca"
            ayuda="Cada configuración guarda sus logos, colores y tamaños. La activa es la que ve todo el sistema."
            resumen={`Activa: ${apariencia.perfil.nombre}`}
        >
            <Plantillas apariencia={apariencia} puede={puede} onEditar={onEditar} />

            <h4 className="mt-6 mb-2 text-sm font-semibold text-gray-700">Configuraciones guardadas</h4>
            <ul className="divide-y divide-gray-200 overflow-hidden rounded-xl border border-gray-200">
                {apariencia.perfiles.map((p) => (
                    <li key={p.id} className={`flex flex-wrap items-center gap-3 px-4 py-3 ${p.id === editando.id ? 'bg-brand-50/60' : 'bg-white'}`}>
                        <button type="button" onClick={() => onEditar(p.id)} className="flex min-w-0 flex-1 items-center gap-3 text-left">
                            <span className="flex h-10 w-24 shrink-0 items-center justify-center rounded-lg bg-white ring-1 ring-gray-200">
                                <LogoMarca logo={p.logos.menu} tipo="menu" fondo="claro" tamano={55} alt="" />
                            </span>
                            <span className="min-w-0">
                                <span className="flex flex-wrap items-center gap-2">
                                    <span className="truncate font-medium text-gray-800">{p.nombre}</span>
                                    {p.activo && (
                                        <span className="inline-flex items-center gap-1 rounded-full bg-green-50 px-2 py-0.5 text-xs font-medium text-green-700">
                                            <Star className="size-3" aria-hidden /> Activa
                                        </span>
                                    )}
                                    {p.id === editando.id && <span className="text-xs text-brand-700">Editando</span>}
                                    {p.plantilla && (
                                        <span className="text-xs text-gray-500">
                                            Desde {apariencia.catalogo_plantillas.find((pl) => pl.clave === p.plantilla)?.nombre ?? p.plantilla}
                                        </span>
                                    )}
                                </span>
                                <span className="mt-0.5 flex items-center gap-2 text-xs text-gray-500">
                                    <Muestras colores={p.colores} /> Último cambio: {fecha(p.actualizado)}
                                </span>
                            </span>
                        </button>
                        {puede && (
                            <span className="flex flex-wrap gap-1.5">
                                {!p.activo && (
                                    <button type="button" onClick={() => activar(p)} className={botonPrimario}>
                                        <Check className="size-4" /> Activar
                                    </button>
                                )}
                                <button
                                    type="button"
                                    onClick={() => setDialogo({ modo: 'duplicar', perfil: p })}
                                    className={botonSecundario}
                                    title="Duplicar"
                                >
                                    <Copy className="size-4" /> <span className="sr-only sm:not-sr-only">Duplicar</span>
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setDialogo({ modo: 'renombrar', perfil: p })}
                                    className={botonSecundario}
                                    title="Renombrar"
                                >
                                    <Pencil className="size-4" /> <span className="sr-only sm:not-sr-only">Renombrar</span>
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setBorrar(p)}
                                    disabled={p.activo}
                                    className={botonSecundario}
                                    title={p.activo ? 'La configuración activa no se puede eliminar' : 'Eliminar'}
                                >
                                    <Trash2 className="size-4" /> <span className="sr-only">Eliminar</span>
                                </button>
                            </span>
                        )}
                    </li>
                ))}
            </ul>
            {puede && (
                <button type="button" onClick={() => setDialogo({ modo: 'crear' })} className={`${botonSecundario} mt-3`}>
                    <Plus className="size-4" /> Nueva configuración
                </button>
            )}

            <Historial perfil={editando} puede={puede} onVolver={setVolver} />

            <DialogoNombre dialogo={dialogo} apariencia={apariencia} onCerrar={() => setDialogo(null)} onCreado={onEditar} />
            <ModalConfirmar
                abierto={borrar !== null}
                titulo="Eliminar configuración"
                textoBoton="Eliminar"
                peligro
                procesando={procesando}
                onClose={() => setBorrar(null)}
                onConfirmar={() =>
                    borrar &&
                    router.delete(route('panel.ajustes.marcas.destroy', borrar.id), {
                        preserveScroll: true,
                        onStart: () => setProcesando(true),
                        onFinish: () => setProcesando(false),
                        onSuccess: () => {
                            if (borrar.id === editando.id) onEditar(apariencia.activo);
                            setBorrar(null);
                        },
                    })
                }
            >
                <p>
                    Se elimina «{borrar?.nombre}» con sus versiones anteriores. Los logos subidos que no use otra configuración se borran. La
                    configuración activa no cambia.
                </p>
            </ModalConfirmar>
            <ModalConfirmar
                abierto={volver !== null}
                titulo="Volver a una versión anterior"
                textoBoton="Volver a esta versión"
                procesando={procesando}
                onClose={() => setVolver(null)}
                onConfirmar={() =>
                    volver &&
                    router.put(
                        route('panel.ajustes.marcas.version', volver),
                        {},
                        {
                            preserveScroll: true,
                            onStart: () => setProcesando(true),
                            onFinish: () => setProcesando(false),
                            onSuccess: () => setVolver(null),
                        },
                    )
                }
            >
                <p>
                    «{editando.nombre}» vuelve a los logos, colores y tamaños de esa versión. La versión de ahora queda guardada en el historial, así
                    que también se puede recuperar.
                </p>
            </ModalConfirmar>
        </Seccion>
    );
}

function Historial({ perfil, puede, onVolver }: { perfil: PerfilMarca; puede: boolean; onVolver: (id: string) => void }) {
    if (perfil.historial.length === 0) {
        return <p className="mt-4 text-xs text-gray-500">«{perfil.nombre}» todavía no tiene versiones anteriores: se guardan con cada cambio.</p>;
    }
    return (
        <details className="mt-4 rounded-xl border border-gray-200">
            <summary className="flex cursor-pointer items-center gap-2 px-4 py-3 text-sm font-medium text-gray-700">
                <History className="size-4" aria-hidden /> Versiones anteriores de «{perfil.nombre}» ({perfil.historial.length})
            </summary>
            <ul className="divide-y divide-gray-200 border-t border-gray-200">
                {perfil.historial.map((v) => (
                    <li key={v.id} className="flex flex-wrap items-center gap-3 px-4 py-2.5 text-sm">
                        <Muestras colores={v.colores} />
                        <span className="min-w-0 flex-1">
                            <span className="text-gray-800">Antes de: {v.motivo || 'un cambio'}</span>
                            <span className="block text-xs text-gray-500">
                                {fecha(v.fecha)}
                                {v.usuario ? ` · ${v.usuario}` : ''}
                            </span>
                        </span>
                        {puede && (
                            <button type="button" onClick={() => onVolver(v.id)} className={botonSecundario}>
                                <RotateCcw className="size-4" /> Volver a esta versión
                            </button>
                        )}
                    </li>
                ))}
            </ul>
        </details>
    );
}

function DialogoNombre({
    dialogo,
    apariencia,
    onCerrar,
    onCreado,
}: {
    dialogo: Dialogo;
    apariencia: AparienciaAjustes;
    onCerrar: () => void;
    onCreado: (id: string) => void;
}) {
    const form = useForm({ nombre: '', copiar_de: '' });
    // «Empezar desde»: '' = predeterminados, 'perfil:<id>' = copia, 'plantilla:<clave>' = configuración lista.
    const [origen, setOrigen] = useState('');
    const { setData, clearErrors } = form;
    useEffect(() => {
        if (!dialogo) return;
        clearErrors();
        setData({
            nombre: dialogo.modo === 'renombrar' ? dialogo.perfil!.nombre : dialogo.modo === 'duplicar' ? `${dialogo.perfil!.nombre} (copia)` : '',
            copiar_de: dialogo.modo === 'duplicar' ? dialogo.perfil!.id : '',
        });
        setOrigen('');
        // Solo al abrir el diálogo (setData y clearErrors no son estables entre renders).
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [dialogo]);

    const titulo =
        dialogo?.modo === 'renombrar' ? 'Renombrar configuración' : dialogo?.modo === 'duplicar' ? 'Duplicar configuración' : 'Nueva configuración';
    const antes = apariencia.perfiles.map((p) => p.id);

    const enviar = (e: FormEvent) => {
        e.preventDefault();
        if (!dialogo) return;
        if (dialogo.modo === 'renombrar') {
            form.put(route('panel.ajustes.marcas.renombrar', dialogo.perfil!.id), { preserveScroll: true, onSuccess: onCerrar });
            return;
        }
        form.transform((d) => {
            const [clase, valor] = origen.split(':');
            return {
                nombre: d.nombre,
                copiar_de: dialogo.modo === 'duplicar' ? d.copiar_de : clase === 'perfil' ? valor : null,
                plantilla: dialogo.modo === 'crear' && clase === 'plantilla' ? valor : null,
            };
        });
        form.post(route('panel.ajustes.marcas.store'), {
            preserveScroll: true,
            onSuccess: (pagina) => {
                const nuevos = ((pagina.props.apariencia as AparienciaAjustes | undefined)?.perfiles ?? []).filter((p) => !antes.includes(p.id));
                if (nuevos[0]) onCreado(nuevos[0].id);
                onCerrar();
            },
        });
    };

    return (
        <Modal abierto={dialogo !== null} titulo={titulo} onClose={onCerrar}>
            <form onSubmit={enviar} className="space-y-4">
                <Campo label="Nombre" error={form.errors.nombre} ayuda="Por ejemplo: «Mobil Xpress» o «Temporada de fiestas».">
                    <input
                        value={form.data.nombre}
                        onChange={(e) => setData('nombre', e.target.value)}
                        maxLength={60}
                        autoFocus
                        className={inputClase}
                    />
                </Campo>
                {dialogo?.modo === 'crear' && (
                    <Campo
                        label="Empezar desde"
                        ayuda="Las marcas traen sus logos, colores y nombre comercial; una copia conserva todo lo de la configuración elegida."
                    >
                        <select
                            value={origen}
                            onChange={(e) => {
                                const valor = e.target.value;
                                setOrigen(valor);
                                const [clase, clave] = valor.split(':');
                                // Con una marca, se propone su nombre si todavía no se escribió otro.
                                if (clase === 'plantilla' && form.data.nombre.trim() === '') setData('nombre', apariencia.plantillas[clave]);
                            }}
                            className={inputClase}
                        >
                            <option value="">Valores predeterminados (logos oficiales de Mobil Xpress)</option>
                            <optgroup label="Marcas">
                                {Object.entries(apariencia.plantillas).map(([clave, nombre]) => (
                                    <option key={clave} value={`plantilla:${clave}`}>
                                        {nombre}
                                    </option>
                                ))}
                            </optgroup>
                            <optgroup label="Copiar una configuración guardada">
                                {apariencia.perfiles.map((p) => (
                                    <option key={p.id} value={`perfil:${p.id}`}>
                                        Copia de «{p.nombre}»
                                    </option>
                                ))}
                            </optgroup>
                        </select>
                    </Campo>
                )}
                <div className="flex justify-end gap-2">
                    <button type="button" onClick={onCerrar} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="submit" disabled={form.processing || form.data.nombre.trim().length < 2} className={botonPrimario}>
                        {dialogo?.modo === 'renombrar' ? 'Guardar nombre' : dialogo?.modo === 'duplicar' ? 'Duplicar' : 'Crear'}
                    </button>
                </div>
            </form>
        </Modal>
    );
}

// ------------------------------------------------------------------ Nombre comercial

/**
 * Nombre que figura en la imagen de la orden, los mensajes al cliente y los comprobantes. Cada
 * configuración puede tener el suyo; vacío, se usa el de Ajustes avanzados → Negocio.
 */
function NombreComercial({ apariencia, perfil, puede }: Props & { perfil: PerfilMarca }) {
    const { data, setData, put, processing, errors, isDirty } = useForm({ nombre_comercial: perfil.nombre_comercial ?? '' });
    return (
        <Seccion
            titulo="Nombre comercial"
            ayuda="Aparece en la imagen de la orden, los mensajes al cliente y los comprobantes."
            resumen={perfil.nombre_comercial ?? `${apariencia.nombre_comercial_negocio} (de Negocio)`}
        >
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    put(route('panel.ajustes.marcas.nombre-comercial', perfil.id), { preserveScroll: true });
                }}
                className="flex flex-col gap-3 sm:flex-row sm:items-end"
            >
                <Campo
                    label={`Nombre comercial de «${perfil.nombre}»`}
                    error={errors.nombre_comercial}
                    ayuda={`Vacío: se usa «${apariencia.nombre_comercial_negocio}», el de Ajustes avanzados → Negocio.`}
                    className="flex-1"
                >
                    <input
                        value={data.nombre_comercial}
                        onChange={(e) => setData('nombre_comercial', e.target.value)}
                        maxLength={80}
                        disabled={!puede}
                        placeholder={apariencia.nombre_comercial_negocio}
                        className={inputClase}
                    />
                </Campo>
                {puede && (
                    <button type="submit" disabled={processing || !isDirty} className={`${botonPrimario} sm:mb-6`}>
                        Guardar nombre
                    </button>
                )}
            </form>
        </Seccion>
    );
}

// ------------------------------------------------------------------ Logos

const MAX_BYTES = 1024 * 1024;

function Logos({ apariencia, perfil, puede }: Props & { perfil: PerfilMarca }) {
    const tipos = Object.keys(apariencia.descripciones_logos) as TipoLogo[];
    const propios = tipos.filter((t) => perfil.logos[t].fuente === 'archivo').length;
    return (
        <Seccion
            titulo="Logos"
            ayuda="Logos oficiales de Mobil Xpress (se adaptan solos al modo oscuro) o una imagen propia: PNG, JPG o WebP de hasta 1 MB."
            resumen={propios ? `${propios} con imagen propia` : 'Oficiales'}
        >
            <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                {tipos.map((t) => (
                    <LogoLugar key={t} tipo={t} apariencia={apariencia} perfil={perfil} puede={puede} />
                ))}
            </div>
        </Seccion>
    );
}

function LogoLugar({ tipo, apariencia, perfil, puede }: { tipo: TipoLogo; apariencia: AparienciaAjustes; perfil: PerfilMarca; puede: boolean }) {
    const actual = perfil.logos[tipo];
    const predeterminado = apariencia.predeterminados[tipo];
    const [fuente, setFuente] = useState<'oficial' | 'archivo'>(actual.fuente);
    const [marca, setMarca] = useState(actual.marca ?? 'mobil-xpress');
    const [forma, setForma] = useState(actual.forma ?? predeterminado.forma);
    const [variante, setVariante] = useState(actual.variante ?? predeterminado.variante);
    const catalogo = apariencia.marcas_oficiales[marca] ?? apariencia.marcas_oficiales['mobil-xpress'];
    const cambiarMarca = (nueva: string) => {
        const c = apariencia.marcas_oficiales[nueva];
        setMarca(nueva);
        setForma(Object.keys(c.formas)[0]);
        setVariante(Object.keys(c.variantes)[0]);
    };
    const [tamano, setTamano] = useState(actual.tamano);
    const [archivo, setArchivo] = useState<File | null>(null);
    const [vista, setVista] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [enviando, setEnviando] = useState(false);
    const errores = usePage().props.errors as Record<string, string | undefined>;

    useEffect(() => setTamano(actual.tamano), [actual.tamano]);
    useEffect(
        () => () => {
            if (vista) URL.revokeObjectURL(vista);
        },
        [vista],
    );

    const opciones = { preserveScroll: true, onStart: () => setEnviando(true), onFinish: () => setEnviando(false) };
    const conPerfil = <T extends object>(datos: T) => ({ ...datos, perfil: perfil.id });

    const elegir = (f: File | null) => {
        setError(null);
        setArchivo(null);
        setVista(null);
        if (!f) return;
        if (!['image/png', 'image/jpeg', 'image/webp'].includes(f.type)) {
            setError('Formato no admitido: usá PNG, JPG o WebP.');
            return;
        }
        if (f.size > MAX_BYTES) {
            setError('El archivo supera 1 MB.');
            return;
        }
        const url = URL.createObjectURL(f);
        const img = new Image();
        img.onload = () => {
            if (img.naturalWidth < 16 || img.naturalHeight < 16 || img.naturalWidth > 2000 || img.naturalHeight > 2000) {
                setError(`Medidas no admitidas (${img.naturalWidth}×${img.naturalHeight} px): entre 16 y 2000 px por lado.`);
                URL.revokeObjectURL(url);
                return;
            }
            setArchivo(f);
            setVista(url);
        };
        img.onerror = () => setError('No se pudo leer la imagen.');
        img.src = url;
    };

    // Lo que se ve en la muestra: lo elegido (todavía sin guardar) o lo guardado.
    const muestra: Logo = useMemo(() => {
        if (fuente === 'archivo') {
            const url = vista ?? (actual.fuente === 'archivo' ? actual.claro : null);
            return url ? { ...actual, fuente: 'archivo', claro: url, oscuro: url } : actual;
        }
        const urls = catalogo.urls[forma]?.[variante];
        return urls
            ? { ...actual, fuente: 'oficial', marca, forma, variante, claro: urls.claro, oscuro: tipo === 'comprobante' ? urls.claro : urls.oscuro }
            : actual;
    }, [fuente, vista, actual, catalogo, marca, forma, variante, tipo]);

    const oficialCambiado =
        fuente === 'oficial' && (actual.fuente !== 'oficial' || actual.marca !== marca || actual.forma !== forma || actual.variante !== variante);
    const esPredeterminado =
        actual.fuente === 'oficial' &&
        actual.marca === 'mobil-xpress' &&
        actual.forma === predeterminado.forma &&
        actual.variante === predeterminado.variante &&
        actual.tamano === 100;
    const catalogoActual = apariencia.marcas_oficiales[actual.marca ?? 'mobil-xpress'];

    return (
        <div className="flex flex-col gap-3 rounded-xl border border-gray-200 p-4">
            <p className="text-sm font-medium text-gray-800">{apariencia.descripciones_logos[tipo]}</p>

            <div className={`grid gap-2 ${tipo === 'comprobante' ? 'grid-cols-1' : 'grid-cols-2'}`}>
                <MuestraFondo etiqueta={tipo === 'comprobante' ? 'Papel' : 'Claro'}>
                    <LogoMarca logo={muestra} tipo={tipo} fondo="claro" tamano={tamano} alt={`Logo: ${apariencia.descripciones_logos[tipo]}`} />
                </MuestraFondo>
                {tipo !== 'comprobante' && (
                    <MuestraFondo etiqueta="Oscuro" oscuro>
                        <LogoMarca logo={muestra} tipo={tipo} fondo="oscuro" tamano={tamano} alt="" />
                    </MuestraFondo>
                )}
            </div>
            <p className="text-xs text-gray-500">
                {vista || oficialCambiado
                    ? 'Vista previa: todavía no se guardó.'
                    : actual.fuente === 'archivo'
                      ? 'Imagen propia (la misma en modo claro y oscuro).'
                      : `${catalogoActual?.nombre} · ${catalogoActual?.formas[actual.forma!]}${esPredeterminado ? ' (predeterminado)' : ''}`}
            </p>

            {puede && (
                <>
                    <div className="grid grid-cols-2 gap-1 rounded-lg bg-gray-100 p-1 text-sm" role="radiogroup" aria-label="Origen del logo">
                        {(
                            [
                                ['oficial', 'Logo oficial'],
                                ['archivo', 'Imagen propia'],
                            ] as const
                        ).map(([valor, texto]) => (
                            <button
                                key={valor}
                                type="button"
                                role="radio"
                                aria-checked={fuente === valor}
                                onClick={() => setFuente(valor)}
                                className={`rounded-md px-2 py-1.5 font-medium ${fuente === valor ? 'bg-white text-gray-800 shadow-theme-xs' : 'text-gray-600 hover:text-gray-800'}`}
                            >
                                {texto}
                            </button>
                        ))}
                    </div>

                    {fuente === 'oficial' ? (
                        <div className="space-y-2">
                            <label className="block">
                                <span className="mb-1 block text-xs font-medium text-gray-600">Marca</span>
                                <select value={marca} onChange={(e) => cambiarMarca(e.target.value)} className={inputClase}>
                                    {Object.entries(apariencia.marcas_oficiales).map(([clave, m]) => (
                                        <option key={clave} value={clave}>
                                            {m.nombre}
                                        </option>
                                    ))}
                                </select>
                            </label>
                            <label className="block">
                                <span className="mb-1 block text-xs font-medium text-gray-600">Forma</span>
                                <select value={forma} onChange={(e) => setForma(e.target.value)} className={inputClase}>
                                    {Object.entries(catalogo.formas).map(([clave, nombre]) => (
                                        <option key={clave} value={clave}>
                                            {nombre}
                                        </option>
                                    ))}
                                </select>
                            </label>
                            <span className="block text-xs font-medium text-gray-600">Versión</span>
                            <div className="grid grid-cols-4 gap-1.5" role="radiogroup" aria-label="Versión del logo">
                                {Object.entries(catalogo.variantes).map(([clave, nombre]) => (
                                    <button
                                        key={clave}
                                        type="button"
                                        role="radio"
                                        aria-checked={variante === clave}
                                        title={nombre}
                                        onClick={() => setVariante(clave)}
                                        className={`flex h-12 items-center justify-center rounded-lg bg-white p-1 ring-1 ${variante === clave ? 'ring-2 ring-brand-500' : 'ring-gray-200 hover:ring-gray-400'}`}
                                    >
                                        <img src={catalogo.urls[forma]?.[clave]?.claro} alt={nombre} className="max-h-9 max-w-full object-contain" />
                                    </button>
                                ))}
                            </div>
                            <p className="text-xs text-gray-500">{catalogo.variantes[variante]}</p>
                            {oficialCambiado && (
                                <button
                                    type="button"
                                    disabled={enviando}
                                    onClick={() =>
                                        router.put(route('panel.ajustes.logo.oficial', tipo), conPerfil({ marca, forma, variante }), opciones)
                                    }
                                    className={botonPrimario}
                                >
                                    Usar este logo
                                </button>
                            )}
                        </div>
                    ) : (
                        <div className="flex flex-wrap gap-2">
                            <label className={`${botonSecundario} cursor-pointer`}>
                                <ImageUp className="size-4" /> Elegir imagen
                                <input
                                    type="file"
                                    accept="image/png,image/jpeg,image/webp"
                                    className="sr-only"
                                    onChange={(e) => elegir(e.target.files?.[0] ?? null)}
                                />
                            </label>
                            {archivo && (
                                <button
                                    type="button"
                                    disabled={enviando}
                                    onClick={() =>
                                        router.post(route('panel.ajustes.logo', tipo), conPerfil({ logo: archivo }), {
                                            ...opciones,
                                            forceFormData: true,
                                            onSuccess: () => elegir(null),
                                        })
                                    }
                                    className={botonPrimario}
                                >
                                    Guardar imagen
                                </button>
                            )}
                        </div>
                    )}
                    {(error ?? errores.logo) && <p className="text-xs text-red-600">{error ?? errores.logo}</p>}

                    <label className="block">
                        <span className="mb-1 flex justify-between text-xs font-medium text-gray-600">
                            <span>Tamaño</span>
                            <span>{tamano} %</span>
                        </span>
                        <input
                            type="range"
                            min={apariencia.tamano.minimo}
                            max={apariencia.tamano.maximo}
                            step={5}
                            value={tamano}
                            onChange={(e) => setTamano(Number(e.target.value))}
                            className="w-full accent-brand-500"
                        />
                    </label>
                    <div className="flex flex-wrap gap-2">
                        {tamano !== actual.tamano && (
                            <button
                                type="button"
                                disabled={enviando}
                                onClick={() => router.put(route('panel.ajustes.logo.tamano', tipo), conPerfil({ tamano }), opciones)}
                                className={botonPrimario}
                            >
                                Guardar tamaño
                            </button>
                        )}
                        <button
                            type="button"
                            disabled={enviando || esPredeterminado}
                            onClick={() =>
                                router.delete(route('panel.ajustes.logo.quitar', tipo), {
                                    ...opciones,
                                    data: { perfil: perfil.id },
                                    onSuccess: () => {
                                        setFuente('oficial');
                                        setForma(predeterminado.forma);
                                        setVariante(predeterminado.variante);
                                        elegir(null);
                                    },
                                })
                            }
                            className={botonSecundario}
                        >
                            <RotateCcw className="size-4" /> Predeterminado
                        </button>
                    </div>
                </>
            )}
        </div>
    );
}

function MuestraFondo({ etiqueta, oscuro = false, children }: { etiqueta: string; oscuro?: boolean; children: ReactNode }) {
    return (
        <div className={oscuro ? 'dark' : ''}>
            <div
                className={`relative flex h-24 items-center justify-center overflow-hidden rounded-lg px-2 ring-1 ring-gray-200 ${oscuro ? 'bg-white' : 'bg-[#ffffff]'}`}
            >
                {children}
                <span className={`absolute bottom-1 left-2 text-[10px] font-medium ${oscuro ? 'text-gray-500' : 'text-[#667085]'}`}>{etiqueta}</span>
            </div>
        </div>
    );
}

// ------------------------------------------------------------------ Colores

const NOMBRES: Record<keyof Colores, [string, string]> = {
    principal: ['Principal', 'Botones, enlaces, menú activo y resaltados.'],
    secundario: ['Secundario', 'Textos de marca y fondos oscuros.'],
    acento: ['Acento', 'Detalles e indicadores destacados.'],
};

/** Avisos de contraste (WCAG): texto blanco sobre principal y secundario, acento como texto. */
function avisosContraste(c: Colores): Partial<Record<keyof Colores, string>> {
    const avisos: Partial<Record<keyof Colores, string>> = {};
    if (esColor(c.principal) && contraste(c.principal, '#ffffff') < 4.5) {
        avisos.principal = `El texto blanco de los botones se lee con dificultad (contraste ${contraste(c.principal, '#ffffff').toFixed(1)}:1; lo recomendable es 4,5:1). Probá un tono más oscuro.`;
    }
    if (esColor(c.secundario) && contraste(c.secundario, '#ffffff') < 4.5) {
        avisos.secundario = `El texto blanco sobre este color se lee con dificultad (contraste ${contraste(c.secundario, '#ffffff').toFixed(1)}:1).`;
    }
    if (esColor(c.acento)) {
        const claro = textoLegible(c.acento, '#ffffff');
        const oscuro = textoLegible(c.acento, SUPERFICIE_OSCURA);
        if (claro !== c.acento.toLowerCase() || oscuro !== c.acento.toLowerCase()) {
            avisos.acento = `Como relleno se usa tal cual. Para que se lea como texto se ajusta solo: ${claro.toUpperCase()} en modo claro y ${oscuro.toUpperCase()} en modo oscuro.`;
        }
    }
    return avisos;
}

function ColoresPerfil({ apariencia, perfil, puede }: Props & { perfil: PerfilMarca }) {
    const { data, setData, transform, put, processing, errors, isDirty, reset, setDefaults } = useForm<Colores>({ ...perfil.colores });
    const originales = apariencia.originales;
    const iguales = (a: Colores, b: Colores) => (Object.keys(a) as (keyof Colores)[]).every((k) => a[k].toLowerCase() === b[k].toLowerCase());
    const sonOriginales = iguales(perfil.colores, originales);
    const validos = (Object.values(data) as string[]).every(esColor);
    const avisos = avisosContraste(data);

    const guardar = (e: FormEvent) => {
        e.preventDefault();
        transform((d) => ({ ...d, perfil: perfil.id }));
        put(route('panel.ajustes.colores'), { preserveScroll: true, onSuccess: () => setDefaults() });
    };

    return (
        <Seccion
            titulo="Colores"
            ayuda="La muestra cambia al instante; el sistema, recién al guardar (si es la configuración activa)."
            resumen={
                isDirty
                    ? 'Sin guardar'
                    : iguales(perfil.colores, apariencia.marca)
                      ? 'Oficiales Mobil Xpress'
                      : sonOriginales
                        ? 'Predeterminados'
                        : 'Personalizados'
            }
        >
            <form onSubmit={guardar} className="grid grid-cols-1 gap-6 lg:grid-cols-[minmax(0,20rem)_1fr]">
                <div className="space-y-4">
                    {(Object.keys(NOMBRES) as (keyof Colores)[]).map((k) => (
                        <Campo key={k} label={NOMBRES[k][0]} ayuda={NOMBRES[k][1]} error={errors[k]}>
                            <span className="flex items-center gap-2">
                                <input
                                    type="color"
                                    value={esColor(data[k]) ? data[k] : '#000000'}
                                    onChange={(e) => setData(k, e.target.value)}
                                    disabled={!puede}
                                    aria-label={`Elegir color ${NOMBRES[k][0]}`}
                                    className="h-10 w-14 cursor-pointer rounded-lg border border-gray-300 bg-white p-1"
                                />
                                <input
                                    value={data[k]}
                                    onChange={(e) => setData(k, e.target.value.trim())}
                                    disabled={!puede}
                                    maxLength={7}
                                    aria-label={`Código del color ${NOMBRES[k][0]}`}
                                    aria-invalid={!esColor(data[k])}
                                    className={`${inputClase} max-w-32 font-mono uppercase`}
                                />
                            </span>
                            {!esColor(data[k]) && <span className="mt-1 block text-xs text-red-500">Formato #RRGGBB.</span>}
                            {avisos[k] && <span className="mt-1 block text-xs text-amber-700">{avisos[k]}</span>}
                        </Campo>
                    ))}
                    {puede && (
                        <div className="flex flex-wrap gap-2">
                            <button type="submit" disabled={processing || !isDirty || !validos} className={botonPrimario}>
                                Guardar colores
                            </button>
                            <button type="button" onClick={() => reset()} disabled={!isDirty} className={botonSecundario}>
                                Descartar cambios
                            </button>
                            <button
                                type="button"
                                onClick={() => setData({ ...apariencia.marca })}
                                disabled={iguales(data, apariencia.marca)}
                                className={botonSecundario}
                            >
                                Colores oficiales Mobil Xpress
                            </button>
                            <button
                                type="button"
                                disabled={sonOriginales}
                                onClick={() =>
                                    router.delete(route('panel.ajustes.colores.restaurar'), {
                                        preserveScroll: true,
                                        data: { perfil: perfil.id },
                                        onSuccess: () => {
                                            setData({ ...originales });
                                            setDefaults({ ...originales });
                                        },
                                    })
                                }
                                className={botonSecundario}
                            >
                                <RotateCcw className="size-4" /> Predeterminados
                            </button>
                        </div>
                    )}
                </div>

                <VistaPrevia colores={validos ? data : perfil.colores} originales={originales} logos={perfil.logos} />
            </form>
        </Seccion>
    );
}

/**
 * Muestra de la interfaz con los colores elegidos, en modo claro y oscuro. Las variables se
 * aplican solo a estos paneles (no al resto de la página).
 */
function VistaPrevia({ colores, originales, logos }: { colores: Colores; originales: Colores; logos: PerfilMarca['logos'] }) {
    const { claro, oscuro } = variablesTema(colores, originales);
    return (
        <div className="space-y-3" style={claro as CSSProperties} aria-label="Vista previa de colores">
            {/* En modo oscuro del sistema la muestra clara no se puede reproducir fielmente: se ve solo la oscura. */}
            <div className="dark:hidden">
                <MuestraInterfaz titulo="Modo claro" logo={logos.menu} fondo="claro" />
            </div>
            <div className="dark" style={oscuro as CSSProperties}>
                <MuestraInterfaz titulo="Modo oscuro" logo={logos.menu} fondo="oscuro" />
            </div>
        </div>
    );
}

function MuestraInterfaz({ titulo, logo, fondo }: { titulo: string; logo: Logo; fondo: 'claro' | 'oscuro' }) {
    return (
        <div className="overflow-hidden rounded-xl border border-gray-200 bg-gray-50 text-gray-800">
            <p className="border-b border-gray-200 bg-white px-3 py-1.5 text-xs font-medium text-gray-500">{titulo}</p>
            <div className="grid grid-cols-[9.5rem_1fr]">
                <div className="space-y-1 border-r border-gray-200 bg-white p-2">
                    <div className="mb-2 flex h-9 items-center px-1">
                        <LogoMarca logo={logo} tipo="menu" fondo={fondo} tamano={60} alt="" />
                    </div>
                    <div className="menu-item menu-item-active text-xs">Órdenes</div>
                    <div className="menu-item menu-item-inactive text-xs">Ventas</div>
                    <div className="menu-item menu-item-inactive text-xs">Inventario</div>
                </div>
                <div className="space-y-3 p-3">
                    <div className="rounded-lg bg-secundario px-3 py-1.5 text-xs font-semibold text-white">Encabezado de marca</div>
                    <div className="space-y-2 rounded-xl border border-gray-200 bg-white p-3">
                        <p className="text-sm font-semibold text-gray-800">Orden OR-F-0123</p>
                        <input readOnly value="Campo de formulario" aria-label="Campo de muestra" className={`${inputClase} h-9`} tabIndex={-1} />
                        <div className="flex flex-wrap items-center gap-2">
                            <span className={botonPrimario}>Guardar</span>
                            <span className={botonSecundario}>Cancelar</span>
                            <span className="text-sm text-brand-600 underline">Un enlace</span>
                        </div>
                        <div className="flex flex-wrap gap-1.5 text-xs font-medium">
                            <span className="rounded-full bg-brand-50 px-2 py-0.5 text-brand-700">Etiqueta</span>
                            <span className="rounded-full bg-acento-suave px-2 py-0.5 text-acento-texto">Acento</span>
                            <span className="rounded bg-green-50 px-2 py-0.5 text-green-700">Correcto</span>
                            <span className="rounded bg-amber-50 px-2 py-0.5 text-amber-700">Advertencia</span>
                            <span className="rounded bg-red-50 px-2 py-0.5 text-red-700">Error</span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    );
}
