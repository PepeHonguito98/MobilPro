@extends('errors.layout')

@section('code', '403')
@section('title', 'Acceso denegado')
@section('message', $exception->getMessage() ?: 'No tenés permiso para ver esta página.')
