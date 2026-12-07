/**
 * Alta y edición de cliente: /panel/clientes/nuevo y /panel/clientes/{id}/editar.
 *
 * Secciones: datos personales, contactos (solo en el alta; después se administran
 * desde la ficha), datos de facturación (todos opcionales, plegables) y observaciones.
 * Solo nombre y apellido son obligatorios. Laravel valida y guarda todo.
 */
import { Link, useForm } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
import type { ComponentProps, FormEvent, ReactNode } from 'react';
import { route } from 'ziggy-js';
import CamposContacto, { contactoVacio } from '@/components/clientes/CamposContacto';
import type { ContactoEditable } from '@/components/clientes/CamposContacto';
import { Campo, botonPrimario, botonSecundario, inputClase } from '@/components/clientes/ui';
import SeccionPlegable, { cargados, hayError } from '@/components/ui/Seccion';
import AdminLayout from '@/layouts/AdminLayout';
import type { DatosFiscales, Opciones } from '@/types/clientes';

type ClienteForm = {
    id: number;
    nombre: string;
    apellido: string;
    fecha_nacimiento: string | null;
    observaciones: string | null;
    categoria?: string;
    fiscal: DatosFiscales;
};

type Props = {
    cliente: ClienteForm | null;
    opciones: Opciones;
};

const FISCAL_VACIO: Record<keyof DatosFiscales, string> = {
    tipo_identificacion: '',
    numero_identificacion: '',
    razon_social: '',
    nombre_fiscal: '',
    domicilio_fiscal: '',
    localidad: '',
    provincia: '',
    codigo_postal: '',
    pais: '',
    condicion_iva: '',
    email_facturacion: '',
};

/** Sección plegable compartida (etapa 13); acá se mantienen los nombres de props de siempre. */
function Seccion({
    descripcion,
    accion,
    ...props
}: { titulo: string; descripcion?: string; accion?: ReactNode; children: ReactNode } & Omit<
    ComponentProps<typeof SeccionPlegable>,
    'ayuda' | 'acciones'
>) {
    return <SeccionPlegable ayuda={descripcion} acciones={accion} {...props} />;
}

