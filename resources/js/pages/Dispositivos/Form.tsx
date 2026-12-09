/**
 * Alta / edición de un dispositivo del catálogo (/panel/dispositivos/nuevo y /{id}/editar).
 * Marca existente o nueva, modelo comercial, códigos técnicos y observaciones.
 *
 * Lo renderiza DispositivoController; la validación está en DispositivoRequest
 * (no permite duplicar un modelo de la marca, ni escrito distinto, ni reutilizar un código).
 */
import { Link, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import { route } from 'ziggy-js';
import AdminLayout from '@/layouts/AdminLayout';

type Props = {
    /** null = dispositivo nuevo. */
    dispositivo: {
        id: number;
        marca_id: number;
        modelo: string;
        codigos: string[];
        observaciones: string | null;
        activo: boolean; // automático: true si algún módulo lo usa
        articulos: number; // módulos del inventario que lo usan
        /** P01 v3: tipo de equipo (celular, tablet, reloj…); null = se deduce del modelo. */
        tipo_equipo?: string | null;
    } | null;
    marcas: { id: number; nombre: string }[];
    /** P01 v3: tipos de equipo, incluidos los ocultos en recepción. */
    tipos?: { clave: string; nombre: string }[];
};

const inputClase =
    'h-10 w-full rounded-lg border border-gray-300 bg-white px-3 text-sm text-gray-700 shadow-theme-xs focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 focus:outline-none';

export default function Form({ dispositivo, marcas, tipos = [] }: Props) {
    const { flash } = usePage().props;
    // Texto que se está escribiendo en "Agregar código" (todavía no está en la lista).
    const [codigoNuevo, setCodigoNuevo] = useState('');

    // marca_id vacío ('') = "Nueva marca…": se usa marca_nueva.
    const { data, setData, post, put, processing, errors } = useForm({
        marca_id: dispositivo?.marca_id ?? ('' as number | ''),
        marca_nueva: '',
        modelo: dispositivo?.modelo ?? '',
        codigos: dispositivo?.codigos ?? ([] as string[]),
        observaciones: dispositivo?.observaciones ?? '',
        tipo_equipo: dispositivo?.tipo_equipo ?? '',
    });

    const err = errors as Record<string, string | undefined>;
    // Laravel devuelve errores como "codigos" o "codigos.2": se muestra el primero que aparezca.
    const errorCodigos = Object.entries(err).find(([k]) => k.startsWith('codigos'))?.[1];

    /** Pasa el código escrito a la lista (normalizado: sin espacios y en mayúsculas, sin repetir). */
    const agregarCodigo = () => {
        const codigo = codigoNuevo.replace(/\s+/g, '').toUpperCase();
        if (codigo !== '' && !data.codigos.includes(codigo)) {
            setData('codigos', [...data.codigos, codigo]);
        }
        setCodigoNuevo('');
    };

    /** Envía a store (nuevo) o update (edición). */
    const enviar = (e: FormEvent) => {
        e.preventDefault();
        if (dispositivo) {
            put(route('panel.dispositivos.update', dispositivo.id), { preserveScroll: true });
        } else {
            post(route('panel.dispositivos.store'));
        }
    };

    return (
        <AdminLayout title={dispositivo ? 'Editar dispositivo' : 'Nuevo dispositivo'}>
            <form onSubmit={enviar} className="max-w-3xl space-y-6" noValidate>
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <Link href={route('panel.dispositivos.index')} className="text-sm text-gray-500 hover:text-gray-700">
                        ← Volver al catálogo
                    </Link>
                    {flash.success && <p className="rounded-lg bg-green-50 px-3 py-1.5 text-sm text-green-700">{flash.success}</p>}
                </div>

                <section className="space-y-5 rounded-2xl border border-gray-200 bg-white p-5 md:p-6">
                    <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                        <label className="block">
                            <span className="mb-1.5 block text-sm font-medium text-gray-700">Marca</span>
                            <select
                                value={data.marca_id}
                                onChange={(e) => setData('marca_id', e.target.value === '' ? '' : Number(e.target.value))}
                                className={inputClase}
                            >
                                <option value="">Nueva marca…</option>
                                {marcas.map((m) => (
                                    <option key={m.id} value={m.id}>
                                        {m.nombre}
                                    </option>
                                ))}
                            </select>
                            {err.marca_id && <span className="mt-1 block text-xs text-red-500">{err.marca_id}</span>}
                        </label>

                        {/* Solo se pide el nombre si se eligió "Nueva marca…". */}
                        {data.marca_id === '' && (
                            <label className="block">
                                <span className="mb-1.5 block text-sm font-medium text-gray-700">Nombre de la marca nueva</span>
                                <input value={data.marca_nueva} onChange={(e) => setData('marca_nueva', e.target.value)} className={inputClase} />
                                {err.marca_nueva && <span className="mt-1 block text-xs text-red-500">{err.marca_nueva}</span>}
                            </label>
                        )}

                        <label className="block md:col-span-2">
                            <span className="mb-1.5 block text-sm font-medium text-gray-700">
                                Modelo comercial (es lo que se muestra, ej. "A13" o "Moto G84")
                            </span>
                            <input value={data.modelo} onChange={(e) => setData('modelo', e.target.value)} className={inputClase} />
                            {err.modelo && <span className="mt-1 block text-xs text-red-500">{err.modelo}</span>}
                        </label>

                        {tipos.length > 0 && (
                            <label className="block">
                                <span className="mb-1.5 block text-sm font-medium text-gray-700">Tipo de equipo</span>
                                <select value={data.tipo_equipo} onChange={(e) => setData('tipo_equipo', e.target.value)} className={inputClase}>
                                    <option value="">Según el modelo (automático)</option>
                                    {tipos.map((t) => (
                                        <option key={t.clave} value={t.clave}>
                                            {t.nombre}
                                        </option>
                                    ))}
                                </select>
                                <span className="mt-1 block text-xs text-gray-500">Decide en qué tipo aparece al buscarlo en la recepción.</span>
                                {err.tipo_equipo && <span className="mt-1 block text-xs text-red-500">{err.tipo_equipo}</span>}
                            </label>
                        )}
                    </div>

                    <div>
                        <span className="mb-1.5 block text-sm font-medium text-gray-700">Códigos técnicos (no se muestran, sirven para buscar)</span>
                        <div className="mb-2 flex flex-wrap gap-2">
                            {data.codigos.map((c) => (
                                <span
                                    key={c}
                                    className="inline-flex items-center gap-1 rounded-full bg-gray-100 py-1 pr-1.5 pl-3 text-sm text-gray-700"
                                >
                                    {c}
                                    <button
                                        type="button"
                                        onClick={() =>
                                            setData(
                                                'codigos',
                                                data.codigos.filter((x) => x !== c),
                                            )
                                        }
                                        aria-label={`Quitar ${c}`}
                                        className="rounded-full px-1.5 text-gray-500 hover:bg-gray-200"
                                    >
                                        ×
                                    </button>
                                </span>
                            ))}
                        </div>
                        <div className="flex gap-2">
                            <input
                                value={codigoNuevo}
                                onChange={(e) => setCodigoNuevo(e.target.value)}
                                // Enter agrega el código en vez de enviar el formulario.
                                onKeyDown={(e) => {
                                    if (e.key === 'Enter') {
                                        e.preventDefault();
                                        agregarCodigo();
                                    }
                                }}
                                placeholder="Ej. SM-A135F"
                                className={inputClase}
                            />
                            <button
                                type="button"
                                onClick={agregarCodigo}
                                className="rounded-lg border border-gray-300 px-3 text-sm whitespace-nowrap text-gray-700 hover:bg-gray-50"
                            >
                                Agregar código
                            </button>
                        </div>
                        {errorCodigos && <span className="mt-1 block text-xs text-red-500">{errorCodigos}</span>}
                    </div>

                    <label className="block">
                        <span className="mb-1.5 block text-sm font-medium text-gray-700">Observaciones (opcional)</span>
                        <textarea
                            value={data.observaciones}
                            onChange={(e) => setData('observaciones', e.target.value)}
                            rows={2}
                            className={`${inputClase} h-auto py-2`}
                        />
                    </label>

                    {/* Estado automático: activo = algún módulo del inventario lo usa. No se edita. */}
                    <p className="text-sm text-gray-500">
                        Estado:{' '}
                        <span className={dispositivo?.activo ? 'font-medium text-green-700' : 'font-medium text-gray-600'}>
                            {dispositivo?.activo ? 'Activo' : 'Inactivo'}
                        </span>
                        {' — '}
                        {dispositivo
                            ? `lo usan ${dispositivo.articulos} módulo(s) del inventario.`
                            : 'un dispositivo nuevo queda inactivo hasta que un módulo lo use.'}{' '}
                        Se activa y desactiva solo, según las compatibilidades.
                    </p>
                </section>

                <div className="flex justify-end gap-3">
                    <Link
                        href={route('panel.dispositivos.index')}
                        className="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-700 hover:bg-gray-50"
                    >
                        Cancelar
                    </Link>
                    <button
                        type="submit"
                        disabled={processing}
                        className="rounded-lg bg-brand-500 px-4 py-2 text-sm font-medium text-white shadow-theme-xs hover:bg-brand-600 disabled:opacity-60"
                    >
                        {processing ? 'Guardando…' : dispositivo ? 'Guardar cambios' : 'Crear dispositivo'}
                    </button>
                </div>
            </form>
        </AdminLayout>
    );
}
