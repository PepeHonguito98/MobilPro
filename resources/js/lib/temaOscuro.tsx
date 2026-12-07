/**
 * Modo oscuro del panel.
 *
 * La preferencia se guarda en este navegador (localStorage «mobilpro.tema») y se aplica con la
 * clase .dark en <html>. layouts/inertia.blade.php la aplica antes de pintar, así no hay
 * parpadeo; los colores oscuros están en resources/css/tema-oscuro.css (no hay componentes
 * duplicados por tema). Se conserva al navegar, al recargar y al cerrar y volver a iniciar sesión
 * en el mismo navegador.
 */
import { Moon, Sun } from 'lucide-react';
import { useEffect, useState } from 'react';

const CLAVE = 'mobilpro.tema';

function oscuroActual(): boolean {
    return typeof document !== 'undefined' && document.documentElement.classList.contains('dark');
}

export function aplicarOscuro(oscuro: boolean): void {
    document.documentElement.classList.toggle('dark', oscuro);
    try {
        localStorage.setItem(CLAVE, oscuro ? 'oscuro' : 'claro');
    } catch {
        // Navegador sin almacenamiento: el tema dura hasta recargar.
    }
}

export function BotonTema({ className = '' }: { className?: string }) {
    const [oscuro, setOscuro] = useState(oscuroActual);

    // Otra pestaña cambió el tema: seguirla.
    useEffect(() => {
        const alCambiar = (e: StorageEvent) => {
            if (e.key === CLAVE) {
                const o = e.newValue === 'oscuro';
                document.documentElement.classList.toggle('dark', o);
                setOscuro(o);
            }
        };
        window.addEventListener('storage', alCambiar);
        return () => window.removeEventListener('storage', alCambiar);
    }, []);

    const texto = oscuro ? 'Cambiar a modo claro' : 'Cambiar a modo oscuro';
    return (
        <button
            type="button"
            onClick={() => {
                aplicarOscuro(!oscuro);
                setOscuro(!oscuro);
            }}
            aria-label={texto}
            title={texto}
            aria-pressed={oscuro}
            className={`inline-flex size-10 items-center justify-center rounded-full border border-gray-200 bg-white text-gray-600 hover:bg-gray-100 hover:text-gray-800 ${className}`}
        >
            {oscuro ? <Sun className="size-5" /> : <Moon className="size-5" />}
        </button>
    );
}
