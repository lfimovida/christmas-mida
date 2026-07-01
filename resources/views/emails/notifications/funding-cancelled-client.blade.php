@extends('emails.layouts.gold-email')

@php
    $isDescont = ($data['new_stage'] ?? '') === 'Descontinuado';
    $labelFem = $isDescont ? 'descontinuada' : 'cancelada';
@endphp

@section('title', 'Proposta ' . ($isDescont ? 'descontinuada' : 'cancelada'))
@section('preheader', 'A tua proposta de financiamento foi ' . $labelFem . '.')

@section('content')
    {{-- ============ TÍTULO + TIPO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">A tua proposta de financiamento foi</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">{{ ucfirst($labelFem) }}</span>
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
                        <p style="margin: 0 0 12px; color: #000000; font-size: 17px; font-weight: bold;">Olá{{ !empty($data['client_name']) ? ', ' . $data['client_name'] : '' }}!</p>
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                            Informamos que a tua proposta de financiamento
                            @if(!empty($data['proposal_id']))(<strong>#{{ $data['proposal_id'] }}</strong>) @endif
                            foi <strong>{{ $labelFem }}</strong> e o processo não terá continuidade.
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ NOTA DE AJUDA ============ --}}
    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <p style="margin: 0; color: #555555; font-size: 14px; line-height: 1.6;">
                Se tiveres alguma dúvida, ou se quiseres retomar ou iniciar um novo pedido, a nossa equipa está disponível para te ajudar.
            </p>
        </td>
    </tr>

    {{-- ============ CONTACTOS ============ --}}
    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <p style="margin: 0; color: #000000; font-size: 13px; line-height: 1.8;">
                📞 +351 912 653 866<br>
                ✉️ financiamento@lfimovida.pt
            </p>
        </td>
    </tr>
@endsection
