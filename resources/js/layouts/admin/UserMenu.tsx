/**
 * UserMenu.tsx — Menú desplegable del usuario (arriba a la derecha).
 *
 * Muestra nombre y email, Mi perfil, Cambiar contraseña, Preferencias y Ajustes (etapa
 * 21.8: antes en el menú lateral; cada uno con su capacidad, como siempre), la
 * suscripción si la hay y "Cerrar sesión". Se cierra con Escape o al elegir una opción.
 *
 * Sobre el cierre de sesión:
 * Se usa un <form method="POST"> HTML normal hacia 'logout.store' (LogoutController): carga
 * completa, así no queda nada de la sesión anterior en memoria. El token CSRF sale de la prop
 * compartida «csrf_token» (vigente); si venció la sesión, el 419 lleva a «Tu sesión terminó».
 * «Cambiar de usuario» cierra la sesión y abre el login (siempre se valida la otra cuenta).
 */
import { Link, usePage } from '@inertiajs/react';
import { UsersRound } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { route } from 'ziggy-js';
import { ChevronDownIcon, DollarIcon, LogOutIcon } from '@/icons';
import { usePuede } from '@/lib/permisos';
import { ajustesItems } from './navigation';

export default function UserMenu() {
    // "user" es un dato compartido por HandleInertiaRequests::share().
    const { user } = usePage().props;
    const [open, setOpen] = useState(false);
    const menuRef = useRef<HTMLDivElement>(null);
    const puede = usePuede();
    const opciones = ajustesItems.filter((i) => !i.capacidad || puede(i.capacidad));

    // Cerrar el menú al hacer clic fuera de él.
    useEffect(() => {
        if (!open) return;
        const handleClick = (event: MouseEvent) => {
            if (!menuRef.current?.contains(event.target as Node)) {
                setOpen(false);
            }
        };
        const handleKey = (event: KeyboardEvent) => {
            if (event.key === 'Escape') setOpen(false);
        };
        document.addEventListener('mousedown', handleClick);
        document.addEventListener('keydown', handleKey);
        return () => {
            document.removeEventListener('mousedown', handleClick);
            document.removeEventListener('keydown', handleKey);
        };
    }, [open]);

    if (!user?.user.name) {
        return null; // sin sesión no hay menú de usuario
    }

    // Token CSRF que Laravel imprime en <meta name="csrf-token"> (inertia.blade.php).
    // Token vigente de la última respuesta (prop compartida); el <meta> de la primera carga queda como respaldo.
    const { csrf_token } = usePage().props as { csrf_token?: string | null };
    const csrfToken = csrf_token || (typeof document !== 'undefined' ? (document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '') : '');

    const itemClass = 'flex items-center gap-3 rounded-lg px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-100';

    return (
        <div className="relative" ref={menuRef}>
            <button
                type="button"
                onClick={() => setOpen(!open)}
                aria-expanded={open}
                aria-haspopup="menu"
                aria-label="Menú de usuario"
                className="flex items-center gap-2 text-gray-700"
            >
                <span className="bg-brand-50 text-brand-500 flex size-10 items-center justify-center rounded-full font-semibold">
                    {user.user.name.charAt(0).toUpperCase()}
                </span>
                <span className="hidden text-sm font-medium sm:block">{user.user.name}</span>
                <ChevronDownIcon className={`size-5 text-gray-500 transition-transform ${open ? 'rotate-180' : ''}`} />
            </button>

            {open && (
                <div className="shadow-theme-lg absolute right-0 mt-3 w-64 rounded-2xl border border-gray-200 bg-white p-3">
                    <div className="border-b border-gray-200 px-3 pb-3">
                        <p className="text-sm font-medium text-gray-700">{user.user.name}</p>
                        <p className="text-xs text-gray-500">{user.user.email}</p>
                    </div>

                    <div className="flex flex-col gap-1 border-b border-gray-200 py-3">
                        {opciones.map((item) => (
                            <Link key={item.route} href={route(item.route)} onClick={() => setOpen(false)} className={itemClass}>
                                <span className="text-gray-500 [&_svg]:size-5">{item.icon}</span>
                                {item.label}
                            </Link>
                        ))}
                        {/* Etapa 13: se quitó la invitación a suscribirse; quien ya está suscripto conserva el acceso a su suscripción. */}
                        {user.subscribed && (
                            <Link href={route('subscription.manage')} className={itemClass}>
                                <DollarIcon className="size-5 text-gray-500" />
                                Suscripción
                            </Link>
                        )}
                    </div>

                    {/* Cambiar de usuario: cierra esta sesión y abre el login para validar la otra cuenta. */}
                    <form method="POST" action={route('logout.store')} className="pt-3">
                        <input type="hidden" name="_token" value={csrfToken} />
                        <input type="hidden" name="cambiar" value="1" />
                        <button type="submit" className={`${itemClass} w-full`}>
                            <UsersRound className="size-5 text-gray-500" />
                            Cambiar de usuario
                        </button>
                    </form>
                    <form method="POST" action={route('logout.store')}>
                        <input type="hidden" name="_token" value={csrfToken} />
                        <button type="submit" className={`${itemClass} w-full`}>
                            <LogOutIcon className="size-5 text-gray-500" />
                            Cerrar sesión
                        </button>
                    </form>
                </div>
            )}
        </div>
    );
}
