@extends('emails.layouts.gold-email')

@section('title', 'Relatório do seu processo de crédito ' . $processNumber)
@section('preheader', 'Relatório do seu processo de crédito ' . $processNumber . ' — simulações e FINEs em anexo')

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Gestão de Crédito</span></p>
            <p style="margin: 0; color: #000000; font-size: 20px; font-weight: 900;">{{ ($audience ?? 'client') === 'internal' ? 'Relatório enviado ao Cliente' : 'Relatório do seu Processo' }}</p>
        </td>
    </tr>

    {{-- ============ CARD DE INTRO (número do processo) ============ --}}
    <tr>
        <td style="padding: 22px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 16px;">
                <tr>
                    <td align="center" style="padding: 22px 28px;">
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                            Processo de crédito <strong>{{ $processNumber }}</strong>
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ SAUDAÇÃO + INTRODUÇÃO ============ --}}
    <tr>
        <td style="padding: 22px 32px 0; color: #000000; font-size: 14px; line-height: 1.6;">
            @if(($audience ?? 'client') === 'internal')
                <p style="margin: 0 0 12px;">Exmo(a). Sr(a).{!! $recipientName ? ' <strong>'.e($recipientName).'</strong>' : '' !!},</p>
                <p style="margin: 0;">Segue o relatório do processo de crédito{!! $clientName ? ' do cliente <strong>'.e($clientName).'</strong>' : '' !!}, enviado ao cliente:</p>
            @else
                <p style="margin: 0 0 12px;">Exmo(a). Sr(a).{!! $clientName ? ' <strong>'.e($clientName).'</strong>' : '' !!},</p>
                <p style="margin: 0;">Segue o relatório do seu processo de crédito:</p>
            @endif
        </td>
    </tr>

    {{-- ============ CORPO DO RELATÓRIO (caixa de destaque) ============ --}}
    <tr>
        <td style="padding: 14px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E6E6E6; border-radius: 12px; background-color: #F7F7F7;">
                <tr>
                    <td style="padding: 16px 20px; color: #000000; font-size: 14px; line-height: 1.7; white-space: pre-wrap;">{{ $bodyText }}</td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ ANEXOS ============ --}}
    <tr>
        <td style="padding: 18px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #FCF3DA; border-radius: 12px;">
                <tr>
                    <td style="padding: 14px 20px; color: #7A5B00; font-size: 13px; line-height: 1.6;">
                        <span style="font-weight: 900;">📎 Em anexo:</span> o mapa de simulações{{ !empty($withInsurancePdf) ? ', a simulação do Seguro de Vida' : '' }} e as FINEs {{ ($audience ?? 'client') === 'internal' ? 'do processo' : 'do seu processo' }}.
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ ESCOLHA DO BANCO (LF-100065; só no email do cliente) ============ --}}
    @if (!empty($choiceUrl))
        <tr>
            <td style="padding: 22px 32px 0; color: #000000; font-size: 14px; line-height: 1.6;">
                <p style="margin: 0;">Para avançarmos com o processo, compara as propostas dos bancos e indica-nos a tua decisão:</p>
            </td>
        </tr>
        <tr>
            <td align="center" style="padding: 18px 32px 0;">
                <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                    <tr>
                        <td style="background-color: #E2A90C; border-radius: 30px;">
                            <a href="{{ $choiceUrl }}" style="display: inline-block; padding: 14px 32px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Escolher o banco</a>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
        <tr>
            <td align="center" style="padding: 14px 32px 0;">
                <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto; background-color: #F2F2F2; border-radius: 12px;">
                    <tr>
                        <td style="padding: 10px 16px; font-size: 12px; color: #555555; line-height: 1.5;">
                            Se o botão não funcionar, copia e cola este endereço no navegador:<br>
                            <a href="{{ $choiceUrl }}" style="color: #7A5B00; word-break: break-all;">{{ $choiceUrl }}</a>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    @endif

    {{-- ============ DESPEDIDA ============ --}}
    <tr>
        <td style="padding: 20px 32px 0; color: #000000; font-size: 14px; line-height: 1.6;">
            <p style="margin: 0;">Com os melhores cumprimentos,<br><strong>Grupo L&amp;F</strong></p>
        </td>
    </tr>

    {{-- LF-252: a retirada do consentimento em todos os emails ao cliente. --}}
    @include('emails.partials.rgpd-withdraw-footer', ['data' => ['rgpd_withdraw_url' => $clientRgpdWithdrawUrl ?? null], 'formal' => true])
@endsection
