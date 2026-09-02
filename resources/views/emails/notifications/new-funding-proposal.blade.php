@extends('emails.layouts.gold-email')

@section('title', 'Nova Proposta de Financiamento')
@section('preheader', 'Foi criada uma nova proposta de financiamento para análise.')

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Financiamento</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Nova</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Proposta</span>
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
                            Foi criada uma nova proposta de financiamento. Revê os detalhes abaixo no sistema.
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
                        @if(!empty($data['proposal_number']) || isset($data['proposal_id']))<strong>Número da Proposta:</strong> {{ !empty($data['proposal_number']) ? $data['proposal_number'] : '#'.$data['proposal_id'] }}<br>@endif
                        @if(isset($data['client_name']))<strong>Nome do Cliente:</strong> {{ $data['client_name'] }}<br>@endif
                        @include('emails.partials.consultant-info')
                        @if(isset($data['client_email']))<strong>Email:</strong> {{ $data['client_email'] }}<br>@endif
                        @if(isset($data['client_phone']))<strong>Telefone:</strong> {{ $data['client_phone'] }}<br>@endif
                        @if(isset($data['requested_capital']))<strong>Capital Solicitado:</strong> {{ number_format($data['requested_capital'], 2, ',', '.') }} €<br>@endif
                        @if(isset($data['priority']))<strong>Prioridade:</strong> {{ ucfirst($data['priority']) }}<br>@endif
                        @if(isset($data['submitted_by']))<strong>Submetido por:</strong> {{ $data['submitted_by'] }}@endif
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ NOTA ============ --}}
    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 13px; line-height: 1.6;">
                Esta mensagem foi gerada automaticamente pelo sistema de propostas.
            </p>
        </td>
    </tr>
@endsection
