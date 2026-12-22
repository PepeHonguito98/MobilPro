/**
 * Cuentas marcadas para los gráficos (Cuentas, Balances e Informes). Un toque marca o desmarca; la elección se guarda
 * en las preferencias del usuario y los gráficos se recalculan en el servidor. «Sin cuenta asignada» agrupa los
 * movimientos anteriores a las cuentas financieras. Las cuentas en divisa van en su propio grupo, con su saldo en la
 * divisa y convertido a pesos al valor actual de Divisas.
 *
 * En Cuentas se suma la tarjeta «Plata a favor de clientes» (aFavor): desmarcada al entrar y sin guardarse. Marcada,
 * cada cuenta muestra cuánto de su saldo es plata de clientes (por los últimos cobros de cada uno). No cambia los
 * gráficos ni los saldos.
 */
import { router } from '@inertiajs/react';
import { Check } from 'lucide-react';
import { route } from 'ziggy-js';
import { enMoneda } from '@/components/finanzas/Divisa';
import { moneda } from '@/types/clientes';

export type CuentaSeleccion = {
    id: number;
    nombre: string;
    color: string;
    /** En pesos (una divisa, convertida a `valor`). */
    saldo: string;
    activa: boolean;
    marcada: boolean;
    moneda: string;
    /** En la moneda de la cuenta. */
    saldo_moneda: string;
    /** Pesos por unidad; null en pesos o si la divisa no tiene valor cargado. */
    valor: string | null;
};

/** Plata a favor de clientes repartida por cuenta (id de la cuenta, 0 = sin cuenta asignada). */
export type AFavorCuentas = {
    total: string;
    cuentas: Record<number, string> | string[];
    sin_cobro: string;
    marcada: boolean;
    onAlternar: () => void;
};

