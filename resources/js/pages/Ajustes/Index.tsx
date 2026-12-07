/**
 * Ajustes (/panel/ajustes) — etapa 13.
 *
 * - Apariencia: logos (menú expandido, menú contraído y comprobantes) y colores
 *   (principal, secundario y acento) con vista previa en vivo antes de guardar. Todo se
 *   puede volver a lo original. Los colores de estado (correcto, advertencia, error,
 *   información) no cambian.
 * - Tipos de trabajo: se agregan, renombran, ordenan, agrupan y desactivan sin tocar código.
 * - Ajustes avanzados (etapa 15): nombre comercial y horarios del negocio, que usa la
 *   entrega estimada del alta de órdenes (+1 h, días hábiles…).
 *
 * Etapa 16A: los usuarios, roles y permisos se mudaron a Administración → Usuarios. La
 * apariencia exige "ajustes.sistema"; tipos de trabajo y datos del negocio, "ajustes.negocio".
 * Laravel vuelve a validar cada cambio.
 */
import { Link, router, useForm, usePage } from '@inertiajs/react';
import { ImageUp, RotateCcw, Trash2 } from 'lucide-react';
import type { FormEvent } from 'react';
import { useEffect, useState } from 'react';
import { route } from 'ziggy-js';
import { AvisoExito, Campo, botonPrimario, botonSecundario, inputClase } from '@/components/clientes/ui';
import Seccion from '@/components/ui/Seccion';
import TiposEquipoAjustes from '@/components/ajustes/TiposEquipo';
import type { TipoEquipoAjuste } from '@/components/ajustes/TiposEquipo';
import AdminLayout from '@/layouts/AdminLayout';
import type { Colores } from '@/lib/tema';
import { aplicarTema, esColor } from '@/lib/tema';
import type { Apariencia, TipoLogo } from '@/types/ajustes';
import { soloImporte } from '@/lib/importe';

type TipoTrabajo = { id: number; nombre: string; activo: boolean; orden: number; ordenes: number; grupo: string };
type MedioPagoAjuste = {
    id: number;
    clave: string;
    nombre: string;
    activo: boolean;
    sistema: boolean;
    orden: number;
    /** Correcciones funcionales: recargo % del medio (null = base sin actualizar). */
    recargo_porcentaje: string | null;
};
type ReglasTelefonos = {
    pais: string;
    codigo_pais: string;
    prefijo_nacional: string;
    prefijo_movil_internacional: string;
    prefijo_movil_local: string;
    digitos_nacionales: number;
    asumir_movil: boolean;
    whatsapp_url: string;
    paises: Record<string, string>;
};
type FranjaDia = { apertura: string; cierre: string } | null;
type DatosNegocio = {
    nombre_comercial: string;
    terminos_url: string | null;
    horarios: {
        configurado: boolean;
        /** Etapa 21.6: true mientras rige el horario inicial (todavía no se guardó ninguno). */
        inicial: boolean;
        /** Franja de cada día, 1 = lunes … 7 = domingo; null = cerrado. */
        semana: Record<string, FranjaDia>;
        dias: number[];
        apertura: string;
        cierre: string;
        no_laborables: string[];
    };
};
type DiaForm = { abierto: boolean; apertura: string; cierre: string };
type Props = {
    puede_sistema: boolean;
    puede_negocio: boolean;
    puede_usuarios: boolean;
    apariencia: Apariencia & { descripciones_logos: Record<TipoLogo, string> };
    tipos_trabajo: TipoTrabajo[];
    grupos_trabajo: Record<string, string>;
    /** Etapa 22. */
    tipos_equipo?: TipoEquipoAjuste[];
    tipos_equipo_disponibles?: boolean;
    identificaciones?: Record<string, string>;
    medios_pago: MedioPagoAjuste[];
    recargos_disponibles: boolean;
    /** Base de los medios de pago que se editan: la demo con la simulación activa. */
    medios_base?: 'real' | 'demo';
    negocio: DatosNegocio;
    telefonos: ReglasTelefonos;
    demo_disponible: boolean;
};

