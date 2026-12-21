/**
 * Header.tsx — Barra superior del panel (estilo TailAdmin).
 *
 * Contiene:
 * - Botón de menú: en móvil abre/cierra el Sidebar; en escritorio lo colapsa.
 * - Título de la página actual.
 * - Menú del usuario (UserMenu).
 * - Etapa 14: botón «En vivo» (centro de operaciones), que además mantiene el latido
 *   de presencia de la pestaña.
 * - Tarea 23: campanita de notificaciones.
 * - El interruptor simple / avanzado (etapa 20) se quitó de acá: no cambiaba nada útil en el
 *   uso diario. La preferencia sigue en Ajustes → Preferencias para quien la quiera.
 */
import { MenuIcon, XIcon } from '@/icons';
import { BotonTema } from '@/lib/temaOscuro';
import { IndicadorAvatar } from '@/components/avatar/Avatar';
import BotonEnVivo from './BotonEnVivo';
import Campanita from './Campanita';
import RelojNegocio from './RelojNegocio';
import UserMenu from './UserMenu';

type Props = {
    title: string;
    mobileOpen: boolean;
    onToggleSidebar: () => void;
};

export default function Header({ title, mobileOpen, onToggleSidebar }: Props) {
    return (
        <header className="sticky top-0 z-30 flex w-full items-center justify-between gap-2 border-b border-gray-200 bg-white px-3 py-3 sm:gap-4 sm:px-4 lg:px-6 lg:py-4">
            <div className="flex min-w-0 items-center gap-2 sm:gap-4">
                <button
                    type="button"
                    onClick={onToggleSidebar}
                    aria-label="Abrir o cerrar el menú"
                    className="flex size-10 shrink-0 items-center justify-center rounded-lg border border-gray-200 text-gray-500 hover:bg-gray-100 lg:size-11"
                >
                    {mobileOpen ? <XIcon className="size-6" /> : <MenuIcon className="size-6" />}
                </button>

                <h1 className="truncate text-base font-semibold text-gray-800 sm:text-lg" title={title}>
                    {title}
                </h1>
            </div>

            <div className="flex shrink-0 items-center gap-1 sm:gap-3">
                <IndicadorAvatar />
                <RelojNegocio />
                <BotonTema />
                <BotonEnVivo />
                <Campanita />
                <UserMenu />
            </div>
        </header>
    );
}
