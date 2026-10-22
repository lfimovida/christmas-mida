@extends('emails.layouts.gold-email')

@section('title', match ($data['reason'] ?? null) {
    'client_explicit' => 'Cliente recusou o RGPD',
    'client_withdrew_post_acceptance' => 'Cliente retirou o RGPD',
    'late_addition_explicit' => ucfirst($data['holder_noun'] ?? 'titular') . ' acrescentado recusou o RGPD',
    default => 'Consentimento RGPD expirado',
})
@section('preheader', match ($data['reason'] ?? null) {
    'late_addition_explicit' => 'Um ' . ($data['holder_noun'] ?? 'titular') . ' acrescentado recusou o RGPD; o processo mantém-se.',
    'client_withdrew_post_acceptance' => 'O cliente retirou o consentimento RGPD; os dados foram removidos e a proposta recusada.',
    default => 'O consentimento RGPD não foi obtido e a proposta foi recusada.',
})

@section('content')
    @php
        $reason = $data['reason'] ?? null;
        $isWithdrawn = $reason === 'client_withdrew_post_acceptance';
        $isLate = $reason === 'late_addition_explicit';
        $isExplicit = $reason === 'client_explicit' || $isLate;
    @endphp

    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Tratamento de Dados</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Consentimento</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">{{ $isWithdrawn ? 'Retirado' : ($isExplicit ? 'Recusado' : 'Expirado') }}</span>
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
                            @if($isWithdrawn)
                                <strong>retirou</strong> o consentimento RGPD que já tinha dado.
                            @elseif($isLate)
                                ({{ $data['holder_noun'] ?? 'titular' }} acrescentado a meio do processo) recusou o consentimento RGPD através do link enviado.
                            @elseif($isExplicit)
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
                            @if(!empty($data['rejected_at']))<strong>{{ $isWithdrawn ? 'Retirado em:' : ($isLate ? 'Recusado em:' : ($isExplicit ? 'Recusada em:' : 'Expirada em:')) }}</strong> {{ $data['rejected_at'] }}@endif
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
                @if($isWithdrawn)
                    A proposta foi marcada como <strong>Recusada (RGPD não aceite)</strong> e os dados pessoais e documentos do cliente foram removidos. Não há nada a recuperar neste processo.
                    @if(!empty($data['had_bank_simulations']))
                        <strong>Atenção:</strong> já tinham sido contactados bancos sobre este cliente. Eles podem ter guardado uma cópia; se o cliente pedir o apagamento junto deles, tens de os contactar tu.
                    @endif
                @elseif($isLate)
                    O processo <strong>não foi encerrado</strong>: continua onde estava, à espera de decisão. Remove o {{ $data['holder_noun'] ?? 'titular' }} acrescentado para retomar, ou corrige os dados dele e envia novo pedido.
                @else
                    A proposta foi automaticamente marcada como <strong>Recusada (RGPD não aceite)</strong>. Podes alterar o estado no detalhe da proposta caso pretendas iniciar um novo processo com o cliente.
                @endif
            </p>
        </td>
    </tr>
@endsection
