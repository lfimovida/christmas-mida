@extends('emails.layouts.gold-email')

@section('title', 'A tua caixa de email deixou de estar ligada')
@section('preheader', 'Os emails dos processos deixaram de chegar à plataforma até voltares a ligar a caixa.')

@section('content')
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Crédito</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">A tua caixa de email deixou de estar ligada</p>
        </td>
    </tr>

    <tr>
        <td style="padding: 28px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #FFF4D6; border-radius: 16px;">
                <tr>
                    <td align="center" style="padding: 26px 28px;">
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                            O servidor de email recusou a palavra-passe de
                            <strong>{{ $data['mailbox_email'] ?? 'a tua caixa' }}</strong>
                            @if(!empty($data['failed_at'])) ({{ $data['failed_at'] }})@endif.
                            Desde então, os emails dos teus processos deixaram de chegar à plataforma.
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    <tr>
        <td style="padding: 18px 32px 28px;">
            <p style="margin: 0; color: #4A4A4A; font-size: 13px; line-height: 1.7;">
                Se mudaste a palavra-passe do email, abre <strong>Email</strong> na plataforma
                (o ícone do envelope, no topo) e volta a ligar a caixa com a palavra-passe nova.
                Os emails que chegaram entretanto são lidos logo a seguir.
            </p>
        </td>
    </tr>
@endsection
