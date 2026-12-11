import { usePage } from '@inertiajs/react';
import type { LogoMarca as Logo, TipoLogo } from '@/types/ajustes';

/**
 * P02: logo de la marca en un lugar del sistema. Respeta las proporciones (object-contain),
 * aplica el tamaño elegido en Ajustes (porcentaje del tamaño base del lugar) y, si el logo
 * tiene versión para fondo oscuro, la muestra en modo oscuro.
 */
export const TAMANO_BASE: Record<TipoLogo, { alto: number; ancho: number; anchoMaximo: number }> = {
    menu: { alto: 36, ancho: 200, anchoMaximo: 240 },
    compacto: { alto: 36, ancho: 36, anchoMaximo: 48 },
    comprobante: { alto: 48, ancho: 220, anchoMaximo: 300 },
};

/** P02: tamaño del logo de comprobantes elegido en Ajustes → Apariencia. */
export function useEstiloLogo() {
    const base = TAMANO_BASE.comprobante;
    const escala = (usePage().props.apariencia?.logos?.comprobante?.tamano ?? 100) / 100;
    return { height: Math.round(base.alto * escala), maxWidth: Math.min(Math.round(base.ancho * escala), base.anchoMaximo) };
}

type Props = {
    logo: Logo;
    tipo: TipoLogo;
    alt?: string;
    className?: string;
    /** Forzar una versión (vista previa de un fondo concreto). Sin esto, sigue al modo del sistema. */
    fondo?: 'claro' | 'oscuro';
    /** Tamaño a mostrar (vista previa antes de guardar). */
    tamano?: number;
};

export default function LogoMarca({ logo, tipo, alt = 'Logo', className = '', fondo, tamano }: Props) {
    const base = TAMANO_BASE[tipo];
    const escala = (tamano ?? logo.tamano) / 100;
    const estilo = {
        height: Math.round(base.alto * escala),
        maxWidth: Math.min(Math.round(base.ancho * escala), base.anchoMaximo),
    };
    const clase = `w-auto object-contain ${className}`;

    if (fondo || logo.claro === logo.oscuro) {
        return <img src={fondo === 'oscuro' ? logo.oscuro : logo.claro} alt={alt} style={estilo} className={`block ${clase}`} />;
    }
    return (
        <>
            <img src={logo.claro} alt={alt} style={estilo} className={`block dark:hidden ${clase}`} />
            <img src={logo.oscuro} alt={alt} style={estilo} className={`${clase} hidden dark:block`} />
        </>
    );
}
