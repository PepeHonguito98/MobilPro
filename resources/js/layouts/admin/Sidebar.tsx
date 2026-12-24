/**
 * Sidebar.tsx — Menú lateral del panel (estilo TailAdmin).
 *
 * Comportamiento:
 * - Escritorio (lg+): siempre visible. Puede estar expandido (290px)
 *   o colapsado (90px, solo iconos).
 * - Móvil: oculto fuera de la pantalla; se desliza al abrirlo desde el Header.
 *
 * El estado (abierto/colapsado) NO vive aquí: lo maneja AdminLayout y llega
 * por props. Este componente solo dibuja.
 *
 * Etapa 13:
 * - Logos de Ajustes > Apariencia: "menu" con el menú expandido y "compacto" con el
 *   menú contraído. Sin logo subido se ve el predeterminado (M + MobilPro).
 * - Etapa 21.8: Mi perfil, Cambiar contraseña, Preferencias y Ajustes pasaron al menú de usuario.
 *
 * Menú en bloques separados por una línea, sin títulos (orden en navigation.tsx).
 * Con el menú contraído se ven solo los íconos y las líneas separadoras. La opción
 * activa es la de dirección más larga que coincide con la página (así "Nueva orden"
 * no marca también "Órdenes"); entre dos opciones de la misma dirección gana la que
 * coincide también en los parámetros de la URL (Órdenes / Historial de órdenes).
 */
import { Link, usePage } from "@inertiajs/react";
import { ChevronDown } from "lucide-react";
import { useEffect, useState } from "react";
import type { ReactNode } from "react";
import { route } from "ziggy-js";
import { usePuede } from "@/lib/permisos";
import { escucharChat } from "@/lib/presencia";
import LogoMarca from "@/components/marca/LogoMarca";
import type { NavItem } from "./navigation";
import { navGrupos as todosGrupos } from "./navigation";

type Props = {
    collapsed: boolean; // escritorio: solo iconos
    mobileOpen: boolean; // móvil: menú visible
    onNavigate: () => void; // cierra el menú en móvil al elegir una opción
};

/** Dónde se recuerda qué grupos del menú dejó abiertos cada uno. */
const CLAVE_GRUPOS = "mobilpro.menu.grupos";

