/**
 * Detalle auditable de un número de las estadísticas del equipo: qué se cuenta y los registros que se contaron (fecha,
 * persona, valor y la orden o venta, con enlace si quien mira la puede abrir). Lo arma el servidor
 * (EstadisticasPersonas::detalle); los importes llegan solo a quien los puede ver.
 */
import { Link } from "@inertiajs/react";
import { useEffect, useState } from "react";
import { route } from "ziggy-js";
import { Modal } from "@/components/clientes/ui";
import { formato } from "@/components/estadisticas/comun";
import type { Indicador } from "@/components/estadisticas/comun";

export type PedidoDetalle = { indicador: string; titulo: string; personas: number[] | null };

type Respuesta = {
    nombre: string;
    como: string;
    importe: boolean;
    total: number;
    suma: number | string;
    filas: {
        fecha: string;
        persona: string;
        valor: number | string;
        referencia: { texto: string; url: string | null } | null;
    }[];
};

const fecha = (f: string) =>
    `${f.slice(8, 10)}/${f.slice(5, 7)}/${f.slice(0, 4)} ${f.slice(11, 16)}`;

export default function DetalleNumero({
    pedido,
    desde,
    hasta,
    onClose,
}: {
    pedido: PedidoDetalle | null;
    desde: string;
    hasta: string;
    onClose: () => void;
}) {
    const [datos, setDatos] = useState<Respuesta | null>(null);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        if (!pedido) {
            return;
        }
        setDatos(null);
        setError(null);
        const consulta: Record<string, unknown> = { indicador: pedido.indicador, desde, hasta };
        if (pedido.personas) {
            consulta.personas = pedido.personas;
        }
        const control = new AbortController();
        fetch(route("panel.estadisticas.equipo.detalle", consulta), {
            headers: { Accept: "application/json" },
            credentials: "same-origin",
            signal: control.signal,
        })
            .then(async (r) => {
                if (!r.ok) {
                    throw new Error(
                        r.status === 403
                            ? "No tenés permiso para ver este detalle."
                            : "No se pudo cargar el detalle.",
                    );
                }
                setDatos(await r.json());
            })
            .catch((e: Error) => e.name !== "AbortError" && setError(e.message));
        return () => control.abort();
    }, [pedido, desde, hasta]);

    const valor = (v: number | string) => formato(pedido?.indicador as Indicador, v);

    return (
        <Modal abierto={pedido !== null} titulo={pedido?.titulo ?? ""} onClose={onClose}>
            {error ? (
                <p className="text-sm text-red-600">{error}</p>
            ) : !datos ? (
                <p className="animate-pulse text-sm text-gray-500">Cargando los registros…</p>
            ) : (
                <div className="space-y-3">
                    <p className="rounded-xl bg-gray-50 p-3 text-sm text-gray-700">
                        <span className="font-medium">Qué se cuenta: </span>
                        {datos.como}
                    </p>
                    <p className="text-sm text-gray-700">
                        {datos.total} {datos.total === 1 ? "registro" : "registros"} · Total:{" "}
                        <span className="font-semibold tabular-nums">{valor(datos.suma)}</span>
                        {datos.filas.length < datos.total && (
                            <span className="text-gray-500">
                                {" "}
                                (se muestran los {datos.filas.length} más recientes)
                            </span>
                        )}
                    </p>
                    {datos.filas.length === 0 ? (
                        <p className="text-sm text-gray-500">No hay registros en el período.</p>
                    ) : (
                        <ul className="divide-y divide-gray-100 text-sm">
                            {datos.filas.map((f, i) => (
                                <li key={i} className="flex items-start justify-between gap-3 py-2">
                                    <div className="min-w-0">
                                        <p className="text-gray-800">
                                            {f.referencia ? (
                                                f.referencia.url ? (
                                                    <Link
                                                        href={f.referencia.url}
                                                        className="font-medium text-brand-600 hover:underline"
                                                    >
                                                        {f.referencia.texto}
                                                    </Link>
                                                ) : (
                                                    f.referencia.texto
                                                )
                                            ) : (
                                                "—"
                                            )}
                                        </p>
                                        <p className="text-xs text-gray-500">
                                            {fecha(f.fecha)} · {f.persona}
                                        </p>
                                    </div>
                                    <span className="shrink-0 font-medium text-gray-800 tabular-nums">
                                        {valor(f.valor)}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            )}
        </Modal>
    );
}