export default function Index({
    puede_sistema,
    puede_negocio,
    puede_usuarios,
    apariencia,
    tipos_trabajo,
    grupos_trabajo,
    tipos_equipo = [],
    tipos_equipo_disponibles = false,
    identificaciones = {},
    medios_pago,
    recargos_disponibles,
    medios_base = 'real',
    negocio,
    telefonos,
    demo_disponible,
}: Props) {
    return (
        <AdminLayout title="Ajustes">
            <AvisoExito />
            <div className="mx-auto max-w-5xl space-y-4">
                {(!puede_sistema || !puede_negocio) && (
                    <p className="rounded-xl border border-blue-200 bg-blue-50 px-4 py-3 text-sm text-blue-800">
                        {puede_sistema
                            ? 'Podés cambiar la apariencia. Los tipos de trabajo y los datos del negocio los cambia quien administra el negocio.'
                            : 'Podés cambiar los tipos de trabajo y los datos del negocio. La apariencia la cambia quien administra el sistema.'}
                    </p>
                )}
                {puede_usuarios && (
                    <p className="rounded-xl border border-gray-200 bg-white px-4 py-3 text-sm text-gray-700">
                        Los usuarios, sus roles y permisos se manejan en{' '}
                        <Link href={route('panel.usuarios.index')} className="font-medium text-brand-600 hover:underline">
                            Administración → Usuarios
                        </Link>
                        .
                    </p>
                )}
                <Logos apariencia={apariencia} puede={puede_sistema} />
                <ColoresMarca apariencia={apariencia} puede={puede_sistema} />
                <TiposTrabajoAjustes tipos={tipos_trabajo} grupos={grupos_trabajo} puede={puede_negocio} />
                <TiposEquipoAjustes tipos={tipos_equipo} identificaciones={identificaciones} disponible={tipos_equipo_disponibles} puede={puede_negocio} />
                <MediosPagoAjustes medios={medios_pago} puede={puede_negocio} recargos={recargos_disponibles} base={medios_base} />
                <TelefonosAjustes reglas={telefonos} puede={puede_negocio} />
                <AjustesAvanzados negocio={negocio} puede={puede_negocio} />
                <Seccion titulo="Datos de demostración y simulación" abierta={false} resumen={demo_disponible ? 'Preparada' : 'Sin preparar'}>
                    <div className="space-y-2 text-sm text-gray-700">
                        <p>
                            La simulación trabaja sobre una base de datos aparte (<code>mobilpro_demo</code>): nunca mezcla datos de demostración con
                            los reales. Cada usuario la activa o desactiva para sí mismo en <strong>Preferencias</strong>.
                        </p>
                        <p>Para prepararla, cargarla, verificarla o eliminarla se usan comandos (ver docs/comandos.md):</p>
                        <pre className="overflow-x-auto rounded-lg bg-gray-100 px-3 py-2 text-xs">
                            php artisan demo:preparar{'\n'}php artisan demo:cargar{'\n'}php artisan demo:verificar{'\n'}php artisan demo:eliminar
                            --confirmar
                        </pre>
                    </div>
                </Seccion>
            </div>
        </AdminLayout>
    );
}

// ------------------------------------------------------------------ Logos

const MAX_BYTES = 1024 * 1024;

function Logos({ apariencia, puede }: { apariencia: Props['apariencia']; puede: boolean }) {
    const tipos = Object.keys(apariencia.descripciones_logos) as TipoLogo[];
    const subidos = tipos.filter((t) => apariencia.logos[t]).length;
    return (
        <Seccion
            titulo="Logos"
            ayuda="PNG, JPG o WebP de hasta 1 MB, entre 16 y 2000 px por lado. Se guardan en privado."
            resumen={`${subidos} de ${tipos.length} personalizados`}
        >
            <div className="grid grid-cols-1 gap-4 md:grid-cols-3">
                {tipos.map((t) => (
                    <LogoTipo key={t} tipo={t} descripcion={apariencia.descripciones_logos[t]} actual={apariencia.logos[t]} puede={puede} />
                ))}
            </div>
        </Seccion>
    );
}

function LogoTipo({ tipo, descripcion, actual, puede }: { tipo: TipoLogo; descripcion: string; actual: string | null; puede: boolean }) {
    const [archivo, setArchivo] = useState<File | null>(null);
    const [vista, setVista] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [enviando, setEnviando] = useState(false);
    const errores = usePage().props.errors as Record<string, string | undefined>;

    useEffect(
        () => () => {
            if (vista) URL.revokeObjectURL(vista);
        },
        [vista],
    );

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

    const subir = () => {
        if (!archivo) return;
        setEnviando(true);
        router.post(
            route('panel.ajustes.logo', tipo),
            { logo: archivo },
            {
                forceFormData: true,
                preserveScroll: true,
                onSuccess: () => elegir(null),
                onFinish: () => setEnviando(false),
            },
        );
    };

    const mostrado = vista ?? actual;
    return (
        <div className="flex flex-col gap-3 rounded-xl border border-gray-200 p-4">
            <p className="text-sm font-medium text-gray-800">{descripcion}</p>
            <div
                className={`flex h-24 items-center justify-center rounded-lg ${tipo === 'comprobante' ? 'bg-white ring-1 ring-gray-200' : 'bg-gray-50'}`}
            >
                {mostrado ? (
                    <img
                        src={mostrado}
                        alt={`Logo: ${descripcion}`}
                        className={`max-h-20 object-contain ${tipo === 'compacto' ? 'size-12' : 'max-w-[90%]'}`}
                    />
                ) : (
                    <span className="flex items-center gap-2">
                        <span className="flex size-8 items-center justify-center rounded-lg bg-brand-500 font-bold text-white">M</span>
                        {tipo !== 'compacto' && <span className="text-lg font-semibold text-secundario">MobilPro</span>}
                    </span>
                )}
            </div>
            <p className="text-xs text-gray-500">
                {vista ? 'Vista previa: todavía no se guardó.' : actual ? 'Logo personalizado.' : 'Predeterminado.'}
            </p>
            {(error ?? errores.logo) && <p className="text-xs text-red-600">{error ?? errores.logo}</p>}
            {puede && (
                <div className="flex flex-wrap gap-2">
                    <label className={`${botonSecundario} cursor-pointer`}>
                        <ImageUp className="size-4" /> Elegir
                        <input
                            type="file"
                            accept="image/png,image/jpeg,image/webp"
                            className="sr-only"
                            onChange={(e) => elegir(e.target.files?.[0] ?? null)}
                        />
                    </label>
                    {archivo && (
                        <button type="button" onClick={subir} disabled={enviando} className={botonPrimario}>
                            {actual ? 'Reemplazar' : 'Guardar'}
                        </button>
                    )}
                    {actual && !archivo && (
                        <button
                            type="button"
                            onClick={() => router.delete(route('panel.ajustes.logo.quitar', tipo), { preserveScroll: true })}
                            className={botonSecundario}
                        >
                            <Trash2 className="size-4" /> Predeterminado
                        </button>
                    )}
                </div>
            )}
        </div>
    );
}

