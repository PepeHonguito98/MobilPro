/**
 * Confirmación en línea ("¿Crear la marca X?  [Crear]  [Cancelar]") que usan los
 * selectores del catálogo antes de dar de alta una marca o un modelo nuevo.
 */
type Props = {
    texto: string;
    detalle?: string;
    procesando: boolean;
    error?: string | null;
    onConfirmar: () => void;
    onCancelar: () => void;
};

export default function Confirmacion({ texto, detalle, procesando, error, onConfirmar, onCancelar }: Props) {
    return (
        <div role="alertdialog" aria-label={texto} className="space-y-2 rounded-lg border border-brand-200 bg-brand-50 p-3 text-sm">
            <p className="font-medium text-gray-800">{texto}</p>
            {detalle && <p className="text-xs text-gray-600">{detalle}</p>}
            {error && <p className="text-xs text-red-500">{error}</p>}
            <div className="flex gap-2">
                <button
                    type="button"
                    onClick={onConfirmar}
                    disabled={procesando}
                    className="rounded-lg bg-brand-500 px-3 py-1.5 text-sm font-medium text-white hover:bg-brand-600 disabled:opacity-60"
                >
                    {procesando ? 'Creando…' : 'Sí, crear'}
                </button>
                <button
                    type="button"
                    onClick={onCancelar}
                    className="rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-sm text-gray-700 hover:bg-gray-50"
                >
                    Cancelar
                </button>
            </div>
        </div>
    );
}
