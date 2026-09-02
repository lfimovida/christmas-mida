@extends('marketing.layout')

@section('title', 'Anular subscrição')
@section('heading', 'Anular subscrição')

@section('content')
    <p style="margin: 0 0 20px; color: #404040; font-size: 15px; line-height: 1.6;">
        Carrega no botão para deixares de receber as nossas comunicações de marketing
        no endereço <strong style="color: #000000;">{{ $email ?? '' }}</strong>.
    </p>

    <form method="POST" action="{{ route('marketing.unsubscribe', ['token' => $token]) }}">
        {{ csrf_field() }}
        <button type="submit"
                style="background-color: #E2A90C; color: #000000; border: none; padding: 14px 36px; border-radius: 9999px; font-weight: bold; font-size: 16px; cursor: pointer;">
            Anular subscrição
        </button>
    </form>

    {{-- O processo de crédito não é tocado por isto: quem quiser retirar o
         consentimento RGPD fá-lo pela ligação do email de consentimento. --}}
    <p style="margin: 24px 0 0; color: #888888; font-size: 13px; line-height: 1.6;">
        Isto só afeta as comunicações de marketing. Se tiveres um processo de crédito
        connosco, ele continua exatamente na mesma.
    </p>
@endsection
