@extends('emails.layouts.gold-email')

@section('title', 'Lead do Simulador Atribuída')
@section('preheader', 'Uma lead do simulador de crédito passou a ser sua.')

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Simulador de Crédito</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Ficou consigo esta</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Lead</span>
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
                            @if(!empty($data['assigned_by_name']))
                                {{ $data['assigned_by_name'] }} atribuiu-lhe uma lead do simulador de crédito.
                            @else
                                Foi-lhe atribuída uma lead do simulador de crédito.
                            @endif
                            O follow-up com esta pessoa passa a ser seu.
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
                        @if(!empty($data['lead_name']))<strong>Nome:</strong> {{ $data['lead_name'] }}<br>@endif
                        @if(!empty($data['lead_email']))<strong>Email:</strong> {{ $data['lead_email'] }}<br>@endif
                        @if(!empty($data['lead_phone']))<strong>Telefone:</strong> {{ $data['lead_phone'] }}<br>@endif
                        @if(isset($data['loan_amount']))<strong>Montante do Crédito:</strong> {{ number_format((float) $data['loan_amount'], 2, ',', '.') }} €<br>@endif
                        @if(!empty($data['term_years']))<strong>Prazo:</strong> {{ $data['term_years'] }} anos<br>@endif
                        @if(!empty($data['previous_assignee_name']))<strong>Estava com:</strong> {{ $data['previous_assignee_name'] }}@endif
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ BOTÃO ============ --}}
    @if(!empty($data['detail_url']))
    <tr>
        <td align="center" style="padding: 22px 32px 0;">
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px;">
                        <a href="{{ $data['detail_url'] }}" style="display: inline-block; padding: 13px 34px; color: #000000; font-size: 14px; font-weight: 900; text-decoration: none;">Ver Lead</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
    @endif

    {{-- ============ NOTA ============ --}}
    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 13px; line-height: 1.6;">
                Na plataforma só vê as leads que lhe estiverem atribuídas.
                Se esta pessoa pedir o apagamento dos dados, fale com a Super Gestora de Crédito.
            </p>
        </td>
    </tr>
@endsection
