@extends('marketing.layout')

@section('title', 'Ligação inválida')
@section('heading', 'Ligação inválida')

@section('content')
    @if(($reason ?? null) === 'withdrawn')
        <p style="margin: 0; color: #404040; font-size: 15px; line-height: 1.6;">
            Este endereço já tinha anulado a subscrição, por isso a confirmação não foi
            aplicada. Não vais receber comunicações de marketing.
        </p>
    @elseif(($reason ?? null) === 'expired')
        <p style="margin: 0; color: #404040; font-size: 15px; line-height: 1.6;">
            Esta ligação de confirmação expirou. Se ainda quiseres subscrever as nossas
            comunicações, volta a submeter o formulário no nosso site para receberes uma
            confirmação nova.
        </p>
    @else
        <p style="margin: 0; color: #404040; font-size: 15px; line-height: 1.6;">
            Esta ligação não é válida ou já expirou. Para gerires as tuas comunicações,
            usa a ligação presente numa mensagem que te tenhamos enviado.
        </p>
    @endif
@endsection
