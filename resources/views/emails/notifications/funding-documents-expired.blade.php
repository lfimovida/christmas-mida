@extends('emails.layouts.gold-email')

@section('title', 'Processo cancelado')
@section('preheader', 'O teu processo de crédito foi cancelado por não termos recebido os documentos no prazo.')

@section('content')
    @php
        // Estado + motivo são variáveis para o template servir vários fins de processo
        // (documentos expirados = "Cancelado"; RGPD = "Recusado"; manual = "Descontinuado").
        $status      = $data['status_label'] ?? 'Cancelado';
        $windowDays  = $data['window_days'] ?? 30;
        $requestedAt = $data['requested_at'] ?? null;
        $reason      = $data['reason']
            ?? ('não termos recebido os documentos necessários à análise no prazo de ' . $windowDays . ' dias'
                . ($requestedAt ? ' (pedido enviado a ' . $requestedAt . ')' : ''));
    @endphp

    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Financiamento</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 22px; font-weight: 900;">O teu financiamento foi</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">{{ $status }}</span>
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
                        <p style="margin: 0 0 16px; color: #000000; font-size: 14px; line-height: 1.6;">
                            No seguimento do teu pedido de análise de crédito, informamos que o teu processo foi formalmente <strong>{{ mb_strtolower($status) }}</strong> e arquivado no nosso sistema. Esta ação deveu-se a <strong>{{ $reason }}</strong>.
                        </p>
                        <p style="margin: 0 0 6px; color: #000000; font-size: 14px; font-weight: bold;">O que acontece aos teus dados</p>
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                            Os teus dados pessoais deixam de ser utilizados para este processo. Podes exercer os teus direitos de proteção de dados a qualquer momento.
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
                Se ainda pretendes prosseguir com o pedido, contacta o teu consultor para iniciar um novo processo.
            </p>
        </td>
    </tr>

    {{-- ============ SITE ============ --}}
    <tr>
        <td align="center" style="padding: 22px 32px 0;">
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 12px; padding: 14px 24px;">
                        <a href="https://www.lfimovida.pt" target="_blank" rel="noopener noreferrer" style="color: #FFFFFF; font-size: 14px; font-weight: bold; text-decoration: none;">Ou visita o nosso site para mais informações: www.lfimovida.pt</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ AVISO AUTOMÁTICO ============ --}}
    <tr>
        <td align="center" style="padding: 22px 32px 0;">
            <p style="margin: 0; color: #E2A90C; font-size: 11px; line-height: 1.5;">| Este email foi gerado <strong>automaticamente</strong>. Caso tenhas recebido este email por engano, ignora e <strong>elimina esta mensagem</strong>. |</p>
        </td>
    </tr>

    @include('emails.partials.rgpd-withdraw-footer')
@endsection
