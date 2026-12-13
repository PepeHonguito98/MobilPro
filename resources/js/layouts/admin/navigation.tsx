/**
 * navigation.tsx — Lista de opciones del menú lateral.
 *
 * Para agregar una opción al menú, se agrega un objeto a la lista.
 *
 * - label:   texto visible.
 * - route:   nombre de la ruta de Laravel (routes/web.php, ->name('...')).
 * - icon:    icono de '@/icons'.
 * - inertia: true  -> la página es React/Inertia: se navega sin recargar.
 *            false -> la página es Blade: se navega con un enlace normal
 *                     (recarga completa). Inertia no puede mostrar Blade.
 * - capacidad: (etapa 16A) capacidad que hace falta para ver la opción (o una lista:
 *            alcanza con una). Solo oculta; Laravel vuelve a controlar la ruta.
 * - soloRol: la opción se ve solo con ese rol (ej. Reseteo de datos: admin_programador).
 *            También solo oculta: el controlador vuelve a controlar el rol.
 */
import {
    BarChart3,
    BookOpen,
    Calculator,
    Inbox,
    ClipboardPlus,
    Kanban,
    Landmark,
    MessagesSquare,
    Package,
    PieChart,
    Receipt,
    Settings,
    ShoppingCart,
    ShoppingBag,
    SlidersHorizontal,
    Smartphone,
    Store,
    TrendingUp,
    Truck,
    UserCog,
    UserPlus,
    Users,
    Wallet,
    DatabaseZap,
    FlaskConical,
} from "lucide-react";
import type { ReactNode } from "react";
import {
    LayoutGridIcon,
    LockIcon,
    UserCircleIcon,
} from "@/icons";

export type NavItem = {
    label: string;
    route: string;
    icon: ReactNode;
    inertia: boolean;
    capacidad?: string | string[];
    soloRol?: string;
    /** Solo con el simulador de personas habilitado (config/simulacion.php). */
    simulador?: boolean;
    /** P01: otras rutas (y sus subpáginas) en las que la opción se marca como activa. */
    activoEn?: string[];
};

export type NavGrupo = {
    /** Título del grupo (se oculta con el menú contraído). */
    titulo: string;
    items: NavItem[];
    /** Línea separadora antes del grupo. */
    separador?: boolean;
    /** Acciones rápidas: se dibujan más compactas. */
    rapido?: boolean;
};

/**
 * Etapa 14: menú principal, con este orden exacto (pedido del negocio).
 * Ventas (historial), Catálogo de dispositivos y Proveedores siguen existiendo:
 * van en el bloque "Administración" (adminItems), al final, junto con Ajustes.
 */
export const navGrupos: NavGrupo[] = [
    {
        titulo: "Inicio",
        items: [
            {
                label: "Inicio",
                route: "panel",
                icon: <LayoutGridIcon className="size-6" />,
                inertia: true,
            },
        ],
    },
    {
        titulo: "Acciones rápidas",
        separador: true,
        rapido: true,
        items: [
            {
                label: "Nueva venta",
                route: "panel.ventas.create",
                icon: <ShoppingBag className="size-5" />,
                inertia: true,
                capacidad: "ventas.crear",
            },
            {
                label: "Nueva orden",
                route: "panel.ordenes.create",
                icon: <ClipboardPlus className="size-5" />,
                inertia: true,
                capacidad: "ordenes.crear",
            },
            {
                label: "Nuevo cliente",
                route: "panel.clientes.create",
                icon: <UserPlus className="size-5" />,
                inertia: true,
                capacidad: "clientes.crear",
            },
        ],
    },
    {
        titulo: "Gestión",
        separador: true,
        items: [
            // P01: un solo acceso al taller. El tablero enlaza a la búsqueda de órdenes y a las
            // fechas pactadas; esas páginas siguen funcionando y marcan «Taller» como activo.
            {
                label: "Taller",
                route: "panel.tablero",
                icon: <Kanban className="size-6" />,
                inertia: true,
                capacidad: "ordenes.ver",
                activoEn: ["panel.ordenes.index", "panel.pactadas"],
            },
            // P01 v2: chat interno del taller (mensajes, avisos y notas de las órdenes).
            {
                label: "Chat del taller",
                route: "panel.chat",
                icon: <MessagesSquare className="size-6" />,
                inertia: true,
                capacidad: "ordenes.ver",
            },
            {
                label: "Solicitudes",
                route: "panel.solicitudes",
                icon: <Inbox className="size-6" />,
                inertia: true,
                capacidad: "ordenes.ver",
            },
            {
                label: "Clientes",
                route: "panel.clientes.index",
                icon: <Users className="size-6" />,
                inertia: true,
                capacidad: "clientes.ver",
            },
        ],
    },
    {
        titulo: "Inventario",
        items: [
            {
                label: "Repuestos",
                route: "panel.inventario",
                icon: <Package className="size-6" />,
                inertia: true,
                capacidad: "inventario.ver",
            },
            {
                label: "Equipos",
                route: "panel.equipos.index",
                icon: <Store className="size-6" />,
                inertia: true,
                capacidad: "equipos.ver",
            },
        ],
    },
    {
        titulo: "Análisis",
        separador: true,
        items: [
            {
                label: "Análisis e informes",
                route: "panel.analisis",
                icon: <BarChart3 className="size-6" />,
                inertia: true,
                capacidad: "analisis.ver",
            },
            {
                label: "Rendimiento",
                route: "panel.rendimiento",
                icon: <TrendingUp className="size-6" />,
                inertia: true,
                capacidad: "analisis.ver",
            },
        ],
    },
    {
        // Etapa 19: finanzas y contabilidad de gestión.
        titulo: "Finanzas",
        separador: true,
        items: [
            {
                label: "Caja",
                route: "panel.finanzas.caja",
                icon: <Wallet className="size-6" />,
                inertia: true,
                capacidad: "finanzas.ver",
            },
            {
                label: "Gastos",
                route: "panel.finanzas.gastos",
                icon: <Receipt className="size-6" />,
                inertia: true,
                capacidad: "finanzas.ver",
            },
            {
                label: "Costos y márgenes",
                route: "panel.finanzas.costos",
                icon: <Calculator className="size-6" />,
                inertia: true,
                capacidad: "finanzas.ver",
            },
            {
                label: "Cuentas de proveedores",
                route: "panel.finanzas.proveedores",
                icon: <Landmark className="size-6" />,
                inertia: true,
                capacidad: "finanzas.ver",
            },
            {
                label: "Informes financieros",
                route: "panel.finanzas.informes",
                icon: <PieChart className="size-6" />,
                inertia: true,
                capacidad: "finanzas.ver",
            },
            {
                label: "Contabilidad",
                route: "panel.contabilidad",
                icon: <BookOpen className="size-6" />,
                inertia: true,
                capacidad: "contabilidad.ver",
            },
        ],
    },
];

