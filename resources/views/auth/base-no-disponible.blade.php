{{-- La base elegida para todo el sistema no responde (AplicarModoSimulacion): la ve quien no puede cambiarla. Se recarga sola. --}}
@extends('errors.layout')

@section('cabecera')
    <meta http-equiv="refresh" content="30">
@endsection

@section('title', 'Base de datos no disponible')
@section('message', $mensaje)

@section('acciones')
    <div class="mt-8 flex flex-col justify-center gap-2 sm:flex-row sm:flex-wrap">
        <a href="{{ route('panel') }}" class="inline-flex items-center justify-center rounded-lg bg-brand-500 px-4 py-2 text-sm font-medium text-white hover:bg-brand-600">
            Probar de nuevo
        </a>
        <form method="POST" action="{{ route('logout.store') }}">
            @csrf
            <button type="submit" class="inline-flex w-full items-center justify-center rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                Cerrar sesión
            </button>
        </form>
    </div>
@endsection
