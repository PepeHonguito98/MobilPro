/**
 * Formulario de equipo para la venta (alta y edición): /panel/equipos/nuevo y /panel/equipos/{id}/editar.
 *
 * - Modelo: del catálogo técnico (marca + modelo con SelectorMarca / SelectorModelo). Si no
 *   existe, se puede crear con confirmación, con el mismo mecanismo que Módulos (sin duplicar).
 * - Todo lo demás es opcional: lo que no se conoce queda vacío ("sin informar").
 *   Stock vacío = "sin cargar" (punto gris), que no es lo mismo que 0.
 * - Laravel no deja crear dos veces la misma variante nueva (modelo + condición +
 *   almacenamiento + RAM): avisa cuál editar.
 */
import { Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { Campo, inputClase } from '@/components/clientes/ui';
import SelectorMarca from '@/components/inventario/SelectorMarca';
import SelectorModelo from '@/components/inventario/SelectorModelo';
import SelectorProveedor from '@/components/ordenes/SelectorProveedor';
import type { ProveedorElegido } from '@/components/ordenes/SelectorProveedor';
import Seccion, { cargados } from '@/components/ui/Seccion';
import { FotoFicha } from '@/components/inventario/Unificado';
import type { FotoDemo } from '@/components/inventario/Unificado';
import AdminLayout from '@/layouts/AdminLayout';
import type { DispositivoOpcion, MarcaOpcion } from '@/types/inventario';
import { soloImporte } from '@/lib/importe';
import { nombreEquipo } from '@/lib/nombreEquipo';

type EquipoForm = {
    id: number;
    marca: MarcaOpcion;
    dispositivo: DispositivoOpcion;
    condicion: 'nuevo' | 'usado' | null;
    ram_gb: number | null;
    almacenamiento_gb: number | null;
    precio_venta: number | null;
    stock: number | null;
    stock_minimo: number | null;
    estado_fisico: string | null;
    bateria_porcentaje: number | null;
    accesorios: string | null;
    descripcion: string | null;
    observaciones: string | null;
    requiere_revision: boolean;
    motivo_revision: string | null;
    origen: string | null;
    proveedor?: ProveedorElegido | null;
};

type Props = {
    /** Etapa 14: foto ilustrativa (solo en la demo). */
    foto?: FotoDemo;
    equipo: EquipoForm | null;
    volver: string;
    marcas: MarcaOpcion[];
    /** La base tiene el proveedor de los equipos (migración 2027_01_24_100000). */
    con_proveedor?: boolean;
};

/** Capacidades habituales (se puede escribir otra). */
const ALMACENAMIENTOS = [32, 64, 128, 256, 512, 1024];
const RAMS = [2, 3, 4, 6, 8, 12, 16];

/** Número opcional: "" = sin informar. */
const num = (v: number | null | undefined): string => (v === null || v === undefined ? '' : String(v));

export default function Form({ equipo, volver, marcas: marcasIniciales, foto, con_proveedor = false }: Props) {
    const editando = equipo !== null;
    const [marcas, setMarcas] = useState(marcasIniciales);

    const { data, setData, post, put, processing, errors, transform } = useForm({
        marca: equipo?.marca ?? (null as MarcaOpcion | null),
        dispositivo: equipo?.dispositivo ?? (null as DispositivoOpcion | null),
        condicion: equipo?.condicion ?? '',
        ram_gb: num(equipo?.ram_gb),
        almacenamiento_gb: num(equipo?.almacenamiento_gb),
        precio_venta: num(equipo?.precio_venta),
        stock: num(equipo?.stock),
        stock_minimo: num(equipo?.stock_minimo),
        estado_fisico: equipo?.estado_fisico ?? '',
        bateria_porcentaje: num(equipo?.bateria_porcentaje),
        accesorios: equipo?.accesorios ?? '',
        descripcion: equipo?.descripcion ?? '',
        observaciones: equipo?.observaciones ?? '',
        requiere_revision: equipo?.requiere_revision ?? false,
        motivo_revision: equipo?.motivo_revision ?? '',
        proveedor: equipo?.proveedor ?? (null as ProveedorElegido | null),
        volver,
    });

    // Laravel recibe el id del dispositivo; los vacíos llegan como "" y se guardan como NULL.
    transform(({ marca, dispositivo, proveedor, ...d }) => ({
        ...d,
        dispositivo_id: dispositivo?.id ?? null,
        ...(con_proveedor ? { proveedor_id: proveedor?.id ?? null } : {}),
    }));

    const enviar = (e: FormEvent) => {
        e.preventDefault();
        if (equipo) {
            put(route('panel.equipos.update', equipo.id));
        } else {
            post(route('panel.equipos.store'));
        }
    };

    const err = errors as Record<string, string | undefined>;
    const usado = data.condicion === 'usado';

    return (
        <AdminLayout title={editando ? 'Editar equipo' : 'Nuevo equipo'}>
            <form onSubmit={enviar} className="mx-auto max-w-3xl space-y-6">
                {foto && (
                    <div className="max-w-sm">
                        <FotoFicha foto={foto} alt={equipo ? nombreEquipo(equipo.dispositivo.marca, equipo.dispositivo.modelo) : 'Equipo'} />
                    </div>
                )}
                <div className="flex items-center justify-between gap-3">
                    <h2 className="text-lg font-semibold text-gray-800">{editando ? 'Editar equipo para la venta' : 'Nuevo equipo para la venta'}</h2>
                    <Link href={volver} className="text-sm text-brand-500 hover:text-brand-600">
                        Volver
                    </Link>
                </div>

                {equipo?.requiere_revision && equipo.motivo_revision && (
                    <p className="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                        <span className="font-semibold">A revisar:</span> {equipo.motivo_revision}
                    </p>
                )}

                <Seccion titulo="Modelo del catálogo" obligatoria>
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <Campo label="Marca">
                            <SelectorMarca
                                marcas={marcas}
                                valor={data.marca}
                                onChange={(m) => {
                                    setData((d) => ({ ...d, marca: m, dispositivo: m && d.dispositivo?.marca === m.nombre ? d.dispositivo : null }));
                                }}
                                onCreada={(m) => setMarcas((ms) => [...ms, m].sort((a, b) => a.nombre.localeCompare(b.nombre)))}
                            />
                        </Campo>
                        <Campo label="Modelo" error={err.dispositivo_id}>
                            <SelectorModelo marca={data.marca} valor={data.dispositivo} onChange={(d) => setData('dispositivo', d)} />
                        </Campo>
                    </div>
                </Seccion>

                <Seccion titulo="Variante y precio" obligatoria>
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <Campo label="Nuevo / usado" error={err.condicion}>
                            <select
                                value={data.condicion ?? ''}
                                onChange={(e) => setData('condicion', e.target.value as typeof data.condicion)}
                                className={inputClase}
                            >
                                <option value="">Sin informar</option>
                                <option value="nuevo">Nuevo</option>
                                <option value="usado">Usado</option>
                            </select>
                        </Campo>
                        <Campo label="Almacenamiento (GB)" error={err.almacenamiento_gb}>
                            <input
                                type="number"
                                min={1}
                                list="almacenamientos"
                                inputMode="numeric"
                                value={data.almacenamiento_gb}
                                onChange={(e) => setData('almacenamiento_gb', e.target.value)}
                                placeholder="Sin informar"
                                className={inputClase}
                            />
                            <datalist id="almacenamientos">
                                {ALMACENAMIENTOS.map((n) => (
                                    <option key={n} value={n} />
                                ))}
                            </datalist>
                        </Campo>
                        <Campo label="RAM (GB)" error={err.ram_gb}>
                            <input
                                type="number"
                                min={1}
                                list="rams"
                                inputMode="numeric"
                                value={data.ram_gb}
                                onChange={(e) => setData('ram_gb', e.target.value)}
                                placeholder="Sin informar"
                                className={inputClase}
                            />
                            <datalist id="rams">
                                {RAMS.map((n) => (
                                    <option key={n} value={n} />
                                ))}
                            </datalist>
                        </Campo>
                        <Campo label="Precio de venta" ayuda="Vacío = «A definir»" error={err.precio_venta}>
                            <input
                                type="number"
                                min={0}
                                step="0.01"
                                inputMode="decimal"
                                value={data.precio_venta}
                                onChange={(e) => setData('precio_venta', soloImporte(e.target.value))}
                                placeholder="A definir"
                                className={inputClase}
                            />
                        </Campo>
                    </div>
                </Seccion>

                <Seccion titulo="Stock">
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <Campo label="Cantidad disponible" ayuda="Vacío = sin cargar (no es lo mismo que 0)." error={err.stock}>
                            <input
                                type="number"
                                min={0}
                                inputMode="numeric"
                                value={data.stock}
                                onChange={(e) => setData('stock', e.target.value)}
                                placeholder="Sin cargar"
                                className={inputClase}
                            />
                        </Campo>
                        <Campo label="Stock mínimo" error={err.stock_minimo}>
                            <input
                                type="number"
                                min={0}
                                inputMode="numeric"
                                value={data.stock_minimo}
                                onChange={(e) => setData('stock_minimo', e.target.value)}
                                placeholder="Sin informar"
                                className={inputClase}
                            />
                        </Campo>
                        {con_proveedor && (
                            <div className="sm:col-span-2">
                                <Campo label="Proveedor" ayuda="A quién se le compró (opcional). Si no está, se da de alta desde acá." error={err.proveedor_id}>
                                    <SelectorProveedor
                                        valor={data.proveedor}
                                        onChange={(p) => setData('proveedor', p)}
                                        urlBuscar="panel.equipos.proveedores"
                                        urlCrear="panel.equipos.proveedor_nuevo"
                                    />
                                </Campo>
                            </div>
                        )}
                    </div>
                </Seccion>

                <Seccion
                    titulo="Condición y detalles"
                    resumen={(() => {
                        const n = cargados(data.bateria_porcentaje, data.accesorios, data.descripcion, data.observaciones);
                        return n > 0 ? `${n} detalles` : undefined;
                    })()}
                >
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <Campo
                            label="Estado físico"
                            ayuda={usado ? 'Ej.: excelente, marcas leves, pantalla rayada…' : undefined}
                            error={err.estado_fisico}
                        >
                            <input
                                type="text"
                                maxLength={120}
                                value={data.estado_fisico}
                                onChange={(e) => setData('estado_fisico', e.target.value)}
                                className={inputClase}
                            />
                        </Campo>
                        <Campo label="Batería (%)" ayuda="Si corresponde (usados)." error={err.bateria_porcentaje}>
                            <input
                                type="number"
                                min={0}
                                max={100}
                                inputMode="numeric"
                                value={data.bateria_porcentaje}
                                onChange={(e) => setData('bateria_porcentaje', e.target.value)}
                                className={inputClase}
                            />
                        </Campo>
                        <div className="sm:col-span-2">
                            <Campo label="Accesorios y presentación" ayuda="Ej.: caja, cargador, cable, funda." error={err.accesorios}>
                                <input
                                    type="text"
                                    maxLength={255}
                                    value={data.accesorios}
                                    onChange={(e) => setData('accesorios', e.target.value)}
                                    className={inputClase}
                                />
                            </Campo>
                        </div>
                        <div className="sm:col-span-2">
                            <Campo label="Descripción" error={err.descripcion}>
                                <textarea
                                    rows={3}
                                    value={data.descripcion}
                                    onChange={(e) => setData('descripcion', e.target.value)}
                                    className={`${inputClase} h-auto py-2`}
                                />
                            </Campo>
                        </div>
                        <div className="sm:col-span-2">
                            <Campo label="Observaciones" error={err.observaciones}>
                                <textarea
                                    rows={3}
                                    value={data.observaciones}
                                    onChange={(e) => setData('observaciones', e.target.value)}
                                    className={`${inputClase} h-auto py-2`}
                                />
                            </Campo>
                        </div>
                        <label className="flex items-center gap-2.5 text-sm text-gray-700 sm:col-span-2">
                            <input
                                type="checkbox"
                                checked={data.requiere_revision}
                                onChange={(e) => setData('requiere_revision', e.target.checked)}
                                className="size-4 accent-brand-500"
                            />
                            Marcar «a revisar» (faltan datos o hay dudas)
                        </label>
                        {data.requiere_revision && (
                            <div className="sm:col-span-2">
                                <Campo label="Motivo" error={err.motivo_revision}>
                                    <input
                                        type="text"
                                        maxLength={255}
                                        value={data.motivo_revision}
                                        onChange={(e) => setData('motivo_revision', e.target.value)}
                                        className={inputClase}
                                    />
                                </Campo>
                            </div>
                        )}
                    </div>
                </Seccion>

                <div className="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
                    <Link
                        href={volver}
                        className="rounded-lg border border-gray-300 px-4 py-2 text-center text-sm font-medium text-gray-700 hover:bg-gray-50"
                    >
                        Cancelar
                    </Link>
                    <button
                        type="submit"
                        disabled={processing}
                        className="rounded-lg bg-brand-500 px-4 py-2 text-sm font-medium text-white shadow-theme-xs hover:bg-brand-600 disabled:opacity-50"
                    >
                        {processing ? 'Guardando…' : editando ? 'Guardar cambios' : 'Agregar equipo'}
                    </button>
                </div>
            </form>
        </AdminLayout>
    );
}
