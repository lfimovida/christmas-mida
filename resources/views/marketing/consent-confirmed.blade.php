@extends('marketing.layout')

@section('title', 'Subscrição confirmada')
@section('heading', 'Subscrição confirmada')

@section('content')
    <p style="margin: 0 0 16px; color: #404040; font-size: 15px; line-height: 1.6;">
        Obrigado. O endereço <strong style="color: #000000;">{{ $email ?? '' }}</strong> está
        agora subscrito para receber as nossas comunicações de marketing.
    </p>
    <p style="margin: 0; color: #888888; font-size: 13px; line-height: 1.6;">
        Podes retirar este consentimento quando quiseres
        @if(!empty($unsubscribe_url))
            <a href="{{ $unsubscribe_url }}" style="color: #E2A90C; font-weight: bold;">nesta ligação</a>
        @endif
        ou em qualquer comunicação que te enviarmos.
    </p>
@endsection
