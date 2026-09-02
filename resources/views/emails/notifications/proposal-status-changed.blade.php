@extends('emails.layouts.gold-email')

@section('title', 'Estado da Proposta Alterado')
@section('preheader', 'O estado de uma proposta foi alterado.')

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Propostas</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Estado da Proposta Alterado</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">{{ $data['new_status'] ?? 'Atualizado' }}</span>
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
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">O estado de uma proposta foi alterado.</p>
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
                        @if(isset($data['proposal_number']))
                        <strong>Número da Proposta:</strong> {{ $data['proposal_number'] }}<br>
                        @endif
                        @if(!empty($data['client_name']))
                        <strong>Cliente:</strong> {{ $data['client_name'] }}<br>
                        @endif
                        @if(!empty($data['agent_name']))
                        <strong>Agente:</strong> {{ $data['agent_name'] }}<br>
                        @endif
                        @if(isset($data['old_status']))
                        <strong>Estado Anterior:</strong> {{ $data['old_status'] }}<br>
                        @endif
                        <strong>Novo Estado:</strong> <span style="color: #E2A90C; font-weight: bold;">{{ $data['new_status'] ?? 'N/A' }}</span>
                        @if(isset($data['notes']) && $data['notes'])
                        <br><strong>Notas:</strong>
                        <p style="margin: 8px 0 0; padding: 10px; background-color: #FFFFFF; border-left: 3px solid #E2A90C; white-space: pre-wrap;">{{ $data['notes'] }}</p>
                        @endif
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 12px; line-height: 1.5;">Esta mensagem foi gerada automaticamente pelo sistema de propostas.</p>
        </td>
    </tr>
@endsection