// ------------------------------------------------------------------ Colores

const NOMBRES: Record<keyof Colores, [string, string]> = {
    principal: ['Principal', 'Botones, enlaces, menú activo y resaltados.'],
    secundario: ['Secundario', 'Textos de marca y fondos oscuros.'],
    acento: ['Acento', 'Detalles e indicadores destacados.'],
};

function ColoresMarca({ apariencia, puede }: { apariencia: Apariencia; puede: boolean }) {
    const { data, setData, put, processing, errors, isDirty, reset, setDefaults } = useForm<Colores>({ ...apariencia.colores });
    const originales = apariencia.originales;
    const sonOriginales = (Object.keys(originales) as (keyof Colores)[]).every(
        (k) => apariencia.colores[k].toLowerCase() === originales[k].toLowerCase(),
    );

    // Vista previa en vivo; al salir de la página vuelve lo guardado.
    useEffect(() => {
        aplicarTema(data, originales);
    }, [data, originales]);
    useEffect(() => () => aplicarTema(apariencia.colores, originales), [apariencia.colores, originales]);

    const guardar = (e: FormEvent) => {
        e.preventDefault();
        put(route('panel.ajustes.colores'), { preserveScroll: true, onSuccess: () => setDefaults() });
    };

    return (
        <Seccion
            titulo="Colores"
            ayuda="Los cambios se ven al instante como vista previa; se aplican a todos recién al guardar."
            resumen={isDirty ? 'Sin guardar' : sonOriginales ? 'Originales' : 'Personalizados'}
        >
            <form onSubmit={guardar} className="grid grid-cols-1 gap-6 lg:grid-cols-[1fr_18rem]">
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
                                    aria-invalid={!esColor(data[k])}
                                    className={`${inputClase} max-w-36 font-mono uppercase`}
                                />
                                {data[k].toLowerCase() !== originales[k].toLowerCase() && (
                                    <button
                                        type="button"
                                        onClick={() => setData(k, originales[k])}
                                        disabled={!puede}
                                        className="text-xs text-gray-500 underline"
                                    >
                                        Original
                                    </button>
                                )}
                            </span>
                            {!esColor(data[k]) && <span className="mt-1 block text-xs text-red-500">Formato #RRGGBB.</span>}
                        </Campo>
                    ))}
                    {puede && (
                        <div className="flex flex-wrap gap-2">
                            <button
                                type="submit"
                                disabled={processing || !isDirty || !(Object.values(data) as string[]).every(esColor)}
                                className={botonPrimario}
                            >
                                Guardar colores
                            </button>
                            <button type="button" onClick={() => reset()} disabled={!isDirty} className={botonSecundario}>
                                Descartar cambios
                            </button>
                            <button
                                type="button"
                                disabled={sonOriginales}
                                onClick={() =>
                                    router.delete(route('panel.ajustes.colores.restaurar'), {
                                        preserveScroll: true,
                                        onSuccess: () => {
                                            setData({ ...originales });
                                            setDefaults({ ...originales });
                                        },
                                    })
                                }
                                className={botonSecundario}
                            >
                                <RotateCcw className="size-4" /> Restaurar originales
                            </button>
                        </div>
                    )}
                </div>

                {/* Vista previa */}
                <div className="space-y-3 rounded-xl border border-gray-200 p-4" aria-label="Vista previa">
                    <p className="text-xs font-medium text-gray-500 uppercase">Vista previa</p>
                    <div className="rounded-lg bg-secundario px-3 py-2 text-sm font-semibold text-white">MobilPro</div>
                    <div className="menu-item menu-item-active">Opción activa del menú</div>
                    <div className="flex flex-wrap items-center gap-2">
                        <span className={botonPrimario}>Botón</span>
                        <span className="rounded-full bg-brand-50 px-2.5 py-0.5 text-xs font-medium text-brand-700">Etiqueta</span>
                        <span className="rounded-full bg-acento-suave px-2.5 py-0.5 text-xs font-medium text-acento">Acento</span>
                    </div>
                    <p className="text-sm text-brand-600 underline">Un enlace</p>
                    <p className="pt-1 text-xs text-gray-500">Colores de estado (no cambian):</p>
                    <div className="flex flex-wrap gap-1.5 text-xs font-medium">
                        <span className="rounded bg-green-50 px-2 py-0.5 text-green-700">Correcto</span>
                        <span className="rounded bg-amber-50 px-2 py-0.5 text-amber-700">Advertencia</span>
                        <span className="rounded bg-red-50 px-2 py-0.5 text-red-700">Error</span>
                        <span className="rounded bg-blue-50 px-2 py-0.5 text-blue-700">Información</span>
                    </div>
                </div>
            </form>
        </Seccion>
    );
}

