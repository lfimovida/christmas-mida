@extends('emails.layouts.gold-email')

@section('title', 'Processo cancelado — documentos não recebidos')
@section('preheader', 'Um processo de crédito foi cancelado automaticamente por falta de documentação.')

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
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                            O cliente
                            @if(!empty($data['client_name']))<strong>{{ $data['client_name'] }}</strong>@endif
                            @if(!empty($data['client_email']))({{ $data['client_email'] }})@endif
                            não submeteu a documentação nos {{ $data['window_days'] ?? 30 }} dias após o pedido de documentos.
                            O processo foi <strong>cancelado automaticamente</strong>.
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ DETALHES ============ --}}
    <tr>
        <td style="padding: 14px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E6E6E6; border-radius: 12px;">
                <tr>
                    <td style="padding: 16px 20px; color: #000000; font-size: 13px; line-height: 1.7;">
                        @if(!empty($data['proposal_number']) || !empty($data['proposal_id']))<strong>Processo:</strong> {{ !empty($data['proposal_number']) ? $data['proposal_number'] : '#'.$data['proposal_id'] }}<br>@endif
                        @include('emails.partials.consultant-info')
                        @if(!empty($data['financing_type']))<strong>Tipo de financiamento:</strong> {{ \App\Support\FinancingType::label($data['financing_type']) }}<br>@endif
                        @if(!empty($data['requested_at']))<strong>Documentos pedidos em:</strong> {{ $data['requested_at'] }}@endif
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ BOTÃO ============ --}}
    @if(!empty($data['proposal_detail_url']))
        <tr>
            <td align="center" style="padding: 24px 32px 0;">
                <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                    <tr>
                        <td style="background-color: #E2A90C; border-radius: 30px;">
                            <a href="{{ $data['proposal_detail_url'] }}" style="display: inline-block; padding: 14px 30px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Ver Processo</a>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    @endif
@endsection
