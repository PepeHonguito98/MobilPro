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
 * - soloRol: la opción se ve solo con ese rol. También solo oculta: el controlador
 *            vuelve a controlar el rol.
 */
import {
    BarChart3,
    Boxes,
    CalendarClock,
    ClipboardCheck,
    ClipboardList,
    ClipboardPlus,
    Coins,
    Database,
    History,
    Kanban,
    MessagesSquare,
    Package,
    PackagePlus,
    PackageX,
    PiggyBank,
    Settings,
    ReceiptText,
    ShoppingBag,
    ShoppingCart,
    SlidersHorizontal,
    Sparkles,
    Store,
    TrendingUp,
    Truck,
    UserCog,
    UserPlus,
    Users,
    Vault,
    Wallet,
    Wrench, Scale, Ship } from "lucide-react";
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
    /** Parámetros de la URL del enlace (ej. un filtro de la página). */
    consulta?: Record<string, string>;
    /**
     * Valores de la URL que debe tener la página para marcar la opción como activa.
     * Sin este campo se usa `consulta`. Así dos opciones de la misma ruta no se marcan a la vez.
     */
    activoConsulta?: Record<string, string[]>;
    /** Opción todavía no disponible: se ve deshabilitada, con la leyenda «Próximamente». */
    proximamente?: boolean;
    /** Muestra al lado el número de pendientes que trae el latido de presencia. */
    contador?: "chat";
};

export type NavGrupo = {
    /** Clave interna del bloque (no se muestra; también guarda si quedó abierto). */
    titulo: string;
    /** Nombre visible del grupo desplegable (los fijos no lo tienen). */
    nombre?: string;
    /** Ícono del encabezado del grupo. */
    icono?: ReactNode;
    items: NavItem[];
    /** Acciones rápidas: se dibujan más compactas. */
    rapido?: boolean;
    /** Siempre a la vista, sin encabezado (Inicio y accesos rápidos). */
    fijo?: boolean;
};

/**
 * Menú principal. Arriba, siempre a la vista, Inicio y los accesos rápidos; el resto en grupos con título que se
 * abren y cierran (pedido del negocio para simplificar el menú). Gastos, Centro de simulación y Reseteo de datos no
 * están en el menú: sus páginas y rutas siguen existiendo.
 */
