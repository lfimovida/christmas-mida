@extends('emails.layouts.gold-email')

@section('title', 'Candidatura Recebida - LF Imovida')
@section('preheader', 'A sua candidatura foi recebida com sucesso.')

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Recrutamento</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">A sua candidatura foi recebida!</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Candidatura</span>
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
                        <p style="margin: 0 0 12px; color: #000000; font-size: 17px; font-weight: bold;">Olá <strong>{{ $data['nomeCompleto'] ?? '' }}</strong>,</p>
                        <p style="margin: 0 0 12px; color: #000000; font-size: 14px; line-height: 1.6;">Obrigado pelo seu interesse em fazer parte da nossa equipa.</p>
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">A sua candidatura foi recebida com sucesso e será analisada pela nossa equipa da Academia. Iremos entrar em contacto consigo brevemente para dar seguimento ao processo.</p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ DETALHES DA CANDIDATURA ============ --}}
    <tr>
        <td style="padding: 18px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E6E6E6; border-radius: 12px;">
                <tr>
                    <td style="padding: 16px 20px; color: #000000; font-size: 13px; line-height: 1.7;">
                        <p style="margin: 0 0 8px; font-size: 12px; font-weight: 900; color: #E2A90C; text-transform: uppercase;">Detalhes da Candidatura</p>
                        <strong>Nome:</strong> {{ $data['nomeCompleto'] ?? 'N/A' }}<br>
                        <strong>Email:</strong> {{ $data['email'] ?? 'N/A' }}<br>
                        <strong>Contacto:</strong> {{ $data['contacto'] ?? 'N/A' }}<br>
                        <strong>Data de Submissão:</strong> {{ $data['submitted_at'] ?? now()->format('d/m/Y H:i') }}
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    <tr>
        <td align="center" style="padding: 20px 32px 0;">
            <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">Enquanto aguarda o nosso contacto, fique à vontade para visitar o nosso website e conhecer mais sobre a nossa empresa.</p>
        </td>
    </tr>

    <tr>
        <td align="center" style="padding: 16px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 12px; line-height: 1.5;">Esta mensagem foi gerada automaticamente. Por favor não responda a este email.</p>
        </td>
    </tr>
@endsection