/** Bloque inferior "Administración": historial y datos de base. */
export const adminItems: NavItem[] = [
    {
        label: "Ventas (historial)",
        route: "panel.ventas.index",
        icon: <ShoppingCart className="size-5" />,
        inertia: true,
        capacidad: "ventas.ver",
    },
    {
        label: "Catálogo de dispositivos",
        route: "panel.dispositivos.index",
        icon: <Smartphone className="size-5" />,
        inertia: true,
        capacidad: "catalogo.ver",
    },
    {
        label: "Proveedores",
        route: "panel.proveedores.index",
        icon: <Truck className="size-5" />,
        inertia: true,
        capacidad: "proveedores.ver",
    },
    {
        label: "Usuarios",
        route: "panel.usuarios.index",
        icon: <UserCog className="size-5" />,
        inertia: true,
        capacidad: "usuarios.administrar",
    },
    {
        // Simulador de personas, retirado: la entrada solo aparece si se lo habilita (config/simulacion.php).
        label: "Centro de simulación",
        route: "panel.simulacion.centro",
        icon: <FlaskConical className="size-5" />,
        inertia: true,
        capacidad: "simulacion.usar",
        simulador: true,
    },
    {
        label: "Reseteo de datos",
        route: "panel.reseteo.index",
        icon: <DatabaseZap className="size-5" />,
        inertia: true,
        soloRol: "admin_programador",
    },
];

/** Todas las opciones planas (para saber cuál está activa). */
export const navItems: NavItem[] = navGrupos.flatMap((g) => g.items);

/**
 * Etapa 13: opciones personales y de configuración. Etapa 21.8: se muestran en el menú
 * de usuario (UserMenu), arriba a la derecha, con las mismas rutas y capacidades.
 * Mi perfil y Cambiar contraseña usan el mecanismo de siempre (settings.*).
 */
export const ajustesItems: NavItem[] = [
    {
        label: "Mi perfil",
        route: "settings.profile",
        icon: <UserCircleIcon className="size-5" />,
        inertia: true,
    },
    {
        label: "Cambiar contraseña",
        route: "settings.password",
        icon: <LockIcon className="size-5" />,
        inertia: true,
    },
    {
        label: "Preferencias",
        route: "panel.ajustes.preferencias",
        icon: <SlidersHorizontal className="size-5" />,
        inertia: true,
    },
    {
        label: "Ajustes",
        route: "panel.ajustes",
        icon: <Settings className="size-5" />,
        inertia: true,
        capacidad: ["ajustes.sistema", "ajustes.negocio", "ajustes.impuestos"],
    },
];

export const ajustesIcono = <Settings className="size-5" />;
