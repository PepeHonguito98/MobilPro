/**
 * Formulario de artículo (crear y editar): /panel/inventario/nuevo y /panel/inventario/{id}/editar.
 *
 * Lo renderiza ArticuloInventarioController. Laravel valida y guarda todo
 * (artículo, compatibilidades y proveedores) en una sola transacción.
 *
 * Marca y modelos salen del CATÁLOGO (no hay texto libre):
 * - Marca: de la tabla marcas (SelectorMarca), con alta confirmada si no existe.
 * - Modelo principal: un dispositivo de esa marca (SelectorModelo), con alta confirmada.
 * - Compatibles adicionales: dispositivos de cualquier marca (SelectorDispositivos).
 * El texto original de los artículos migrados se muestra como referencia, sin editarse.
 *
 * "volver": URL del listado de donde vino el usuario (con sus filtros y página).
 * Se envía junto con el formulario y, al guardar, Laravel redirige ahí con un
 * cartel de éxito. Los enlaces "Volver" y "Cancelar" también la usan.
 */
import { Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { route } from 'ziggy-js';
import { useState } from 'react';
import { botonSecundario, Campo, inputClase } from '@/components/clientes/ui';
import SelectorDispositivos from '@/components/inventario/SelectorDispositivos';
import SelectorMarca from '@/components/inventario/SelectorMarca';
import SelectorModelo from '@/components/inventario/SelectorModelo';
import Seccion, { hayError } from '@/components/ui/Seccion';
import { CargaFotos } from '@/components/inventario/FotosArticulo';
import { FotoFicha } from '@/components/inventario/Unificado';
import type { FotoDemo } from '@/components/inventario/Unificado';
import AdminLayout from '@/layouts/AdminLayout';
import type { DispositivoOpcion, FotoArticulo, MarcaOpcion, ProveedorDeArticulo, ProveedorOpcion } from '@/types/inventario';

/** Un campo numérico se puede vaciar mientras se escribe: si no, el 0 no se puede borrar. */
const numeroOVacio = (texto: string): number | '' => (texto === '' ? '' : Number(texto));

type ArticuloForm = {
    id: number;
    marca: MarcaOpcion | null;
    principal: DispositivoOpcion | null;
    texto_original: string | null;
    descripcion: string | null;
    precio_venta: number;
    stock: number;
    /** Unidades de cada proveedor (null = «Sin proveedor»); el total es la suma. null sin la migración. */
    stock_proveedores?: { proveedor_id: number | null; nombre: string; cantidad: number }[] | null;
    stock_minimo: number;
    en_camino: number;
    activo: boolean;
    con_marco: boolean;
    color: string | null;
    calidad: string | null;
    /** Complemento P01. */
    categoria?: string;
    /** Nombre propio (insumos, accesorios y otros). */
    nombre?: string | null;
    /** Código de caja (SAM-001/OM) y su base sugerida (SAM-001); null sin la migración o sin modelo. */
    codigo_caja?: string | null;
    caja_base?: string | null;
    dispositivos: DispositivoOpcion[];
    proveedores: ProveedorDeArticulo[];
};

type Props = {
    /** Etapa 14: foto ilustrativa (solo en la demo). */
    foto?: FotoDemo;
    /** Fotos ya cargadas (al editar), la principal primero. */
    fotos?: FotoArticulo[];
    /** Máximo por artículo; null = la base todavía no tiene fotos (no se muestra la sección). */
    max_fotos?: number | null;
    /** null = artículo nuevo. */
    articulo: ArticuloForm | null;
    /** URL (ya validada por Laravel) del listado al que se vuelve. */
    volver: string;
    marcas: MarcaOpcion[];
    proveedores: ProveedorOpcion[];
    calidades: string[];
    /** Complemento P01: categorías del inventario (null si la base todavía no tiene la migración). */
    categorias?: Record<string, string> | null;
    /** Categorías con nombre propio y marca/modelo opcionales (insumo, accesorio, otro). */
    categorias_libres?: string[];
    /** Códigos de caja: letras del sufijo (null sin la migración: no se muestra el campo). */
    cajas?: { letras_calidad: Record<string, string>; letra_marco: string } | null;
};

/** Categoría de un artículo nuevo: la del filtro del listado (?categoria=) o «modulo». */
function categoriaInicial(categorias: Record<string, string> | null): string {
    const pedida = typeof window === 'undefined' ? '' : (new URLSearchParams(window.location.search).get('categoria') ?? '');
    return categorias && pedida in categorias ? pedida : 'modulo';
}

/** Sugerencias del campo color (se puede escribir otro). Negro no aparece: es el valor por defecto. */
const COLORES = ['Blanco', 'Azul', 'Dorado', 'Plata', 'Rojo', 'Verde', 'Violeta', 'Rosa', 'Gris'];

export default function Form({
    articulo,
    volver,
    marcas: marcasIniciales,
    proveedores,
    calidades,
    categorias = null,
    categorias_libres = [],
    foto,
    fotos = [],
    max_fotos = null,
    cajas = null,
}: Props) {
    const editando = articulo !== null;
    // Las marcas creadas desde el formulario se suman a la lista sin recargar la página.
    const [marcas, setMarcas] = useState(marcasIniciales);

    // useForm guarda el estado del formulario y maneja envío, "procesando" y errores.
    const { data, setData, post, put, processing, errors, transform } = useForm({
        marca: articulo?.marca ?? (null as MarcaOpcion | null),
        principal: articulo?.principal ?? (null as DispositivoOpcion | null),
        descripcion: articulo?.descripcion ?? '',
        precio_venta: (articulo?.precio_venta ?? 0) as number | '',
        stock: (articulo?.stock ?? 0) as number | '',
        // Stock por proveedor: clave «p<id>» o «sin».
        stock_proveedores: Object.fromEntries(
            (articulo?.stock_proveedores ?? []).map((r) => [r.proveedor_id === null ? 'sin' : `p${r.proveedor_id}`, r.cantidad as number | '']),
        ) as Record<string, number | ''>,
        stock_minimo: (articulo?.stock_minimo ?? 0) as number | '',
        en_camino: (articulo?.en_camino ?? 0) as number | '',
        activo: articulo?.activo ?? true,
        con_marco: articulo?.con_marco ?? false,
        color: articulo?.color ?? '', // vacío = negro
        calidad: articulo?.calidad ?? '',
        // Complemento P01: un artículo nuevo se crea en la categoría elegida en el listado (?categoria=), si vino.
        categoria: articulo?.categoria ?? categoriaInicial(categorias),
        nombre: articulo?.nombre ?? articulo?.texto_original ?? '',
        codigo_caja: articulo?.codigo_caja ?? '',
        dispositivos: articulo?.dispositivos ?? ([] as DispositivoOpcion[]),
        proveedores: articulo?.proveedores ?? ([] as ProveedorDeArticulo[]),
        fotos: [] as File[], // solo en un artículo nuevo: al editar se guardan al momento
        volver, // viaja con el formulario para que Laravel sepa a dónde volver
    });

    const err = errors as Record<string, string | undefined>;
    // Insumos, accesorios y otros: nombre escrito; marca y modelo opcionales.
    const libre = categorias_libres.includes(data.categoria);
    // Código sugerido: el número del modelo (caja_base) con el sufijo de la calidad y el marco elegidos.
    const sufijoCaja = cajas ? (cajas.letras_calidad[data.calidad] ?? '') + (data.con_marco ? cajas.letra_marco : '') : '';
    const cajaSugerida = articulo?.caja_base ? `${articulo.caja_base}${sufijoCaja ? `/${sufijoCaja}` : ''}` : null;

    // Stock por proveedor (al editar, con la migración): los proveedores del formulario, los demás que tienen unidades y
    // «Sin proveedor». Con algún proveedor, el total es la suma y se edita renglón por renglón.
    const renglonesStock = (() => {
        const servidor = articulo?.stock_proveedores;
        if (!servidor) return [];
        const nombreDe = (id: number) => proveedores.find((p) => p.id === id)?.nombre ?? servidor.find((r) => r.proveedor_id === id)?.nombre ?? 'Proveedor';
        const filas: { clave: string; proveedor_id: number | null; nombre: string }[] = [];
        for (const p of data.proveedores) {
            if (p.proveedor_id !== '') filas.push({ clave: `p${p.proveedor_id}`, proveedor_id: p.proveedor_id, nombre: nombreDe(p.proveedor_id) });
        }
        for (const r of servidor) {
            const clave = r.proveedor_id === null ? 'sin' : `p${r.proveedor_id}`;
            if (r.proveedor_id !== null && r.cantidad > 0 && !filas.some((f) => f.clave === clave)) filas.push({ clave, proveedor_id: r.proveedor_id, nombre: r.nombre });
        }
        if (filas.length === 0) return [];
        return [...filas, { clave: 'sin', proveedor_id: null, nombre: 'Sin proveedor' }];
    })();
    const cantidadDe = (clave: string) => {
        const v = data.stock_proveedores[clave];
        return v === '' || v === undefined ? 0 : v;
    };
    const stockSumado = renglonesStock.reduce((t, r) => t + cantidadDe(r.clave), 0);

    // Laravel recibe solo ids: marca, modelo principal y compatibles adicionales.
    transform(({ marca, principal, codigo_caja, stock_proveedores: _porProveedor, ...d }) => ({
        ...d,
        ...(renglonesStock.length > 0
            ? { stock: stockSumado, stock_proveedores: renglonesStock.map((r) => ({ proveedor_id: r.proveedor_id, cantidad: cantidadDe(r.clave) })) }
            : {}),
        // Sin la migración el código de caja no se envía.
        ...(cajas ? { codigo_caja } : {}),
        // Vacíos al guardar: valen 0 (el precio no: lo pide el servidor).
        ...(renglonesStock.length > 0 ? {} : { stock: d.stock === '' ? 0 : d.stock }),
        stock_minimo: d.stock_minimo === '' ? 0 : d.stock_minimo,
        en_camino: d.en_camino === '' ? 0 : d.en_camino,
        marca_id: marca?.id ?? null,
        dispositivo_principal_id: principal?.id ?? null,
        dispositivos: d.dispositivos.map((x) => x.id).filter((id) => id !== principal?.id),
        proveedores: d.proveedores.map((p) => ({
            ...p,
            coste_usdt: p.coste_usdt === '' ? null : p.coste_usdt,
        })),
    }));

    const enviar = (e: FormEvent) => {
        e.preventDefault();
        if (articulo) {
            put(route('panel.inventario.update', articulo.id));
        } else {
            post(route('panel.inventario.store'));
        }
    };

    const cambiarProveedor = (i: number, cambios: Partial<ProveedorDeArticulo>) =>
        setData(
            'proveedores',
            data.proveedores.map((p, j) => {
                if (j === i) {
                    return { ...p, ...cambios };
                }
                // Solo un preferido: marcar uno desmarca los demás.
                return cambios.preferido ? { ...p, preferido: false } : p;
            }),
        );

    const idsProveedores = data.proveedores.map((p) => p.proveedor_id);
    const errorDispositivos = Object.entries(err).find(([k]) => k.startsWith('dispositivos'))?.[1];

    return (
        <AdminLayout title={editando ? 'Editar artículo' : 'Nuevo artículo'}>
            <form onSubmit={enviar} className="space-y-6" noValidate>
                {foto && fotos.length === 0 && (
                    <div className="max-w-sm">
                        <FotoFicha foto={foto} alt={articulo?.texto_original ?? 'Módulo'} />
                    </div>
                )}
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <Link href={volver} className="text-sm text-gray-500 hover:text-gray-700">
                        ← Volver al inventario
                    </Link>
                </div>

                <Seccion titulo="Datos del artículo" obligatoria>
                    <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                        {libre && (
                            <div className="md:col-span-2">
                                <Campo label="Nombre" error={err.nombre}>
                                    <input
                                        value={data.nombre}
                                        onChange={(e) => setData('nombre', e.target.value)}
                                        maxLength={120}
                                        placeholder="Ej.: Alcohol isopropílico 1 L, Cable USB-C, Funda…"
                                        className={inputClase}
                                    />
                                </Campo>
                            </div>
                        )}
                        <div>
                            <span className="mb-1.5 block text-sm font-medium text-gray-700">{libre ? 'Marca (opcional)' : 'Marca'}</span>
                            <SelectorMarca
                                marcas={marcas}
                                valor={data.marca}
                                onChange={(m) =>
                                    setData((d) => ({
                                        ...d,
                                        marca: m,
                                        // El principal tiene que ser de la marca: si cambia, se vuelve a elegir.
                                        principal: d.principal && m && d.principal.marca === m.nombre ? d.principal : null,
                                    }))
                                }
                                onCreada={(m) => setMarcas((lista) => [...lista, m].sort((a, b) => a.nombre.localeCompare(b.nombre)))}
                                error={err.marca_id}
                            />
                        </div>
                        <div>
                            <span className="mb-1.5 block text-sm font-medium text-gray-700">
                                {libre ? 'Modelo compatible (opcional)' : 'Modelo principal'}
                            </span>
                            <SelectorModelo
                                marca={data.marca}
                                valor={data.principal}
                                onChange={(p) =>
                                    setData((d) => ({
                                        ...d,
                                        principal: p,
                                        // Si estaba entre los adicionales, deja de estarlo (sin duplicar).
                                        dispositivos: p ? d.dispositivos.filter((x) => x.id !== p.id) : d.dispositivos,
                                    }))
                                }
                                error={err.dispositivo_principal_id}
                            />
                        </div>
                        {articulo?.texto_original && !libre && (
                            <p className="text-xs text-gray-500 md:col-span-2">
                                Texto original (referencia, no se edita): <span className="font-medium text-gray-700">{articulo.texto_original}</span>
                            </p>
                        )}
                        {categorias && (
                            <Campo label="Categoría" error={err.categoria}>
                                <select value={data.categoria} onChange={(e) => setData('categoria', e.target.value)} className={inputClase}>
                                    {Object.entries(categorias).map(([clave, nombre]) => (
                                        <option key={clave} value={clave}>
                                            {nombre}
                                        </option>
                                    ))}
                                </select>
                            </Campo>
                        )}
                        <Campo label="Calidad" error={err.calidad}>
                            <select value={data.calidad} onChange={(e) => setData('calidad', e.target.value)} className={inputClase}>
                                <option value="">Sin especificar</option>
                                {calidades.map((c) => (
                                    <option key={c} value={c}>
                                        {c}
                                    </option>
                                ))}
                            </select>
                        </Campo>
                        <Campo label="Color" error={err.color}>
                            {/* Vacío = negro: se guarda NULL y no se muestra en el nombre. */}
                            <input
                                list="colores"
                                value={data.color}
                                placeholder="Negro (no se muestra)"
                                onChange={(e) => setData('color', e.target.value)}
                                className={inputClase}
                            />
                            <datalist id="colores">
                                {COLORES.map((c) => (
                                    <option key={c} value={c} />
                                ))}
                            </datalist>
                        </Campo>
                        <label className="flex items-center gap-3 text-sm text-gray-700">
                            <input
                                type="checkbox"
                                checked={data.con_marco}
                                onChange={(e) => setData('con_marco', e.target.checked)}
                                className="size-4 accent-brand-500"
                            />
                            Con marco
                        </label>
                        {cajas && data.categoria === 'modulo' && (
                            <Campo
                                label="Código de caja"
                                error={err.codigo_caja}
                                ayuda={
                                    cajaSugerida && cajaSugerida !== data.codigo_caja
                                        ? `Sugerido con la calidad y el marco de ahora: ${cajaSugerida}.`
                                        : 'Vacío: se asigna solo al guardar (número del modelo y sufijo de calidad y marco).'
                                }
                            >
                                <div className="flex gap-2">
                                    <input
                                        value={data.codigo_caja}
                                        placeholder="SAM-001/OM"
                                        onChange={(e) => setData('codigo_caja', e.target.value.toUpperCase())}
                                        className={`${inputClase} font-mono`}
                                    />
                                    {cajaSugerida && cajaSugerida !== data.codigo_caja && (
                                        <button type="button" onClick={() => setData('codigo_caja', cajaSugerida)} className={`${botonSecundario} shrink-0`}>
                                            Usar sugerido
                                        </button>
                                    )}
                                </div>
                            </Campo>
                        )}
                        <label className="flex items-center gap-3 text-sm text-gray-700">
                            <input
                                type="checkbox"
                                checked={data.activo}
                                onChange={(e) => setData('activo', e.target.checked)}
                                className="size-4 accent-brand-500"
                            />
                            Activo
                        </label>
                        <div className="md:col-span-2">
                            <Campo label="Descripción" error={err.descripcion}>
                                <textarea
                                    value={data.descripcion ?? ''}
                                    onChange={(e) => setData('descripcion', e.target.value)}
                                    rows={2}
                                    className={`${inputClase} h-auto py-2`}
                                />
                            </Campo>
                        </div>
                    </div>
                </Seccion>

                {max_fotos !== null && (
                    <Seccion
                        titulo="Fotos (opcional)"
                        conError={hayError(err, 'fotos', 'fotos.')}
                        resumen={(articulo ? fotos : data.fotos).length > 0 ? `${(articulo ? fotos : data.fotos).length} de ${max_fotos}` : 'Sin fotos'}
                    >
                        <CargaFotos
                            maximo={max_fotos}
                            articuloId={articulo?.id ?? null}
                            fotos={fotos}
                            nuevas={data.fotos}
                            onNuevas={(f) => setData('fotos', f)}
                            error={Object.entries(err).find(([k]) => k === 'fotos' || k.startsWith('fotos.'))?.[1]}
                        />
                    </Seccion>
                )}

                <Seccion titulo="Precio y stock" obligatoria conError={hayError(err, 'precio_venta', 'stock', 'stock_minimo', 'en_camino', 'stock_proveedores', 'stock_proveedores.')}>
                    <div className="grid grid-cols-2 gap-4 md:grid-cols-4">
                        <Campo label="Precio de venta (ARS)" error={err.precio_venta}>
                            <input
                                type="number"
                                min={0}
                                step="0.01"
                                value={data.precio_venta}
                                onChange={(e) => setData('precio_venta', numeroOVacio(e.target.value))}
                                className={inputClase}
                            />
                        </Campo>
                        <Campo label={renglonesStock.length > 0 ? 'Stock (suma de los proveedores)' : 'Stock'} error={err.stock}>
                            <input
                                type="number"
                                min={0}
                                value={renglonesStock.length > 0 ? stockSumado : data.stock}
                                readOnly={renglonesStock.length > 0}
                                onChange={(e) => setData('stock', numeroOVacio(e.target.value))}
                                className={`${inputClase} ${renglonesStock.length > 0 ? 'bg-gray-50 text-gray-600' : ''}`}
                            />
                        </Campo>
                        <Campo label="Stock mínimo" error={err.stock_minimo}>
                            <input
                                type="number"
                                min={0}
                                value={data.stock_minimo}
                                onChange={(e) => setData('stock_minimo', numeroOVacio(e.target.value))}
                                className={inputClase}
                            />
                        </Campo>
                        <Campo label="En camino" error={err.en_camino}>
                            <input
                                type="number"
                                min={0}
                                value={data.en_camino}
                                onChange={(e) => setData('en_camino', numeroOVacio(e.target.value))}
                                className={inputClase}
                            />
                        </Campo>
                    </div>
                    {renglonesStock.length > 0 && (
                        <fieldset className="mt-4 rounded-xl border border-gray-200 p-3">
                            <legend className="px-1 text-sm font-medium text-gray-700">Stock por proveedor</legend>
                            <p className="mb-2 text-xs text-gray-500">
                                Cuántas unidades hay de cada proveedor. El stock total es la suma. Cada cambio queda en el historial como un ajuste.
                            </p>
                            <div className="grid grid-cols-1 gap-2 sm:grid-cols-2 md:grid-cols-3">
                                {renglonesStock.map((r, i) => (
                                    <Campo key={r.clave} label={r.nombre} error={err[`stock_proveedores.${i}.cantidad`]}>
                                        <input
                                            type="number"
                                            min={0}
                                            aria-label={`Stock de ${r.nombre}`}
                                            value={data.stock_proveedores[r.clave] ?? 0}
                                            onChange={(e) => setData('stock_proveedores', { ...data.stock_proveedores, [r.clave]: numeroOVacio(e.target.value) })}
                                            className={inputClase}
                                        />
                                    </Campo>
                                ))}
                            </div>
                            {err.stock_proveedores && <p className="mt-1 text-xs text-red-500">{err.stock_proveedores}</p>}
                        </fieldset>
                    )}
                </Seccion>

                <Seccion
                    titulo="Compatibles adicionales"
                    abierta={data.dispositivos.length > 0}
                    conError={Boolean(errorDispositivos)}
                    resumen={data.dispositivos.length > 0 ? `${data.dispositivos.length} modelos` : 'Ninguno'}
                >
                    <SelectorDispositivos
                        seleccionados={data.dispositivos}
                        onChange={(d) => setData('dispositivos', d)}
                        principalId={data.principal?.id ?? null}
                        marcas={marcas}
                        marcaArticulo={data.marca}
                        error={errorDispositivos}
                    />
                </Seccion>

                <Seccion
                    titulo="Proveedores (precio en la moneda de cada proveedor)"
                    abierta={data.proveedores.length > 0}
                    conError={hayError(err, 'proveedores', 'proveedores.')}
                    resumen={data.proveedores.length > 0 ? `${data.proveedores.length} asignados` : 'Sin proveedores'}
                >
                    <div className="space-y-3">
                        {data.proveedores.length === 0 && <p className="text-sm text-gray-500">Sin proveedores asignados.</p>}
                        {data.proveedores.map((p, i) => (
                            <div key={i} className="grid grid-cols-1 items-start gap-3 rounded-lg border border-gray-200 p-3 md:grid-cols-12">
                                <div className="md:col-span-3">
                                    <select
                                        value={p.proveedor_id}
                                        onChange={(e) =>
                                            cambiarProveedor(i, {
                                                proveedor_id: e.target.value === '' ? '' : Number(e.target.value),
                                            })
                                        }
                                        className={inputClase}
                                        aria-label="Proveedor"
                                    >
                                        <option value="">Elegir proveedor…</option>
                                        {proveedores.map((o) => (
                                            <option key={o.id} value={o.id} disabled={o.id !== p.proveedor_id && idsProveedores.includes(o.id)}>
                                                {o.nombre}
                                            </option>
                                        ))}
                                    </select>
                                    {err[`proveedores.${i}.proveedor_id`] && (
                                        <span className="mt-1 block text-xs text-red-500">{err[`proveedores.${i}.proveedor_id`]}</span>
                                    )}
                                </div>
                                <div className="md:col-span-2">
                                    <input
                                        type="number"
                                        min={0}
                                        step="0.01"
                                        placeholder="Precio"
                                        value={p.coste_usdt ?? ''}
                                        onChange={(e) =>
                                            cambiarProveedor(i, {
                                                coste_usdt: e.target.value === '' ? '' : Number(e.target.value),
                                            })
                                        }
                                        className={inputClase}
                                        aria-label="Precio del proveedor"
                                    />
                                    {err[`proveedores.${i}.coste_usdt`] && (
                                        <span className="mt-1 block text-xs text-red-500">{err[`proveedores.${i}.coste_usdt`]}</span>
                                    )}
                                </div>
                                <input
                                    placeholder="Referencia (opcional)"
                                    value={p.referencia ?? ''}
                                    onChange={(e) => cambiarProveedor(i, { referencia: e.target.value })}
                                    className={`${inputClase} md:col-span-2`}
                                    aria-label="Referencia"
                                />
                                <input
                                    placeholder="Observaciones (opcional)"
                                    value={p.observaciones ?? ''}
                                    onChange={(e) => cambiarProveedor(i, { observaciones: e.target.value })}
                                    className={`${inputClase} md:col-span-3`}
                                    aria-label="Observaciones"
                                />
                                <div className="flex h-10 items-center justify-between gap-2 md:col-span-2">
                                    <label className="flex items-center gap-2 text-sm text-gray-700">
                                        <input
                                            type="radio"
                                            name="preferido"
                                            checked={p.preferido}
                                            onChange={() => cambiarProveedor(i, { preferido: true })}
                                            className="accent-brand-500"
                                        />
                                        Preferido
                                    </label>
                                    <button
                                        type="button"
                                        onClick={() =>
                                            setData(
                                                'proveedores',
                                                data.proveedores.filter((_, j) => j !== i),
                                            )
                                        }
                                        className="text-sm text-red-500 hover:text-red-600"
                                    >
                                        Quitar
                                    </button>
                                </div>
                            </div>
                        ))}
                        {err.proveedores && <p className="text-xs text-red-500">{err.proveedores}</p>}

                        <div className="flex flex-wrap items-center gap-3">
                            <button
                                type="button"
                                onClick={() =>
                                    setData('proveedores', [
                                        ...data.proveedores,
                                        {
                                            proveedor_id: '',
                                            coste_usdt: '',
                                            referencia: '',
                                            observaciones: '',
                                            preferido: data.proveedores.length === 0,
                                        },
                                    ])
                                }
                                className="rounded-lg border border-gray-300 px-3 py-1.5 text-sm text-gray-700 hover:bg-gray-50"
                            >
                                + Agregar proveedor
                            </button>
                            <Link href={route('panel.proveedores.index')} className="text-sm text-brand-500 hover:text-brand-600">
                                Administrar proveedores
                            </Link>
                        </div>
                    </div>
                </Seccion>

                <div className="flex justify-end gap-3">
                    <Link href={volver} className="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-700 hover:bg-gray-50">
                        Cancelar
                    </Link>
                    <button
                        type="submit"
                        disabled={processing}
                        className="rounded-lg bg-brand-500 px-4 py-2 text-sm font-medium text-white shadow-theme-xs hover:bg-brand-600 disabled:opacity-60"
                    >
                        {processing ? 'Guardando…' : editando ? 'Guardar cambios' : 'Crear artículo'}
                    </button>
                </div>
            </form>
        </AdminLayout>
    );
}
