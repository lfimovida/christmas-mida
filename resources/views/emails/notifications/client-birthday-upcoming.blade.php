@extends('emails.layouts.gold-email')

@section('title', 'Aniversário de Cliente')
@section('preheader', 'Aproxima-se o aniversário de um cliente da sua carteira.')

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Lembretes</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Aniversário de Cliente</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Aniversário</span>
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
                        @if(($data['lead_days'] ?? 0) > 0)
                            <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">Faltam <strong>{{ $data['lead_days'] }} dia(s)</strong> para o aniversário de um cliente da sua carteira.</p>
                        @else
                            <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">Hoje é o aniversário de um cliente da sua carteira. Um bom momento para um contacto de proximidade.</p>
                        @endif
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
                        <strong>Cliente:</strong> {{ $data['client_name'] ?? 'N/A' }}<br>
                        @if(!empty($data['birthday']))
                        <strong>Aniversário:</strong> {{ $data['birthday'] }}<br>
                        @endif
                        @if(!empty($data['observed_date']) && ($data['observed_date'] !== ($data['birthday'] ?? null)))
                        <strong>Lembrete (dia útil):</strong> {{ $data['observed_date'] }}<br>
                        @endif
                        @if(!empty($data['turning_age']))
                        <strong>Faz:</strong> {{ $data['turning_age'] }} anos<br>
                        @endif
                        @if(!empty($data['policies_count']))
                        <strong>Apólices:</strong> {{ $data['policies_count'] }}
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
