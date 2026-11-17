@extends('emails.layouts.gold-email')

@section('title', 'Documentação validada')
@section('preheader', 'A tua documentação foi validada e o processo avançou.')

@section('content')
    @php
        $financingType = \App\Support\FinancingType::labelOrGeneric($data['financing_type'] ?? null, 'Financiamento');
    @endphp

    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">{{ $financingType }}</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Documentação</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Validada</span>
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
                        <p style="margin: 0 0 12px; color: #000000; font-size: 17px; font-weight: bold;">Obrigado{{ !empty($data['client_name']) ? ', ' . $data['client_name'] : '' }}!</p>
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                            @if (!empty($data['advanced_by_team']))
                            A tua documentação foi validada com sucesso pela nossa equipa. O teu processo avançou para a próxima fase de análise.
                            @else
                            A documentação que submeteste foi validada com sucesso pela nossa equipa. O teu processo avançou para a próxima fase de análise.
                            @endif
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ PRÓXIMO PASSO ============ --}}
    <tr>
        <td align="center" style="padding: 20px 32px 0;">
            <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                Vamos manter-te informado nos próximos passos. Se tens dúvidas, contacta o consultor responsável pelo teu processo.
            </p>
        </td>
    </tr>

    {{-- ============ DATA ============ --}}
    @if(!empty($data['approved_at_formatted']))
        <tr>
            <td align="center" style="padding: 16px 32px 0;">
                <p style="margin: 0; color: #888888; font-size: 13px;">Validada em {{ $data['approved_at_formatted'] }}</p>
            </td>
        </tr>
    @endif

    @include('emails.partials.rgpd-withdraw-footer')
@endsection
