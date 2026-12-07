@extends('errors.layout')

{{-- Solo llega acá un 419 que no se pudo redirigir (normalmente se muestra /auth/sesion-vencida). --}}
@section('code', '419')
@section('title', 'La sesión venció')
@section('message', 'Por seguridad, la página expiró. Ingresá de nuevo para seguir.')

@section('acciones')
    <div class="mt-8 flex flex-col justify-center gap-2 sm:flex-row">
        <a href="{{ route('login') }}" class="inline-flex items-center justify-center rounded-lg bg-brand-500 px-4 py-2 text-sm font-medium text-white hover:bg-brand-600">
            Iniciar sesión
        </a>
        <a href="{{ url('/panel') }}" class="inline-flex items-center justify-center rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
            Ir al inicio
        </a>
    </div>
@endsection
