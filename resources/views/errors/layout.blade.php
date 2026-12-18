{{--
    Páginas de error de MobilPro (etapa 13). Reemplazan a las heredadas de CashTrackr.

    Pensadas para funcionar aunque falle la base de datos o la sesión (por ejemplo en un
    500): no consultan la base, no usan auth() y solo cargan la hoja de estilos del panel.
    Los colores personalizados se intentan aplicar, pero si la base no responde se usan
    los originales.
--}}
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>MobilPro - @yield('title')</title>
    @yield('cabecera')
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@100..900&display=swap" rel="stylesheet">
    {{-- Isotipo oficial de la configuración activa (sin sesión ni base: el de Mobil Xpress). --}}
    @php
        $iconoNavegador = \App\Support\Ajustes\Apariencia::iconoNavegador(false);
    @endphp
    <link rel="icon" href="{{ $iconoNavegador['url'] }}" type="{{ $iconoNavegador['tipo'] }}">
    {{-- Modo oscuro elegido en este navegador (antes de pintar). --}}
    <script>
        try {
            if (localStorage.getItem('mobilpro.tema') === 'oscuro') document.documentElement.classList.add('dark');
        } catch (e) {}
    </script>
    @if (file_exists(public_path('build/manifest.json')) || file_exists(public_path('hot')))
        @vite(['resources/css/admin.css'])
    @endif
    @php
        try {
            $temaMobilPro = \App\Support\Ajustes\Apariencia::estilo();
        } catch (\Throwable) {
            $temaMobilPro = '';
        }
    @endphp
    {!! $temaMobilPro !!}
</head>
<body class="min-h-screen bg-gray-50 font-outfit antialiased">
    <main class="flex min-h-screen flex-col items-center justify-center px-6 py-12 text-center">
        <a href="{{ url('/panel') }}" class="mb-10 flex items-center gap-2" aria-label="MobilPro">
            <span class="flex size-9 items-center justify-center rounded-lg bg-brand-500 text-lg font-bold text-white">M</span>
            <span class="text-2xl font-semibold text-secundario">MobilPro</span>
        </a>
        <div class="w-full max-w-md rounded-2xl border border-gray-200 bg-white px-6 py-10 shadow-theme-xs">
            @hasSection('code')
                <p class="text-6xl font-bold text-brand-500">@yield('code')</p>
            @endif
            <h1 class="mt-4 text-xl font-semibold text-gray-800">@yield('title')</h1>
            <p class="mt-2 text-sm text-gray-600">@yield('message')</p>
            @section('acciones')
            <div class="mt-8 flex flex-col justify-center gap-2 sm:flex-row">
                <a href="{{ url('/panel') }}" class="inline-flex items-center justify-center rounded-lg bg-brand-500 px-4 py-2 text-sm font-medium text-white hover:bg-brand-600">
                    Ir al inicio
                </a>
                <a href="javascript:history.back()" class="inline-flex items-center justify-center rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                    Volver
                </a>
            </div>
            @show
        </div>
    </main>
</body>
</html>
