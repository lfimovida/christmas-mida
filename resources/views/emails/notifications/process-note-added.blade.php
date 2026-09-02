@extends('emails.layouts.gold-email')

@section('title', 'Nova Nota em Processo de Financiamento')
@section('preheader', 'Foi adicionada uma nova nota num processo de financiamento.')

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Crédito</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Nova Nota em Processo de Financiamento</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Nota</span>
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
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">Foi adicionada uma nova nota num processo de financiamento.</p>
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
                        <strong>Número do Processo:</strong> {{ !empty($data['proposal_number']) ? $data['proposal_number'] : '#'.$data['proposal_id'] }}<br>
                        @endif
                        @if(!empty($data['client_name']))
                        <strong>Cliente:</strong> {{ $data['client_name'] }}<br>
                        @endif
                        @include('emails.partials.consultant-info', ['paragraph' => true])
                        @if(!empty($data['author_name']))
                        <strong>Adicionada por:</strong> {{ $data['author_name'] }}
                        @endif
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    @if(!empty($data['note']))
    {{-- ============ NOTA ============ --}}
    <tr>
        <td style="padding: 14px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #FFFFFF; border-left: 4px solid #E2A90C;">
                <tr>
                    <td style="padding: 15px 20px;">
                        <p style="margin: 0 0 8px; color: #888888; font-size: 12px; text-transform: uppercase; letter-spacing: 0.5px;"><strong>Nota</strong></p>
                        <p style="margin: 0; color: #000000; white-space: pre-wrap; line-height: 1.5;">{{ $data['note'] }}</p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
    @endif

    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 12px; line-height: 1.5;">Esta mensagem foi gerada automaticamente pelo sistema de processos.</p>
        </td>
    </tr>
@endsection
