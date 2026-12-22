/**
 * Etiquetas de las cajas del estante (/panel/inventario/etiquetas): 10 × 9,5 cm, 6 por hoja A4 (2 × 3), con líneas
 * de corte. Se imprimen o se guardan como PDF desde el navegador (Imprimir → Guardar como PDF, tamaño A4, márgenes
 * «ninguno», escala 100 %).
 *
 * Las cajas las calcula Laravel con el stock de ahora (EtiquetasCajas): un código con más de 3 unidades ocupa una
 * caja cada 10; los de 1 a 3 unidades comparten caja (hasta 3 códigos). La hoja de control es la lista ordenada de
 * cajas para revisar el estante y ver si falta alguna.
 *
 * Dos modos: «Por rango» (lo de arriba) y «Elegir artículos»: una lista armada a mano (con o sin stock), con la
 * cantidad de etiquetas de cada uno y cajas compartidas elegidas a mano. Se guarda en el equipo (localStorage).
 * En los dos se puede empezar en otra posición de la hoja (para usar una hoja ya empezada) y quitar etiquetas
 * desde la vista previa.
 */
import { Head, Link, router } from "@inertiajs/react";
import { ArrowLeft, Link2, Printer, Trash2, Unlink, X } from "lucide-react";
import { useEffect, useMemo, useState } from "react";
import type { FormEvent } from "react";
import { route } from "ziggy-js";
import {
    botonPrimario,
    botonSecundario,
    Campo,
    inputClase,
} from "@/components/clientes/ui";
import { MarcaDemo } from "@/components/entorno/Entorno";
import GenerarCodigosCaja from "@/components/inventario/GenerarCodigosCaja";
import { useBusqueda } from "@/lib/busqueda";

type CodigoEnCaja = { codigo: string; nombre: string; unidades: number };
type Caja = {
    marca: string;
    prefijo: string;
    numero: number;
    total: number;
    codigos: CodigoEnCaja[];
};

/** Un módulo con código de caja (buscador y lista a mano). */
type Articulo = {
    id: number;
    codigo: string;
    nombre: string;
    marca: string;
    stock: number;
};
/** Fila de la lista a mano: un artículo con N etiquetas, o de 2 a 3 artículos en una caja compartida (1 etiqueta). */
type Fila = { clave: string; articulos: Articulo[]; etiquetas: number };
type Modo = "rango" | "lista";

type Props = {
    cajas: Caja[];
    filtros: {
        marca: string;
        desde: number | null;
        hasta: number | null;
        codigos: string;
        control: boolean;
    };
    marcas: { nombre: string; prefijo: string }[];
    capacidad: number;
    preseleccion: Articulo | null;
};

const POR_HOJA = 6;
const MAX_ETIQUETAS = 20;
const MAX_COMPARTIDA = 3;
const CLAVE_MODO = "mobilpro.etiquetas.modo";
const CLAVE_LISTA = "mobilpro.etiquetas.lista";

function leerLista(): Fila[] {
    try {
        const v = JSON.parse(localStorage.getItem(CLAVE_LISTA) ?? "[]");
        return Array.isArray(v)
            ? (v as Fila[]).filter(
                  (f) => Array.isArray(f?.articulos) && f.articulos.length > 0,
              )
            : [];
    } catch {
        return [];
    }
}

const sugeridas = (a: Articulo, capacidad: number) =>
    Math.min(MAX_ETIQUETAS, Math.max(1, Math.ceil(a.stock / capacidad)));
const filaDe = (a: Articulo, capacidad: number): Fila => ({
    clave: String(a.id),
    articulos: [a],
    etiquetas: sugeridas(a, capacidad),
});

/** Etiquetas de una fila, con la misma forma que las cajas que arma Laravel. */
function cajasDeFila(f: Fila): Caja[] {
    const codigos = f.articulos.map((a) => ({
        codigo: a.codigo,
        nombre: a.nombre,
        unidades: a.stock,
    }));
    const marca = [...new Set(f.articulos.map((a) => a.marca))].join(" / ");
    const prefijo = f.articulos[0].codigo.split("-")[0];
    if (f.articulos.length > 1) {
        return [{ marca, prefijo, numero: 1, total: 1, codigos }];
    }
    return Array.from({ length: f.etiquetas }, (_, i) => ({
        marca,
        prefijo,
        numero: i + 1,
        total: f.etiquetas,
        codigos,
    }));
}

