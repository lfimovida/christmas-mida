@extends('emails.layouts.gold-email')

@section('title', 'Financiamento Escriturado')
@section('preheader', 'Foi criado um novo registo de financiamento após escrituração.')

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Financiamento</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Financiamento</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Escriturado</span>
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
                            Foi criado um novo registo de financiamento após escrituração. Revê os detalhes abaixo.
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
                        @if(isset($data['funding_number']))<strong>Número do Financiamento:</strong> {{ $data['funding_number'] }}<br>@endif
                        @if(isset($data['deed_date']))<strong>Data da Escritura:</strong> {{ \Carbon\Carbon::parse($data['deed_date'])->format('d/m/Y') }}<br>@endif
                        @if(isset($data['deed_amount']))<strong>Valor da Escritura:</strong> {{ number_format($data['deed_amount'], 2, ',', '.') }} €<br>@endif
                        @if(isset($data['proposal_id']))<strong>ID da Proposta:</strong> #{{ $data['proposal_id'] }}@endif
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ NOTA ============ --}}
    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 13px; line-height: 1.6;">
                Esta mensagem foi gerada automaticamente pelo sistema de financiamentos.
            </p>
        </td>
    </tr>
@endsection
