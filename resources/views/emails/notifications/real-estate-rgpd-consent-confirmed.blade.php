@extends('emails.layouts.gold-email')
{{-- Real-estate footer and contacts, not the credit ones. --}}
@php
    $emailBrand = 'real_estate';
@endphp

@section('title', 'Consentimento RGPD registado')
@section('preheader', 'O teu consentimento para o tratamento de dados ficou registado.')

@section('content')
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Imobiliário</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 22px; font-weight: 900;">Obrigado! O teu</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Consentimento foi registado</span>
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
                        <p style="margin: 0 0 12px; font-size: 17px; font-weight: bold;">Olá{{ !empty($data['client_name']) ? ', ' . $data['client_name'] : '' }}!</p>
                        <p style="margin: 0 0 14px;">Este email serve como comprovativo de que o teu consentimento para o tratamento de dados pessoais, no âmbito da mediação do teu imóvel, foi registado com sucesso.</p>
                        <strong>Nome:</strong> {{ $data['client_name'] ?? '—' }}<br>
                        <strong>Email:</strong> {{ $data['client_email'] ?? '—' }}<br>
                        <strong>NIF:</strong> {{ \App\Services\RgpdWithdrawalCode::maskNif($data['client_nif'] ?? null) ?: '—' }}<br>{{-- LF-100642: mascarado, como no recibo --}}
                        <strong>Contacto:</strong> {{ $data['client_phone'] ?? '—' }}<br>
                        @if(!empty($data['process_number']))<strong>Processo:</strong> {{ $data['process_number'] }}<br>@endif
                        @if(!empty($data['signed_at_formatted']))<strong>Registado em:</strong> {{ $data['signed_at_formatted'] }}<br>@endif
                        @if(array_key_exists('marketing_consent', $data) && $data['marketing_consent'] !== null)
                            <strong>Comunicações de marketing:</strong> {{ $data['marketing_consent'] ? 'autorizadas' : 'não autorizadas' }}<br>
                        @endif
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <p style="margin: 0; color: #555555; font-size: 13px; line-height: 1.6;">Podes retirar o teu consentimento a qualquer momento contactando o consultor responsável pelo teu processo.</p>
        </td>
    </tr>

    @include('emails.partials.help-contacts', ['helpIntro' => 'Caso tenhas alguma dúvida, a nossa equipa poderá ajudar.'])

    <tr>
        <td align="center" style="padding: 22px 32px 0;">
            <p style="margin: 0; color: #E2A90C; font-size: 11px; line-height: 1.5;">| Este email foi gerado <strong>automaticamente</strong>. |</p>
        </td>
    </tr>
    {{-- LF-252: a retirada do consentimento em todos os emails ao cliente. --}}
    @include('emails.partials.rgpd-withdraw-footer')
@endsection