// ------------------------------------------------------------------ Tipos de trabajo

function TiposTrabajoAjustes({ tipos, grupos, puede }: { tipos: TipoTrabajo[]; grupos: Record<string, string>; puede: boolean }) {
    const nuevo = useForm({ nombre: '', grupo: 'generales' });
    const activos = tipos.filter((t) => t.activo).length;

    return (
        <Seccion
            titulo="Tipos de trabajo"
            ayuda="Clasifican las órdenes (falla principal). Desactivar uno no lo borra de las órdenes que ya lo tienen."
            abierta={false}
            resumen={`${activos} activos de ${tipos.length}`}
        >
            <ul className="divide-y divide-gray-100 rounded-lg border border-gray-200">
                {tipos.map((t) => (
                    <FilaTipo key={t.id} tipo={t} grupos={grupos} puede={puede} />
                ))}
            </ul>
            {puede && (
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        nuevo.post(route('panel.ajustes.tipos.store'), { preserveScroll: true, onSuccess: () => nuevo.reset() });
                    }}
                    className="mt-3 flex flex-col gap-2 sm:flex-row sm:items-start"
                >
                    <Campo label="Nuevo tipo" error={nuevo.errors.nombre} className="flex-1">
                        <input
                            value={nuevo.data.nombre}
                            onChange={(e) => nuevo.setData('nombre', e.target.value)}
                            maxLength={80}
                            className={inputClase}
                        />
                    </Campo>
                    <Campo label="Grupo" error={nuevo.errors.grupo} className="sm:w-44">
                        <SelectGrupo valor={nuevo.data.grupo} grupos={grupos} onChange={(v) => nuevo.setData('grupo', v)} />
                    </Campo>
                    <button type="submit" disabled={nuevo.processing || nuevo.data.nombre.trim().length < 3} className={`${botonPrimario} sm:mt-7`}>
                        Agregar
                    </button>
                </form>
            )}
        </Seccion>
    );
}

function SelectGrupo({
    valor,
    grupos,
    onChange,
    disabled = false,
}: {
    valor: string;
    grupos: Record<string, string>;
    onChange: (v: string) => void;
    disabled?: boolean;
}) {
    return (
        <select value={valor} onChange={(e) => onChange(e.target.value)} disabled={disabled} aria-label="Grupo" className={`${inputClase} h-9`}>
            {Object.entries(grupos).map(([v, t]) => (
                <option key={v} value={v}>
                    {t}
                </option>
            ))}
        </select>
    );
}

function FilaTipo({ tipo, grupos, puede }: { tipo: TipoTrabajo; grupos: Record<string, string>; puede: boolean }) {
    const { data, setData, put, processing, errors, isDirty } = useForm({
        nombre: tipo.nombre,
        activo: tipo.activo,
        orden: tipo.orden,
        grupo: tipo.grupo,
    });
    const guardar = (cambios?: Partial<typeof data>) => {
        if (cambios) {
            setData({ ...data, ...cambios });
        }
        router.put(route('panel.ajustes.tipos.update', tipo.id), { ...data, ...cambios }, { preserveScroll: true });
    };
    return (
        <li className="grid grid-cols-[1fr_auto] items-center gap-2 px-3 py-2 sm:grid-cols-[1fr_10rem_5rem_auto_auto]">
            <div>
                <input
                    value={data.nombre}
                    onChange={(e) => setData('nombre', e.target.value)}
                    disabled={!puede}
                    aria-label="Nombre del tipo"
                    className={`${inputClase} h-9 ${data.activo ? '' : 'text-gray-400 line-through'}`}
                />
                {errors.nombre && <span className="text-xs text-red-500">{errors.nombre}</span>}
                <span className="text-xs text-gray-500">{tipo.ordenes === 1 ? '1 orden' : `${tipo.ordenes} órdenes`}</span>
            </div>
            <div className="hidden sm:block">
                <SelectGrupo valor={data.grupo} grupos={grupos} onChange={(v) => setData('grupo', v)} disabled={!puede} />
            </div>
            <input
                type="number"
                min={0}
                max={9999}
                value={data.orden}
                onChange={(e) => setData('orden', Number(e.target.value))}
                disabled={!puede}
                aria-label="Posición"
                title="Posición en la lista"
                className={`${inputClase} hidden h-9 sm:block`}
            />
            <label className="flex items-center gap-1.5 text-xs text-gray-700">
                <input
                    type="checkbox"
                    checked={data.activo}
                    disabled={!puede || processing}
                    onChange={(e) => guardar({ activo: e.target.checked })}
                    className="size-4 rounded"
                />
                Activo
            </label>
            {puede && isDirty && (
                <button
                    type="button"
                    onClick={() => put(route('panel.ajustes.tipos.update', tipo.id), { preserveScroll: true })}
                    className={`${botonPrimario} col-span-2 sm:col-span-1`}
                >
                    Guardar
                </button>
            )}
        </li>
    );
}

