@extends('emails.layouts.gold-email')

@section('title', ($data['reason'] ?? null) === 'client_explicit' ? 'Cliente recusou o RGPD' : 'Consentimento RGPD expirado')
@section('preheader', 'O consentimento RGPD não foi obtido e a proposta foi recusada.')

@section('content')
    @php $isExplicit = ($data['reason'] ?? null) === 'client_explicit'; @endphp

    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Tratamento de Dados</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Consentimento</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">{{ $isExplicit ? 'Recusado' : 'Expirado' }}</span>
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
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                            O cliente
                            @if(!empty($data['client_name']))<strong>{{ $data['client_name'] }}</strong>@endif
                            @if(!empty($data['client_email']))({{ $data['client_email'] }})@endif
                            @if($isExplicit)
                                recusou explicitamente o consentimento RGPD através do link enviado.
                            @else
                                não confirmou o consentimento RGPD nos 7 dias após a emissão da proposta.
                            @endif
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ DETALHES ============ --}}
    @if(!empty($data['proposal_id']) || !empty($data['sent_at']) || !empty($data['rejected_at']))
        <tr>
            <td style="padding: 14px 32px 0;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E6E6E6; border-radius: 12px;">
                    <tr>
                        <td style="padding: 16px 20px; color: #000000; font-size: 13px; line-height: 1.7;">
                            @if(!empty($data['proposal_number']) || !empty($data['proposal_id']))<strong>Processo:</strong> {{ !empty($data['proposal_number']) ? $data['proposal_number'] : '#'.$data['proposal_id'] }}<br>@endif
                            @if(!empty($data['sent_at']))<strong>Pedido enviado em:</strong> {{ $data['sent_at'] }}<br>@endif
                            @if(!empty($data['rejected_at']))<strong>{{ $isExplicit ? 'Recusada em:' : 'Expirada em:' }}</strong> {{ $data['rejected_at'] }}@endif
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    @endif

    {{-- ============ NOTA ============ --}}
    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 13px; line-height: 1.6;">
                A proposta foi automaticamente marcada como <strong>Recusada (RGPD não aceite)</strong>. Podes alterar o estado no detalhe da proposta caso pretendas iniciar um novo processo com o cliente.
            </p>
        </td>
    </tr>
@endsection
