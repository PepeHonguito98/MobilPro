/** Novedad del sistema (App\Support\Novedades\Novedades::paraFrontend): capturas con poco texto. */
export type Novedad = {
    clave: string;
    fecha: string;
    titulo: string;
    pasos: { imagen: string; texto: string }[];
};

/** Ajustes → Novedades: la novedad con su estado. */
export type NovedadAjuste = Novedad & {
    activa: boolean;
    por: string | null;
    vieron: number;
    sector_texto: string;
};
