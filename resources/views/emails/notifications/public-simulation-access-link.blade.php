@extends('emails.layouts.gold-email')

@section('title', 'Acesso às suas simulações')
@section('preheader', 'O link para consultar as simulações que fez no nosso site.')

@section('content')
    {{-- LF-100637 — enviado a pedido de quem usou «Consultar Simulações» com
         este endereço. O link é de uso único e expira: sem ele ninguém abre as
         simulações deste email. --}}

    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Consultar Simulações</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 22px; font-weight: 900;">Acesso às suas simulações</p>
        </td>
    </tr>

    {{-- ============ CARD DE INTRO ============ --}}
    <tr>
        <td style="padding: 20px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 16px;">
                <tr>
                    <td align="center" style="padding: 26px 28px;">
                        <p style="margin: 0 0 12px; color: #000000; font-size: 17px; font-weight: bold;">Olá,</p>
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                            Recebemos um pedido para consultar as simulações feitas no nosso site com o
                            endereço <strong>{{ $data['email'] ?? '' }}</strong>.
                        </p>
                        <p style="margin: 12px 0 0; color: #000000; font-size: 14px; line-height: 1.6;">
                            Para as ver, utilize o botão abaixo. Por segurança, este link só pode ser usado
                            uma vez e é válido durante {{ $data['expires_minutes'] ?? 30 }} minutos.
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
                        <a href="{{ $data['access_url'] ?? '#' }}" style="display: inline-block; padding: 14px 30px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Ver as minhas simulações</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ SE NÃO FOI O PRÓPRIO ============ --}}
    <tr>
        <td align="center" style="padding: 20px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 12px; line-height: 1.6;">
                Se não fez este pedido, pode ignorar este email: sem este link, ninguém tem acesso
                às suas simulações.
            </p>
        </td>
    </tr>

    {{-- ============ AVISO AUTOMÁTICO ============ --}}
    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <p style="margin: 0; color: #E2A90C; font-size: 11px; line-height: 1.5;">| Este email foi gerado <strong>automaticamente</strong>. Não é necessário responder. |</p>
        </td>
    </tr>
@endsection
