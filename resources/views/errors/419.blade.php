@extends('errors.layout')

@section('title', 'Sessão expirada')
@section('code', '419')
@section('heading', 'Sessão expirada')
@section('message', 'A sua sessão expirou. Atualize a página e tente de novo.')
@section('action')
    <button type="button" class="action" onclick="location.reload()">Atualizar a página</button>
@endsection
