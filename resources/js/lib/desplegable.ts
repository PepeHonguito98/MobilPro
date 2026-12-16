/** Panel desplegable: abierto o cerrado, y se cierra solo con Escape o al hacer clic fuera del contenedor (`ref`). */
import { useEffect, useRef, useState } from 'react';

export function useDesplegable() {
    const [abierto, setAbierto] = useState(false);
    const ref = useRef<HTMLDivElement>(null);

    useEffect(() => {
        if (!abierto) {
            return;
        }
        const clicAfuera = (e: MouseEvent) => {
            if (!ref.current?.contains(e.target as Node)) {
                setAbierto(false);
            }
        };
        const escape = (e: KeyboardEvent) => e.key === 'Escape' && setAbierto(false);
        document.addEventListener('mousedown', clicAfuera);
        document.addEventListener('keydown', escape);
        return () => {
            document.removeEventListener('mousedown', clicAfuera);
            document.removeEventListener('keydown', escape);
        };
    }, [abierto]);

    return { abierto, setAbierto, ref };
}