export default function SelectorCuentas({ cuentas, conSaldo = false, aFavor }: { cuentas: CuentaSeleccion[]; conSaldo?: boolean; aFavor?: AFavorCuentas }) {
    if (cuentas.length === 0 && !aFavor) {
        return null;
    }
    const guardar = (ocultas: number[]) =>
        router.put(route('panel.finanzas.cuentas.seleccion'), { ocultas }, { preserveScroll: true, preserveState: true });
    const ocultas = cuentas.filter((c) => !c.marcada).map((c) => c.id);
    const alternar = (c: CuentaSeleccion) => guardar(c.marcada ? [...ocultas, c.id] : ocultas.filter((id) => id !== c.id));

    const enPesos = cuentas.filter((c) => c.moneda === 'ARS');
    const enDivisa = cuentas.filter((c) => c.moneda !== 'ARS');
    const valores = [...new Map(enDivisa.filter((c) => c.valor !== null).map((c) => [c.moneda, c.valor as string]))];
    const sinValor = [...new Set(enDivisa.filter((c) => c.valor === null).map((c) => c.moneda))];
    // Cuánto de cada cuenta es de clientes (solo con la tarjeta marcada).
    const deClientes = (id: number): string | null => {
        if (!aFavor?.marcada) return null;
        const v = (aFavor.cuentas as Record<number, string>)[id];
        return v !== undefined && Number(v) > 0 ? v : null;
    };
    const reparto = aFavor?.marcada
        ? [
              ...cuentas.filter((c) => deClientes(c.id) !== null).map((c) => `${c.nombre} ${moneda(deClientes(c.id) ?? '0')}`),
              ...(Number(aFavor.sin_cobro) > 0 ? [`sin cobro registrado ${moneda(aFavor.sin_cobro)}`] : []),
          ]
        : [];
    const grilla = (grupo: CuentaSeleccion[], conAFavor = false) => (
        <div className="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-4">
            {conAFavor && aFavor && (
                <button
                    type="button"
                    onClick={aFavor.onAlternar}
                    aria-pressed={aFavor.marcada}
                    title={aFavor.marcada ? 'Dejar de marcar las cuentas' : 'Marcar en qué cuentas está la plata de los clientes'}
                    className={`relative rounded-xl border-2 border-dashed px-3 py-2 text-left transition ${
                        aFavor.marcada ? 'border-amber-500 bg-amber-50 text-amber-900' : 'border-gray-300 bg-white text-gray-600'
                    }`}
                >
                    <span className="block truncate pr-5 text-sm font-medium">Plata a favor de clientes</span>
                    <span className="block text-base font-semibold tabular-nums">{moneda(aFavor.total)}</span>
                    {aFavor.marcada && <Check className="absolute top-2 right-2 size-4" aria-hidden="true" />}
                </button>
            )}
            {grupo.map((c) => (
                <button
                    key={c.id}
                    type="button"
                    onClick={() => alternar(c)}
                    aria-pressed={c.marcada}
                    title={c.marcada ? 'Quitar de los gráficos' : 'Mostrar en los gráficos'}
                    className={`relative rounded-xl px-3 py-2 text-left text-white shadow-sm transition ${c.marcada ? '' : 'opacity-35 grayscale'} ${
                        deClientes(c.id) !== null ? 'ring-2 ring-amber-500 ring-offset-2' : ''
                    }`}
                    style={{ backgroundColor: c.color }}
                >
                    <span className="block truncate pr-5 text-sm font-medium [text-shadow:0_1px_2px_rgb(0_0_0/0.35)]">{c.nombre}</span>
                    {conSaldo && (
                        <span className="block text-base font-semibold tabular-nums [text-shadow:0_1px_2px_rgb(0_0_0/0.35)]">{enMoneda(c.moneda, c.saldo_moneda)}</span>
                    )}
                    {conSaldo && c.valor !== null && (
                        <span className="block text-xs tabular-nums [text-shadow:0_1px_2px_rgb(0_0_0/0.35)]">= {moneda(c.saldo)}</span>
                    )}
                    {deClientes(c.id) !== null && (
                        <span className="mt-1 block rounded bg-amber-100 px-1.5 py-0.5 text-xs font-medium text-amber-900 tabular-nums">
                            de clientes: {moneda(deClientes(c.id) ?? '0')}
                        </span>
                    )}
                    {c.marcada && <Check className="absolute top-2 right-2 size-4" aria-hidden="true" />}
                </button>
            ))}
        </div>
    );

    return (
        <div className="mb-4 rounded-2xl border border-gray-200 bg-white p-3">
            <div className="mb-2 flex items-center justify-between gap-2">
                <p className="text-xs font-medium text-gray-500">Cuentas en los gráficos ({cuentas.length - ocultas.length} de {cuentas.length})</p>
                <div className="flex gap-3 text-xs">
                    <button type="button" onClick={() => guardar([])} className="font-medium text-brand-600 hover:underline" disabled={ocultas.length === 0}>
                        Todas
                    </button>
                    <button type="button" onClick={() => guardar(cuentas.map((c) => c.id))} className="text-gray-500 hover:underline">
                        Ninguna
                    </button>
                </div>
            </div>
            {grilla(enPesos, true)}
            {aFavor?.marcada && (
                <p className="mt-2 text-xs text-amber-900">
                    {Number(aFavor.total) > 0
                        ? `La plata a favor de clientes está en: ${reparto.join(' · ')}. Se calcula por los últimos cobros de cada cliente; si después la pasaste a otra cuenta, sigue figurando donde entró.`
                        : 'Ningún cliente tiene plata a favor.'}
                </p>
            )}
            {enDivisa.length > 0 && (
                <div role="group" aria-label="Cuentas en divisas" className={enPesos.length > 0 ? 'mt-3 border-t border-gray-100 pt-3' : ''}>
                    <p className="mb-2 text-xs font-medium text-gray-500">Cuentas en divisas</p>
                    {grilla(enDivisa)}
                    {valores.length > 0 && (
                        <p className="mt-2 text-xs text-gray-500">
                            En los gráficos, los saldos se convierten al valor cargado en Divisas ({valores.map(([m, v]) => `1 ${m} = ${moneda(v)}`).join(' · ')}); los
                            ingresos y egresos, a la cotización de cada movimiento.
                        </p>
                    )}
                    {sinValor.length > 0 && (
                        <p className="mt-2 text-xs text-amber-800" role="alert">
                            {sinValor.join(', ')} no tiene valor cargado en Divisas: su saldo no suma en los gráficos.
                        </p>
                    )}
                </div>
            )}
        </div>
    );
}
