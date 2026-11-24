@extends('emails.layouts.gold-email')

@section('title', 'Proposta Aprovada')
@section('preheader', 'Boas notícias — a proposta foi aprovada.')

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Propostas</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Proposta Aprovada 🎉</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Aprovada</span>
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
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">Boas notícias — a proposta @if(!empty($data['proposal_number'])) <strong>{{ $data['proposal_number'] }}</strong> @endif foi <strong style="color: #2E9E5B;">aprovada</strong>.</p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ DETALHES ============ --}}
    <tr>
        <td style="padding: 18px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E6E6E6; border-radius: 12px;">
                <tr>
                    <td style="padding: 16px 20px; color: #000000; font-size: 13px; line-height: 1.7;">
                        <p style="margin: 0 0 8px; font-size: 12px; font-weight: 900; color: #E2A90C; text-transform: uppercase;">Detalhes</p>
                        @if(!empty($data['proposal_number']) || isset($data['proposal_id']))
                        <strong>Número da Proposta:</strong> {{ !empty($data['proposal_number']) ? $data['proposal_number'] : '#'.$data['proposal_id'] }}<br>
                        @endif
                        @if(!empty($data['agent_name']))
                        <strong>Agente:</strong> {{ $data['agent_name'] }}<br>
                        @endif
                        @if(!empty($data['status']))
                        <strong>Estado:</strong> <span style="color: #2E9E5B; font-weight: bold;">{{ $data['status'] }}</span><br>
                        @endif
                        @if(!empty($data['notes']))
                        <strong>Notas:</strong>
                        <p style="margin: 8px 0 0; padding: 10px; background-color: #FFFFFF; border-left: 3px solid #2E9E5B; white-space: pre-wrap;">{{ $data['notes'] }}</p>
                        @endif
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    <tr>
        <td align="center" style="padding: 20px 32px 0;">
            @if(!empty($data['policy_number']))
            {{-- LF-101130: insurance — the policy was issued in the same approval. --}}
            <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">A apólice <strong>{{ $data['policy_number'] }}</strong> já foi emitida.</p>
            @else
            <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">Os próximos passos (emissão da apólice e agendamento) seguem na plataforma.</p>
            @endif
        </td>
    </tr>

    @if(isset($data['proposal_id']))
    {{-- ============ BOTÃO ============ --}}
    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px;">
                        <a href="{{ route('proposal.review-insurance-specific', ['id' => $data['proposal_id']]) }}" style="display: inline-block; padding: 14px 32px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Ver Proposta</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
    @endif

    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 12px; line-height: 1.5;">Esta mensagem foi gerada automaticamente pelo sistema de propostas.</p>
        </td>
    </tr>
@endsection
