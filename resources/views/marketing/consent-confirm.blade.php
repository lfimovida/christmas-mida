@extends('marketing.layout')

@section('title', 'Confirmar subscrição')
@section('heading', 'Falta só um passo')

@section('content')
    <p style="margin: 0 0 20px; color: #404040; font-size: 15px; line-height: 1.6;">
        Carrega no botão para confirmares que <strong style="color: #000000;">{{ $email ?? '' }}</strong>
        quer receber as nossas comunicações de marketing. A subscrição só fica ativa
        depois desta confirmação.
    </p>

    <form method="POST" action="{{ route('marketing.confirm', ['token' => $token]) }}">
        {{ csrf_field() }}
        <button type="submit"
                style="background-color: #E2A90C; color: #000000; border: none; padding: 14px 36px; border-radius: 9999px; font-weight: bold; font-size: 16px; cursor: pointer;">
            Confirmar subscrição
        </button>
    </form>

    <p style="margin: 24px 0 0; color: #888888; font-size: 13px; line-height: 1.6;">
        Se não foste tu a pedir esta subscrição, ignora esta página — sem a confirmação,
        não enviamos comunicação de marketing nenhuma.
    </p>
@endsection
