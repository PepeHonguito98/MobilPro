/**
 * Ficha del proveedor: contactos (WhatsApp, teléfono, correo…), dirección y notas, los artículos que provee y, con
 * finanzas, lo que se le debe y sus últimos movimientos. Los precios llegan solo a quien puede verlos.
 */
import { Link, router, useForm } from '@inertiajs/react';
import { ArrowLeft, Pencil, Plus, Star, Truck } from 'lucide-react';
import type { FormEvent, ReactNode } from 'react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import AccionesContacto from '@/components/clientes/AccionesContacto';
import ModalContacto from '@/components/clientes/ModalContacto';
import { Campo, ModalConfirmar, botonPrimario, botonSecundario, inputClase } from '@/components/clientes/ui';
import AdminLayout from '@/layouts/AdminLayout';
import { usePuede } from '@/lib/permisos';
import { moneda } from '@/types/clientes';
import type { Contacto, Opcion } from '@/types/clientes';
import { ModalEliminarProveedor } from './Index';

type Props = {
    proveedor: {
        id: number;
        nombre: string;
        activo: boolean;
        moneda: string | null;
        gastos: { nombre: string; porcentaje: string }[];
        direccion: string | null;
        localidad: string | null;
        notas: string | null;
        /** Local (entra en la lista de compras) o importador; null sin la migración. */
        categoria?: 'local' | 'importador' | null;
    };
    ficha: boolean;
    contactos: Contacto[];
    tipos_contacto: Opcion[];
    articulos: { id: number; nombre: string; enlace?: string | null; preferido: boolean; stock: number | null; precio: string | null }[];
    cuenta: {
        pendiente: string;
        compras_pendientes: number;
        movimientos: { id: number; fecha: string; tipo: string; tipo_texto: string; descripcion: string | null; importe: string }[];
    } | null;
    avatar: boolean;
};

function Tarjeta({ titulo, accion, children }: { titulo: string; accion?: ReactNode; children: ReactNode }) {
    return (
        <section className="rounded-2xl border border-gray-200 bg-white p-5">
            <div className="mb-3 flex items-center justify-between gap-2">
                <h2 className="text-base font-semibold text-gray-800">{titulo}</h2>
                {accion}
            </div>
            {children}
        </section>
    );
}

/** Dirección, localidad y notas, editables en el lugar. */
function DireccionNotas({ proveedor, editable }: { proveedor: Props['proveedor']; editable: boolean }) {
    const [editando, setEditando] = useState(false);
    const form = useForm({
        nombre: proveedor.nombre,
        direccion: proveedor.direccion ?? '',
        localidad: proveedor.localidad ?? '',
        notas: proveedor.notas ?? '',
        // Sin la migración el servidor la ignora.
        categoria: proveedor.categoria ?? 'local',
    });
    const guardar = (e: FormEvent) => {
        e.preventDefault();
        form.put(route('panel.proveedores.update', proveedor.id), { preserveScroll: true, onSuccess: () => setEditando(false) });
    };
    const errores = form.errors as Record<string, string | undefined>;
    if (editando) {
        return (
            <form onSubmit={guardar} className="space-y-3">
                {proveedor.categoria && (
                    <Campo label="Categoría" error={errores.categoria}>
                        <select
                            value={form.data.categoria}
                            onChange={(e) => form.setData('categoria', e.target.value as 'local' | 'importador')}
                            className={inputClase}
                        >
                            <option value="local">Local (entra en la lista de compras)</option>
                            <option value="importador">Importador</option>
                        </select>
                    </Campo>
                )}
                <Campo label="Dirección" error={errores.direccion}>
                    <input value={form.data.direccion} onChange={(e) => form.setData('direccion', e.target.value)} className={inputClase} maxLength={200} />
                </Campo>
                <Campo label="Localidad" error={errores.localidad}>
                    <input value={form.data.localidad} onChange={(e) => form.setData('localidad', e.target.value)} className={inputClase} maxLength={100} />
                </Campo>
                <Campo label="Notas" error={errores.notas}>
                    <textarea
                        value={form.data.notas}
                        onChange={(e) => form.setData('notas', e.target.value)}
                        rows={3}
                        maxLength={2000}
                        className={`${inputClase} h-auto py-2`}
                    />
                </Campo>
                <div className="flex justify-end gap-2">
                    <button type="button" onClick={() => setEditando(false)} className={botonSecundario}>
                        Cancelar
                    </button>
                    <button type="submit" disabled={form.processing} className={botonPrimario}>
                        Guardar
                    </button>
                </div>
            </form>
        );
    }
    return (
        <div className="space-y-2 text-sm">
            {proveedor.categoria && (
                <p>
                    <span
                        className={`inline-flex rounded-full px-2 py-0.5 text-xs font-medium ${proveedor.categoria === 'importador' ? 'bg-violet-50 text-violet-700' : 'bg-sky-50 text-sky-700'}`}
                    >
                        {proveedor.categoria === 'importador' ? 'Importador' : 'Local'}
                    </span>
                </p>
            )}
            <p className="text-gray-800">
                {proveedor.direccion || proveedor.localidad ? (
                    [proveedor.direccion, proveedor.localidad].filter(Boolean).join(', ')
                ) : (
                    <span className="text-gray-500">Sin dirección cargada.</span>
                )}
            </p>
            {proveedor.notas && <p className="whitespace-pre-line text-gray-600">{proveedor.notas}</p>}
            {editable && (
                <button type="button" onClick={() => setEditando(true)} className={`${botonSecundario} px-2.5 py-1.5 text-xs`}>
                    <Pencil className="size-3.5" aria-hidden="true" />
                    Editar categoría, dirección y notas
                </button>
            )}
        </div>
    );
}

