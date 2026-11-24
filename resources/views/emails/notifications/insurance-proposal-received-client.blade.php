@extends('emails.layouts.gold-email')

@php
    $url = $data['consent_url'] ?? '#';
    $withRgpd = !empty($data['with_rgpd']);
    $product = !empty($data['insurance_type']) ? $data['insurance_type'] : 'seguro';
    // LF-101106 — «Reenviar pedido» after the policy was issued.
    $policyIssued = !empty($data['policy_issued']);
@endphp
@section('title', $policyIssued ? 'Apólice de seguro emitida' : 'Proposta de seguro recebida')
@section('preheader', $policyIssued ? 'A tua apólice de seguro já está emitida. Falta um passo.' : 'A tua proposta de seguro foi recebida. Falta um passo.')

@section('content')
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Seguros</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 22px; font-weight: 900;">{{ $policyIssued ? 'Apólice emitida' : 'Proposta recebida' }}</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Falta um passo</span>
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
                        <p style="margin: 0 0 12px; color: #000000; font-size: 17px; font-weight: bold;">Olá{{ !empty($data['first_name']) ? ', ' . $data['first_name'] : '' }}.</p>
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                            @if($policyIssued)
                                A tua apólice de <strong>{{ $product }}</strong>@if(!empty($data['policy_number'])) (Nº {{ $data['policy_number'] }})@endif já está emitida.
                                Para a gerirmos junto da seguradora, confirma os teus dados e diz-nos como preferes ser contactado.
                            @else
                            O teu consultor{{ !empty($data['consultant_name']) ? ' ' . $data['consultant_name'] : '' }} submeteu a tua proposta de <strong>{{ $product }}</strong>@if(!empty($data['proposal_number'])) ({{ $data['proposal_number'] }})@endif.
                            @if($withRgpd)
                                Para avançarmos, precisamos de duas coisas, no mesmo link: confirmares os teus dados e autorizares o seu tratamento, e dizeres-nos como preferes ser contactado (email, WhatsApp ou os dois).
                            @else
                                Para avançarmos, precisamos que nos digas como preferes ser contactado (email, WhatsApp ou os dois).
                            @endif
                            @endif
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    <tr>
        <td align="center" style="padding: 26px 32px 0;">
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px;">
                        <a href="{{ $url }}" style="display: inline-block; padding: 14px 30px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">{{ $withRgpd ? 'Confirmar e autorizar' : 'Escolher como prefiro ser contactado' }}</a>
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
                        <a href="{{ $url }}" style="color: #555555; font-size: 12px; text-decoration: none; word-break: break-all;">{{ $url }}</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    <tr>
        <td style="padding: 22px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 16px;">
                <tr>
                    <td align="center" style="padding: 24px 28px;">
                        @unless($policyIssued)
                            <p style="margin: 0 0 14px; color: #000000; font-size: 14px; line-height: 1.6;">Quando a apólice estiver ativa, avisamos-te.</p>
                        @endunless
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">Até breve,<br>Equipa L&amp;F</p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    @include('emails.partials.help-contacts', ['helpIntro' => 'Se tiveres dúvidas, a nossa equipa poderá ajudar.'])

    <tr>
        <td align="center" style="padding: 22px 32px 0;">
            <p style="margin: 0; color: #E2A90C; font-size: 11px; line-height: 1.5;">| Este email foi gerado <strong>automaticamente</strong>. Caso o tenhas recebido por engano, ignora e <strong>elimina esta mensagem</strong>. |</p>
        </td>
    </tr>
@endsection
