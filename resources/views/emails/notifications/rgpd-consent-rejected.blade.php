@extends('emails.layouts.gold-email')

@section('title', match ($data['reason'] ?? null) {
    'client_withdrew_post_acceptance' => 'Processo encerrado',
    'late_addition_explicit' => 'Consentimento recusado',
    default => 'Proposta recusada',
})
@section('preheader', match ($data['reason'] ?? null) {
    'client_withdrew_post_acceptance' => 'O teu processo de financiamento foi encerrado a pedido teu.',
    'late_addition_explicit' => 'Recusaste o consentimento RGPD; não serás incluído neste processo de financiamento.',
    default => 'A tua proposta de financiamento foi recusada.',
})

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Tratamento de Dados</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">{{ ($data['reason'] ?? null) === 'late_addition_explicit' ? 'Consentimento' : 'Proposta' }}</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">{{ match ($data['reason'] ?? null) { 'client_withdrew_post_acceptance' => 'Encerrada', 'late_addition_explicit' => 'Recusado', default => 'Recusada' } }}</span>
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
                            @if(($data['reason'] ?? null) === 'client_withdrew_post_acceptance')
                                {{-- Retirada DEPOIS de aceitar: o prazo de 7 dias não tem nada a ver. --}}
                                Confirmamos que <strong>retiraste o consentimento RGPD</strong> que tinhas dado. Os teus dados pessoais e documentos foram removidos da nossa plataforma e o processo de financiamento foi <strong>encerrado</strong>.
                                @if(!empty($data['banks_notified']))
                                    {{-- LF-252: aviso automático aos bancos ligado nas Definições de Email. --}}
                                    Já tínhamos enviado o teu processo a bancos: avisámo-los para deixarem de tratar os teus dados e os apagarem, salvo obrigação legal de os guardar.
                                @elseif(!empty($data['had_bank_simulations']))
                                    Já tínhamos contactado bancos sobre o teu processo: esses bancos podem ter guardado uma cópia da informação que lhes enviámos. Se quiseres que lhes peçamos o apagamento, fala com o teu consultor.
                                @endif
                            @elseif(($data['reason'] ?? null) === 'late_addition_explicit')
                                {{-- Titular acrescentado a um processo já a decorrer: a recusa
                                     dele não encerra o processo do 1.º titular, por isso o texto
                                     não pode dizer que a proposta foi recusada. --}}
                                Confirmamos que recusaste o pedido de consentimento RGPD, pelo que <strong>não vamos tratar os teus dados</strong> e não serás incluído neste processo de financiamento.
                            @elseif(($data['reason'] ?? null) === 'client_explicit')
                                Confirmamos que recusaste o pedido de consentimento RGPD. A tua proposta de financiamento foi, por isso, <strong>recusada</strong>.
                            @else
                                Não recebemos o teu consentimento RGPD nos 7 dias seguintes ao envio do pedido, pelo que a tua proposta de financiamento foi automaticamente <strong>recusada</strong>.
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
                @if(($data['reason'] ?? null) === 'late_addition_explicit')
                    Se foi engano e ainda queres entrar neste financiamento, fala com o consultor — ele volta a enviar-te o pedido.
                @else
                    Se mudaste de ideias e ainda pretendes prosseguir, contacta o teu consultor para iniciar um novo processo.
                @endif
            </p>
        </td>
    </tr>
@endsection