// ------------------------------------------------------------------ Medios de pago (etapa 17A)

function MediosPagoAjustes({ medios, puede, recargos, base }: { medios: MedioPagoAjuste[]; puede: boolean; recargos: boolean; base: 'real' | 'demo' }) {
    const nuevo = useForm({ nombre: '' });
    const activos = medios.filter((m) => m.activo).length;
    return (
        <Seccion
            titulo="Medios de pago"
            ayuda="Se ofrecen al cobrar ventas y órdenes. Los del sistema no se desactivan; ninguno se borra para no perder el historial. El recargo (%) se suma al cobrar una orden con ese medio."
            abierta={false}
            resumen={`${activos} activos de ${medios.length}`}
        >
            {base === 'demo' && (
                <p className="mb-3 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-900">
                    Simulación activa: estos son los medios de pago y recargos de la base demo. Los de la base real no se modifican.
                </p>
            )}
            <ul className="divide-y divide-gray-100 rounded-lg border border-gray-200">
                {medios.map((m) => (
                    <FilaMedio key={m.id} medio={m} puede={puede} recargos={recargos} />
                ))}
            </ul>
            {puede && (
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        nuevo.post(route('panel.ajustes.medios.store'), { preserveScroll: true, onSuccess: () => nuevo.reset() });
                    }}
                    className="mt-3 flex flex-col gap-2 sm:flex-row sm:items-start"
                >
                    <Campo label="Nuevo medio de pago" error={nuevo.errors.nombre} className="flex-1">
                        <input
                            value={nuevo.data.nombre}
                            onChange={(e) => nuevo.setData('nombre', e.target.value)}
                            maxLength={60}
                            placeholder="Ej.: Mercado Pago"
                            className={inputClase}
                        />
                    </Campo>
                    <button type="submit" disabled={nuevo.processing || nuevo.data.nombre.trim().length < 3} className={`${botonPrimario} sm:mt-7`}>
                        Agregar
                    </button>
                </form>
            )}
        </Seccion>
    );
}

function FilaMedio({ medio, puede, recargos }: { medio: MedioPagoAjuste; puede: boolean; recargos: boolean }) {
    const { data, setData, put, processing, errors, isDirty } = useForm({
        nombre: medio.nombre,
        activo: medio.activo,
        orden: medio.orden,
        recargo_porcentaje: medio.recargo_porcentaje ?? '0',
    });
    const err = errors as Record<string, string | undefined>;
    return (
        <li className="grid grid-cols-[1fr_auto] items-center gap-2 px-3 py-2 sm:grid-cols-[1fr_5rem_6rem_auto_auto]">
            <div>
                <input
                    value={data.nombre}
                    onChange={(e) => setData('nombre', e.target.value)}
                    disabled={!puede}
                    aria-label="Nombre del medio de pago"
                    className={`${inputClase} h-9 ${data.activo ? '' : 'text-gray-400 line-through'}`}
                />
                {err.nombre && <span className="text-xs text-red-500">{err.nombre}</span>}
                {err.activo && <span className="text-xs text-red-500">{err.activo}</span>}
                {medio.sistema && <span className="text-xs text-gray-500">Del sistema</span>}
            </div>
            <input
                type="number"
                min={0}
                max={9999}
                value={data.orden}
                onChange={(e) => setData('orden', Number(e.target.value))}
                disabled={!puede}
                aria-label="Posición"
                title="Posición en la lista"
                className={`${inputClase} hidden h-9 sm:block`}
            />
            <div className="flex items-center gap-1" title="Recargo que se suma al cobrar una orden con este medio">
                <input
                    type="number"
                    min={0}
                    max={100}
                    step="0.01"
                    inputMode="decimal"
                    value={data.recargo_porcentaje}
                    onChange={(e) => setData('recargo_porcentaje', soloImporte(e.target.value))}
                    disabled={!puede || !recargos}
                    aria-label="Recargo en porcentaje"
                    className={`${inputClase} h-9`}
                />
                <span className="text-xs text-gray-500">%</span>
                {err.recargo_porcentaje && <span className="text-xs text-red-500">{err.recargo_porcentaje}</span>}
            </div>
            <label className="flex items-center gap-1.5 text-xs text-gray-700">
                <input
                    type="checkbox"
                    checked={data.activo}
                    disabled={!puede || processing || medio.sistema}
                    onChange={(e) =>
                        router.put(route('panel.ajustes.medios.update', medio.id), { ...data, activo: e.target.checked }, { preserveScroll: true })
                    }
                    className="size-4 rounded"
                />
                Activo
            </label>
            {puede && isDirty && (
                <button
                    type="button"
                    onClick={() => put(route('panel.ajustes.medios.update', medio.id), { preserveScroll: true })}
                    className={`${botonPrimario} col-span-2 sm:col-span-1`}
                >
                    Guardar
                </button>
            )}
        </li>
    );
}

