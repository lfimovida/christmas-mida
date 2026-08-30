@extends('emails.layouts.gold-email')

@section('title', 'Apólice em Risco')
@section('preheader', 'Uma apólice da sua carteira tem pagamentos pendentes e está em risco de cancelamento.')

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Apólices</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Apólice em Risco de Cancelamento</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Em Risco</span>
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
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">Uma apólice da sua carteira tem pagamentos pendentes e está em risco de cancelamento.</p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ DETALHES ============ --}}
    <tr>
        <td style="padding: 18px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #D0342C; border-radius: 12px;">
                <tr>
                    <td style="padding: 16px 20px; color: #000000; font-size: 13px; line-height: 1.7;">
                        <strong>Apólice:</strong> {{ $data['policy_number'] ?? 'N/A' }}<br>
                        @if(!empty($data['holder_name']))
                        <strong>Cliente:</strong> {{ $data['holder_name'] }}<br>
                        @endif
                        @if(!empty($data['status_label']))
                        <strong>Situação:</strong> {{ $data['status_label'] }}<br>
                        @endif
                        @if(($data['days_overdue'] ?? 0) > 0)
                        <strong>Dias em atraso:</strong> {{ $data['days_overdue'] }}<br>
                        @endif
                        @if(!empty($data['due_date']))
                        <strong>Vencimento:</strong> {{ $data['due_date'] }}
                        @endif
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 12px; line-height: 1.5;">Esta mensagem foi gerada automaticamente pelo sistema de lembretes.</p>
        </td>
    </tr>
@endsection
