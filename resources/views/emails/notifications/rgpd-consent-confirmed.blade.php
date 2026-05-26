@extends('emails.layouts.gold-email')

@section('title', 'Consentimento registado')
@section('preheader', 'O teu consentimento RGPD foi registado com sucesso.')

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Tratamento de Dados</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Consentimento</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Registado</span>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ CARD DE INTRO ============ --}}
    <tr>
        <td style="padding: 28px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 16px;">
                <tr>
                    <td align="center" style="padding: 26px 28px;">
                        <p style="margin: 0 0 12px; color: #000000; font-size: 17px; font-weight: bold;">Obrigado{{ !empty($data['client_name']) ? ', ' . $data['client_name'] : '' }}!</p>
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                            O teu consentimento RGPD foi registado com sucesso e fica como prova
                            de que autorizaste o tratamento dos teus dados pessoais para este processo.
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ DETALHES DO PROCESSO ============ --}}
    @php
        $hasConsentData = !empty($data['client_name']) || !empty($data['client_email']) || !empty($data['client_nif']) || !empty($data['client_phone']);
        $hasProcessData = !empty($data['proposal_number']) || !empty($data['proposal_id']) || !empty($data['financing_type']) || !empty($data['signed_at_formatted']);
    @endphp
    @if($hasConsentData || $hasProcessData)
        <tr>
            <td style="padding: 14px 32px 0;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E6E6E6; border-radius: 12px;">
                    <tr>
                        <td style="padding: 16px 20px; color: #000000; font-size: 13px; line-height: 1.7;">
                            @if($hasConsentData)
                                <p style="margin: 0 0 8px; font-size: 12px; font-weight: 900; color: #E2A90C; text-transform: uppercase;">Dados consentidos</p>
                                @if(!empty($data['client_name']))<strong>Nome:</strong> {{ $data['client_name'] }}<br>@endif
                                @if(!empty($data['client_email']))<strong>Email:</strong> {{ $data['client_email'] }}<br>@endif
                                @if(!empty($data['client_nif']))<strong>NIF:</strong> {{ $data['client_nif'] }}<br>@endif
                                @if(!empty($data['client_phone']))<strong>Contacto Telefónico:</strong> {{ $data['client_phone'] }}<br>@endif
                            @endif
                            @if($hasProcessData)
                                @if($hasConsentData)<div style="border-top: 1px solid #D4D4D4; margin: 10px 0;"></div>@endif
                                @if(!empty($data['proposal_number']))
                                    <strong>Processo:</strong> {{ $data['proposal_number'] }}<br>
                                @elseif(!empty($data['proposal_id']))
                                    <strong>Processo:</strong> #{{ $data['proposal_id'] }}<br>
                                @endif
                                @if(!empty($data['financing_type']))
                                    <strong>Tipo de financiamento:</strong> {{ $data['financing_type'] }}<br>
                                @endif
                                @if(!empty($data['signed_at_formatted']))
                                    <strong>Registado em:</strong> {{ $data['signed_at_formatted'] }}
                                @endif
                            @endif
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    @endif

    {{-- ============ PRÓXIMO PASSO ============ --}}
    <tr>
        <td align="center" style="padding: 20px 32px 0;">
            <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                @if(!empty($data['remaining_signatures']) && $data['remaining_signatures'] > 0)
                    Ainda falta o consentimento dos restantes titulares para avançarmos com a análise. Vamos avisar-te quando o processo passar à fase seguinte.
                @else
                    Em breve receberás um novo email com o pedido de documentos necessários para a análise do teu financiamento.
                @endif
            </p>
        </td>
    </tr>

    {{-- ============ DIREITO DE RETIRADA ============ --}}
    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 12px; line-height: 1.5;">
                Podes <strong style="color: #E2A90C;">retirar o teu consentimento</strong> a qualquer momento, contactando o consultor responsável pelo teu processo. A retirada não afeta a licitude do tratamento já efetuado.
            </p>
        </td>
    </tr>
@endsection