// ------------------------------------------------------------------ Teléfonos y WhatsApp (correcciones funcionales)

/** Vista previa local de la normalización (la regla que vale es la del servidor). */
function previsualizar(numero: string, r: ReglasTelefonos): string {
    const limpio = numero.trim();
    if (!limpio) return '';
    let d = limpio.replace(/\D/g, '');
    let internacional = limpio.startsWith('+') || d.startsWith('00');
    if (d.startsWith('00')) d = d.slice(2);
    const cc = r.codigo_pais;
    const n = Number(r.digitos_nacionales);
    const m = r.prefijo_movil_internacional;
    if (!internacional && cc && d.startsWith(cc)) {
        const resto = d.slice(cc.length);
        if (resto.length === n || (m && resto.length === n + m.length && resto.startsWith(m))) internacional = true;
    }
    let nac = d;
    if (internacional) {
        if (!cc || !d.startsWith(cc)) return d.length >= 8 && d.length <= 15 ? `+${d} (otro país)` : 'No válido';
        nac = d.slice(cc.length);
        if (m && nac.startsWith(m) && nac.length === n + m.length) nac = nac.slice(m.length);
    } else if (r.prefijo_nacional && nac.startsWith(r.prefijo_nacional)) {
        nac = nac.slice(r.prefijo_nacional.length);
    }
    const q = r.prefijo_movil_local;
    if (q && nac.length === n + q.length) {
        for (const a of [2, 3, 4]) {
            if (nac.slice(a, a + q.length) === q) {
                nac = nac.slice(0, a) + nac.slice(a + q.length);
                break;
            }
        }
    }
    if (nac.length < n) return 'Incompleto';
    if (nac.length > n || nac.startsWith('0')) return 'No válido';
    return `+${cc}${r.asumir_movil ? m : ''}${nac}`;
}

function TelefonosAjustes({ reglas, puede }: { reglas: ReglasTelefonos; puede: boolean }) {
    const { paises, ...inicial } = reglas;
    const { data, setData, put, processing, errors, isDirty } = useForm(inicial);
    const [prueba, setPrueba] = useState('2616350112');
    const err = errors as Record<string, string | undefined>;
    const campoTexto = (clave: 'codigo_pais' | 'prefijo_nacional' | 'prefijo_movil_internacional' | 'prefijo_movil_local', label: string, ayuda: string) => (
        <Campo label={label} error={err[clave]}>
            <input
                value={data[clave]}
                onChange={(e) => setData(clave, e.target.value.replace(/\D/g, '').slice(0, clave === 'codigo_pais' ? 3 : 2))}
                inputMode="numeric"
                disabled={!puede}
                className={inputClase}
            />
            <span className="text-xs text-gray-500">{ayuda}</span>
        </Campo>
    );
    return (
        <Seccion
            titulo="Teléfonos y WhatsApp"
            ayuda="Cómo se normalizan los números de los clientes. El número se guarda tal como se cargó; el formato internacional se usa para llamar y abrir WhatsApp."
            abierta={false}
            resumen={`${paises[data.pais] ?? data.pais} · +${data.codigo_pais}`}
        >
            <form
                onSubmit={(e: FormEvent) => {
                    e.preventDefault();
                    put(route('panel.ajustes.telefonos'), { preserveScroll: true });
                }}
                className="space-y-3"
            >
                <div className="grid gap-3 sm:grid-cols-3">
                    <Campo label="País" error={err.pais}>
                        <select value={data.pais} onChange={(e) => setData('pais', e.target.value)} disabled={!puede} className={inputClase}>
                            {Object.entries(paises).map(([k, v]) => (
                                <option key={k} value={k}>
                                    {v}
                                </option>
                            ))}
                        </select>
                    </Campo>
                    {campoTexto('codigo_pais', 'Código de país', 'Argentina: 54')}
                    {campoTexto('prefijo_nacional', 'Prefijo nacional', 'Se quita al principio (Argentina: 0)')}
                    {campoTexto('prefijo_movil_internacional', 'Prefijo móvil internacional', 'Va después del código de país (Argentina: 9)')}
                    {campoTexto('prefijo_movil_local', 'Prefijo móvil local', 'Se quita después del área (Argentina: 15)')}
                    <Campo label="Dígitos del número nacional" error={err.digitos_nacionales}>
                        <input
                            type="number"
                            min={6}
                            max={13}
                            value={data.digitos_nacionales}
                            onChange={(e) => setData('digitos_nacionales', Number(e.target.value))}
                            disabled={!puede}
                            className={inputClase}
                        />
                        <span className="text-xs text-gray-500">Área + número (Argentina: 10)</span>
                    </Campo>
                </div>
                <label className="flex items-center gap-2 text-sm text-gray-700">
                    <input
                        type="checkbox"
                        checked={data.asumir_movil}
                        onChange={(e) => setData('asumir_movil', e.target.checked)}
                        disabled={!puede}
                        className="size-4 rounded"
                    />
                    Tratar como celulares los teléfonos escritos sin 15 ni 9 (agrega el prefijo móvil; los contactos de WhatsApp siempre son celulares)
                </label>
                <Campo label="Dirección de WhatsApp" error={err.whatsapp_url}>
                    <input value={data.whatsapp_url} onChange={(e) => setData('whatsapp_url', e.target.value)} disabled={!puede} className={inputClase} />
                </Campo>
                <div className="rounded-lg bg-gray-50 px-3 py-2 text-sm">
                    <label className="flex flex-col gap-1 sm:flex-row sm:items-center sm:gap-3">
                        <span className="text-gray-600">Probar un número:</span>
                        <input value={prueba} onChange={(e) => setPrueba(e.target.value)} className={`${inputClase} h-9 sm:w-56`} aria-label="Número de prueba" />
                        <span className="font-mono font-medium text-gray-900">{previsualizar(prueba, { ...data, paises })}</span>
                    </label>
                </div>
                {puede && (
                    <button type="submit" disabled={processing || !isDirty} className={botonPrimario}>
                        Guardar reglas
                    </button>
                )}
            </form>
        </Seccion>
    );
}

