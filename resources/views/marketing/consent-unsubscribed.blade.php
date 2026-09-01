@extends('marketing.layout')

@section('title', 'Subscrição anulada')
@section('heading', 'Subscrição anulada')

@section('content')
    <p style="margin: 0 0 16px; color: #404040; font-size: 15px; line-height: 1.6;">
        O endereço <strong style="color: #000000;">{{ $email ?? '' }}</strong> foi removido
        das nossas comunicações de marketing. Não voltas a receber estas mensagens.
    </p>
    <p style="margin: 0; color: #888888; font-size: 13px; line-height: 1.6;">
        Se mudares de ideias, escreve-nos para
        <a href="mailto:geral@lfimovida.pt" style="color: #E2A90C; font-weight: bold;">geral@lfimovida.pt</a>.
    </p>
@endsection
