@extends('emails.layouts.gold-email')

@section('title', 'CPCV assinado')
@section('preheader', 'Envia-nos o contrato-promessa de compra e venda assinado.')

@section('content')
    @php
        $uploadUrl = $data['upload_url'] ?? '#';
    @endphp

    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Imobiliário</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 22px; font-weight: 900;">Falta-nos o</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">CPCV Assinado</span>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    <tr>
        <td style="padding: 28px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 16px;">
                <tr>
                    <td align="center" style="padding: 26px 28px;">
                        <p style="margin: 0 0 12px; color: #000000; font-size: 17px; font-weight: bold;">Olá{{ !empty($data['client_name']) ? ', ' . $data['client_name'] : '' }}!</p>
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                            Para avançarmos com o negócio
                            @if(!empty($data['property_label']))do imóvel (<strong>{{ $data['property_label'] }}</strong>)@endif,
                            falta-nos o <strong>contrato-promessa de compra e venda (CPCV) assinado</strong>. No link abaixo podes enviar-nos o documento — basta o PDF ou uma fotografia legível de todas as páginas assinadas.
                        </p>
                        @if(!empty($data['consultant_name']))
                            <p style="margin: 12px 0 0; color: #555555; font-size: 13px;">O teu consultor: <strong>{{ $data['consultant_name'] }}</strong></p>
                        @endif
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- LF-100646: uma cópia interna nunca leva o link pessoal do cliente. --}}
    @if(empty($data['client_link_removed']))
    <tr>
        <td align="center" style="padding: 26px 32px 0;">
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px;">
                        <a href="{{ $uploadUrl }}" style="display: inline-block; padding: 14px 30px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Enviar CPCV Assinado</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    <tr>
        <td align="center" style="padding: 16px 32px 0;">
            <p style="margin: 0 0 10px; color: #000000; font-size: 13px; font-weight: bold;">Se o botão não funcionar, utiliza o link abaixo:</p>
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 12px;">
                <tr>
                    <td style="padding: 10px 14px; vertical-align: middle;">
                        <a href="{{ $uploadUrl }}" style="color: #555555; font-size: 12px; text-decoration: none; word-break: break-all;">{{ $uploadUrl }}</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
    @else
        @include('emails.partials.internal-copy-no-link')
    @endif

    <tr>
        <td style="padding: 22px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 16px;">
                <tr>
                    <td align="center" style="padding: 24px 28px;">
                        <p style="margin: 0 0 14px; color: #000000; font-size: 14px; line-height: 1.6;">Depois de o enviares, o teu consultor confirma-o e damos seguimento ao processo.</p>
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">Com os melhores cumprimentos,<br>Equipa L&amp;F</p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    @include('emails.partials.help-contacts', ['helpIntro' => 'Caso tenhas alguma dúvida, a nossa equipa poderá ajudar.'])

    <tr>
        <td align="center" style="padding: 22px 32px 0;">
            <p style="margin: 0; color: #E2A90C; font-size: 11px; line-height: 1.5;">| Este email foi gerado <strong>automaticamente</strong>. Caso tenhas recebido este email por engano, ignora e <strong>elimina esta mensagem</strong>. |</p>
        </td>
    </tr>

    <tr>
        <td align="center" style="padding: 16px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 12px; line-height: 1.5;">
                Para saberes mais sobre como protegemos os teus dados, consulta a nossa
                <a href="{{ route('privacy-policy') }}" target="_blank" rel="noopener noreferrer" style="color: #E2A90C; text-decoration: none; font-weight: bold;">Política de Privacidade</a>.
            </p>
        </td>
    </tr>
    {{-- LF-252: a retirada do consentimento em todos os emails ao cliente. --}}
    @include('emails.partials.rgpd-withdraw-footer')
@endsection
