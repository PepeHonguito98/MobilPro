{{-- Local cerrado (Preferencias): lo ve quien no es socio ni programador. Se recarga sola y, al abrir, vuelve al panel. --}}
@extends('errors.layout')

@section('cabecera')
    <meta http-equiv="refresh" content="30">
@endsection

@section('title', 'Local cerrado')
@section('message', 'Por ahora no se puede usar el sistema. No hace falta que vuelvas a ingresar: cuando el local abra, esta pantalla te lleva sola al panel.')

@section('acciones')
    <div class="mt-8 flex flex-col justify-center gap-2 sm:flex-row sm:flex-wrap">
        <a href="{{ route('local.cerrado') }}" class="inline-flex items-center justify-center rounded-lg bg-brand-500 px-4 py-2 text-sm font-medium text-white hover:bg-brand-600">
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
