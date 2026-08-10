@extends('emails.layouts.gold-email')

@php
    $isDescont = ($data['new_stage'] ?? '') === 'Descontinuado';
    $labelMasc = $isDescont ? 'Descontinuado' : 'Cancelado';
    $labelLower = $isDescont ? 'descontinuado' : 'cancelado';
@endphp

@section('title', 'Processo ' . $labelMasc)
@section('preheader', 'Um processo de financiamento foi ' . $labelLower . '.')

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Financiamento</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Processo</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">{{ $labelMasc }}</span>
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
                            O processo de financiamento
                            @if(!empty($data['proposal_number']) || !empty($data['proposal_id']))<strong>{{ !empty($data['proposal_number']) ? $data['proposal_number'] : '#'.$data['proposal_id'] }}</strong>@endif
                            @if(!empty($data['client_name'])) do cliente <strong>{{ $data['client_name'] }}</strong>@endif
                            foi <strong>{{ $labelLower }}</strong>.
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ DETALHES ============ --}}
    @if(!empty($data['proposal_id']) || !empty($data['proposal_number']) || !empty($data['old_stage']))
        <tr>
            <td style="padding: 14px 32px 0;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E6E6E6; border-radius: 12px;">
                    <tr>
                        <td style="padding: 16px 20px; color: #000000; font-size: 13px; line-height: 1.7;">
                            @if(!empty($data['proposal_number']) || !empty($data['proposal_id']))<strong>Nº da Proposta:</strong> {{ !empty($data['proposal_number']) ? $data['proposal_number'] : '#'.$data['proposal_id'] }}<br>@endif
                            @include('emails.partials.consultant-info')
                            @if(!empty($data['cancel_reason']))<strong>Motivo:</strong> {{ $data['cancel_reason'] }}<br>@endif
                            @if(!empty($data['old_stage']))<strong>Estado anterior:</strong> {{ $data['old_stage'] }}@endif
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    @endif
@endsection