export default function Sidebar({ collapsed, mobileOpen, onNavigate }: Props) {
    // URL actual que conoce Inertia, por ejemplo "/dashboard/settings/profile".
    const { url, props } = usePage();
    const [currentPath, currentQuery = ""] = url.split("?");
    const consultaActual = new URLSearchParams(currentQuery);
    const logos = props.apariencia?.logos;
    const [chatSinLeer, setChatSinLeer] = useState(0);
    useEffect(() => escucharChat(setChatSinLeer), []);

    // Etapa 16A: cada usuario ve solo las opciones de su rol (los grupos vacíos no se
    // muestran). Es solo visual: Laravel controla cada ruta.
    const puede = usePuede();
    const rol = props.rol?.clave ?? null;
    const visible = (item: NavItem) =>
        (!item.capacidad || puede(item.capacidad)) && (!item.soloRol || item.soloRol === rol) &&
        (!item.simulador || props.simulador);
    const navGrupos = todosGrupos
        .map((g) => ({ ...g, items: g.items.filter(visible) }))
        .filter((g) => g.items.length > 0);
    // Etapa 21.8: Mi perfil, Cambiar contraseña, Preferencias y Ajustes están en el menú de usuario.

    // La opción activa: la que coincide con la dirección más larga.
    const todas = navGrupos.flatMap((g) => g.items).filter((item) => !item.proximamente);
    // Parámetros de la URL que la opción exige para marcarse: todos deben coincidir.
    const requisitos = (item: NavItem): Record<string, string[]> =>
        item.activoConsulta ??
        Object.fromEntries(Object.entries(item.consulta ?? {}).map(([clave, valor]) => [clave, [valor]]));
    const coincideConsulta = (item: NavItem): boolean =>
        Object.entries(requisitos(item)).every(([clave, valores]) =>
            valores.includes(consultaActual.get(clave) ?? ""),
        );
    // P01: una opción puede abarcar otras secciones (Taller = tablero y pactadas).
    const coincide = (item: NavItem): number => {
        if (!coincideConsulta(item)) {
            return 0;
        }
        const ruta = Math.max(
            0,
            ...[item.route, ...(item.activoEn ?? [])].map((nombre) => {
                const r = new URL(route(nombre)).pathname;
                return currentPath === r ||
                    (r !== "/panel" && currentPath.startsWith(r + "/"))
                    ? r.length
                    : 0;
            }),
        );

        // Desempate: a igual dirección gana la opción que exige más parámetros de la URL.
        return ruta === 0 ? 0 : ruta * 10 + Object.keys(requisitos(item)).length;
    };
    const activa = todas
        .filter((item) => coincide(item) > 0)
        .sort((a, b) => coincide(b) - coincide(a))[0];
    const esActivo = (item: NavItem) => activa === item;

    // Grupos desplegables: el de la página actual empieza abierto (se puede cerrar mientras se está en ella); lo que
    // cada uno abre o cierra en los demás grupos se recuerda.
    const [abiertos, setAbiertos] = useState<Record<string, boolean>>(() => {
        if (typeof window === "undefined") {
            return {};
        }
        try {
            return JSON.parse(window.localStorage.getItem(CLAVE_GRUPOS) ?? "{}") as Record<string, boolean>;
        } catch {
            return {};
        }
    });
    const [cerradoActual, setCerradoActual] = useState<{ ruta: string; titulo: string } | null>(null);
    const contieneActiva = (items: NavItem[]) => items.some((item) => item === activa);
    const estaAbierto = (titulo: string, items: NavItem[]) =>
        contieneActiva(items)
            ? !(cerradoActual?.titulo === titulo && cerradoActual.ruta === currentPath)
            : (abiertos[titulo] ?? false);
    const alternar = (titulo: string, items: NavItem[], abierto: boolean) => {
        if (contieneActiva(items)) {
            setCerradoActual(abierto ? { ruta: currentPath, titulo } : null);
            return;
        }
        setAbiertos((a) => {
            const nuevo = { ...a, [titulo]: !abierto };
            try {
                window.localStorage.setItem(CLAVE_GRUPOS, JSON.stringify(nuevo));
            } catch {
                // sin almacenamiento local: solo dura hasta recargar
            }
            return nuevo;
        });
    };

    return (
        <aside
            className={[
                "fixed inset-y-0 left-0 z-50 flex flex-col border-r border-gray-200 bg-white px-5 transition-all duration-300",
                // Ancho: en móvil siempre 290px; en escritorio depende de "collapsed".
                collapsed ? "w-[290px] lg:w-[90px]" : "w-[290px]",
                // Posición: en móvil entra/sale; en escritorio siempre visible.
                mobileOpen ? "translate-x-0" : "-translate-x-full",
                "lg:translate-x-0",
            ].join(" ")}
        >
            {/* Logo / nombre */}
            <div
                className={`flex items-center pt-8 pb-7 ${collapsed ? "lg:justify-center" : ""}`}
            >
                <Link
                    href={route("panel")}
                    className="flex items-center gap-2"
                    aria-label="MobilPro — Inicio"
                >
                    {/* Expandido (y siempre en móvil) */}
                    <span className={collapsed ? "lg:hidden" : ""}>
                        {logos?.menu ? (
                            <LogoMarca logo={logos.menu} tipo="menu" alt="Inicio" />
                        ) : (
                            <LogoPredeterminado conNombre />
                        )}
                    </span>
                    {/* Contraído (solo escritorio) */}
                    {collapsed && (
                        <span className="hidden lg:block">
                            {logos?.compacto ? (
                                <LogoMarca logo={logos.compacto} tipo="compacto" alt="Inicio" />
                            ) : (
                                <LogoPredeterminado />
                            )}
                        </span>
                    )}
                </Link>
            </div>

            {/* Opciones */}
            <nav className="custom-scrollbar flex-1 overflow-y-auto pb-6">
                {navGrupos.map((grupo, indice) => {
                    // Un grupo con una sola opción visible se muestra como esa opción, sin encabezado.
                    const desplegable = !grupo.fijo && grupo.nombre !== undefined && grupo.items.length > 1;
                    const abierto = !desplegable || estaAbierto(grupo.titulo, grupo.items);
                    const listaId = `menu-grupo-${grupo.titulo}`;
                    return (
                    <div
                        key={grupo.titulo}
                        className={
                            indice === 0
                                ? "mt-2"
                                : grupo.fijo
                                  ? "mt-3 border-t border-gray-100 pt-3"
                                  : indice > 0 && navGrupos[indice - 1].fijo
                                    ? "mt-3 border-t border-gray-100 pt-3"
                                    : `mt-0.5 ${collapsed ? "lg:mt-3 lg:border-t lg:border-gray-100 lg:pt-3" : ""}`
                        }
                    >
                        {desplegable && (
                            // Con el menú contraído (escritorio) se ven todos los íconos, sin encabezados.
                            <button
                                type="button"
                                onClick={() => alternar(grupo.titulo, grupo.items, abierto)}
                                aria-expanded={abierto}
                                aria-controls={listaId}
                                className={`menu-item menu-item-inactive w-full ${collapsed ? "lg:hidden" : ""}`}
                            >
                                <span className="menu-item-icon-inactive">{grupo.icono}</span>
                                <span className="flex-1 text-left font-medium">{grupo.nombre}</span>
                                <ChevronDown
                                    className={`size-4 shrink-0 text-gray-400 transition-transform ${abierto ? "rotate-180" : ""}`}
                                    aria-hidden="true"
                                />
                            </button>
                        )}
                        <ul
                            id={listaId}
                            className={`flex-col gap-0.5 ${abierto ? "flex" : collapsed ? "hidden lg:flex" : "hidden"} ${desplegable ? `${collapsed ? "lg:ml-0 lg:border-l-0 lg:pl-0" : ""} ml-3 border-l border-gray-100 pl-2` : ""}`}
                        >
                            {grupo.items.map((item) => (
                                <li key={item.label}>
                                    <Opcion
                                        item={item}
                                        active={esActivo(item)}
                                        collapsed={collapsed}
                                        onNavigate={onNavigate}
                                        compacta={grupo.rapido}
                                        // Con el chat abierto ya se está leyendo.
                                        pendientes={item.contador === "chat" && !esActivo(item) ? chatSinLeer : 0}
                                    />
                                </li>
                            ))}
                        </ul>
                    </div>
                    );
                })}

            </nav>
        </aside>
    );
}

