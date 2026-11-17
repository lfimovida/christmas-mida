@extends('emails.layouts.gold-email')

@section('title', 'Lead da Meta por tratar')
@section('preheader', 'Uma lead de um anúncio da Meta não conseguiu entrar no Centro de Leads.')

@section('content')
    <tr>
        <td style="padding: 28px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 16px;">
                <tr>
                    <td align="center" style="padding: 26px 28px;">
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                            Uma lead de um anúncio da Meta (Facebook/Instagram) falhou todas as tentativas
                            de entrar no Centro de Leads. A Meta continua a tê-la: pode vê-la no Gestor de
                            Anúncios pelo id abaixo.
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    <tr>
        <td style="padding: 14px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E6E6E6; border-radius: 12px;">
                <tr>
                    <td style="padding: 16px 20px; color: #000000; font-size: 13px; line-height: 1.7;">
                        <strong>Registo:</strong> {{ $data['event_id'] ?? '-' }}<br>
                        <strong>Lead (Meta):</strong> {{ $data['leadgen_id'] ?? '-' }}<br>
                        @if(!empty($data['form_id']))<strong>Formulário:</strong> {{ $data['form_id'] }}<br>@endif
                        @if(!empty($data['ad_id']))<strong>Anúncio:</strong> {{ $data['ad_id'] }}<br>@endif
                        <strong>Tentativas:</strong> {{ $data['attempts'] ?? '-' }}<br>
                        <strong>Último erro:</strong> {{ $data['last_error'] ?? '-' }}
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 13px; line-height: 1.6;">
                Para tentar de novo (equipa técnica): php artisan meta-leads:retry {{ $data['event_id'] ?? '' }}
            </p>
        </td>
    </tr>
@endsection