export default function Form({ cliente, opciones }: Props) {
    const editando = cliente !== null;
    const fiscalInicial = Object.fromEntries(
        Object.entries(FISCAL_VACIO).map(([campo]) => [campo, cliente?.fiscal[campo as keyof DatosFiscales] ?? '']),
    ) as Record<keyof DatosFiscales, string>;
    const conFiscal = Object.values(fiscalInicial).some((v) => v !== '');
    // Etapa 13: país predeterminado Argentina (solo se envía si se carga otro dato fiscal).
    if (!editando && fiscalInicial.pais === '') {
        fiscalInicial.pais = 'Argentina';
    }

    const { data, setData, post, put, processing, errors, transform } = useForm({
        nombre: cliente?.nombre ?? '',
        apellido: cliente?.apellido ?? '',
        fecha_nacimiento: cliente?.fecha_nacimiento ?? '',
        observaciones: cliente?.observaciones ?? '',
        // Correcciones funcionales: obligatoria en el alta (sin valor predeterminado).
        categoria: cliente?.categoria ?? '',
        categoria_motivo: '',
        fiscal: fiscalInicial,
        contactos: editando ? [] : [contactoVacio(true)],
    });

    // Las filas de contacto que quedaron vacías no se envían.
    transform((d) => {
        const { contactos, ...resto } = d;
        // El país solo no alcanza para guardar datos de facturación.
        const soloPais = Object.entries(resto.fiscal).every(([k, v]) => k === 'pais' || v === '');
        const fiscalEnviado = soloPais && resto.fiscal.pais === 'Argentina' && !conFiscal ? { ...resto.fiscal, pais: '' } : resto.fiscal;
        const base = { ...resto, fiscal: fiscalEnviado };
        return editando ? base : { ...base, contactos: contactos.filter((c) => c.valor.trim() !== '') };
    });

    const enviar = (e: FormEvent) => {
        e.preventDefault();
        if (cliente) {
            put(route('panel.clientes.update', cliente.id));
        } else {
            post(route('panel.clientes.store'));
        }
    };

    const err = errors as Record<string, string | undefined>;
    const volver = cliente ? route('panel.clientes.show', cliente.id) : route('panel.clientes.index');
    const fiscal = (campo: keyof DatosFiscales, valor: string) => setData('fiscal', { ...data.fiscal, [campo]: valor });

    const cambiarContacto = (i: number, cambios: Partial<ContactoEditable>) =>
        setData(
            'contactos',
            data.contactos.map((c, j) => (j === i ? { ...c, ...cambios } : cambios.principal ? { ...c, principal: false } : c)),
        );
    // Las filas vacías no se envían: los errores de Laravel vienen con el índice de lo enviado.
    const indiceEnviado = data.contactos.map((_, i) => data.contactos.slice(0, i + 1).filter((c) => c.valor.trim() !== '').length - 1);
    const errorContacto = (i: number, campo: string) =>
        data.contactos[i].valor.trim() === '' ? undefined : err[`contactos.${indiceEnviado[i]}.${campo}`];

    const quitarContacto = (i: number) => {
        const quedan = data.contactos.filter((_, j) => j !== i);
        if (quedan.length > 0 && !quedan.some((c) => c.principal)) {
            quedan[0] = { ...quedan[0], principal: true };
        }
        setData('contactos', quedan);
    };

    const textoFiscal = (
        campo: keyof DatosFiscales,
        label: string,
        props: { max: number; tipo?: string; placeholder?: string; className?: string },
    ) => (
        <Campo label={label} error={err[`fiscal.${campo}`]} className={props.className}>
            <input
                type={props.tipo ?? 'text'}
                maxLength={props.max}
                value={data.fiscal[campo]}
                onChange={(e) => fiscal(campo, e.target.value)}
                placeholder={props.placeholder}
                className={inputClase}
            />
        </Campo>
    );

    return (
        <AdminLayout title={editando ? 'Editar cliente' : 'Nuevo cliente'}>
            <form onSubmit={enviar} className="mx-auto max-w-3xl space-y-6">
                <div className="flex items-center justify-between gap-3">
                    <h2 className="text-lg font-semibold text-gray-800">
                        {editando ? `Editar a ${cliente.nombre} ${cliente.apellido}` : 'Nuevo cliente'}
                    </h2>
                    <Link href={volver} className="text-sm text-brand-500 hover:text-brand-600">
                        Volver
                    </Link>
                </div>

                <Seccion titulo="Datos personales" obligatoria conError={hayError(err, 'nombre', 'apellido', 'fecha_nacimiento')}>
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <Campo label="Nombre *" error={err.nombre}>
                            <input
                                type="text"
                                maxLength={80}
                                value={data.nombre}
                                onChange={(e) => setData('nombre', e.target.value)}
                                autoComplete="off"
                                className={inputClase}
                            />
                        </Campo>
                        <Campo label="Apellido *" error={err.apellido}>
                            <input
                                type="text"
                                maxLength={80}
                                value={data.apellido}
                                onChange={(e) => setData('apellido', e.target.value)}
                                autoComplete="off"
                                className={inputClase}
                            />
                        </Campo>
                        <Campo label="Fecha de nacimiento (opcional)" error={err.fecha_nacimiento}>
                            <input
                                type="date"
                                value={data.fecha_nacimiento}
                                onChange={(e) => setData('fecha_nacimiento', e.target.value)}
                                className={inputClase}
                            />
                        </Campo>
                        <Campo
                            label="Clasificación *"
                            ayuda="Se aplica sola a las órdenes nuevas del cliente (OR-F minorista, OR-M mayorista). Cambiarla queda registrado."
                            error={err.categoria}
                        >
                            <select value={data.categoria} onChange={(e) => setData('categoria', e.target.value)} className={inputClase} required>
                                {!editando && (
                                    <option value="" disabled>
                                        Elegí minorista o mayorista
                                    </option>
                                )}
                                <option value="minorista">Minorista</option>
                                <option value="mayorista">Mayorista</option>
                            </select>
                        </Campo>
                        {editando && cliente?.categoria && data.categoria !== cliente.categoria && (
                            <Campo label="Motivo del cambio de clasificación" ayuda="Las órdenes anteriores conservan la suya." error={err.categoria_motivo}>
                                <input
                                    value={data.categoria_motivo}
                                    onChange={(e) => setData('categoria_motivo', e.target.value)}
                                    maxLength={250}
                                    className={inputClase}
                                />
                            </Campo>
                        )}
                    </div>
                </Seccion>

                {!editando && (
                    <Seccion
                        titulo="Contactos"
                        descripcion="Podés cargar varios. El principal es el que se muestra en el listado."
                        accion={
                            <button
                                type="button"
                                onClick={() => setData('contactos', [...data.contactos, contactoVacio(data.contactos.length === 0)])}
                                className={botonSecundario}
                            >
                                <Plus className="size-4" aria-hidden="true" />
                                Agregar contacto
                            </button>
                        }
                    >
                        {data.contactos.length === 0 && (
                            <p className="text-sm text-gray-500">Sin contactos. Se pueden agregar ahora o más tarde desde la ficha.</p>
                        )}
                        <div className="space-y-4">
                            {data.contactos.map((c, i) => (
                                <div key={i} className="rounded-xl border border-gray-200 p-4">
                                    <div className="mb-3 flex items-center justify-between gap-3">
                                        <label className="flex items-center gap-2 text-sm text-gray-700">
                                            <input
                                                type="radio"
                                                name="contacto-principal"
                                                checked={c.principal}
                                                onChange={() => cambiarContacto(i, { principal: true })}
                                                className="size-4 accent-brand-500"
                                            />
                                            Contacto principal
                                        </label>
                                        <button
                                            type="button"
                                            onClick={() => quitarContacto(i)}
                                            className="inline-flex items-center gap-1 text-sm text-gray-500 hover:text-red-600"
                                        >
                                            <Trash2 className="size-4" aria-hidden="true" />
                                            Quitar
                                        </button>
                                    </div>
                                    <CamposContacto
                                        contacto={c}
                                        tipos={opciones.tipos_contacto}
                                        onChange={(cambios) => cambiarContacto(i, cambios)}
                                        errores={{
                                            tipo: errorContacto(i, 'tipo'),
                                            valor: errorContacto(i, 'valor'),
                                            etiqueta: errorContacto(i, 'etiqueta'),
                                            observaciones: errorContacto(i, 'observaciones'),
                                        }}
                                    />
                                </div>
                            ))}
                        </div>
                    </Seccion>
                )}

                <Seccion
                    titulo="Datos de facturación"
                    descripcion="Todos opcionales. Solo se guardan para futuras facturas."
                    abierta={conFiscal}
                    conError={hayError(err, 'fiscal.')}
                    resumen={(() => {
                        const n = Object.entries(data.fiscal).filter(([k, v]) => k !== 'pais' && v !== '').length;
                        return n > 0 ? `${n} ${n === 1 ? 'dato' : 'datos'}` : 'Sin datos';
                    })()}
                >
                    {
                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <Campo label="Tipo de identificación" error={err['fiscal.tipo_identificacion']}>
                                <select
                                    value={data.fiscal.tipo_identificacion}
                                    onChange={(e) => fiscal('tipo_identificacion', e.target.value)}
                                    className={inputClase}
                                >
                                    <option value="">Sin informar</option>
                                    {opciones.tipos_identificacion.map((t) => (
                                        <option key={t.valor} value={t.valor}>
                                            {t.texto}
                                        </option>
                                    ))}
                                </select>
                            </Campo>
                            {textoFiscal('numero_identificacion', 'Número de identificación', {
                                max: 30,
                                placeholder: 'DNI 30111222 · CUIT 20-30111222-3',
                            })}
                            {textoFiscal('razon_social', 'Razón social', { max: 150 })}
                            {textoFiscal('nombre_fiscal', 'Nombre fiscal', { max: 150 })}
                            <Campo label="Condición frente al IVA" error={err['fiscal.condicion_iva']}>
                                <select
                                    value={data.fiscal.condicion_iva}
                                    onChange={(e) => fiscal('condicion_iva', e.target.value)}
                                    className={inputClase}
                                >
                                    <option value="">Sin informar</option>
                                    {opciones.condiciones_iva.map((t) => (
                                        <option key={t.valor} value={t.valor}>
                                            {t.texto}
                                        </option>
                                    ))}
                                </select>
                            </Campo>
                            {textoFiscal('email_facturacion', 'Correo de facturación', { max: 150, tipo: 'email' })}
                            {textoFiscal('domicilio_fiscal', 'Domicilio fiscal', { max: 200, className: 'sm:col-span-2' })}
                            {textoFiscal('localidad', 'Localidad', { max: 100 })}
                            {textoFiscal('provincia', 'Provincia', { max: 100 })}
                            {textoFiscal('codigo_postal', 'Código postal', { max: 12 })}
                            {textoFiscal('pais', 'País', { max: 60 })}
                        </div>
                    }
                </Seccion>

                <Seccion
                    titulo="Observaciones"
                    abierta={Boolean(data.observaciones)}
                    conError={hayError(err, 'observaciones')}
                    resumen={cargados(data.observaciones) ? 'Con notas' : 'Sin notas'}
                >
                    <Campo label="Observaciones generales (opcional)" error={err.observaciones}>
                        <textarea
                            rows={3}
                            maxLength={5000}
                            value={data.observaciones}
                            onChange={(e) => setData('observaciones', e.target.value)}
                            className={`${inputClase} h-auto py-2`}
                        />
                    </Campo>
                </Seccion>

                <div className="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
                    <Link href={volver} className={botonSecundario}>
                        Cancelar
                    </Link>
                    <button type="submit" disabled={processing} className={botonPrimario}>
                        {processing ? 'Guardando…' : editando ? 'Guardar cambios' : 'Crear cliente'}
                    </button>
                </div>
            </form>
        </AdminLayout>
    );
}