// ------------------------------------------------------------------ Ajustes avanzados (etapa 15; horario por día, etapa 21.6)

const NOMBRES_DIAS: [number, string][] = [
    [1, 'Lunes'],
    [2, 'Martes'],
    [3, 'Miércoles'],
    [4, 'Jueves'],
    [5, 'Viernes'],
    [6, 'Sábado'],
    [7, 'Domingo'],
];
const CORTOS = ['', 'Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'];

/** «Lun a Vie 10:30–19:00 · Sáb 10:30–15:00»: agrupa días seguidos con la misma franja. */
function resumenHorarios(semana: Record<string, FranjaDia>): string {
    const partes: string[] = [];
    let desde = 0;
    for (let d = 1; d <= 8; d++) {
        const actual = d <= 7 ? semana[d] ?? semana[String(d)] ?? null : null;
        const previa = desde ? semana[desde] ?? semana[String(desde)] ?? null : null;
        const igual = previa && actual && previa.apertura === actual.apertura && previa.cierre === actual.cierre;
        if (desde && !igual) {
            const hasta = d - 1;
            const dias = hasta === desde ? CORTOS[desde] : `${CORTOS[desde]} a ${CORTOS[hasta]}`;
            partes.push(`${dias} ${previa!.apertura}–${previa!.cierre}`);
            desde = 0;
        }
        if (!desde && actual) desde = d;
    }
    return partes.length ? partes.join(' · ') : 'Cerrado todos los días';
}

