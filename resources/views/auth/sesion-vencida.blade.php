{{--
    Sesión vencida (419: el token CSRF ya no vale). Se muestra sin depender de la sesión anterior.
    - Sin sesión (venció por tiempo o se cerró en otro lugar): «Iniciar sesión».
    - Con sesión todavía abierta (la página había quedado desactualizada): volver al panel,
      cerrar sesión o ingresar con otro usuario (con un token CSRF nuevo).
    No redirige a ningún lado por sí sola, así que no puede generar bucles.
--}}
@extends('errors.layout')

@php($abierta = auth()->check())

@section('title', $abierta ? 'La página quedó desactualizada' : 'Tu sesión terminó')
@section('message', $abierta
    ? 'Tu sesión sigue abierta, pero la página que tenías ya no era válida. Volvé al panel y probá de nuevo.'
    : 'Por seguridad, la sesión se cerró (por tiempo sin uso o porque se cerró en otro lugar). Ingresá de nuevo para seguir.')

@section('acciones')
    <div class="mt-8 flex flex-col justify-center gap-2 sm:flex-row sm:flex-wrap">
        @if ($abierta)
            <a href="{{ route('panel') }}" class="inline-flex items-center justify-center rounded-lg bg-brand-500 px-4 py-2 text-sm font-medium text-white hover:bg-brand-600">
                Volver al panel
            </a>
            <form method="POST" action="{{ route('logout.store') }}">
                @csrf
                <input type="hidden" name="cambiar" value="1">
                <button type="submit" class="inline-flex w-full items-center justify-center rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                    Ingresar con otro usuario
                </button>
            </form>
            <form method="POST" action="{{ route('logout.store') }}">
                @csrf
                <button type="submit" class="inline-flex w-full items-center justify-center rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                    Cerrar sesión
                </button>
            </form>
        @else
            <a href="{{ route('login') }}" class="inline-flex items-center justify-center rounded-lg bg-brand-500 px-4 py-2 text-sm font-medium text-white hover:bg-brand-600">
                Iniciar sesión
            </a>
            <a href="{{ url('/') }}" class="inline-flex items-center justify-center rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                Volver al inicio
            </a>
        @endif
    </div>
@endsection
