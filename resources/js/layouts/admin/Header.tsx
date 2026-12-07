/**
 * Header.tsx — Barra superior del panel (estilo TailAdmin).
 *
 * Contiene:
 * - Botón de menú: en móvil abre/cierra el Sidebar; en escritorio lo colapsa.
 * - Título de la página actual.
 * - Menú del usuario (UserMenu).
 * - Etapa 14: botón «En vivo» (centro de operaciones), que además mantiene el latido
 *   de presencia de la pestaña.
 * - Etapa 20: interruptor de modo simple / avanzado.
 */
import { MenuIcon, XIcon } from '@/icons';
import { InterruptorModo } from '@/lib/modo';
import { BotonTema } from '@/lib/temaOscuro';
import BotonEnVivo from './BotonEnVivo';
import RelojNegocio from './RelojNegocio';
import UserMenu from './UserMenu';

type Props = {
    title: string;
    mobileOpen: boolean;
    onToggleSidebar: () => void;
};

export default function Header({ title, mobileOpen, onToggleSidebar }: Props) {
    return (
        <header className="sticky top-0 z-30 flex w-full items-center justify-between gap-4 border-b border-gray-200 bg-white px-4 py-3 lg:px-6 lg:py-4">
            <div className="flex min-w-0 items-center gap-4">
                <button
                    type="button"
                    onClick={onToggleSidebar}
                    aria-label="Abrir o cerrar el menú"
                    className="flex size-10 items-center justify-center rounded-lg border border-gray-200 text-gray-500 hover:bg-gray-100 lg:size-11"
                >
                    {mobileOpen ? <XIcon className="size-6" /> : <MenuIcon className="size-6" />}
                </button>

                <h1 className="truncate text-lg font-semibold text-gray-800">{title}</h1>
            </div>

            <div className="flex shrink-0 items-center gap-2 sm:gap-3">
                {/* Etapa 20: modo simple / avanzado (en celulares, desde Preferencias). */}
                {/* El contenedor oculta el interruptor en celulares (su «inline-flex» propio le ganaba a «hidden»). */}
                <div className="hidden md:block">
                    <InterruptorModo />
                </div>
                <RelojNegocio />
                <BotonTema />
                <BotonEnVivo />
                <UserMenu />
            </div>
        </header>
    );
}