function AjustesAvanzados({ negocio, puede }: { negocio: DatosNegocio; puede: boolean }) {
    const h = negocio.horarios;
    const semanaInicial = (): Record<string, DiaForm> =>
        Object.fromEntries(
            NOMBRES_DIAS.map(([n]) => {
                const f = h.semana[n] ?? h.semana[String(n)] ?? null;
                return [String(n), { abierto: f !== null, apertura: f?.apertura ?? '', cierre: f?.cierre ?? '' }];
            }),
        );
    const { data, setData, put, processing, errors } = useForm({
        nombre_comercial: negocio.nombre_comercial,
        terminos_url: negocio.terminos_url ?? '',
        semana: semanaInicial(),
        no_laborables: h.no_laborables,
    });
    const [feriado, setFeriado] = useState('');
    const err = errors as Record<string, string | undefined>;
    const errorFeriado = Object.entries(err).find(([k]) => k.startsWith('no_laborables'))?.[1];
    const conErrores = Object.keys(err).length > 0;
    const cambiarDia = (n: number, cambio: Partial<DiaForm>) =>
        setData('semana', { ...data.semana, [String(n)]: { ...data.semana[String(n)], ...cambio } });

    return (
        <Seccion
            titulo="Ajustes avanzados"
            ayuda="Nombre comercial, horarios y términos y condiciones: la entrega estimada usa los horarios al recibir equipos."
            abierta={false}
            conError={conErrores}
            resumen={h.configurado ? `${resumenHorarios(h.semana)}${h.inicial ? ' (inicial, sin guardar)' : ''}` : 'Sin horario configurado'}
        >
            <form
                onSubmit={(e: FormEvent) => {
                    e.preventDefault();
                    put(route('panel.ajustes.negocio'), { preserveScroll: true });
                }}
                className="space-y-4"
            >
                <Campo label="Nombre comercial" ayuda="Aparece en la imagen de la orden que se manda por WhatsApp." error={err.nombre_comercial}>
                    <input
                        value={data.nombre_comercial}
                        onChange={(e) => setData('nombre_comercial', e.target.value)}
                        maxLength={80}
                        disabled={!puede}
                        className={inputClase}
                    />
                </Campo>
                <Campo
                    label="Términos y condiciones (dirección)"
                    ayuda="Se enlaza desde la orden y el comprobante, y se imprime completa. MobilPro no redacta su contenido."
                    error={err.terminos_url}
                >
                    <input
                        type="url"
                        value={data.terminos_url}
                        onChange={(e) => setData('terminos_url', e.target.value)}
                        maxLength={500}
                        placeholder="https://ejemplo.com/terminos"
                        disabled={!puede}
                        className={inputClase}
                    />
                </Campo>
                <div>
                    <h4 className="mb-1 text-sm font-semibold text-gray-800">Horarios del negocio</h4>
                    {h.inicial && (
                        <p className="mb-2 rounded-lg bg-blue-50 px-3 py-2 text-xs text-blue-800">
                            Este es el horario inicial y ya se usa para la entrega estimada. Revisalo y guardalo para confirmarlo.
                        </p>
                    )}
                    <div className="divide-y divide-gray-100 rounded-lg border border-gray-200">
                        {NOMBRES_DIAS.map(([n, nombre]) => {
                            const dia = data.semana[String(n)];
                            const eA = err[`semana.${n}.apertura`];
                            const eC = err[`semana.${n}.cierre`];
                            return (
                                <div key={n} className="flex flex-wrap items-center gap-x-3 gap-y-1 px-3 py-2">
                                    <label className="flex w-32 items-center gap-2 text-sm font-medium text-gray-800">
                                        <input
                                            type="checkbox"
                                            checked={dia.abierto}
                                            disabled={!puede}
                                            onChange={(e) => cambiarDia(n, { abierto: e.target.checked })}
                                            className="size-4 rounded"
                                        />
                                        {nombre}
                                    </label>
                                    {dia.abierto ? (
                                        <div className="flex items-center gap-2">
                                            <input
                                                type="time"
                                                value={dia.apertura}
                                                aria-label={`Apertura del ${nombre.toLowerCase()}`}
                                                aria-invalid={!!eA}
                                                onChange={(e) => cambiarDia(n, { apertura: e.target.value })}
                                                disabled={!puede}
                                                className={`${inputClase} h-9 w-32 ${eA ? 'border-red-400' : ''}`}
                                            />
                                            <span className="text-sm text-gray-500">a</span>
                                            <input
                                                type="time"
                                                value={dia.cierre}
                                                aria-label={`Cierre del ${nombre.toLowerCase()}`}
                                                aria-invalid={!!eC}
                                                onChange={(e) => cambiarDia(n, { cierre: e.target.value })}
                                                disabled={!puede}
                                                className={`${inputClase} h-9 w-32 ${eC ? 'border-red-400' : ''}`}
                                            />
                                        </div>
                                    ) : (
                                        <span className="text-sm text-gray-500">Cerrado</span>
                                    )}
                                    {(eA || eC) && <p className="w-full text-xs text-red-500 sm:pl-35">{eA ?? eC}</p>}
                                </div>
                            );
                        })}
                    </div>
                </div>
                <div>
                    <p className="mb-2 text-sm font-medium text-gray-700">Días no laborables (feriados, vacaciones)</p>
                    <div className="flex flex-wrap items-center gap-2">
                        {data.no_laborables.map((f) => (
                            <span key={f} className="inline-flex items-center gap-1 rounded-full bg-gray-100 px-3 py-1 text-xs text-gray-700">
                                {f.split('-').reverse().join('/')}
                                {puede && (
                                    <button
                                        type="button"
                                        onClick={() =>
                                            setData(
                                                'no_laborables',
                                                data.no_laborables.filter((x) => x !== f),
                                            )
                                        }
                                        aria-label={`Quitar ${f}`}
                                        className="text-gray-500 hover:text-red-600"
                                    >
                                        ✕
                                    </button>
                                )}
                            </span>
                        ))}
                        {puede && (
                            <>
                                <input
                                    type="date"
                                    value={feriado}
                                    onChange={(e) => setFeriado(e.target.value)}
                                    aria-label="Día no laborable"
                                    className={`${inputClase} h-9 w-44`}
                                />
                                <button
                                    type="button"
                                    disabled={!feriado || data.no_laborables.includes(feriado)}
                                    onClick={() => {
                                        setData('no_laborables', [...data.no_laborables, feriado].sort());
                                        setFeriado('');
                                    }}
                                    className={botonSecundario}
                                >
                                    Agregar
                                </button>
                            </>
                        )}
                    </div>
                    {errorFeriado && <p className="mt-1 text-xs text-red-500">{errorFeriado}</p>}
                </div>
                <p className="text-xs text-gray-500">
                    Con todos los días cerrados no hay horario: la entrega «en N días hábiles» cuenta de lunes a viernes y la hora se elige a mano.
                </p>
                {puede && (
                    <div className="flex justify-end">
                        <button type="submit" disabled={processing} className={botonPrimario}>
                            Guardar
                        </button>
                    </div>
                )}
            </form>
        </Seccion>
    );
}
