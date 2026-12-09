import { createInertiaApp } from '@inertiajs/react';
import { nombreTitulo } from '@/lib/titulo';

void createInertiaApp({
    // El nombre de la pestaña es el nombre comercial de la identidad activa (ver lib/titulo.ts).
    title: (title) => (title ? `${title} - ${nombreTitulo()}` : nombreTitulo()),
    progress: {
        color: '#4B5563',
    },
});
