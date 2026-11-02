@extends('emails.layouts.gold-email')

@section('title', 'Confirme o seu endereço de email')
@section('preheader', 'Falta só um passo para mudar o email da sua conta.')

@section('content')
    {{-- LF-100154 — enviado para o endereço NOVO de quem o altera no perfil. Até
         clicar, a conta continua no endereço anterior. --}}

    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Conta</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 22px; font-weight: 900;">Confirme o seu email</p>
        </td>
    </tr>

    {{-- ============ CARD DE INTRO ============ --}}
    <tr>
        <td style="padding: 20px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 16px;">
                <tr>
                    <td align="center" style="padding: 26px 28px;">
                        {{-- Sem o nome da conta, de propósito: este endereço ainda não foi
                             confirmado e nenhum texto escrito pelo utilizador lhe é enviado. --}}
                        <p style="margin: 0 0 12px; color: #000000; font-size: 17px; font-weight: bold;">Olá!</p>
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                            Para confirmar que este endereço de email é seu, clique no botão abaixo.
                            Até lá, a sua conta continua a usar o endereço anterior.
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ BOTÃO ============ --}}
    <tr>
        <td align="center" style="padding: 28px 32px 0;">
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px;">
                        <a href="{{ $data['verification_url'] ?? '#' }}" style="display: inline-block; padding: 14px 30px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Confirmar email</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    <tr>
        <td align="center" style="padding: 20px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 12px; line-height: 1.6;">
                A ligação é válida durante {{ $data['expires_minutes'] ?? 60 }} minutos e só funciona com a sessão
                iniciada nesta conta. Se não pediu esta alteração, contacte a administração.
            </p>
        </td>
    </tr>

    {{-- ============ AVISO AUTOMÁTICO ============ --}}
    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <p style="margin: 0; color: #E2A90C; font-size: 11px; line-height: 1.5;">| Este email foi gerado <strong>automaticamente</strong>. Não é preciso responder. |</p>
        </td>
    </tr>
@endsection
