@extends('emails.layouts.gold-email')

@section('title', 'Novo Pedido de Financiamento')
@section('preheader', 'Alguém pediu financiamento no site. Entrou como lead no Centro de Leads.')

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Financiamento</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Nova</p>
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
                            @if(!empty($data['contacts_unconfirmed']))
                            {{-- LF-100637 --}}
                            Foi enviado no site um pedido de financiamento com um contacto de uma lead já
                            aberta, sem prova de que seja a mesma pessoa: <strong>contactos não confirmados</strong>.
                            A lead não foi alterada; o pedido ficou na cronologia. Os dados abaixo são os
                            indicados no formulário e podem não ser da pessoa da lead.
                            @elseif(!empty($data['assigned_name']))
                            Uma pessoa voltou a enviar um pedido de financiamento no site. A lead dela
                            já está atribuída a {{ $data['assigned_name'] }}; o tipo e o capital da lead
                            foram atualizados com os valores abaixo.
                            @else
                            Uma pessoa enviou um pedido de financiamento no site.
                            Entrou como lead no Centro de Leads, por atribuir. O processo de crédito
                            só é criado quando a lead for convertida.
                            @endif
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
                        @if(!empty($data['financing_type']))<strong>Tipo de Financiamento:</strong> {{ $data['financing_type'] }}<br>@endif
                        @if(isset($data['requested_capital']))<strong>Capital Requisitado:</strong> {{ number_format((float) $data['requested_capital'], 2, ',', '.') }} €<br>@endif
                        <strong>Comunicações comerciais:</strong> {{ !empty($data['marketing_consent']) ? 'Autorizadas' : 'Não autorizadas' }}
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
                O pedido de RGPD ao cliente só é enviado quando a lead for convertida em processo de crédito.
            </p>
        </td>
    </tr>
@endsection