/** Partes de un lote en grupos de n (hojas de 6 etiquetas, páginas de la hoja de control). */
function enGrupos<T>(lista: T[], n: number): T[][] {
    const grupos: T[][] = [];
    for (let i = 0; i < lista.length; i += n) {
        grupos.push(lista.slice(i, i + n));
    }
    return grupos;
}

/** Texto de la caja para la hoja de control: «SAM-001 · 2 de 3» o «SAM-004/M + SAM-005 + SAM-006/O». */
const textoCaja = (c: Caja) =>
    c.codigos.length > 1
        ? c.codigos.map((x) => x.codigo).join(" + ")
        : `${c.codigos[0].codigo}${c.total > 1 ? ` · ${c.numero} de ${c.total}` : ""}`;

function Etiqueta({ caja, onQuitar }: { caja: Caja; onQuitar: () => void }) {
    const compartida = caja.codigos.length > 1;

    return (
        <div className="group relative flex h-[95mm] w-[100mm] flex-col overflow-hidden border border-dashed border-black p-[6mm] text-black">
            <button
                type="button"
                onClick={onQuitar}
                title="Quitar esta etiqueta de la impresión"
                aria-label={`Quitar la etiqueta ${textoCaja(caja)}`}
                className="absolute top-[0.8mm] right-[0.8mm] rounded-full border border-gray-300 bg-white p-0.5 text-gray-500 opacity-60 hover:border-red-400 hover:text-red-600 hover:opacity-100 group-hover:opacity-100 print:hidden"
            >
                <X className="size-3.5" aria-hidden="true" />
            </button>
            <div className="flex items-baseline justify-between text-[11pt] font-semibold tracking-wide text-black uppercase">
                <span>{caja.marca}</span>
                {caja.total > 1 && (
                    <span>
                        Caja {caja.numero} de {caja.total}
                    </span>
                )}
                {compartida && <span>Caja compartida</span>}
            </div>
            {compartida ? (
                <div className="mt-[4mm] flex flex-1 flex-col justify-center gap-[4mm]">
                    {caja.codigos.map((c) => (
                        <div
                            key={c.codigo}
                            className="border-b border-black pb-[2mm] last:border-0"
                        >
                            <div className="font-mono text-[24pt] leading-none font-bold">
                                {c.codigo}
                            </div>
                            <div className="mt-[1mm] line-clamp-2 text-[10pt] leading-tight">
                                {c.nombre}
                            </div>
                        </div>
                    ))}
                </div>
            ) : (
                <div className="flex flex-1 flex-col justify-center text-center">
                    <div className="font-mono text-[46pt] leading-none font-bold">
                        {caja.codigos[0].codigo}
                    </div>
                    <div className="mt-[5mm] line-clamp-3 text-[14pt] leading-tight">
                        {caja.codigos[0].nombre}
                    </div>
                </div>
            )}
        </div>
    );
}

/** Lugar vacío al principio de la hoja (no se imprime nada). */
function Vacia() {
    return (
        <div className="flex h-[95mm] w-[100mm] items-center justify-center border border-dashed border-gray-300 text-sm text-gray-400 print:invisible">
            Lugar ya usado
        </div>
    );
}

