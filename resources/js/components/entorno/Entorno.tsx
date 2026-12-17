/**
 * Base en la que se trabaja: indicadores permanentes (DEMO en violeta, PRUEBA en naranja) y selector de Preferencias.
 */
import { Link, router, usePage } from '@inertiajs/react';
import { Copy, CopyCheck, Database, FlaskConical } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { botonSecundario } from '@/components/clientes/ui';

export type ClaveEntorno = 'produccion' | 'demo' | 'prueba';
export type Bases = {
    /** La de todo el sistema. */
    sistema: ClaveEntorno;
    /** La elegida solo para esta cuenta; null = la del sistema. */
    propia: ClaveEntorno | null;
    opciones: {
        clave: ClaveEntorno;
        nombre: string;
        disponible: boolean;
        pendientes: number;
    }[];
    /** Fecha de la última copia de la real. */
    copia: string | null;
};

const AVISOS = {
    demo: {
        titulo: 'BASE DEMO',
        texto: 'Datos ficticios: nada de lo que hagas acá cambia los datos reales.',
        impreso: 'DEMO · DATOS FICTICIOS · SIN VALIDEZ',
        franja: 'bg-fuchsia-700',
        marco: 'border-fuchsia-700',
        letra: 'text-fuchsia-700',
    },
    prueba: {
        titulo: 'BASE DE PRUEBA',
        texto: 'Es una copia: lo que cargues acá no queda en el sistema real. Los clientes y sus teléfonos sí son reales.',
        impreso: 'PRUEBA · SIN VALIDEZ',
        franja: 'bg-orange-700',
        marco: 'border-orange-700',
        letra: 'text-orange-700',
    },
};

const avisoDe = (clave: ClaveEntorno | undefined) =>
    clave === 'demo' || clave === 'prueba' ? AVISOS[clave] : null;

/** Aviso fijo y marco de toda la pantalla fuera de PRODUCCIÓN. */
export function AvisoDemo() {
    const { entorno, simulacion } = usePage().props;
    const aviso = avisoDe(entorno?.clave);
    if (!aviso) return null;
    return (
        <>
            <div
                role="status"
                className={`flex flex-wrap items-center justify-center gap-x-3 gap-y-1 px-4 py-1.5 text-center text-sm text-white print:hidden ${aviso.franja}`}
            >
                <strong className="tracking-widest">
                    {aviso.titulo}
                    {simulacion?.copia && ` · copia del ${simulacion.copia}`}
                </strong>
                <span>
                    {simulacion?.activa
                        ? aviso.texto
                        : 'Esta pantalla muestra la configuración real del negocio.'}
                </span>
                {entorno.puede_cambiar && (
                    <Link
                        href={route('panel.ajustes.preferencias')}
                        className="font-semibold underline"
                    >
                        Cambiar de base
                    </Link>
                )}
            </div>
            <div
                aria-hidden
                className={`pointer-events-none fixed inset-0 z-[60] border-4 print:hidden ${aviso.marco}`}
            />
        </>
    );
}

/** Para las pantallas sin menú (comprobantes): también sale impresa. */
export function MarcaDemo() {
    const aviso = avisoDe(usePage().props.entorno?.clave);
    if (!aviso) return null;
    return (
        <p
            className={`mx-auto mb-3 max-w-3xl border-2 p-1 text-center font-bold ${aviso.marco} ${aviso.letra}`}
        >
            {aviso.impreso}
        </p>
    );
}

const OPCIONES: Record<
    ClaveEntorno,
    { texto: string; icono: typeof Database; elegida: string }
> = {
    produccion: {
        texto: 'Los datos reales del negocio.',
        icono: Database,
        elegida: 'border-green-600 bg-green-50 text-green-900',
    },
    demo: {
        texto: 'Datos ficticios.',
        icono: FlaskConical,
        elegida: 'border-fuchsia-700 bg-fuchsia-50 text-fuchsia-900',
    },
    prueba: {
        texto: 'Copia de la real.',
        icono: CopyCheck,
        elegida: 'border-orange-700 bg-orange-50 text-orange-900',
    },
};

