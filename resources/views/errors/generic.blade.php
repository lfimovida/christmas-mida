@extends('errors.layout')

@section('title', $title)
@section('code', $status)
@section('heading', $title)
@section('message', $message)
@section('action')
    <a class="action" href="/">Voltar à página inicial</a>
@endsection
