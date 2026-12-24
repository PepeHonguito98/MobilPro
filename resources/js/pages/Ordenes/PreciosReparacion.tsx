/**
 * O4: lista de precios estándar de reparaciones. Precio general por tipo de trabajo (minorista y mayorista) y, si hace
 * falta, uno específico para un modelo, que manda sobre el general. Dos conceptos: el total (lo que paga el cliente,
 * repuesto incluido; se propone al cargar la orden) y la mano de obra sola (para cotizar con el repuesto aparte).
 * Cada importe se guarda al salir del campo; vacío = sin precio de lista.
 */
import { router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { route } from 'ziggy-js';
import { AvisoExito, inputClase } from '@/components/clientes/ui';
import SelectorDispositivo from '@/components/operaciones/SelectorDispositivo';
import AdminLayout from '@/layouts/AdminLayout';
import { soloImporte } from '@/lib/importe';
import { nombreEquipo } from '@/lib/nombreEquipo';
import type { DispositivoOpcion } from '@/types/inventario';

type Categoria = 'minorista' | 'mayorista';
type Concepto = 'total' | 'mano_obra';
type Valores = { minorista: string | null; mayorista: string | null; mano_minorista: string | null; mano_mayorista: string | null };
type Tipo = Valores & { id: number; nombre: string };
type Modelo = { dispositivo_id: number; modelo: string; precios: (Valores & { tipo_trabajo_id: number })[] };
type Props = { migrada: boolean; mano_obra: boolean; lista: { tipos: Tipo[]; modelos: Modelo[] } };

const SIN_VALORES: Valores = { minorista: null, mayorista: null, mano_minorista: null, mano_mayorista: null };
/** Columnas de la tabla: total y, si la base tiene la migración, mano de obra. */
const COLUMNAS: { clave: keyof Valores; categoria: Categoria; concepto: Concepto; titulo: string }[] = [
    { clave: 'minorista', categoria: 'minorista', concepto: 'total', titulo: 'Total minorista' },
    { clave: 'mayorista', categoria: 'mayorista', concepto: 'total', titulo: 'Total mayorista' },
    { clave: 'mano_minorista', categoria: 'minorista', concepto: 'mano_obra', titulo: 'Mano de obra minorista' },
    { clave: 'mano_mayorista', categoria: 'mayorista', concepto: 'mano_obra', titulo: 'Mano de obra mayorista' },
];

const aPantalla = (v: string | null) => (v === null ? '' : v.replace(/\.00$/, '').replace('.', ','));

function CeldaPrecio({
    tipoId,
    dispositivoId,
    categoria,
    concepto,
    titulo,
    valor,
}: {
    tipoId: number;
    dispositivoId: number | null;
    categoria: Categoria;
    concepto: Concepto;
    titulo: string;
    valor: string | null;
}) {
    const [texto, setTexto] = useState(aPantalla(valor));
    const guardar = () => {
        if (texto === aPantalla(valor)) return;
        router.post(
            route('panel.precios_reparacion.guardar'),
            { tipo_trabajo_id: tipoId, dispositivo_id: dispositivoId, categoria, concepto, precio: texto },
            { preserveScroll: true, preserveState: true },
        );
    };
    return (
        <input
            inputMode="decimal"
            aria-label={titulo}
            value={texto}
            onChange={(e) => setTexto(soloImporte(e.target.value))}
            onBlur={guardar}
            onKeyDown={(e) => e.key === 'Enter' && (e.target as HTMLInputElement).blur()}
            placeholder="Sin precio"
            className={`${inputClase} w-32 text-right`}
        />
    );
}

function Tabla({ tipos, dispositivoId, manoObra, valores }: { tipos: Tipo[]; dispositivoId: number | null; manoObra: boolean; valores: (t: Tipo) => Valores }) {
    const columnas = manoObra ? COLUMNAS : COLUMNAS.filter((c) => c.concepto === 'total');
    return (
        <div className="custom-scrollbar overflow-x-auto">
            <table className="w-full text-sm">
                <thead>
                    <tr className="text-left text-xs text-gray-500">
                        <th className="py-2 font-medium">Tipo de trabajo</th>
                        {columnas.map((c) => (
                            <th key={c.clave} className="py-2 pl-2 text-right font-medium">
                                {c.titulo}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody className="divide-y divide-gray-100">
                    {tipos.map((t) => {
                        const v = valores(t);
                        return (
                            <tr key={`${dispositivoId ?? 'g'}-${t.id}`}>
                                <td className="py-2 pr-3 text-gray-800">{t.nombre}</td>
                                {columnas.map((c) => (
                                    <td key={c.clave} className="py-2 pl-2 text-right">
                                        <CeldaPrecio
                                            key={`${t.id}-${c.clave}-${v[c.clave]}`}
                                            tipoId={t.id}
                                            dispositivoId={dispositivoId}
                                            categoria={c.categoria}
                                            concepto={c.concepto}
                                            titulo={`${c.titulo} de ${t.nombre}`}
                                            valor={v[c.clave]}
                                        />
                                    </td>
                                ))}
                            </tr>
                        );
                    })}
                </tbody>
            </table>
        </div>
    );
}

export default function PreciosReparacion({ migrada, mano_obra, lista }: Props) {
    const { errors } = usePage().props as { errors: Record<string, string> };
    const [modelo, setModelo] = useState<DispositivoOpcion | null>(null);
    const deModelo = (id: number) => lista.modelos.find((m) => m.dispositivo_id === id);

    return (
        <AdminLayout title="Precios de reparación">
            <AvisoExito />
            <div className="space-y-4">
                <section className="rounded-2xl border border-gray-200 bg-white p-5">
                    <h2 className="text-lg font-semibold text-gray-800">Precios de reparación</h2>
                    <p className="mt-1 text-sm text-gray-600">
                        <strong>Total:</strong> lo que paga el cliente, repuesto incluido. Al cargar una orden se propone la suma de los tipos de trabajo
                        elegidos, según el modelo y si el cliente es minorista o mayorista; se puede cambiar.
                        {mano_obra && (
                            <>
                                {' '}
                                <strong>Mano de obra:</strong> solo el trabajo, para cotizar con el repuesto aparte (a su precio de venta).
                            </>
                        )}{' '}
                        Cada precio se guarda al salir del campo; vacío = sin precio de lista.
                    </p>
                    {!migrada && (
                        <p className="mt-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">
                            Esta base todavía no tiene la lista de precios: falta aplicar la migración.
                        </p>
                    )}
                    {Object.values(errors).length > 0 && <p className="mt-3 text-sm text-red-600">{Object.values(errors)[0]}</p>}
                </section>

                {migrada && (
                    <>
                        <section className="rounded-2xl border border-gray-200 bg-white p-5">
                            <h3 className="mb-2 text-base font-semibold text-gray-800">Generales (cualquier modelo)</h3>
                            <Tabla tipos={lista.tipos} dispositivoId={null} manoObra={mano_obra} valores={(t) => t} />
                        </section>

                        <section className="space-y-3 rounded-2xl border border-gray-200 bg-white p-5">
                            <h3 className="text-base font-semibold text-gray-800">Para un modelo puntual</h3>
                            <p className="text-sm text-gray-600">Mandan sobre el general. Elegí el modelo y cargá solo los trabajos que cambian de precio.</p>
                            <SelectorDispositivo valor={modelo} onChange={setModelo} />
                            {modelo && (
                                <div className="rounded-xl border border-brand-200 p-3">
                                    <p className="mb-1 font-medium text-gray-800">{nombreEquipo(modelo.marca, modelo.etiqueta ?? modelo.modelo)}</p>
                                    <Tabla
                                        tipos={lista.tipos}
                                        dispositivoId={modelo.id}
                                        manoObra={mano_obra}
                                        valores={(t) => deModelo(modelo.id)?.precios.find((p) => p.tipo_trabajo_id === t.id) ?? SIN_VALORES}
                                    />
                                </div>
                            )}
                            {lista.modelos.length > 0 && (
                                <div>
                                    <p className="mb-1 text-sm font-medium text-gray-700">Modelos con precio propio</p>
                                    <ul className="space-y-2 text-sm">
                                        {lista.modelos.map((m) => (
                                            <li key={m.dispositivo_id} className="rounded-lg bg-gray-50 px-3 py-2">
                                                <span className="font-medium text-gray-800">{m.modelo}</span>
                                                <span className="text-gray-600">
                                                    {' · '}
                                                    {m.precios
                                                        .map((p) => {
                                                            const tipo = lista.tipos.find((t) => t.id === p.tipo_trabajo_id)?.nombre ?? 'Trabajo';
                                                            const partes = [
                                                                p.minorista && `min. $${aPantalla(p.minorista)}`,
                                                                p.mayorista && `may. $${aPantalla(p.mayorista)}`,
                                                                p.mano_minorista && `M.O. min. $${aPantalla(p.mano_minorista)}`,
                                                                p.mano_mayorista && `M.O. may. $${aPantalla(p.mano_mayorista)}`,
                                                            ];
                                                            return `${tipo}: ${partes.filter(Boolean).join(' / ')}`;
                                                        })
                                                        .join(' · ')}
                                                </span>
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            )}
                        </section>
                    </>
                )}
            </div>
        </AdminLayout>
    );
}
