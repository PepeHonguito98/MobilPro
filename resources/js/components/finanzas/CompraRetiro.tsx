/**
 * «Cargar lo comprado» con un retiro de caja: cada línea es un artículo del inventario (o uno nuevo, con alta rápida),
 * cantidad e importe pagado. Entra al stock y, si se elige una orden, se usa en ella con el costo real de la compra.
 * No cambia el costo actual del artículo. Lo carga quien se llevó el dinero (o un socio).
 * Cada línea puede llevar el proveedor al que se le compró (uno existente o uno nuevo, por nombre): queda también en su
 * cuenta, pagada con el retiro. El vuelto vuelve a la caja en el acto; si compras y vuelto cubren todo, el retiro queda
 * rendido.
 */
import { useForm } from '@inertiajs/react';
import { Trash2 } from 'lucide-react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { botonPrimario, botonSecundario, Campo, inputClase, Modal } from '@/components/clientes/ui';
import SelectorMarca from '@/components/inventario/SelectorMarca';
import SelectorModelo from '@/components/inventario/SelectorModelo';
import SelectorProveedor from '@/components/ordenes/SelectorProveedor';
import type { ProveedorElegido } from '@/components/ordenes/SelectorProveedor';
import BuscadorProducto from '@/components/operaciones/BuscadorProducto';
import { enviarJson } from '@/lib/http';
import { sinAcentos } from '@/lib/busqueda';
import { soloImporte } from '@/lib/importe';
import { usePuede } from '@/lib/permisos';
import { moneda } from '@/types/clientes';
import type { DispositivoOpcion, MarcaOpcion } from '@/types/inventario';

export type OrdenTaller = { id: number; numero: string; equipo: string };
export type RetiroCompra = { id: number; responsable: string | null; importe: string; motivo: string; falta: string };

type Linea = {
    articulo: { id: number; nombre: string } | null;
    cantidad: string;
    importe: string;
    orden_id: string;
    prueba: boolean;
    proveedor: ProveedorElegido | null;
    /** Precio de venta con ese proveedor (vacío = no se cambia). Solo con «inventario.valores». */
    precio_venta: string;
};

const CATEGORIAS_LIBRES = ['insumo', 'accesorio', 'otro'];

const lineaVacia = (): Linea => ({ articulo: null, cantidad: '1', importe: '', orden_id: '', prueba: false, proveedor: null, precio_venta: '' });

