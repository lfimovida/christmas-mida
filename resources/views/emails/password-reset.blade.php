@extends('emails.layouts.gold-email')

@section('title', 'Redefinir palavra-passe')
@section('preheader', 'Recebemos um pedido para redefinir a sua palavra-passe.')

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Conta</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Redefinir palavra-passe</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Palavra-passe</span>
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
                        <p style="margin: 0 0 12px; color: #000000; font-size: 17px; font-weight: bold;">Olá {{ $user->name ?? 'there' }},</p>
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">Recebemos um pedido para redefinir a sua palavra-passe.</p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ BOTÃO ============ --}}
    <tr>
        <td align="center" style="padding: 24px 32px 0;">
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px;">
                        <a href="{{ $url }}" style="display: inline-block; padding: 14px 32px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Redefinir palavra-passe</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ NOTAS ============ --}}
    <tr>
        <td align="center" style="padding: 20px 32px 0;">
            <p style="margin: 0 0 10px; color: #000000; font-size: 14px; line-height: 1.6;">Este link irá expirar em 60 minutos.</p>
            <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">Se não pediu para redefinir a palavra-passe, ignore este email: a atual continua válida.</p>
        </td>
    </tr>

    {{-- ============ LINK DE FALLBACK ============ --}}
    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 12px; line-height: 1.5;">Se o botão «Redefinir palavra-passe» não funcionar, copie este endereço e cole-o no browser: <a target="_blank" href="{{ $url }}" style="color: #555555; word-break: break-all;">{{ $url }}</a></p>
        </td>
    </tr>
@endsection
