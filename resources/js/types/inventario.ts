/**
 * Tipos del módulo de inventario, catálogo de dispositivos y proveedores.
 * Reflejan lo que envían los controladores de Laravel.
 */

/** Salida de App\Support\Inventario\NombreArticulo::para(). */
export type NombreArticuloDatos = {
    marca: string; // marca del artículo (catálogo; se muestra solo si no tiene compatibilidades)
    mostrar_marca: boolean;
    // Compatibles del catálogo: marca del dispositivo, y si se escribe (una vez por grupo).
    // principal = modelo principal del artículo (va primero si no hay búsqueda).
    compatibles: { id: number; marca: string; mostrar_marca: boolean; modelo: string; principal: boolean; coincide: boolean }[];
    hay_busqueda: boolean;
    calidad: string | null;
    con_marco: boolean;
    color: string | null;
    extras: string[]; // calidad, "C/M" y color, en orden y sin repetir lo que ya dice el texto original
    proveedor: string | null;
    modelo_original: string;
    texto: string; // el mismo nombre en texto plano
};

/** Resultado del buscador de dispositivos (selector de compatibilidades). */
export type DispositivoOpcion = {
    id: number;
    marca: string;
    modelo: string;
    /** Etapa 15 (búsqueda con ?detalle=1). */
    tipo?: string;
    /** 4G / 5G solo si el catálogo lo respalda; null = sin confirmar. */
    variante?: string | null;
    /** Modelo con la variante: «Galaxy A17 4G». */
    etiqueta?: string;
    /** Código técnico que coincidió con lo buscado (ej.: SM-A175F). */
    codigo?: string | null;
    codigos?: string[];
};

/** Marca del catálogo (tabla marcas). */
export type MarcaOpcion = {
    id: number;
    nombre: string;
};

export type ProveedorOpcion = {
    id: number;
    nombre: string;
};

export type ProveedorDeArticulo = {
    proveedor_id: number | '';
    coste_usdt: number | '' | null;
    referencia: string | null;
    observaciones: string | null;
    preferido: boolean;
};

export type Paginado<T> = {
    data: T[];
    current_page: number;
    last_page: number;
    from: number | null;
    to: number | null;
    total: number;
};

/** Valores editables de un artículo (ValoresArticulo::edicion): respuesta del modo edición y del recuento. */
export type ValoresArticulo = {
    precio: string | null;
    costo_moneda: string;
    costo_valor: string | null;
    costo_proveedor: string | null;
    costo: string | null;
    ganancia: string | null;
    ganancia_pct: string | null;
    aviso: string | null;
};

/** Foto cargada de un artículo (FotosArticulo::deArticulos). */
export type FotoArticulo = { id: number; url: string; principal: boolean };

/** Fila del listado de inventario (InventarioController::index). */
export type ArticuloListado = {
    id: number;
    /** Caja del estante (SAM-001/OM); null sin código o sin la migración. */
    codigo_caja?: string | null;
    /** Complemento P01: modulo | glass | bateria | subplaca | tapa (null sin la migración). */
    categoria?: string | null;
    fotos: FotoArticulo[]; // cargadas por el negocio, la principal primero (vacío = sin fotos)
    foto?: { url: string; credito: string } | null; // etapa 14: solo en la demo
    marca: string;
    modelo: string;
    nombre: NombreArticuloDatos;
    codigos_tecnicos: string[]; // columna "Modelos técnicos"
    precio: number | null; // null = sin permiso "inventario.precios" (etapa 16B)
    /** Solo con «inventario.costos» (si no, el servidor no envía las claves). null = sin costo o sin precio. */
    costo?: string | null;
    ganancia?: string | null;
    /** Porcentaje sobre el costo («33.3»). */
    ganancia_pct?: string | null;
    /** Solo con «inventario.valores» (modo edición): moneda en que se carga el costo (la del proveedor o ARS) y su valor. */
    costo_moneda?: string;
    costo_valor?: string | null;
    costo_proveedor?: string | null;
    /** Ej. falta el valor de la divisa para pasar el costo a pesos. */
    costo_aviso?: string | null;
    stock: number;
    /** Recuento de stock abierto en su categoría: contado (verde) o pendiente (rojo); null sin recuento. */
    recuento?: 'contado' | 'pendiente' | null;
    /** Contado: cuándo, quién y la diferencia con el sistema (null sin contar o sin recuento). */
    recuento_info?: InfoRecuento | null;
    stock_minimo: number;
    en_camino: number;
    estado: 'disponible' | 'bajo' | 'sin_stock';
    proveedor: string | null; // proveedor preferido
    /** Stock, precio y costo con cada proveedor (vacío sin la migración). Ver PreciosProveedor (Laravel). */
    por_proveedor: PorProveedor[];
    calidad: string | null;
    con_marco: boolean;
    color: string | null; // null = negro o sin dato (se guardan igual)
    /** Ficha de consulta rápida (solo lectura). */
    detalle: {
        codigo: string | null;
        descripcion: string | null;
        compatibles: { id: number; marca: string | null; modelo: string; principal: boolean; codigos: string[] }[];
        proveedores: {
            id: number;
            nombre: string;
            preferido: boolean;
            referencia: string | null;
            observaciones: string | null;
            /** Solo con «inventario.costos». null = sin costo cargado; pesos null = falta el valor de la divisa. */
            costo?: { moneda: string; precio: string; pesos: string | null } | null;
        }[];
    };
};

/**
 * Renglón de un artículo con un proveedor (id null = «Sin proveedor»). precio solo con «inventario.precios» y costo solo
 * con «inventario.costos» (si no, las claves no llegan).
 */
export type PorProveedor = {
    id: number | null;
    nombre: string;
    preferido: boolean;
    stock: number;
    precio?: string | null;
    costo?: { moneda: string; precio: string; pesos: string | null } | null;
};

/** Conteo de un artículo en el recuento abierto: «✓ 18/12 14:30 · Juan». */
export type InfoRecuento = { fecha: string | null; usuario: string | null; diferencia: number };