export default function ModalCompraRetiro({
    retiro,
    ordenes,
    marcas,
    categorias,
    conProveedor = false,
    onClose,
}: {
    retiro: RetiroCompra;
    ordenes: OrdenTaller[];
    marcas: MarcaOpcion[];
    /** Categorías del inventario (null en una base sin la migración: solo módulos). */
    categorias: Record<string, string> | null;
    /** La base guarda el proveedor de la compra (migración aplicada). */
    conProveedor?: boolean;
    onClose: () => void;
}) {
    const [lineas, setLineas] = useState<Linea[]>([lineaVacia()]);
    const [altaEn, setAltaEn] = useState<number | null>(null);
    const [vuelto, setVuelto] = useState('');
    const [aceptaSobrante, setAceptaSobrante] = useState(false);
    const cambiaPrecios = usePuede()('inventario.valores');
    const form = useForm<{
        lineas: { articulo_inventario_id: number | null; cantidad: string; importe: string; orden_id: string | null; prueba: boolean; proveedor_id: number | null; precio_venta: string }[];
        vuelto: string;
        sobrante: boolean;
    }>({ lineas: [], vuelto: '', sobrante: false });
    const errores = form.errors as Record<string, string>;
    const cambiar = (i: number, c: Partial<Linea>) => setLineas((ls) => ls.map((l, j) => (j === i ? { ...l, ...c } : l)));
    const comprado = lineas.reduce((s, l) => s + (Number(l.importe.replace(',', '.')) || 0), 0);
    const montoVuelto = Number(vuelto.replace(',', '.')) || 0;
    const total = comprado + montoVuelto;
    const resto = Number(retiro.falta) - total;
    const sinNada = lineas.length === 0 && montoVuelto <= 0;
    // Volvió más vuelto del que queda sin rendir (lo comprado sí entra): la diferencia es sobrante de caja.
    const sobrante = resto < -0.005 && comprado <= Number(retiro.falta) + 0.005 ? -resto : 0;

    const guardar = () => {
        form.transform(() => ({
            lineas: lineas.map((l) => ({
                articulo_inventario_id: l.articulo?.id ?? null,
                cantidad: l.cantidad,
                importe: l.importe,
                orden_id: l.orden_id === '' ? null : l.orden_id,
                prueba: l.orden_id !== '' && l.prueba,
                proveedor_id: l.proveedor?.id ?? null,
                precio_venta: cambiaPrecios ? l.precio_venta : '',
            })),
            vuelto,
            sobrante: sobrante > 0 && aceptaSobrante,
        }));
        form.post(route('panel.caja_dia.retiros.compra', retiro.id), { preserveScroll: true, onSuccess: onClose });
    };

    return (
        <Modal abierto titulo="Cargar lo comprado y el vuelto" onClose={onClose}>
            <div className="space-y-3 text-sm">
                <p className="text-gray-600">
                    Retiro de {retiro.responsable} por {moneda(retiro.importe)} («{retiro.motivo}»). Quedan {moneda(retiro.falta)} sin rendir. Lo que cargues entra
                    al inventario; si lo usás en una orden, queda en la orden con lo que pagaste. El vuelto vuelve a la caja.
                </p>
                {Object.entries(errores).map(([k, v]) => (
                    <p key={k} role="alert" className="text-red-700">
                        {v}
                    </p>
                ))}
                {lineas.map((l, i) => (
                    <div key={i} className="space-y-2 rounded-xl border border-gray-200 p-3">
                        <div className="flex items-start justify-between gap-2">
                            <div className="min-w-0 flex-1">
                                {l.articulo ? (
                                    <p className="font-medium text-gray-800">
                                        {l.articulo.nombre}{' '}
                                        <button type="button" className="ml-1 text-xs text-brand-700 hover:underline" onClick={() => cambiar(i, { articulo: null })}>
                                            cambiar
                                        </button>
                                    </p>
                                ) : altaEn === i ? (
                                    <AltaRapida
                                        url={route('panel.caja_dia.retiros.articulo_nuevo', retiro.id)}
                                        marcas={marcas}
                                        categorias={categorias}
                                        onCreado={(a) => {
                                            cambiar(i, { articulo: a });
                                            setAltaEn(null);
                                        }}
                                        onCancelar={() => setAltaEn(null)}
                                    />
                                ) : (
                                    <div className="space-y-1">
                                        <BuscadorProducto
                                            tipo="articulo"
                                            permitirSinStock
                                            placeholder="Buscar el artículo comprado…"
                                            onElegir={(p) => cambiar(i, { articulo: { id: p.id, nombre: p.nombre } })}
                                        />
                                        <button type="button" className="text-xs font-medium text-brand-700 hover:underline" onClick={() => setAltaEn(i)}>
                                            + No está en el inventario: cargarlo como nuevo
                                        </button>
                                    </div>
                                )}
                            </div>
                            {lineas.length > 1 && (
                                <button
                                    type="button"
                                    aria-label="Quitar línea"
                                    className="text-gray-400 hover:text-red-600"
                                    onClick={() => setLineas((ls) => ls.filter((_, j) => j !== i))}
                                >
                                    <Trash2 className="size-4" />
                                </button>
                            )}
                        </div>
                        <div className="grid gap-2 sm:grid-cols-3">
                            <Campo label="Cantidad">
                                <input
                                    inputMode="numeric"
                                    value={l.cantidad}
                                    onChange={(e) => cambiar(i, { cantidad: e.target.value.replace(/\D/g, '') })}
                                    className={inputClase}
                                />
                            </Campo>
                            <Campo label="Pagado (total)">
                                <input inputMode="decimal" value={l.importe} onChange={(e) => cambiar(i, { importe: soloImporte(e.target.value) })} className={inputClase} />
                            </Campo>
                            {cambiaPrecios && l.orden_id === '' && (
                                <Campo label="Precio de venta (opcional)" error={errores[`lineas.${i}.precio_venta`]}>
                                    <input
                                        inputMode="decimal"
                                        value={l.precio_venta}
                                        placeholder="Sin cambiar"
                                        onChange={(e) => cambiar(i, { precio_venta: soloImporte(e.target.value) })}
                                        className={inputClase}
                                    />
                                </Campo>
                            )}
                            {ordenes.length > 0 && (
                                <Campo label="¿Para una orden?">
                                    <select value={l.orden_id} onChange={(e) => cambiar(i, { orden_id: e.target.value })} className={inputClase}>
                                        <option value="">No: queda en el inventario</option>
                                        {ordenes.map((o) => (
                                            <option key={o.id} value={o.id}>
                                                {o.numero} · {o.equipo}
                                            </option>
                                        ))}
                                    </select>
                                </Campo>
                            )}
                        </div>
                        {conProveedor && (
                            <SelectorProveedor
                                valor={l.proveedor}
                                onChange={(p) => cambiar(i, { proveedor: p })}
                                error={errores[`lineas.${i}.proveedor_id`]}
                                urlBuscar="panel.caja_dia.proveedores.opciones"
                                urlCrear="panel.caja_dia.proveedores.rapido"
                            />
                        )}
                        {l.orden_id !== '' && (
                            <label className="flex items-center gap-2 text-xs text-gray-700">
                                <input type="checkbox" checked={l.prueba} onChange={(e) => cambiar(i, { prueba: e.target.checked })} className="size-4 accent-brand-500" />
                                Pedido para pruebas (si funciona, se confirma desde la orden)
                            </label>
                        )}
                    </div>
                ))}
                <div className="flex flex-wrap items-center gap-3">
                    <button type="button" className="text-xs font-medium text-brand-700 hover:underline" onClick={() => setLineas((ls) => [...ls, lineaVacia()])}>
                        + Agregar {lineas.length === 0 ? 'un' : 'otro'} artículo
                    </button>
                    {lineas.length > 0 && (
                        <button type="button" className="text-xs font-medium text-gray-600 hover:underline" onClick={() => setLineas([])}>
                            Sin compras: solo el vuelto
                        </button>
                    )}
                </div>
                <div className="rounded-lg border border-gray-200 p-3">
                    <Campo label="Vuelto que devolvés a la caja (efectivo)" error={errores.vuelto}>
                        <input inputMode="decimal" value={vuelto} onChange={(e) => setVuelto(soloImporte(e.target.value))} placeholder="0" className={inputClase} />
                    </Campo>
                </div>
                <div className="space-y-0.5 text-right">
                    <p className={resto < -0.005 ? 'text-red-700' : 'text-gray-700'}>
                        Comprado {moneda(comprado.toFixed(2))} + vuelto {moneda(montoVuelto.toFixed(2))} = {moneda(total.toFixed(2))}
                    </p>
                    {sobrante > 0 ? (
                        <div className="space-y-1 text-left text-amber-900">
                            <p>Volvió {moneda(sobrante.toFixed(2))} más de lo que queda sin rendir ({moneda(retiro.falta)}).</p>
                            <label className="flex items-center gap-2 font-medium">
                                <input type="checkbox" checked={aceptaSobrante} onChange={(e) => setAceptaSobrante(e.target.checked)} />
                                Registrar {moneda(sobrante.toFixed(2))} como sobrante de caja
                            </label>
                        </div>
                    ) : resto < -0.005 ? (
                        <p className="text-red-700">Pasa lo que queda sin rendir ({moneda(retiro.falta)}).</p>
                    ) : Math.abs(resto) < 0.005 ? (
                        <p className="font-medium text-emerald-700">Con esto el retiro queda rendido.</p>
                    ) : (
                        <p className="text-gray-500">Quedan {moneda(resto.toFixed(2))} sin rendir: los rinde un socio.</p>
                    )}
                </div>
                <div className="flex flex-col-reverse gap-2 pt-2 sm:flex-row sm:justify-end">
                    <button type="button" onClick={onClose} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="button" className={botonPrimario} disabled={form.processing || sinNada || lineas.some((l) => l.articulo === null)} onClick={guardar}>
                        {form.processing ? 'Guardando…' : lineas.length === 0 ? 'Registrar el vuelto' : 'Guardar'}
                    </button>
                </div>
            </div>
        </Modal>
    );
}

