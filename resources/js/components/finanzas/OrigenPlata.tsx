/**
 * De dónde sale la plata para apartar módulos o pagar horas: de una cuenta del negocio o del bolsillo de un socio, como
 * aporte o como plata a devolver. El servidor vuelve a controlar todo (App\Support\Tesoreria\Bolsillo).
 */
import { Campo, inputClase } from '@/components/clientes/ui';
import { Opciones } from '@/components/finanzas/Comun';
import { moneda } from '@/types/clientes';

export type CuentaPlata = { valor: string; texto: string; saldo: string };
export type Plata = { cuentas: CuentaPlata[]; socios: { valor: string; texto: string }[] };
export type DatosPlata = {
    origen: 'cuenta' | 'bolsillo';
    cuenta_origen_id: string;
    cuenta_destino_id: string;
    socio_id: string;
    modo: '' | 'aporte' | 'devolver';
};

export const plataInicial = (plata: Plata): DatosPlata => ({
    origen: 'cuenta',
    cuenta_origen_id: '',
    cuenta_destino_id: '',
    socio_id: plata.socios[0]?.valor ?? '',
    modo: '',
});

/** ¿Está todo elegido? Con `destino`, también a qué cuenta va. */
export function plataCompleta(v: DatosPlata, destino = false): boolean {
    const sale = v.origen === 'cuenta' ? v.cuenta_origen_id !== '' : v.socio_id !== '' && v.modo !== '';
    const entra = !destino || (v.cuenta_destino_id !== '' && (v.origen === 'bolsillo' || v.cuenta_destino_id !== v.cuenta_origen_id));
    return sale && entra;
}

/** Cuentas con su saldo, para un desplegable. */
export function OpcionesCuenta({ cuentas }: { cuentas: CuentaPlata[] }) {
    return <Opciones opciones={cuentas.map((c) => ({ valor: c.valor, texto: `${c.texto} · ${moneda(c.saldo)}` }))} vacia="Elegí una cuenta" />;
}

export default function OrigenPlata({
    plata,
    valor,
    errores,
    destino = false,
    onChange,
}: {
    plata: Plata;
    valor: DatosPlata;
    errores: Record<string, string | undefined>;
    /** Pide también a qué cuenta va la plata (apartar). */
    destino?: boolean;
    onChange: (cambio: Partial<DatosPlata>) => void;
}) {
    const opcion = (activa: boolean) =>
        `flex cursor-pointer items-start gap-2 rounded-lg border px-3 py-2 text-sm ${activa ? 'border-brand-500 ring-1 ring-brand-500' : 'border-gray-200'}`;
    return (
        <div className="space-y-3">
            <fieldset className="grid gap-2 sm:grid-cols-2">
                <legend className="mb-1.5 text-sm font-medium text-gray-700">¿De dónde sale la plata?</legend>
                <label className={opcion(valor.origen === 'cuenta')}>
                    <input type="radio" name="origen-plata" className="mt-1" checked={valor.origen === 'cuenta'} onChange={() => onChange({ origen: 'cuenta' })} />
                    <span className="font-medium text-gray-800">Desde una cuenta</span>
                </label>
                <label className={`${opcion(valor.origen === 'bolsillo')} ${plata.socios.length === 0 ? 'cursor-not-allowed opacity-60' : ''}`}>
                    <input
                        type="radio"
                        name="origen-plata"
                        className="mt-1"
                        checked={valor.origen === 'bolsillo'}
                        disabled={plata.socios.length === 0}
                        onChange={() => onChange({ origen: 'bolsillo' })}
                    />
                    <span>
                        <span className="block font-medium text-gray-800">De mi bolsillo</span>
                        {plata.socios.length === 0 && <span className="block text-xs text-gray-500">No hay socios cargados en Finanzas › Cuentas.</span>}
                    </span>
                </label>
            </fieldset>
            {valor.origen === 'cuenta' ? (
                <Campo label="Sale de" error={errores.cuenta_origen_id ?? errores.cuenta_financiera_id}>
                    <select value={valor.cuenta_origen_id} onChange={(e) => onChange({ cuenta_origen_id: e.target.value })} className={inputClase}>
                        <OpcionesCuenta cuentas={plata.cuentas} />
                    </select>
                </Campo>
            ) : (
                <>
                    <Campo label="Quién la puso" error={errores.socio_id}>
                        <select value={valor.socio_id} onChange={(e) => onChange({ socio_id: e.target.value })} className={inputClase}>
                            <Opciones opciones={plata.socios} />
                        </select>
                    </Campo>
                    <fieldset className="space-y-2">
                        <legend className="mb-1.5 text-sm font-medium text-gray-700">¿Cómo queda?</legend>
                        <label className={opcion(valor.modo === 'aporte')}>
                            <input type="radio" name="modo-plata" className="mt-1" checked={valor.modo === 'aporte'} onChange={() => onChange({ modo: 'aporte' })} />
                            <span>
                                <span className="block font-medium text-gray-800">Es un aporte al negocio</span>
                                <span className="block text-xs text-gray-500">No se devuelve: queda como capital.</span>
                            </span>
                        </label>
                        <label className={opcion(valor.modo === 'devolver')}>
                            <input type="radio" name="modo-plata" className="mt-1" checked={valor.modo === 'devolver'} onChange={() => onChange({ modo: 'devolver' })} />
                            <span>
                                <span className="block font-medium text-gray-800">Hay que devolverla</span>
                                <span className="block text-xs text-gray-500">Queda anotada en Finanzas › Cuentas hasta que se devuelva.</span>
                            </span>
                        </label>
                        {errores.modo && <p className="text-xs text-red-600">{errores.modo}</p>}
                    </fieldset>
                </>
            )}
            {destino && (
                <Campo label={valor.origen === 'cuenta' ? 'Va a' : 'Entra en'} error={errores.cuenta_destino_id}>
                    <select value={valor.cuenta_destino_id} onChange={(e) => onChange({ cuenta_destino_id: e.target.value })} className={inputClase}>
                        <OpcionesCuenta cuentas={plata.cuentas.filter((c) => valor.origen === 'bolsillo' || c.valor !== valor.cuenta_origen_id)} />
                    </select>
                </Campo>
            )}
        </div>
    );
}
