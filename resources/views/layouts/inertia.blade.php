<!DOCTYPE html>
{{--
    Vista raíz de Inertia (HandleInertiaRequests::$rootView = 'layouts.inertia').

    Se carga en la PRIMERA visita a cualquier página Inertia. Después, Inertia
    solo cambia el componente React dentro de <x-inertia::app />.

    Todo el diseño visible (sidebar, header) está en React:
    resources/js/layouts/AdminLayout.tsx
--}}
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <!-- Fuente Outfit (la misma de TailAdmin) -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@100..900&display=swap" rel="stylesheet">

    {{-- Modo oscuro: se aplica antes de pintar (sin parpadeo claro → oscuro). Preferencia del navegador en localStorage. --}}
    <script>
        try {
            if (localStorage.getItem('mobilpro.tema') === 'oscuro') document.documentElement.classList.add('dark');
        } catch (e) {}
    </script>

    {{-- Ícono de la pestaña: el isotipo de la configuración de marca activa (Apariencia::iconoNavegador). --}}
    @php
        $iconoNavegador = \App\Support\Ajustes\Apariencia::iconoNavegador(auth()->check());
    @endphp
    <link rel="icon" href="{{ $iconoNavegador['url'] }}" type="{{ $iconoNavegador['tipo'] }}">
    <link rel="apple-touch-icon" href="{{ $iconoNavegador['url'] }}">

    {{-- Lo usa el formulario de "Cerrar sesión" del panel (UserMenu.tsx). --}}
    <meta name="csrf-token" content="{{ csrf_token() }}">

    {{-- Ziggy: permite usar route('nombre') en React. --}}
    @routes
    @viteReactRefresh
    <x-inertia::head />

    @if (file_exists(public_path('build/manifest.json')) || file_exists(public_path('hot')))
        @vite(['resources/css/admin.css', 'resources/js/inertia.tsx'])
    @endif

    {{-- Colores elegidos en Ajustes > Apariencia (vacío con los originales). Valores validados como #rrggbb. --}}
    {!! \App\Support\Ajustes\Apariencia::estilo() !!}
</head>

<body class="antialiased">
    <x-inertia::app />
</body>

</html>