export default function Show({ proveedor, ficha, contactos, tipos_contacto, articulos, cuenta, avatar }: Props) {
    const puede = usePuede();
    const editable = puede('proveedores.editar') && ficha;
    const [modalContacto, setModalContacto] = useState(false);
    const [contactoEditado, setContactoEditado] = useState<Contacto | null>(null);
    const [contactoAEliminar, setContactoAEliminar] = useState<Contacto | null>(null);
    const [eliminando, setEliminando] = useState(false);
    const [eliminandoProveedor, setEliminandoProveedor] = useState(false);
    const conPrecio = articulos.some((a) => a.precio !== null);

    return (
        <AdminLayout title={proveedor.nombre}>
            <div className="mx-auto max-w-6xl space-y-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="flex items-center gap-3">
                        <Link href={route('panel.proveedores.index')} className={`${botonSecundario} px-2.5`} aria-label="Volver a proveedores">
                            <ArrowLeft className="size-4" aria-hidden="true" />
                        </Link>
                        <Truck className="size-6 text-gray-500" aria-hidden="true" />
                        <div>
                            <h1 className="text-xl font-semibold text-gray-800">{proveedor.nombre}</h1>
                            <p className="text-xs text-gray-500">
                                {proveedor.activo ? 'Activo' : 'Inactivo'}
                                {proveedor.moneda && proveedor.moneda !== 'ARS' && ` · precios en ${proveedor.moneda}`}
                                {proveedor.gastos.length > 0 && ` · gastos: ${proveedor.gastos.map((g) => `${g.nombre} ${g.porcentaje.replace('.', ',')} %`).join(' → ')}`}
                            </p>
                        </div>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        {cuenta && (
                            <Link href={route('panel.finanzas.proveedores.show', proveedor.id)} className={botonSecundario}>
                                Ver su cuenta
                            </Link>
                        )}
                        {puede('compras.registrar') && (
                            <Link href={route('panel.compras.anotar')} className={botonSecundario}>
                                Anotar una compra
                            </Link>
                        )}
                        {avatar && (
                            <button type="button" onClick={() => setEliminandoProveedor(true)} className={`${botonSecundario} text-red-600`}>
                                Eliminar proveedor
                            </button>
                        )}
                    </div>
                </div>

                <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
                    <Tarjeta
                        titulo="Contactos"
                        accion={
                            editable && (
                                <button
                                    type="button"
                                    onClick={() => {
                                        setContactoEditado(null);
                                        setModalContacto(true);
                                    }}
                                    className={`${botonSecundario} px-2.5 py-1.5 text-xs`}
                                >
                                    <Plus className="size-3.5" aria-hidden="true" />
                                    Agregar contacto
                                </button>
                            )
                        }
                    >
                        {!ficha ? (
                            <p className="text-sm text-gray-500">Esta base todavía no tiene la ficha del proveedor.</p>
                        ) : contactos.length === 0 ? (
                            <p className="text-sm text-gray-500">Sin contactos cargados. Agregá su WhatsApp para escribirle con un toque.</p>
                        ) : (
                            <ul className="divide-y divide-gray-100">
                                {contactos.map((c) => (
                                    <li key={c.id} className="py-3 first:pt-0 last:pb-0">
                                        <div className="flex items-start justify-between gap-2">
                                            <div className="min-w-0">
                                                <p className="flex flex-wrap items-center gap-1.5 text-xs text-gray-500">
                                                    {c.tipo_texto}
                                                    {c.etiqueta && <span>· {c.etiqueta}</span>}
                                                    {c.principal && (
                                                        <span className="inline-flex items-center gap-0.5 rounded-full bg-brand-50 px-1.5 py-0.5 text-[11px] font-medium text-brand-700">
                                                            <Star className="size-3" aria-hidden="true" />
                                                            Principal
                                                        </span>
                                                    )}
                                                </p>
                                                <p className="text-sm font-medium break-all text-gray-800">{c.valor}</p>
                                                {c.observaciones && <p className="text-xs text-gray-500">{c.observaciones}</p>}
                                                {c.aviso && <p className="mt-0.5 text-xs text-amber-700">{c.aviso}</p>}
                                            </div>
                                            <AccionesContacto acciones={c.acciones} valor={c.valor} />
                                        </div>
                                        {editable && (
                                            <div className="mt-1.5 flex flex-wrap gap-3 text-xs">
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        setContactoEditado(c);
                                                        setModalContacto(true);
                                                    }}
                                                    className="text-brand-600 hover:text-brand-700"
                                                >
                                                    Editar
                                                </button>
                                                <button type="button" onClick={() => setContactoAEliminar(c)} className="text-gray-500 hover:text-red-600">
                                                    Eliminar
                                                </button>
                                            </div>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Tarjeta>

                    <Tarjeta titulo="Dirección y notas">
                        {ficha ? (
                            <DireccionNotas proveedor={proveedor} editable={editable} />
                        ) : (
                            <p className="text-sm text-gray-500">Esta base todavía no tiene la ficha del proveedor.</p>
                        )}
                    </Tarjeta>
                </div>

                {cuenta && (
                    <Tarjeta titulo="Cuenta y compras">
                        <p className="mb-3 text-sm text-gray-700">
                            {Number(cuenta.pendiente) > 0 ? (
                                <>
                                    Se le debe <strong className="text-red-700">{moneda(cuenta.pendiente)}</strong> ({cuenta.compras_pendientes}{' '}
                                    {cuenta.compras_pendientes === 1 ? 'compra' : 'compras'} por pagar).
                                </>
                            ) : (
                                'No se le debe nada.'
                            )}
                        </p>
                        {cuenta.movimientos.length === 0 ? (
                            <p className="text-sm text-gray-500">Sin compras ni pagos registrados.</p>
                        ) : (
                            <ul className="divide-y divide-gray-100 rounded-lg border border-gray-200">
                                {cuenta.movimientos.map((m) => (
                                    <li key={m.id} className="relative flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-sm hover:bg-gray-50">
                                        <span className="min-w-0">
                                            <Link
                                                href={route('panel.finanzas.proveedores.show', proveedor.id)}
                                                className="font-medium text-gray-800 after:absolute after:inset-0 hover:text-brand-700"
                                            >
                                                {m.tipo_texto}
                                            </Link>
                                            <span className="text-gray-500"> · {m.fecha}</span>
                                            {m.descripcion && <span className="block truncate text-xs text-gray-500">{m.descripcion}</span>}
                                        </span>
                                        <span className="font-semibold tabular-nums">{moneda(m.importe)}</span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Tarjeta>
                )}

                <Tarjeta titulo={`Artículos que provee (${articulos.length})`}>
                    {articulos.length === 0 ? (
                        <p className="text-sm text-gray-500">Todavía no tiene artículos vinculados.</p>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="min-w-full text-sm">
                                <thead>
                                    <tr className="text-left text-xs text-gray-500">
                                        <th className="py-2 pr-3 font-medium">Artículo</th>
                                        <th className="py-2 pr-3 text-right font-medium">Stock de él</th>
                                        {conPrecio && <th className="py-2 text-right font-medium">Precio de venta</th>}
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-gray-100">
                                    {articulos.map((a) => (
                                        <tr key={a.id}>
                                            <td className="py-2 pr-3 text-gray-800">
                                                {a.enlace ? (
                                                    <Link href={a.enlace} className="text-brand-700 hover:underline">
                                                        {a.nombre}
                                                    </Link>
                                                ) : (
                                                    a.nombre
                                                )}
                                                {a.preferido && <span className="ml-1.5 text-xs text-amber-600">★ preferido</span>}
                                            </td>
                                            <td className="py-2 pr-3 text-right tabular-nums">{a.stock ?? '—'}</td>
                                            {conPrecio && <td className="py-2 text-right tabular-nums">{a.precio ? moneda(a.precio) : '—'}</td>}
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </Tarjeta>
            </div>

            {ficha && (
                <ModalContacto
                    abierto={modalContacto}
                    clienteId={0}
                    contacto={contactoEditado}
                    esPrimero={contactos.length === 0}
                    tipos={tipos_contacto}
                    onClose={() => setModalContacto(false)}
                    urls={{
                        crear: route('panel.proveedores.contactos.store', proveedor.id),
                        editar: (id) => route('panel.proveedores.contactos.update', { proveedor: proveedor.id, contacto: id }),
                    }}
                />
            )}
            <ModalConfirmar
                abierto={contactoAEliminar !== null}
                titulo="Eliminar contacto"
                textoBoton="Eliminar"
                peligro
                procesando={eliminando}
                onConfirmar={() =>
                    contactoAEliminar &&
                    router.delete(route('panel.proveedores.contactos.destroy', { proveedor: proveedor.id, contacto: contactoAEliminar.id }), {
                        preserveScroll: true,
                        onStart: () => setEliminando(true),
                        onFinish: () => {
                            setEliminando(false);
                            setContactoAEliminar(null);
                        },
                    })
                }
                onClose={() => setContactoAEliminar(null)}
            >
                ¿Eliminar {contactoAEliminar?.tipo_texto} {contactoAEliminar?.valor}?
            </ModalConfirmar>
            {eliminandoProveedor && (
                <ModalEliminarProveedor
                    proveedor={{ id: proveedor.id, nombre: proveedor.nombre, articulos: articulos.length }}
                    onClose={() => setEliminandoProveedor(false)}
                    volverALista
                />
            )}
        </AdminLayout>
    );
}
