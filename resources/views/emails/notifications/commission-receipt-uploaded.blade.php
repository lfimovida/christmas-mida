@extends('emails.layouts.gold-email')

@section('title', 'Recibo de comissão inserido')
@section('preheader', 'Um consultor inseriu o recibo da sua comissão.')

@section('content')
    @php
        $consultantName = $data['consultant_name'] ?? 'N/A';
        $agentCode      = $data['agent_code'] ?? null;
        $period         = $data['period'] ?? null;
        $fileName       = $data['file_name'] ?? null;
    @endphp

    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Comissões</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Recibo</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Inserido</span>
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
                            O consultor <strong>{{ $consultantName }}</strong>
                            @if($agentCode)
                                (código <strong>{{ $agentCode }}</strong>)
                            @endif
                            inseriu o recibo da sua comissão{{ $period ? ' de ' : '' }}@if($period)<strong>{{ $period }}</strong>@endif.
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
                        <strong>Consultor:</strong> {{ $data['consultant_name'] ?? 'N/A' }}<br>
                        @if(!empty($data['agent_code']))<strong>Código de agente:</strong> {{ $data['agent_code'] }}<br>@endif
                        @if(!empty($data['period']))<strong>Período:</strong> {{ $data['period'] }}<br>@endif
                        @if(!empty($data['file_name']))<strong>Ficheiro:</strong> {{ $data['file_name'] }}@endif
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ BOTÃO ============ --}}
    <tr>
        <td align="center" style="padding: 24px 32px 0;">
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px;">
                        <a href="{{ route('commissions.financial') }}" style="display: inline-block; padding: 14px 32px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Ver Comissões</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
@endsection
