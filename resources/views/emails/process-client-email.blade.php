@extends('emails.layouts.gold-email')

@section('title', 'Processo de crédito ' . $processNumber)
@section('preheader', 'Mensagem sobre o seu processo de crédito ' . $processNumber)

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Gestão de Crédito</span></p>
            <p style="margin: 0; color: #000000; font-size: 20px; font-weight: 900;">Mensagem sobre o seu Processo</p>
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

    {{-- ============ SAUDAÇÃO (ou aviso de cópia ao consultor) ============ --}}
    <tr>
        <td style="padding: 22px 32px 0; color: #000000; font-size: 14px; line-height: 1.6;">
            @if (!empty($copyFor))
                <p style="margin: 0;">Cópia, para conhecimento, do email enviado ao cliente (<strong>{{ $copyFor }}</strong>). Esta cópia não leva o link de resposta do cliente.</p>
            @else
                <p style="margin: 0;">Exmo(a). Sr(a).{!! !empty($greetingNames) ? ' <strong>'.e(implode(' e ', $greetingNames)).'</strong>' : '' !!},</p>
            @endif
        </td>
    </tr>

    {{-- ============ A MENSAGEM (caixa de destaque) ============ --}}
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
    @if (!empty($fileNames))
        <tr>
            <td style="padding: 18px 32px 0;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #FCF3DA; border-radius: 12px;">
                    <tr>
                        <td style="padding: 14px 20px; color: #7A5B00; font-size: 13px; line-height: 1.6;">
                            <span style="font-weight: 900;">📎 Em anexo:</span> {{ implode(', ', $fileNames) }}.
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    @endif

    {{-- ============ RESPONDER COM O DOCUMENTO ASSINADO ============ --}}
    @if (!empty($replyUrl))
        <tr>
            <td style="padding: 22px 32px 0; color: #000000; font-size: 14px; line-height: 1.6;">
                <p style="margin: 0;">Depois de assinar, pode devolver-nos os documentos por aqui (PDF ou fotografia), sem precisar de criar conta:</p>
            </td>
        </tr>
        <tr>
            <td align="center" style="padding: 18px 32px 0;">
                <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                    <tr>
                        <td style="background-color: #E2A90C; border-radius: 30px;">
                            <a href="{{ $replyUrl }}" style="display: inline-block; padding: 14px 32px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Responder com o documento assinado</a>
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
                            @if (!empty($replyDeadline))O link está disponível até {{ $replyDeadline }}. @endif
                            Se o botão não funcionar, copie e cole este endereço no navegador:<br>
                            <a href="{{ $replyUrl }}" style="color: #7A5B00; word-break: break-all;">{{ $replyUrl }}</a>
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