export function SelectorEntorno({ bases }: { bases: Bases }) {
    const { errors } = usePage().props as { errors?: Record<string, string> };
    const [ocupado, setOcupado] = useState<'cambio' | 'copia' | null>(null);
    const nombre = (clave: ClaveEntorno) =>
        bases.opciones.find((o) => o.clave === clave)?.nombre ?? clave;
    const enUso = (que: 'cambio' | 'copia') => ({
        preserveScroll: true,
        onStart: () => setOcupado(que),
        onFinish: () => setOcupado(null),
    });

    const elegir = (
        alcance: 'propio' | 'sistema',
        entorno: ClaveEntorno | null,
    ) => {
        if (
            alcance === 'sistema' &&
            entorno &&
            !window.confirm(
                entorno === 'produccion'
                    ? '¿Volver todo el sistema a PRODUCCIÓN?\n\nTodos vuelven a trabajar con los datos reales. Lo que cargaron en la otra base no se pasa.'
                    : `¿Poner todo el sistema en ${nombre(entorno)}?\n\nTodo el personal va a trabajar en esa base: las órdenes, ventas y cobros que carguen NO quedan en el sistema real ni se pasan después.`,
            )
        ) {
            return;
        }
        router.put(
            route('panel.ajustes.simulacion'),
            { alcance, entorno },
            enUso('cambio'),
        );
    };
    const copiar = () => {
        if (
            bases.copia &&
            !window.confirm(
                `¿Volver a copiar la base real?\n\nSe borra todo lo cargado en PRUEBA desde el ${bases.copia}.`,
            )
        )
            return;
        router.post(
            route('panel.ajustes.simulacion.copia'),
            {},
            enUso('copia'),
        );
    };
    const boton = (actual: boolean, elegida: string) =>
        `flex min-h-16 items-center gap-3 rounded-xl border-2 p-3 text-left ${actual ? elegida : 'border-gray-200 bg-white hover:bg-gray-50 disabled:opacity-50'}`;

    const grupo = (
        alcance: 'propio' | 'sistema',
        actual: ClaveEntorno | null,
    ) =>
        bases.opciones.map((o) => {
            const { texto, icono: Icono, elegida } = OPCIONES[o.clave];
            return (
                <button
                    key={o.clave}
                    type="button"
                    aria-pressed={actual === o.clave}
                    disabled={
                        ocupado !== null || actual === o.clave || !o.disponible
                    }
                    onClick={() => elegir(alcance, o.clave)}
                    className={boton(actual === o.clave, elegida)}
                >
                    <Icono className="size-5 shrink-0" aria-hidden />
                    <span>
                        <span className="block font-bold">{o.nombre}</span>
                        <span className="text-xs">
                            {o.disponible ? texto : 'No disponible.'}
                        </span>
                    </span>
                </button>
            );
        });

    return (
        <div className="space-y-5 text-sm text-gray-700">
            <div>
                <h3 className="font-semibold text-gray-900">
                    Para todo el sistema
                </h3>
                <p className="mb-2 text-xs text-gray-500">
                    La que usan todas las personas. Al cambiarla, a cada una se
                    le recarga MobilPro.
                </p>
                <div
                    role="group"
                    aria-label="Base de todo el sistema"
                    className="grid gap-2 sm:grid-cols-3"
                >
                    {grupo('sistema', bases.sistema)}
                </div>
            </div>
            <div>
                <h3 className="font-semibold text-gray-900">Solo para mí</h3>
                <p className="mb-2 text-xs text-gray-500">
                    Manda sobre la anterior, en todos tus equipos. A los demás
                    no les cambia nada.
                </p>
                <div
                    role="group"
                    aria-label="Base solo para mí"
                    className="grid gap-2 sm:grid-cols-2"
                >
                    <button
                        type="button"
                        aria-pressed={bases.propia === null}
                        disabled={ocupado !== null || bases.propia === null}
                        onClick={() => elegir('propio', null)}
                        className={boton(
                            bases.propia === null,
                            'border-brand-500 bg-brand-50 text-brand-700',
                        )}
                    >
                        <span>
                            <span className="block font-bold">
                                La del sistema
                            </span>
                            <span className="text-xs">
                                Ahora: {nombre(bases.sistema)}.
                            </span>
                        </span>
                    </button>
                    {grupo('propio', bases.propia)}
                </div>
            </div>
            {errors?.entorno && (
                <p role="alert" className="text-red-600">
                    {errors.entorno}
                </p>
            )}
            <div className="rounded-xl border border-gray-200 p-3">
                <h3 className="font-semibold text-gray-900">Base PRUEBA</h3>
                <p className="mb-2 text-xs text-gray-500">
                    {bases.copia
                        ? `Última copia: ${bases.copia}. `
                        : 'Todavía no hay copia. '}
                    Trae todo lo de la real, con clientes, órdenes, caja y
                    fotos. La real no se modifica.
                </p>
                <button
                    type="button"
                    disabled={ocupado !== null || bases.sistema === 'prueba'}
                    onClick={copiar}
                    className={botonSecundario}
                >
                    <Copy className="size-4" aria-hidden />
                    {ocupado === 'copia'
                        ? 'Copiando, no cierres esta pantalla…'
                        : bases.copia
                          ? 'Volver a copiar la real'
                          : 'Crear copia de la real'}
                </button>
                {bases.sistema === 'prueba' && (
                    <p className="mt-2 text-xs text-amber-800">
                        No se puede volver a copiar mientras todo el sistema
                        trabaja en PRUEBA.
                    </p>
                )}
                {errors?.copia && (
                    <p role="alert" className="mt-2 text-red-600">
                        {errors.copia}
                    </p>
                )}
            </div>
            {bases.opciones
                .filter((o) => o.pendientes > 0)
                .map((o) => (
                    <p
                        key={o.clave}
                        className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-amber-800"
                    >
                        La base {o.nombre} está desactualizada (
                        {o.pendientes === 1
                            ? 'falta 1 migración'
                            : `faltan ${o.pendientes} migraciones`}
                        ): algunas funciones de PRODUCCIÓN no aparecen.{' '}
                        {o.clave === 'prueba' ? (
                            'Se arregla volviendo a copiar.'
                        ) : (
                            <>
                                El detalle se ve con{' '}
                                <code>php artisan demo:verificar</code>.
                            </>
                        )}
                    </p>
                ))}
            {!bases.opciones.find((o) => o.clave === 'demo')?.disponible && (
                <p className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-amber-800">
                    La base DEMO no está disponible. Se prepara con{' '}
                    <code>php artisan demo:preparar</code> y{' '}
                    <code>php artisan demo:cargar</code>.
                </p>
            )}
        </div>
    );
}
