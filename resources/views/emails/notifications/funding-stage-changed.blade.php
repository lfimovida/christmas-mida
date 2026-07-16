@extends('emails.layouts.gold-email')

@section('title', 'Estado do Financiamento Alterado')
@section('preheader', 'O estado de um processo de financiamento foi alterado.')

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Financiamento</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Estado</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Alterado</span>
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
                            O estado de um processo de financiamento foi alterado. Revê os detalhes abaixo.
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
                        @if(isset($data['proposal_id']))<strong>ID do Processo:</strong> #{{ $data['proposal_id'] }}<br>@endif
                        @if(isset($data['proposal_number']))<strong>Número do Processo:</strong> {{ $data['proposal_number'] }}<br>@endif
                        @if(!empty($data['client_name']))<strong>Cliente:</strong> {{ $data['client_name'] }}<br>@endif
                        @include('emails.partials.consultant-info')
                        @if(isset($data['old_stage']))<strong>Estado Anterior:</strong> {{ $data['old_stage'] }}<br>@endif
                        <strong>Novo Estado:</strong> <span style="color: #E2A90C; font-weight: bold;">{{ $data['new_stage'] ?? 'N/A' }}</span>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ NOTA ============ --}}
    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 13px; line-height: 1.6;">
                Esta mensagem foi gerada automaticamente pelo sistema de processos.
            </p>
        </td>
    </tr>
@endsection
