@extends('emails.layouts.gold-email')

@php
    // LF-101106 — sent again after the policy was issued: the request is about managing it.
    $policyIssued = !empty($data['policy_issued']);
@endphp
@section('title', 'Pedido de consentimento RGPD')
@section('preheader', $policyIssued ? 'Precisamos da sua autorização para tratar os seus dados na apólice de seguro.' : 'Precisamos da sua autorização para tratar os seus dados na proposta de seguro.')

@section('content')
    @php
        $signingUrl = $data['signing_url'] ?? '#';
    @endphp

    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Seguros</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 22px; font-weight: 900;">Precisamos do seu</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Consentimento</span>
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
                        <p style="margin: 0 0 12px; color: #000000; font-size: 17px; font-weight: bold;">Exmo(a). Senhor(a){{ !empty($data['client_name']) ? ' ' . $data['client_name'] : '' }},</p>
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                            @if($policyIssued)
                                Para gerirmos a sua apólice de seguro
                                @if(!empty($data['insurance_type']))(<strong>{{ $data['insurance_type'] }}</strong>)@endif
                                junto da seguradora,
                            @else
                                Para analisarmos e emitirmos a sua proposta de seguro
                                @if(!empty($data['insurance_type']))(<strong>{{ $data['insurance_type'] }}</strong>)@endif,
                            @endif
                            precisamos da sua autorização para tratar os seus dados pessoais. Confira os dados e dê a sua resposta no botão abaixo.
                        </p>
                        @if(!empty($data['consultant_name']))
                            <p style="margin: 12px 0 0; color: #555555; font-size: 13px;">A sua consultora ou o seu consultor: <strong>{{ $data['consultant_name'] }}</strong></p>
                        @endif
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
                        <a href="{{ $signingUrl }}" style="display: inline-block; padding: 14px 30px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Confirmar os meus dados</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    <tr>
        <td align="center" style="padding: 16px 32px 0;">
            <p style="margin: 0 0 10px; color: #000000; font-size: 13px; font-weight: bold;">Se o botão não funcionar, utilize o link abaixo:</p>
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 12px;">
                <tr>
                    <td style="padding: 10px 14px; vertical-align: middle;">
                        <a href="{{ $signingUrl }}" style="color: #555555; font-size: 12px; text-decoration: none; word-break: break-all;">{{ $signingUrl }}</a>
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
                        <p style="margin: 0 0 14px; color: #000000; font-size: 14px; line-height: 1.6;">Pode retirar o consentimento a qualquer momento, no mesmo link.</p>
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">Com os melhores cumprimentos,<br>Equipa L&amp;F</p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    @include('emails.partials.help-contacts', ['helpIntro' => 'Se tiver dúvidas, a nossa equipa poderá ajudar.'])

    <tr>
        <td align="center" style="padding: 22px 32px 0;">
            <p style="margin: 0; color: #E2A90C; font-size: 11px; line-height: 1.5;">| Este email foi gerado <strong>automaticamente</strong>. Caso o tenha recebido por engano, ignore e <strong>elimine esta mensagem</strong>. |</p>
        </td>
    </tr>
@endsection