/** Modo «Elegir artículos»: buscador y lista a mano. */
function ListaManual({
    lista,
    setLista,
    capacidad,
}: {
    lista: Fila[];
    setLista: (f: (l: Fila[]) => Fila[]) => void;
    capacidad: number;
}) {
    const [texto, setTexto] = useState("");
    const [elegidas, setElegidas] = useState<string[]>([]);
    const termino = texto.trim();
    const { resultados, buscando, buscado } = useBusqueda<Articulo>(
        termino.length < 2
            ? null
            : route("panel.inventario.etiquetas.buscar", { q: termino }),
    );

    const enLista = new Set(lista.flatMap((f) => f.articulos.map((a) => a.id)));
    const agregar = (a: Articulo) => {
        if (!enLista.has(a.id)) {
            setLista((l) => [...l, filaDe(a, capacidad)]);
        }
    };
    const cambiar = (clave: string, etiquetas: number) =>
        setLista((l) =>
            l.map((f) =>
                f.clave === clave
                    ? {
                          ...f,
                          etiquetas: Math.min(
                              MAX_ETIQUETAS,
                              Math.max(1, etiquetas || 1),
                          ),
                      }
                    : f,
            ),
        );
    const quitar = (clave: string) => {
        setLista((l) => l.filter((f) => f.clave !== clave));
        setElegidas((e) => e.filter((c) => c !== clave));
    };
    const alternar = (clave: string) =>
        setElegidas((e) =>
            e.includes(clave) ? e.filter((c) => c !== clave) : [...e, clave],
        );

    const filasElegidas = lista.filter((f) => elegidas.includes(f.clave));
    const juntables =
        filasElegidas.length >= 2 &&
        filasElegidas.every(
            (f) => f.articulos.length === 1 && f.etiquetas === 1,
        ) &&
        filasElegidas.length <= MAX_COMPARTIDA;
    const juntar = () => {
        const articulos = filasElegidas.flatMap((f) => f.articulos);
        const nueva: Fila = {
            clave: articulos.map((a) => a.id).join("+"),
            articulos,
            etiquetas: 1,
        };
        // La compartida queda donde estaba la primera elegida.
        setLista((l) => {
            const primera = l.findIndex((f) => elegidas.includes(f.clave));
            const resto = l.filter((f) => !elegidas.includes(f.clave));
            resto.splice(Math.min(primera, resto.length), 0, nueva);
            return resto;
        });
        setElegidas([]);
    };
    const separar = (f: Fila) =>
        setLista((l) =>
            l.flatMap((x) =>
                x.clave === f.clave
                    ? f.articulos.map((a) => ({
                          clave: String(a.id),
                          articulos: [a],
                          etiquetas: 1,
                      }))
                    : [x],
            ),
        );

    let ayudaJuntar =
        "Tildá de 2 a 3 artículos con 1 etiqueta cada uno para ponerlos en una misma caja.";
    if (filasElegidas.length > MAX_COMPARTIDA) {
        ayudaJuntar = `Una caja compartida lleva hasta ${MAX_COMPARTIDA} códigos.`;
    } else if (
        filasElegidas.some((f) => f.articulos.length > 1 || f.etiquetas > 1)
    ) {
        ayudaJuntar =
            "Solo se juntan artículos sueltos con 1 etiqueta (bajá la cantidad o separá la caja primero).";
    }

    return (
        <div className="space-y-3 rounded-xl border border-gray-200 bg-white p-4">
            <div className="relative">
                <input
                    type="search"
                    value={texto}
                    onChange={(e) => setTexto(e.target.value)}
                    placeholder="Buscar por código de caja o modelo (ej. «sam-014» o «a32»)…"
                    className={inputClase}
                    aria-label="Buscar artículos para la etiqueta"
                />
                {termino.length >= 2 && (
                    <ul className="absolute z-10 mt-1 max-h-72 w-full overflow-auto rounded-lg border border-gray-200 bg-white shadow-lg">
                        {buscando && resultados.length === 0 && (
                            <li className="px-3 py-2 text-sm text-gray-500">
                                Buscando…
                            </li>
                        )}
                        {buscado && !buscando && resultados.length === 0 && (
                            <li className="px-3 py-2 text-sm text-gray-500">
                                Ningún módulo con código de caja coincide.
                            </li>
                        )}
                        {resultados.map((a) => (
                            <li key={a.id}>
                                <button
                                    type="button"
                                    onClick={() => agregar(a)}
                                    disabled={enLista.has(a.id)}
                                    className="flex w-full items-center gap-3 px-3 py-2 text-left text-sm hover:bg-gray-50 disabled:cursor-default disabled:opacity-50"
                                >
                                    <span className="shrink-0 rounded bg-gray-900 px-1.5 py-0.5 font-mono text-xs font-bold whitespace-nowrap text-white">
                                        {a.codigo}
                                    </span>
                                    <span className="flex-1 text-gray-800">
                                        {a.nombre}
                                    </span>
                                    <span className="text-xs text-gray-500">
                                        {enLista.has(a.id)
                                            ? "En la lista"
                                            : `Stock ${a.stock}`}
                                    </span>
                                </button>
                            </li>
                        ))}
                    </ul>
                )}
            </div>

            {lista.length === 0 ? (
                <p className="text-sm text-gray-500">
                    Buscá y tocá los artículos para agregarlos. Salen aunque no
                    tengan stock (por ejemplo, para preparar la caja antes de
                    que llegue).
                </p>
            ) : (
                <>
                    <ul className="divide-y divide-gray-100 rounded-lg border border-gray-200">
                        {lista.map((f) => (
                            <li
                                key={f.clave}
                                className="flex flex-wrap items-center gap-3 px-3 py-2 text-sm"
                            >
                                <input
                                    type="checkbox"
                                    checked={elegidas.includes(f.clave)}
                                    onChange={() => alternar(f.clave)}
                                    className="size-4 accent-brand-500"
                                    aria-label={`Elegir ${f.articulos.map((a) => a.codigo).join(" + ")} para juntar`}
                                />
                                <div className="min-w-0 flex-1">
                                    {f.articulos.length > 1 && (
                                        <div className="text-xs font-semibold text-brand-600 uppercase">
                                            Caja compartida
                                        </div>
                                    )}
                                    {f.articulos.map((a) => (
                                        <div
                                            key={a.id}
                                            className="flex items-center gap-2"
                                        >
                                            <span className="shrink-0 rounded bg-gray-900 px-1.5 py-0.5 font-mono text-xs font-bold whitespace-nowrap text-white">
                                                {a.codigo}
                                            </span>
                                            <span className="truncate text-gray-800">
                                                {a.nombre}
                                            </span>
                                            <span className="shrink-0 text-xs text-gray-500">
                                                stock {a.stock}
                                            </span>
                                        </div>
                                    ))}
                                </div>
                                {f.articulos.length > 1 ? (
                                    <button
                                        type="button"
                                        onClick={() => separar(f)}
                                        className={botonSecundario}
                                    >
                                        <Unlink
                                            className="size-4"
                                            aria-hidden="true"
                                        />{" "}
                                        Separar
                                    </button>
                                ) : (
                                    <label className="flex items-center gap-2 text-gray-700">
                                        Etiquetas
                                        <input
                                            type="number"
                                            min={1}
                                            max={MAX_ETIQUETAS}
                                            value={f.etiquetas}
                                            onChange={(e) =>
                                                cambiar(
                                                    f.clave,
                                                    Number(e.target.value),
                                                )
                                            }
                                            className={`${inputClase} w-20`}
                                        />
                                    </label>
                                )}
                                <button
                                    type="button"
                                    onClick={() => quitar(f.clave)}
                                    className="rounded p-1.5 text-gray-400 hover:bg-red-50 hover:text-red-600"
                                    title="Quitar de la lista"
                                    aria-label={`Quitar ${f.articulos.map((a) => a.codigo).join(" + ")} de la lista`}
                                >
                                    <Trash2
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                </button>
                            </li>
                        ))}
                    </ul>
                    <div className="flex flex-wrap items-center gap-3">
                        <button
                            type="button"
                            onClick={juntar}
                            disabled={!juntables}
                            className={botonSecundario}
                        >
                            <Link2 className="size-4" aria-hidden="true" />{" "}
                            Juntar en una caja
                        </button>
                        <span className="flex-1 text-xs text-gray-500">
                            {ayudaJuntar}
                        </span>
                        <button
                            type="button"
                            onClick={() => {
                                setLista(() => []);
                                setElegidas([]);
                            }}
                            className="text-sm text-gray-500 underline hover:text-red-600"
                        >
                            Vaciar lista
                        </button>
                    </div>
                    <p className="text-xs text-gray-500">
                        La cantidad sugerida es 1 etiqueta cada {capacidad}{" "}
                        unidades del stock. Con más de una salen «Caja 1 de N»,
                        «Caja 2 de N»…
                    </p>
                </>
            )}
        </div>
    );
}

