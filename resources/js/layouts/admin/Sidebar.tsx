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
 * Etapa 14: menú en grupos (Inicio · Acciones rápidas · Gestión · Inventario ·
 * Análisis) con separadores, y al final el bloque "Administración" (Ventas,
 * Catálogo, Proveedores y Ajustes). Con el menú contraído se ven solo los íconos
 * y las líneas separadoras. La opción activa es la de dirección más larga que
 * coincide con la página (así "Nueva orden" no marca también "Órdenes").
 */
import { Link, usePage } from "@inertiajs/react";
import type { ReactNode } from "react";
import { route } from "ziggy-js";
import { usePuede } from "@/lib/permisos";
import LogoMarca from "@/components/marca/LogoMarca";
import type { NavItem } from "./navigation";
import { adminItems as todosAdmin, navGrupos as todosGrupos } from "./navigation";

type Props = {
    collapsed: boolean; // escritorio: solo iconos
    mobileOpen: boolean; // móvil: menú visible
    onNavigate: () => void; // cierra el menú en móvil al elegir una opción
};

export default function Sidebar({ collapsed, mobileOpen, onNavigate }: Props) {
    // URL actual que conoce Inertia, por ejemplo "/dashboard/settings/profile".
    const { url, props } = usePage();
    const currentPath = url.split("?")[0];
    const logos = props.apariencia?.logos;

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
    const adminItems = todosAdmin.filter(visible);
    // Etapa 21.8: Mi perfil, Cambiar contraseña, Preferencias y Ajustes están en el menú de usuario.

    // La opción activa: la que coincide con la dirección más larga.
    const todas = [...navGrupos.flatMap((g) => g.items), ...adminItems];
    const ruta = (item: NavItem) => new URL(route(item.route)).pathname;
    // P01: una opción puede abarcar otras secciones (Taller = tablero, órdenes y pactadas).
    const coincide = (item: NavItem): number =>
        Math.max(
            0,
            ...[item.route, ...(item.activoEn ?? [])].map((nombre) => {
                const r = new URL(route(nombre)).pathname;
                return currentPath === r ||
                    (r !== "/panel" && currentPath.startsWith(r + "/"))
                    ? r.length
                    : 0;
            }),
        );
    const activa = todas
        .filter((item) => coincide(item) > 0)
        .sort((a, b) => coincide(b) - coincide(a))[0];
    const esActivo = (item: NavItem) => activa?.route === item.route;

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
                {navGrupos.map((grupo) => (
                    <div
                        key={grupo.titulo}
                        className={
                            grupo.separador
                                ? "mt-3 border-t border-gray-100 pt-3"
                                : "mt-2"
                        }
                    >
                        <h2
                            className={`mb-1.5 px-3 text-[11px] font-medium tracking-wide text-gray-400 uppercase ${collapsed ? "lg:hidden" : ""}`}
                        >
                            {grupo.titulo}
                        </h2>
                        <ul className="flex flex-col gap-0.5">
                            {grupo.items.map((item) => (
                                <li key={item.route}>
                                    <Opcion
                                        item={item}
                                        active={esActivo(item)}
                                        collapsed={collapsed}
                                        onNavigate={onNavigate}
                                        compacta={grupo.rapido}
                                    />
                                </li>
                            ))}
                        </ul>
                    </div>
                ))}

                {/* Administración: historial y datos de base, separados de la operación diaria */}
                <div className="mt-5 border-t border-gray-200 pt-3">
                    <h2
                        className={`mb-1.5 px-3 text-[11px] font-medium tracking-wide text-gray-400 uppercase ${collapsed ? "lg:hidden" : ""}`}
                    >
                        Administración
                    </h2>
                <ul className="flex flex-col gap-0.5">
                    {adminItems.map((item) => (
                        <li key={item.route}>
                            <Opcion
                                item={item}
                                active={esActivo(item)}
                                collapsed={collapsed}
                                onNavigate={onNavigate}
                                compacta
                            />
                        </li>
                    ))}

                </ul>
                </div>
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
}: {
    item: NavItem;
    active: boolean;
    collapsed: boolean;
    onNavigate: () => void;
    compacta?: boolean;
}) {
    const href = route(item.route);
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
        </>
    );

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