function LogoPredeterminado({ conNombre = false }: { conNombre?: boolean }) {
    return (
        <span className="flex items-center gap-2">
            <span className="bg-brand-500 flex size-8 items-center justify-center rounded-lg font-bold text-white">
                M
            </span>
            {conNombre && (
                <span className="text-secundario text-xl font-semibold">
                    MobilPro
                </span>
            )}
        </span>
    );
}

function Opcion({
    item,
    active,
    collapsed,
    onNavigate,
    compacta = false,
    pendientes = 0,
}: {
    item: NavItem;
    active: boolean;
    collapsed: boolean;
    onNavigate: () => void;
    compacta?: boolean;
    /** Mensajes sin leer (0 = no se muestra). */
    pendientes?: number;
}) {
    const className = `group menu-item ${active ? "menu-item-active" : "menu-item-inactive"} ${collapsed ? "lg:justify-center" : ""} ${compacta ? "py-1.5! text-[13px]!" : ""}`;

    const content: ReactNode = (
        <>
            <span
                className={
                    active ? "menu-item-icon-active" : "menu-item-icon-inactive"
                }
            >
                {item.icon}
            </span>
            <span className={collapsed ? "lg:hidden" : ""}>{item.label}</span>
            {pendientes > 0 && (
                <span
                    className={`ml-auto inline-flex h-5 min-w-5 items-center justify-center rounded-full bg-red-500 px-1 text-[11px] font-semibold text-white ${collapsed ? "lg:absolute lg:top-0.5 lg:right-0.5" : ""}`}
                >
                    {pendientes > 99 ? "99+" : pendientes}
                    <span className="sr-only"> sin leer</span>
                </span>
            )}
        </>
    );

    if (item.proximamente) {
        // Opción todavía no disponible: sin enlace.
        return (
            <span
                aria-disabled="true"
                className={`menu-item menu-item-inactive cursor-not-allowed opacity-60 ${collapsed ? "lg:justify-center" : ""} ${compacta ? "py-1.5! text-[13px]!" : ""}`}
                title={`${item.label} (próximamente)`}
            >
                <span className="menu-item-icon-inactive">{item.icon}</span>
                <span className={`flex flex-1 items-center justify-between gap-2 ${collapsed ? "lg:hidden" : ""}`}>
                    {item.label}
                    <span className="rounded-full bg-gray-100 px-2 py-0.5 text-[10px] font-medium text-gray-500">
                        Próximamente
                    </span>
                </span>
            </span>
        );
    }

    const href = route(item.route, item.consulta);

    return item.inertia ? (
        // Página Inertia: navegación sin recargar.
        <Link
            href={href}
            className={className}
            onClick={onNavigate}
            title={item.label}
        >
            {content}
        </Link>
    ) : (
        // Página Blade: enlace HTML normal.
        <a href={href} className={className} title={item.label}>
            {content}
        </a>
    );
}
