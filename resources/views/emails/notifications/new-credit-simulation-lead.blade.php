@extends('emails.layouts.gold-email')

@section('title', !empty($data['contacts_unconfirmed']) ? 'Submissão por confirmar no Simulador de Crédito' : 'Nova Lead do Simulador de Crédito')
@section('preheader', !empty($data['contacts_unconfirmed']) ? 'Contactos não confirmados: a lead não foi alterada.' : (!empty($data['known_person']) ? 'Uma pessoa já conhecida voltou a simular e deixou contacto — lead nova.' : 'Alguém simulou um crédito no site e deixou contacto.'))

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Simulador de Crédito</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">{{ !empty($data['contacts_unconfirmed']) ? 'Por confirmar' : 'Nova' }}</p>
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
                                Foi feita no site uma simulação de crédito com um contacto de uma lead já aberta,
                                sem prova de que seja a mesma pessoa: <strong>contactos não confirmados</strong>.
                                A lead e a sua simulação não foram alteradas; a submissão ficou na cronologia.
                                @if(!empty($data['submitted_contacts']))
                                <br><strong>Contactos indicados (não confirmados):</strong> {{ implode(' · ', $data['submitted_contacts']) }}
                                @endif
                            @elseif(!empty($data['known_person']))
                                <strong>Pessoa já conhecida</strong>: tinha
                                {{ (int) ($data['previous_leads_count'] ?? 1) === 1 ? '1 lead anterior' : (int) $data['previous_leads_count'] . ' leads anteriores' }}
                                do Simulador de Crédito no Centro de Leads — a última{{ !empty($data['previous_lead_reference']) ? ', ' . $data['previous_lead_reference'] . ',' : '' }}
                                está em «{{ $data['previous_status_label'] ?? 'Fechada' }}»{{ !empty($data['previous_assignee_name']) ? ', responsável ' . $data['previous_assignee_name'] : '' }}.
                                Voltou a fazer uma simulação de crédito no site e pediu para ser contactada e/ou para receber a simulação por email.
                                <strong>Esta é uma lead nova</strong>, ligada à mesma pessoa, no centro para a direção distribuir; as leads anteriores
                                ficam como estão (e estão a um clique no detalhe, em «Outras leads desta pessoa»).
                            @elseif(!empty($data['returning']))
                                Uma pessoa que já tinha uma lead no Centro de Leads voltou a fazer uma simulação
                                de crédito no site e pediu para ser contactada e/ou para receber a simulação por email.
                                A lead existente foi atualizada com a nova simulação.
                            @else
                                Uma pessoa fez uma simulação de crédito no site e pediu para ser contactada
                                e/ou para receber a simulação por email.
                            @endif
                            Os dados completos estão no Centro de Leads (origem «Simulador de Crédito»).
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
                        @if(!empty($data['acquisition_value']))<strong>Valor de Aquisição:</strong> {{ number_format((float) $data['acquisition_value'], 2, ',', '.') }} €<br>@endif
                        @if(!empty($data['term_years']))<strong>Prazo:</strong> {{ $data['term_years'] }} anos<br>@endif
                        <strong>Comunicações comerciais:</strong> {{ !empty($data['marketing_consent']) ? 'Autorizadas' : 'Não autorizadas' }}
                        @if(!empty($data['request_call']) || !empty($data['request_email']))
                            <br><strong>Pediu:</strong>
                            {{ implode(' e ', array_filter([
                                !empty($data['request_call']) ? 'contacto de um gestor de crédito' : null,
                                !empty($data['request_email']) ? 'receber a simulação por email' : null,
                            ])) }}
                        @endif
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
                A pessoa aceitou o tratamento dos dados e a política de privacidade ao submeter a simulação.
                Se pedir o apagamento, a lead pode ser apagada no detalhe da lead, no Centro de Leads.
            </p>
        </td>
    </tr>
@endsection
