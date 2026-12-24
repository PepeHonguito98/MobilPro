/**
 * Celda de un «Modo edición» tipo planilla para texto o una lista de opciones (como la del inventario para importes):
 * doble clic (o Enter / F2) abre el campo; Enter o salir de la celda guarda al instante; Esc cancela; Tab guarda y pasa
 * a la misma columna de la fila siguiente. Guarda con PATCH {campo, valor} y devuelve lo que responde el servidor.
 */
import { useEffect, useRef, useState } from "react";
import type { ReactNode } from "react";
import { enviarJson } from "@/lib/http";

type Props<T> = {
    url: string;
    campo: string;
    /** Nombre del campo para el lector de pantalla. */
    etiqueta: string;
    valor: string | null;
    /** Con opciones, un desplegable; sin ellas, un campo de texto. */
    opciones?: Record<string, string>;
    /** Vacío permitido (se guarda como vacío). */
    vacioPermitido?: boolean;
    editando: boolean;
    onAbrir: () => void;
    /** siguiente = pasar a la fila de abajo (Tab). */
    onCerrar: (siguiente: boolean) => void;
    onGuardado: (respuesta: T) => void;
    children: ReactNode;
};

export default function CeldaPlanilla<T>({
    url,
    campo,
    etiqueta,
    valor,
    opciones,
    vacioPermitido = true,
    editando,
    onAbrir,
    onCerrar,
    onGuardado,
    children,
}: Props<T>) {
    const [texto, setTexto] = useState(valor ?? "");
    const [estado, setEstado] = useState<"normal" | "guardando" | "ok" | "error">("normal");
    const [error, setError] = useState<string | null>(null);
    const input = useRef<HTMLInputElement & HTMLSelectElement>(null);
    const cerrando = useRef(false);

    useEffect(() => {
        if (editando) {
            setTexto(valor ?? "");
            setError(null);
            cerrando.current = false;
            requestAnimationFrame(() => {
                input.current?.focus();
                if (!opciones) {
                    input.current?.select();
                }
            });
        }
    }, [editando, valor, opciones]);

    const guardar = async (siguiente: boolean, nuevo = texto) => {
        if (cerrando.current) {
            return;
        }
        cerrando.current = true;
        if (nuevo.trim() === (valor ?? "").trim() || (!vacioPermitido && nuevo.trim() === "")) {
            onCerrar(siguiente);
            return;
        }
        setEstado("guardando");
        const r = await enviarJson<T & { errors?: Record<string, string[]> }>(url, "PATCH", {
            campo,
            valor: nuevo.trim(),
        });
        if (r.ok) {
            onGuardado(r.datos);
            setEstado("ok");
            setTimeout(() => setEstado("normal"), 900);
            onCerrar(siguiente);
            return;
        }
        cerrando.current = false;
        setEstado("error");
        setError(
            r.datos.errors?.valor?.[0] ??
                r.datos.errors?.campo?.[0] ??
                r.datos.message ??
                "No se pudo guardar.",
        );
        input.current?.focus();
    };

    const teclas = (e: React.KeyboardEvent) => {
        if (e.key === "Enter" || e.key === "Tab") {
            e.preventDefault();
            void guardar(e.key === "Tab");
        } else if (e.key === "Escape") {
            e.preventDefault();
            cerrando.current = true;
            onCerrar(false);
        }
    };
    const clase = `w-full min-w-28 rounded border bg-white px-2 py-1 text-sm focus:outline-none ${error ? "border-red-500 ring-2 ring-red-200" : "border-brand-500 ring-2 ring-brand-200"}`;

    if (editando) {
        return (
            <div className="relative">
                {opciones ? (
                    <select
                        ref={input}
                        value={texto}
                        aria-label={etiqueta}
                        onChange={(e) => {
                            setTexto(e.target.value);
                            void guardar(false, e.target.value);
                        }}
                        onKeyDown={teclas}
                        onBlur={() => void guardar(false)}
                        disabled={estado === "guardando"}
                        className={clase}
                    >
                        {Object.entries(opciones).map(([k, v]) => (
                            <option key={k} value={k}>
                                {v}
                            </option>
                        ))}
                    </select>
                ) : (
                    <input
                        ref={input}
                        value={texto}
                        aria-label={etiqueta}
                        onChange={(e) => {
                            setTexto(e.target.value);
                            setError(null);
                        }}
                        onKeyDown={teclas}
                        onBlur={() => void guardar(false)}
                        disabled={estado === "guardando"}
                        className={clase}
                    />
                )}
                {error && (
                    <span className="absolute top-full left-0 z-20 mt-1 w-56 rounded bg-red-600 px-2 py-1 text-left text-xs text-white shadow">
                        {error}
                    </span>
                )}
            </div>
        );
    }

    return (
        <div
            role="button"
            tabIndex={0}
            title="Doble clic para cambiar"
            aria-label={`${etiqueta}: doble clic para cambiar`}
            onDoubleClick={onAbrir}
            onKeyDown={(e) => {
                if (e.key === "Enter" || e.key === "F2") {
                    e.preventDefault();
                    onAbrir();
                }
            }}
            className={`-mx-1 min-h-6 cursor-cell rounded px-1 transition-colors outline-dashed outline-1 outline-gray-300 hover:bg-brand-50 focus:outline-brand-500 ${estado === "ok" ? "bg-green-100" : ""} ${estado === "guardando" ? "opacity-50" : ""}`}
        >
            {children}
        </div>
    );
}
