@extends('emails.layouts.gold-email')

{{-- LF-100642 — código de uso único para confirmar a retirada do consentimento
     RGPD. Sem o link da página: link e código juntos bastavam para retirar a
     quem recebesse este email reencaminhado. --}}
@php
    if (!empty($data['real_estate'])) {
        $emailBrand = 'real_estate';
    }
@endphp

@section('title', 'Código de confirmação')
@section('preheader', 'O código para confirmar a retirada do seu consentimento RGPD.')

@section('content')
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Tratamento de Dados</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">O seu código de confirmação</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 26px; font-weight: 900; letter-spacing: 4px;">{{ $data['code'] ?? '' }}</span>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    <tr>
        <td style="padding: 28px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 16px;">
                <tr>
                    <td style="padding: 26px 28px; color: #000000; font-size: 14px; line-height: 1.7;">
                        Olá{{ !empty($data['client_name']) ? ', ' . $data['client_name'] : '' }}.<br><br>
                        Foi pedida a retirada do seu consentimento RGPD. Para a confirmar, introduza este código na página do consentimento. O código é válido durante {{ $data['ttl_minutes'] ?? 15 }} minutos e só pode ser utilizado uma vez.
                        <br><br>
                        Se não foi o próprio a fazer este pedido, ignore este email: nada será alterado. Não partilhe este código com ninguém.
                    </td>
                </tr>
            </table>
        </td>
    </tr>
@endsection
