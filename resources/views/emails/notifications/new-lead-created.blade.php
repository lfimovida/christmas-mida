@extends('emails.layouts.gold-email')

@section('title', !empty($data['contacts_unconfirmed']) ? 'Simulação por Confirmar' : 'Nova Lead Criada')
@section('preheader', !empty($data['contacts_unconfirmed']) ? 'Contactos não confirmados: a lead não foi alterada.' : 'Foi criada uma nova simulação com informações de contacto.')

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Leads</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">{{ !empty($data['contacts_unconfirmed']) ? 'Simulação por Confirmar' : 'Nova Lead Criada' }}</p>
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
                            Foi feita no site uma simulação com um contacto de uma lead já aberta, sem prova de que seja a mesma pessoa: <strong>contactos não confirmados</strong>. A lead não foi alterada e a simulação não ficou ligada a ela. Os dados abaixo são os indicados no formulário.
                            @else
                            Foi criada uma nova simulação com informações de contacto.
                            @endif
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ DETALHES DA SIMULAÇÃO ============ --}}
    <tr>
        <td style="padding: 18px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E6E6E6; border-radius: 12px;">
                <tr>
                    <td style="padding: 16px 20px; color: #000000; font-size: 13px; line-height: 1.7;">
                        <p style="margin: 0 0 8px; font-size: 12px; font-weight: 900; color: #E2A90C; text-transform: uppercase;">Detalhes da Simulação</p>
                        <strong>Tipo:</strong> {{ ucfirst($data['simulation_type'] ?? 'N/A') }}<br>
                        @if(isset($data['email']))<strong>Email:</strong> {{ $data['email'] }}<br>@endif
                        @if(isset($data['phone']))<strong>Telefone:</strong> {{ $data['phone'] }}<br>@endif
                        @if(isset($data['premium_total']))<strong>Prémio Total:</strong> {{ number_format($data['premium_total'], 2, ',', '.') }} €<br>@endif
                        @if(isset($data['capital']))<strong>Capital:</strong> {{ $data['capital'] }}@endif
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

    <tr>
        <td align="center" style="padding: 20px 32px 0;">
            <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">Por favor, entre em contacto com esta lead o mais breve possível.</p>
        </td>
    </tr>

    <tr>
        <td align="center" style="padding: 16px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 12px; line-height: 1.5;">Esta mensagem foi gerada automaticamente pelo sistema de simulações.</p>
        </td>
    </tr>
@endsection
