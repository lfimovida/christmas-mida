@extends('emails.layouts.gold-email')

@section('title', 'Consentimento registado')
@section('preheader', 'O teu consentimento RGPD foi registado com sucesso.')

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Tratamento de Dados</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Consentimento</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Registado</span>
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
                            O teu consentimento RGPD foi registado com sucesso e fica como prova
                            de que autorizaste o tratamento dos teus dados pessoais e dos documentos
                            que venhas a fornecer para este processo.
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ ÂMBITO CONSENTIDO (dados + documentos + resposta ao marketing) ============ --}}
    {{-- O mesmo bloco do pedido e do lembrete, agora já preenchido: o cliente fica
         com o registo exato do que autorizou, incluindo a resposta que deu à caixa
         de marketing, que até aqui só o gestor via. --}}
    @include('emails.partials.consent-scope')

    {{-- ============ DETALHES DO PROCESSO ============ --}}
    @php
        $hasProcessData = !empty($data['proposal_number']) || !empty($data['proposal_id']) || !empty($data['financing_type']) || !empty($data['signed_at_formatted']);
    @endphp
    @if($hasProcessData)
        <tr>
            <td style="padding: 14px 32px 0;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E6E6E6; border-radius: 12px;">
                    <tr>
                        <td style="padding: 16px 20px; color: #000000; font-size: 13px; line-height: 1.7;">
                            @if(!empty($data['proposal_number']))
                                <strong>Processo:</strong> {{ $data['proposal_number'] }}<br>
                            @elseif(!empty($data['proposal_id']))
                                <strong>Processo:</strong> #{{ $data['proposal_id'] }}<br>
                            @endif
                            @if(!empty($data['financing_type']))
                                <strong>Tipo de financiamento:</strong> {{ $data['financing_type'] }}<br>
                            @endif
                            @if(!empty($data['signed_at_formatted']))
                                <strong>Registado em:</strong> {{ $data['signed_at_formatted'] }}
                            @endif
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    @endif

    {{-- ============ COMUNICAÇÕES DE MARKETING: A SAÍDA ============ --}}
    {{-- Só para quem marcou a caixa opcional. A subscrição já está ativa — a caixa
         de correio foi provada pelo token que o trouxe à página de assinatura, e a
         assinatura é prova mais forte do que um clique de confirmação seria. O que
         este bloco dá é a saída a um clique, que é também a rede de segurança para
         o caso de alguém ter escrito aqui o endereço de outra pessoa. --}}
    @if(!empty($data['marketing_unsubscribe_url']))
        <tr>
            <td style="padding: 20px 32px 0;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 16px;">
                    <tr>
                        <td align="center" style="padding: 20px 28px;">
                            <p style="margin: 0 0 6px; color: #000000; font-size: 14px; font-weight: bold;">Comunicações de marketing</p>
                            <p style="margin: 0; color: #000000; font-size: 13px; line-height: 1.6;">
                                Autorizaste receber as nossas novidades, oportunidades e campanhas. Se não
                                foste tu, ou se mudares de ideias,
                                <a href="{{ $data['marketing_unsubscribe_url'] }}" style="color: #E2A90C; font-weight: bold; text-decoration: underline;">cancela aqui</a>
                                — o teu processo de crédito segue exatamente na mesma.
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    @endif

    {{-- ============ PRÓXIMO PASSO ============ --}}
    <tr>
        <td align="center" style="padding: 20px 32px 0;">
            <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                @if(!empty($data['remaining_signatures']) && $data['remaining_signatures'] > 0)
                    Ainda falta o consentimento dos restantes {{ !empty($data['company']['name']) ? 'sócios-gerentes' : 'titulares' }} para avançarmos com a análise. Vamos avisar-te quando o processo passar à fase seguinte.
                @elseif(!empty($data['documents_paused']))
                    A gestora de crédito vai entrar em contacto contigo com os próximos passos da análise do financiamento.
                @else
                    Em breve receberás um novo email com o pedido de documentos necessários para a análise do teu financiamento.
                @endif
            </p>
        </td>
    </tr>

    @include('emails.partials.rgpd-withdraw-footer')
@endsection
