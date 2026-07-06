@extends('emails.layouts.gold-email')

@section('title', 'Processo cancelado')
@section('preheader', 'O teu processo de crédito foi cancelado por não termos recebido os documentos no prazo.')

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Documentação</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Processo</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Cancelado</span>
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
                        <p style="margin: 0 0 12px; color: #000000; font-size: 17px; font-weight: bold;">Olá{{ !empty($data['client_name']) ? ', ' . $data['client_name'] : '' }}!</p>
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                            Não recebemos os documentos necessários à análise do teu pedido de
                            crédito nos <strong>{{ $data['window_days'] ?? 30 }} dias</strong> seguintes ao pedido de
                            documentação{{ !empty($data['requested_at']) ? ' (enviado a ' . $data['requested_at'] . ')' : '' }},
                            pelo que o teu processo foi automaticamente <strong>cancelado</strong>.
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ PRÓXIMO PASSO ============ --}}
    <tr>
        <td align="center" style="padding: 20px 32px 0;">
            <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                Se ainda pretendes prosseguir com o pedido, contacta o teu consultor para iniciar um novo processo.
            </p>
        </td>
    </tr>

    {{-- ============ AVISO AUTOMÁTICO ============ --}}
    <tr>
        <td align="center" style="padding: 22px 32px 0;">
            <p style="margin: 0; color: #E2A90C; font-size: 11px; line-height: 1.5;">| Este email foi gerado <strong>automaticamente</strong>. Caso tenha recebido este email por engano, ignore e <strong>elimine esta mensagem</strong>. |</p>
        </td>
    </tr>

    @include('emails.partials.rgpd-withdraw-footer')
@endsection
