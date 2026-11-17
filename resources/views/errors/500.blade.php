@extends('errors.layout')

@section('title', 'Erro no servidor')
@section('code', '500')
@section('heading', 'Erro no servidor')
@section('message', 'Ocorreu um erro inesperado. Tente de novo dentro de momentos.')
@section('action')
    <a class="action" href="/">Voltar à página inicial</a>
@endsection