/** Alta rápida: las mismas reglas que el alta del inventario; nace con stock 0 (lo suma la compra). */
export function AltaRapida({
    url,
    marcas,
    categorias,
    inicial,
    proveedor,
    conStock = false,
    onCreado,
    onCancelar,
}: {
    /** Ruta que crea el artículo, según desde dónde se carga. */
    url: string;
    marcas: MarcaOpcion[];
    categorias: Record<string, string> | null;
    /** Lo que ya se sabe del artículo (Clini). Lo que no se leyó llega vacío. */
    inicial?: {
        nombre?: string | null;
        categoria?: string | null;
        marca?: string | null;
        modelo?: string | null;
        calidad?: string | null;
        con_marco?: boolean | null;
        color?: string | null;
    };
    /**
     * Clini: proveedor de la carga (se puede cambiar) y el costo leído. El artículo queda vinculado al proveedor como
     * preferido; el costo se guarda solo si está en la moneda del proveedor (no se convierte).
     */
    proveedor?: { inicial: ProveedorElegido | null; costo: string | null; moneda: 'ARS' | 'USD'; urlBuscar: string; urlCrear: string };
    /** V1 (venta): pide las unidades que hay en el local; el artículo nace con ese stock. */
    conStock?: boolean;
    onCreado: (a: { id: number; nombre: string; stock?: number; precio?: string | null }) => void;
    onCancelar: () => void;
}) {
    const [listaMarcas, setListaMarcas] = useState(marcas);
    const [categoria, setCategoria] = useState(inicial?.categoria ?? 'modulo');
    const [nombre, setNombre] = useState(inicial?.nombre ?? '');
    // La marca leída se elige sola si existe con ese nombre (sin distinguir acentos ni mayúsculas).
    const [marca, setMarca] = useState<MarcaOpcion | null>(() =>
        inicial?.marca ? (marcas.find((m) => sinAcentos(m.nombre) === sinAcentos(inicial.marca ?? '')) ?? null) : null,
    );
    const [elegido, setElegido] = useState<ProveedorElegido | null>(proveedor?.inicial ?? null);
    const [modelo, setModelo] = useState<DispositivoOpcion | null>(null);
    const [precio, setPrecio] = useState('');
    const [unidades, setUnidades] = useState('1');
    const [errores, setErrores] = useState<Record<string, string>>({});
    const [guardando, setGuardando] = useState(false);
    const libre = CATEGORIAS_LIBRES.includes(categoria);

    const crear = async () => {
        setGuardando(true);
        const r = await enviarJson<{ id: number; nombre: string; stock?: number; precio?: string | null; errors?: Record<string, string[]> }>(url, 'POST', {
            ...(categorias ? { categoria } : {}),
            nombre: libre ? nombre : null,
            marca_id: libre ? null : (marca?.id ?? null),
            dispositivo_principal_id: libre ? null : (modelo?.id ?? null),
            dispositivos: [],
            // Lo leído por Clini (solo si se leyó; si no, el valor por defecto del alta).
            ...(!libre && inicial?.calidad ? { calidad: inicial.calidad } : {}),
            ...(!libre && typeof inicial?.con_marco === 'boolean' ? { con_marco: inicial.con_marco } : {}),
            ...(inicial?.color ? { color: inicial.color } : {}),
            ...(proveedor && elegido ? { clini_proveedor_id: elegido.id, clini_costo: proveedor.costo, clini_moneda: proveedor.moneda } : {}),
            precio_venta: precio.replace(',', '.') || '0',
            stock: conStock ? Number(unidades) || 0 : 0,
            stock_minimo: 0,
            en_camino: 0,
            activo: true,
        });
        setGuardando(false);
        if (r.ok) {
            onCreado({ id: r.datos.id, nombre: r.datos.nombre, stock: r.datos.stock, precio: r.datos.precio });
            return;
        }
        setErrores(Object.fromEntries(Object.entries(r.datos.errors ?? {}).map(([k, v]) => [k, v[0]])));
        if (!r.datos.errors) {
            setErrores({ general: r.datos.message ?? 'No se pudo crear el artículo.' });
        }
    };

    return (
        <div className="space-y-2 rounded-lg bg-gray-50 p-3">
            <p className="text-xs font-semibold text-gray-700">Artículo nuevo (después completás la ficha desde Inventario)</p>
            {errores.general && <p className="text-xs text-red-700">{errores.general}</p>}
            {categorias && (
                <Campo label="Categoría" error={errores.categoria}>
                    <select value={categoria} onChange={(e) => setCategoria(e.target.value)} className={inputClase}>
                        {Object.entries(categorias).map(([c, t]) => (
                            <option key={c} value={c}>
                                {t}
                            </option>
                        ))}
                    </select>
                </Campo>
            )}
            {libre ? (
                <Campo label="Nombre" error={errores.nombre}>
                    <input value={nombre} onChange={(e) => setNombre(e.target.value)} className={inputClase} maxLength={120} />
                </Campo>
            ) : (
                <div className="grid gap-2 sm:grid-cols-2">
                    <SelectorMarca
                        marcas={listaMarcas}
                        valor={marca}
                        onChange={(m) => {
                            setMarca(m);
                            setModelo(null);
                        }}
                        onCreada={(m) => {
                            setListaMarcas((ms) => [...ms, m]);
                            setMarca(m);
                        }}
                        error={errores.marca_id}
                    />
                    <SelectorModelo marca={marca} valor={modelo} onChange={setModelo} error={errores.dispositivo_principal_id} textoInicial={inicial?.modelo} />
                </div>
            )}
            {!libre && (inicial?.calidad || typeof inicial?.con_marco === 'boolean' || inicial?.color) && (
                <p className="text-xs text-gray-600">
                    Se guarda con lo leído: {[inicial?.calidad, inicial?.con_marco === true ? 'con marco' : inicial?.con_marco === false ? 'sin marco' : null, inicial?.color].filter(Boolean).join(' · ')}
                </p>
            )}
            {proveedor && (
                <div>
                    <SelectorProveedor valor={elegido} onChange={setElegido} error={errores.clini_proveedor_id} urlBuscar={proveedor.urlBuscar} urlCrear={proveedor.urlCrear} />
                    <p className="mt-1 text-xs text-gray-500">
                        {proveedor.costo
                            ? `Costo leído: ${proveedor.moneda === 'USD' ? 'US$' : '$'} ${proveedor.costo} c/u. Se guarda como costo de este proveedor si trabaja en ${proveedor.moneda === 'USD' ? 'dólares' : 'pesos'} (no se convierte).`
                            : 'Queda como proveedor preferido del artículo.'}
                    </p>
                </div>
            )}
            <div className={conStock ? 'grid gap-2 sm:grid-cols-2' : ''}>
                <Campo label="Precio de venta" error={errores.precio_venta}>
                    <input inputMode="decimal" value={precio} onChange={(e) => setPrecio(soloImporte(e.target.value))} className={inputClase} placeholder="0 = a definir" />
                </Campo>
                {conStock && (
                    <Campo label="Unidades en el local" error={errores.stock}>
                        <input type="number" min={1} value={unidades} onChange={(e) => setUnidades(e.target.value)} className={inputClase} />
                    </Campo>
                )}
            </div>
            <div className="flex justify-end gap-2">
                <button type="button" onClick={onCancelar} className={botonSecundario}>
                    Volver a buscar
                </button>
                <button type="button" onClick={crear} disabled={guardando} className={botonPrimario}>
                    {guardando ? 'Creando…' : 'Crear artículo'}
                </button>
            </div>
        </div>
    );
}
