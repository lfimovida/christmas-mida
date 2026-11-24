@extends('emails.layouts.gold-email')
{{-- LF-100646: corrigido o email de quem já assinou, só o aviso e o link novo.
     Se o endereço estiver errado, isto chega a um estranho: nenhum dado do
     cliente passa por aqui, nem o nome. --}}
@php
    if (! empty($data['email_brand'])) {
        $emailBrand = $data['email_brand'];
    }
@endphp

@section('title', 'Email atualizado')
@section('preheader', 'O email associado ao seu processo foi atualizado.')

@section('content')
    <tr>
        <td style="padding: 28px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 16px;">
                <tr>
                    <td align="center" style="padding: 26px 28px;">
                        <p style="margin: 0 0 12px; color: #000000; font-size: 17px; font-weight: bold;">Email atualizado</p>
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                            O email associado ao seu processo no Grupo L&amp;F foi atualizado para este endereço.
                            No link abaixo pode consultar ou retirar o seu consentimento para o tratamento de dados pessoais.
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    @if(empty($data['client_link_removed']) && !empty($data['rgpd_withdraw_url']))
        <tr>
            <td align="center" style="padding: 28px 32px 0;">
                <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                    <tr>
                        <td style="background-color: #E2A90C; border-radius: 30px;">
                            <a href="{{ $data['rgpd_withdraw_url'] }}" style="display: inline-block; padding: 14px 30px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Consultar ou retirar o consentimento</a>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    @else
        @include('emails.partials.internal-copy-no-link')
    @endif

    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            {{-- Só o crédito tem um Reply-To que chega a uma pessoa (a gestora). --}}
            @if(($data['email_brand'] ?? null) === 'real_estate')
                <p style="margin: 0; color: #555555; font-size: 13px; line-height: 1.6;">Se este email não lhe diz respeito, ignore-o e contacte o seu consultor.</p>
            @else
                <p style="margin: 0; color: #555555; font-size: 13px; line-height: 1.6;">Se este email não lhe diz respeito, ignore-o e informe-nos respondendo a esta mensagem.</p>
            @endif
        </td>
    </tr>
@endsection
