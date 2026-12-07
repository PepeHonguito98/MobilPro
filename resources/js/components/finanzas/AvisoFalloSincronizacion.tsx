/** Etapa 21.5: la sincronización automática falló; la operación comercial quedó registrada igual. */
export default function AvisoFallo({ fallo }: { fallo: { mensaje: string; fecha: string } }) {
    return (
        <p className="mb-4 rounded-xl border border-red-200 bg-red-50 px-4 py-2 text-sm text-red-800" role="alert">
            La última generación automática de asientos falló ({fallo.fecha}): {fallo.mensaje}. Las operaciones quedaron registradas; sus asientos
            quedan pendientes hasta que «Sincronizar» termine bien.
        </p>
    );
}