export default function Etiquetas({
    cajas,
    filtros,
    marcas,
    capacidad,
    preseleccion,
}: Props) {
    const [modo, setModoEstado] = useState<Modo>(() =>
        preseleccion
            ? "lista"
            : localStorage.getItem(CLAVE_MODO) === "lista"
              ? "lista"
              : "rango",
    );
    const [lista, setListaEstado] = useState<Fila[]>(() => {
        const guardada = leerLista();
        return preseleccion &&
            !guardada.some((f) =>
                f.articulos.some((a) => a.id === preseleccion.id),
            )
            ? [...guardada, filaDe(preseleccion, capacidad)]
            : guardada;
    });
    const [inicio, setInicio] = useState(1);
    // «Por rango»: etiquetas quitadas desde la vista previa (se limpian al cambiar los filtros).
    const [ocultas, setOcultas] = useState<number[]>([]);
    const [cajasVistas, setCajasVistas] = useState(cajas);
    if (cajasVistas !== cajas) {
        setCajasVistas(cajas);
        setOcultas([]);
    }

    const setModo = (m: Modo) => {
        setModoEstado(m);
        localStorage.setItem(CLAVE_MODO, m);
    };
    const setLista = (f: (l: Fila[]) => Fila[]) => setListaEstado((l) => f(l));
    useEffect(() => {
        localStorage.setItem(CLAVE_LISTA, JSON.stringify(lista));
    }, [lista]);

    const [marca, setMarca] = useState(filtros.marca);
    const [desde, setDesde] = useState(filtros.desde?.toString() ?? "");
    const [hasta, setHasta] = useState(filtros.hasta?.toString() ?? "");
    const [codigos, setCodigos] = useState(filtros.codigos);
    const [control, setControl] = useState(filtros.control);

    // Las etiquetas se ven e imprimen siempre en claro (fondo blanco, letras negras), aunque el usuario use el
    // modo oscuro. Al salir se vuelve a poner; la preferencia guardada no cambia.
    useEffect(() => {
        const raiz = document.documentElement;
        const oscuro = raiz.classList.contains("dark");
        raiz.classList.remove("dark");
        return () => {
            if (oscuro) {
                raiz.classList.add("dark");
            }
        };
    }, []);

    const aplicar = (e?: FormEvent) => {
        e?.preventDefault();
        const datos = {
            marca,
            desde,
            hasta,
            codigos,
            control: control ? "1" : "",
        };
        router.get(
            route("panel.inventario.etiquetas"),
            Object.fromEntries(
                Object.entries(datos).filter(([, v]) => v !== ""),
            ),
            { preserveState: true },
        );
    };

    /** Etiquetas a imprimir, cada una con cómo quitarla de la vista previa. */
    const etiquetas = useMemo(() => {
        if (modo === "rango") {
            return cajas.flatMap((caja, i) =>
                ocultas.includes(i)
                    ? []
                    : [{ caja, quitar: () => setOcultas((o) => [...o, i]) }],
            );
        }
        return lista.flatMap((f) =>
            cajasDeFila(f).map((caja) => ({
                caja,
                // En la lista, quitar una etiqueta resta una a su fila (y la saca si era la última).
                quitar: () =>
                    setListaEstado((l) =>
                        l.flatMap((x) =>
                            x.clave !== f.clave
                                ? [x]
                                : x.etiquetas > 1 && x.articulos.length === 1
                                  ? [{ ...x, etiquetas: x.etiquetas - 1 }]
                                  : [],
                        ),
                    ),
            })),
        );
    }, [modo, cajas, ocultas, lista]);

    const imprimibles = etiquetas.map((e) => e.caja);
    const lugares = [
        ...Array.from(
            { length: etiquetas.length > 0 ? inicio - 1 : 0 },
            () => null,
        ),
        ...etiquetas,
    ];
    const hojas = enGrupos(lugares, POR_HOJA);
    const compartidas = imprimibles.filter((c) => c.codigos.length > 1).length;
    const tituloControl =
        modo === "rango" && filtros.marca ? ` · ${filtros.marca}` : "";

    return (
        <div className="min-h-screen bg-gray-100 py-6 print:bg-white print:py-0">
            <MarcaDemo />
            <Head title="Etiquetas de cajas" />
            {/* A4 sin márgenes: cada hoja ya trae su margen para centrar las 6 etiquetas. */}
            <style>
                {
                    "@page { size: A4; margin: 0 } @media print { html, body { background: #fff !important; } * { -webkit-print-color-adjust: exact; print-color-adjust: exact; } .hoja { break-after: page; } .hoja:last-child { break-after: auto; } }"
                }
            </style>

            <div className="mx-auto mb-6 max-w-[210mm] space-y-4 px-4 print:hidden">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <Link
                        href={route("panel.inventario")}
                        className={botonSecundario}
                    >
                        <ArrowLeft className="size-4" aria-hidden="true" />{" "}
                        Inventario
                    </Link>
                    <button
                        type="button"
                        onClick={() => window.print()}
                        className={botonPrimario}
                        disabled={imprimibles.length === 0}
                    >
                        <Printer className="size-4" aria-hidden="true" />{" "}
                        Imprimir o guardar PDF
                    </button>
                </div>

                <GenerarCodigosCaja />

                <div
                    role="tablist"
                    aria-label="Cómo elegir las etiquetas"
                    className="inline-flex rounded-lg border border-gray-200 bg-white p-1"
                >
                    {(
                        [
                            ["rango", "Por rango"],
                            ["lista", "Elegir artículos"],
                        ] as const
                    ).map(([valor, texto]) => (
                        <button
                            key={valor}
                            type="button"
                            role="tab"
                            aria-selected={modo === valor}
                            onClick={() => setModo(valor)}
                            className={`rounded-md px-4 py-1.5 text-sm font-medium ${modo === valor ? "bg-brand-500 text-white" : "text-gray-600 hover:bg-gray-100"}`}
                        >
                            {texto}
                            {valor === "lista" && lista.length > 0
                                ? ` (${lista.length})`
                                : ""}
                        </button>
                    ))}
                </div>

                {modo === "lista" && (
                    <ListaManual
                        lista={lista}
                        setLista={setLista}
                        capacidad={capacidad}
                    />
                )}

                {modo === "rango" && (
                    <form
                        onSubmit={aplicar}
                        className="grid gap-3 rounded-xl border border-gray-200 bg-white p-4 sm:grid-cols-4"
                    >
                        <Campo label="Marca">
                            <select
                                value={marca}
                                onChange={(e) => setMarca(e.target.value)}
                                className={inputClase}
                            >
                                <option value="">Todas</option>
                                {marcas.map((m) => (
                                    <option key={m.nombre} value={m.nombre}>
                                        {m.nombre} ({m.prefijo})
                                    </option>
                                ))}
                            </select>
                        </Campo>
                        <Campo label="Desde el número">
                            <input
                                type="number"
                                min={1}
                                value={desde}
                                onChange={(e) => setDesde(e.target.value)}
                                placeholder="1"
                                className={inputClase}
                            />
                        </Campo>
                        <Campo label="Hasta el número">
                            <input
                                type="number"
                                min={1}
                                value={hasta}
                                onChange={(e) => setHasta(e.target.value)}
                                placeholder="Último"
                                className={inputClase}
                            />
                        </Campo>
                        <Campo label="Solo estos códigos">
                            <input
                                value={codigos}
                                onChange={(e) => setCodigos(e.target.value)}
                                placeholder="SAM-001, MOT-014/M"
                                className={inputClase}
                            />
                        </Campo>
                        <button
                            type="submit"
                            className={`${botonSecundario} sm:col-start-4`}
                        >
                            Ver etiquetas
                        </button>
                    </form>
                )}

                <div className="flex flex-wrap items-center gap-x-6 gap-y-2 rounded-xl border border-gray-200 bg-white px-4 py-3 text-sm text-gray-700">
                    <label className="flex items-center gap-2">
                        Empezar en la etiqueta
                        <select
                            value={inicio}
                            onChange={(e) => setInicio(Number(e.target.value))}
                            className={`${inputClase} w-20`}
                        >
                            {Array.from({ length: POR_HOJA }, (_, i) => (
                                <option key={i + 1} value={i + 1}>
                                    {i + 1}
                                </option>
                            ))}
                        </select>
                    </label>
                    <span className="text-xs text-gray-500">
                        Para usar una hoja ya empezada: se cuenta de izquierda a
                        derecha y de arriba abajo.
                    </span>
                    <label className="flex items-center gap-2">
                        <input
                            type="checkbox"
                            checked={control}
                            onChange={(e) => setControl(e.target.checked)}
                            className="size-4 accent-brand-500"
                        />
                        Agregar la hoja de control (lista de cajas en orden,
                        para revisar el estante)
                    </label>
                    {modo === "rango" && ocultas.length > 0 && (
                        <button
                            type="button"
                            onClick={() => setOcultas([])}
                            className="text-sm text-brand-600 underline"
                        >
                            Volver a poner las {ocultas.length} quitadas
                        </button>
                    )}
                </div>

                <p className="text-sm text-gray-600">
                    {imprimibles.length === 0
                        ? modo === "rango"
                            ? "No hay cajas para estos filtros (solo llevan etiqueta los módulos con código de caja y stock)."
                            : "La lista está vacía."
                        : `${imprimibles.length} etiquetas (${compartidas} de cajas compartidas) · ${hojas.length} hojas A4 (${POR_HOJA} etiquetas de 10 × 9,5 cm por hoja). Con la ✕ de cada etiqueta se la quita de esta impresión. Al imprimir: tamaño A4, márgenes «Ninguno», escala 100 %.${modo === "rango" ? ` Hasta ${capacidad} módulos por caja; los códigos con 1 a 3 unidades comparten caja.` : ""}`}
                </p>
            </div>

            {control &&
                imprimibles.length > 0 &&
                enGrupos(imprimibles, 40).map((pagina, i) => (
                    <section
                        key={`control-${i}`}
                        className="hoja mx-auto mb-6 w-[210mm] bg-white p-[15mm] text-black shadow print:mb-0 print:shadow-none"
                    >
                        <h1 className="mb-3 text-lg font-bold">
                            Hoja de control de cajas{tituloControl} ({i + 1}/
                            {Math.ceil(imprimibles.length / 40)})
                        </h1>
                        <ol className="columns-2 gap-8 text-[10pt]">
                            {pagina.map((c, j) => (
                                <li
                                    key={j}
                                    className="flex items-center gap-2 py-[1mm] break-inside-avoid"
                                >
                                    <span className="inline-block size-[4mm] shrink-0 border border-black" />
                                    <span className="font-mono">
                                        {textoCaja(c)}
                                    </span>
                                </li>
                            ))}
                        </ol>
                    </section>
                ))}

            {hojas.map((hoja, i) => (
                <section
                    key={i}
                    className="hoja mx-auto mb-6 grid h-[297mm] w-[210mm] grid-cols-[100mm_100mm] content-center justify-center bg-white text-black shadow print:mb-0 print:shadow-none"
                    style={{ gridTemplateRows: "repeat(3, 95mm)" }}
                >
                    {hoja.map((lugar, j) =>
                        lugar === null ? (
                            <Vacia key={j} />
                        ) : (
                            <Etiqueta
                                key={j}
                                caja={lugar.caja}
                                onQuitar={lugar.quitar}
                            />
                        ),
                    )}
                </section>
            ))}
        </div>
    );
}