export const navGrupos: NavGrupo[] = [
    {
        titulo: "inicio",
        fijo: true,
        items: [
            {
                label: "Inicio",
                route: "panel",
                icon: <LayoutGridIcon className="size-6" />,
                inertia: true,
            },
            {
                // Asistente con IA: arma la carga de stock desde un texto o un PDF.
                label: "Clini",
                route: "panel.clini.index",
                icon: <Sparkles className="size-6" />,
                inertia: true,
                capacidad: "clini.usar",
            },
            {
                // Chat interno de todo el equipo, con el número de mensajes sin leer.
                label: "Chat Global",
                route: "panel.chat",
                icon: <MessagesSquare className="size-6" />,
                inertia: true,
                capacidad: "ordenes.ver",
                contador: "chat",
            },
        ],
    },
    {
        titulo: "acciones",
        rapido: true,
        fijo: true,
        items: [
            {
                label: "Nueva venta",
                route: "panel.ventas.create",
                icon: <ShoppingBag className="size-5" />,
                inertia: true,
                capacidad: "ventas.crear",
            },
            {
                // Lista de compras: lo que hay que salir a comprar (para el stock, una orden o un pedido).
                label: "Lista de compras",
                route: "panel.compras.create",
                icon: <PackagePlus className="size-5" />,
                inertia: true,
                capacidad: "compras.registrar",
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
        titulo: "taller",
        nombre: "Taller y órdenes",
        icono: <Kanban className="size-6" />,
        items: [
            {
                label: "Taller",
                route: "panel.tablero",
                icon: <Kanban className="size-6" />,
                inertia: true,
                capacidad: "ordenes.ver",
                activoEn: ["panel.pactadas"],
            },
            {
                label: "Órdenes",
                route: "panel.ordenes.index",
                icon: <ClipboardList className="size-6" />,
                inertia: true,
                capacidad: "ordenes.ver",
                consulta: { vista: "todas" },
                activoConsulta: {},
            },
            {
                label: "Historial de órdenes",
                route: "panel.ordenes.index",
                icon: <History className="size-6" />,
                inertia: true,
                capacidad: "ordenes.ver",
                consulta: { vista: "todas", estado: "entregado" },
                activoConsulta: { estado: ["entregado"] },
            },
            {
                // Solicitudes de cambio: para quien ve y resuelve las de todos (igual que SolicitudesController).
                label: "Peticiones a aprobar",
                route: "panel.solicitudes",
                icon: <ClipboardCheck className="size-6" />,
                inertia: true,
                capacidad: ["ordenes.pactar", "solicitudes.resolver", "ordenes.supervisar"],
            },
        ],
    },
    {
        titulo: "ventas",
        nombre: "Ventas y clientes",
        icono: <ShoppingCart className="size-6" />,
        items: [
            {
                label: "Clientes",
                route: "panel.clientes.index",
                icon: <Users className="size-6" />,
                inertia: true,
                capacidad: "clientes.ver",
            },
            {
                label: "Historial de ventas",
                route: "panel.ventas.index",
                icon: <ShoppingCart className="size-6" />,
                inertia: true,
                capacidad: "ventas.ver",
                activoEn: ["panel.pedidos.index"],
            },
        ],
    },
    {
        titulo: "inventario",
        nombre: "Inventario",
        icono: <Package className="size-6" />,
        items: [
            {
                label: "Repuestos",
                route: "panel.inventario",
                icon: <Package className="size-6" />,
                inertia: true,
                capacidad: "inventario.ver",
            },
            {
                label: "Productos",
                route: "panel.inventario",
                icon: <Boxes className="size-6" />,
                inertia: true,
                capacidad: "inventario.ver",
                consulta: { clasificacion: "insumos" },
                activoConsulta: { clasificacion: ["insumos", "accesorios", "otros"] },
            },
            {
                label: "Equipos",
                route: "panel.equipos.index",
                icon: <Store className="size-6" />,
                inertia: true,
                capacidad: "equipos.ver",
            },
            {
                // Lo que hay que pedirle a cada proveedor.
                label: "Faltantes",
                route: "panel.faltantes",
                icon: <PackageX className="size-6" />,
                inertia: true,
                capacidad: "inventario.ver",
            },
            {
                // O4: lista de precios estándar de reparaciones (Programador y socios), en el lugar de «Servicios».
                label: "Precios de reparación",
                route: "panel.precios_reparacion.index",
                icon: <Wrench className="size-6" />,
                inertia: true,
                capacidad: "inventario.valores",
            },
            {
                // Listas de precios de la competencia, comparadas con las nuestras.
                label: "Precios de la competencia",
                route: "panel.competencia.index",
                icon: <Scale className="size-6" />,
                inertia: true,
                capacidad: "inventario.precios",
            },
        ],
    },
    {
        titulo: "compras",
        nombre: "Compras y proveedores",
        icono: <Truck className="size-6" />,
        items: [
            {
                // Todas las compras de mercadería, de todos los proveedores.
                label: "Compras",
                route: "panel.compras.index",
                icon: <ReceiptText className="size-6" />,
                inertia: true,
                capacidad: "compras.registrar",
            },
            {
                // Lo pedido a importadores: llega días después, a veces en partes.
                label: "Pedidos a importadores",
                route: "panel.compras.importadores.index",
                icon: <Ship className="size-6" />,
                inertia: true,
                capacidad: "compras.registrar",
            },
            {
                label: "Proveedores",
                route: "panel.proveedores.index",
                icon: <Truck className="size-6" />,
                inertia: true,
                capacidad: "proveedores.ver",
                activoEn: ["panel.finanzas.proveedores"],
            },
            {
                // Plata que se aparta por cada módulo usado en una orden, para reponerlo.
                label: "Repuestos por reponer",
                route: "panel.modulos",
                icon: <PiggyBank className="size-6" />,
                inertia: true,
                capacidad: "modulos.apartar",
            },
        ],
    },
    {
        titulo: "finanzas",
        nombre: "Finanzas",
        icono: <Wallet className="size-6" />,
        items: [
            {
                // Caja del día: apertura, cierre y retiros (vendedor, socio y Programador).
                label: "Caja",
                route: "panel.caja_dia.index",
                icon: <Vault className="size-6" />,
                inertia: true,
                capacidad: "caja.cerrar",
            },
            {
                // Las demás secciones de dinero y contabilidad están en las pestañas de cada página. Informes y Situación
                // se marcan acá solo para quien no tiene «Análisis e informes» ni «Rendimiento».
                label: "Cuentas",
                route: "panel.finanzas.cuentas",
                icon: <Wallet className="size-6" />,
                inertia: true,
                capacidad: "finanzas.ver",
                activoEn: [
                    "panel.finanzas.caja",
                    "panel.finanzas.conciliacion",
                    "panel.finanzas.informes",
                    "panel.contabilidad",
                    "panel.finanzas.balances",
                    "panel.finanzas.apertura",
                    "panel.finanzas.rentabilidad",
                    "panel.finanzas.impuestos",
                ],
            },
            {
                // Pagos (compras y mensuales), personal, gastos y costos.
                label: "Por pagar",
                route: "panel.finanzas.por_pagar",
                icon: <CalendarClock className="size-6" />,
                inertia: true,
                capacidad: "finanzas.ver",
                activoEn: [
                    "panel.finanzas.nomina",
                    "panel.finanzas.gastos",
                    "panel.finanzas.costos",
                ],
            },
            {
                label: "Divisas",
                route: "panel.divisas.index",
                icon: <Coins className="size-6" />,
                inertia: true,
                capacidad: "divisas.ver",
            },
        ],
    },
    {
        titulo: "analisis",
        nombre: "Análisis",
        icono: <BarChart3 className="size-6" />,
        items: [
            {
                label: "Análisis e informes",
                route: "panel.analisis",
                icon: <BarChart3 className="size-6" />,
                inertia: true,
                capacidad: "analisis.ver",
                activoEn: ["panel.finanzas.informes"],
            },
            {
                label: "Rendimiento",
                route: "panel.rendimiento",
                icon: <TrendingUp className="size-6" />,
                inertia: true,
                capacidad: "analisis.ver",
                activoEn: ["panel.finanzas.rentabilidad"],
            },
            {
                // Compara lo que hizo cada empleado (la ve todo el personal; importes solo con analisis.ver).
                label: "Estadísticas del equipo",
                route: "panel.estadisticas.equipo",
                icon: <Users className="size-6" />,
                inertia: true,
                capacidad: ["ordenes.ver", "ventas.ver"],
            },
        ],
    },
    {
        titulo: "administracion",
        nombre: "Administración",
        icono: <UserCog className="size-6" />,
        items: [
            {
                label: "Base de datos",
                route: "panel.dispositivos.index",
                icon: <Database className="size-6" />,
                inertia: true,
                capacidad: "catalogo.ver",
            },
            {
                label: "Usuarios",
                route: "panel.usuarios.index",
                icon: <UserCog className="size-6" />,
                inertia: true,
                capacidad: "usuarios.administrar",
            },
        ],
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
