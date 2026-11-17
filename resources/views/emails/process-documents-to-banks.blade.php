@extends('emails.layouts.gold-email')

@section('title', 'Processo de crédito ' . $processNumber . ' — Documentação')
@section('preheader', 'Documentação do processo de crédito ' . $processNumber . ' para análise')

@section('content')
    {{-- ============ TÍTULO (XD "Documentos do Processo para Banco") ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Financiamento</span></p>
            <p style="margin: 0; color: #000000; font-size: 20px; font-weight: 900;">Documentos do Processo</p>
        </td>
    </tr>

    {{-- ============ NÚMERO DO PROCESSO — pill dourado, como no XD ============ --}}
    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%">
                <tr>
                    <td align="center" style="background-color: #E2A90C; border-radius: 999px; padding: 14px 28px; color: #000000; font-size: 22px; font-weight: 900;">
                        {{ $processNumber }}
                    </td>
                </tr>
            </table>
            @if ($clientName)
                <p style="margin: 10px 0 0; color: #000000; font-size: 13px;">Cliente: <strong>{{ $clientName }}</strong></p>
            @endif
            {{-- LF-1755: o número da L&F neste banco, que cada operação tem de citar. --}}
            @if (!empty($bankInternalNumber))
                <p style="margin: 6px 0 0; color: #000000; font-size: 13px;">Nº interno L&amp;F neste banco: <strong>{{ $bankInternalNumber }}</strong></p>
            @endif
        </td>
    </tr>

    {{-- ============ CÓPIA INTERNA (LF-100188, André 23/10) ============
         A cópia para a equipa não leva anexos: diz onde estão os documentos. --}}
    @if (!empty($internalCopy))
    <tr>
        <td style="padding: 18px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #F7F7F7; border: 1px solid #E6E6E6; border-radius: 12px;">
                <tr>
                    <td style="padding: 14px 20px; color: #000000; font-size: 13px; line-height: 1.6;">
                        <span style="font-weight: 900;">Cópia interna</span> do email enviado ao banco {{ $bankName }}.
                        @if (!empty($documentsWentToBank))
                            Os documentos foram enviados ao banco e podem ser consultados no processo {{ $processNumber }}; esta cópia não os inclui em anexo.
                        @endif
                    </td>
                </tr>
            </table>
        </td>
    </tr>
    @endif

    {{-- ============ AVISO DO SISTEMA (LF-1095) ============
         Texto escrito pela própria L&F, usado como está. Fica no topo do corpo
         e não no assunto: o assunto tem de continuar curto o suficiente para
         sobreviver a reencaminhamentos, e isto é um parágrafo. A frase sobre a
         devolução automática só aparece quando a auto-resposta existir mesmo
         (config services.bank_email.auto_reply_enabled) — prometer uma
         devolução que ninguém faz seria mentir a quem responde. --}}
    @if (!empty($keepSubjectNotice))
    <tr>
        <td style="padding: 18px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #FCF3DA; border: 1px solid #E2A90C; border-radius: 12px;">
                <tr>
                    <td style="padding: 14px 20px; color: #5A4300; font-size: 13px; line-height: 1.6;">
                        <span style="font-weight: 900;">Aviso do Sistema:</span>
                        Para que a sua simulação seja recebida e associada corretamente a este cliente, por favor
                        responda diretamente a este email <strong>sem alterar o assunto</strong>.
                        @if (config('services.bank_email.auto_reply_enabled'))
                            Emails sem o Nome e o NIF dos titulares do processo no assunto serão devolvidos automaticamente.
                        @endif
                    </td>
                </tr>
            </table>
        </td>
    </tr>
    @endif

    {{-- ============ SAUDAÇÃO ============ --}}
    <tr>
        <td style="padding: 22px 32px 0; color: #000000; font-size: 14px; line-height: 1.6;">
            <p style="margin: 0 0 12px;">Exmos. Senhores <strong>({{ $bankName }})</strong>,</p>
        </td>
    </tr>

    {{-- ============ O PEDIDO (L&F 19/08) ============
         O primeiro email com a documentação tem de dizer ao gestor bancário o
         que se espera dele. Sem esta frase seguia a documentação e mais nada, e
         a simulação ficava à espera de um pedido que ninguém tinha feito. Não
         aparece nos lembretes nem nos envios seguintes — o pedido já foi
         feito, e repeti-lo em cada anexo novo lia-se como insistência. --}}
    @if (!empty($asksForSimulations))
    <tr>
        <td style="padding: 18px 32px 0; color: #000000; font-size: 14px; line-height: 1.6;">
            <p style="margin: 0 0 12px;">
                Enviamos em anexo a documentação deste processo de crédito
                <strong>para que possam analisá-la e enviar-nos a vossa simulação de financiamento</strong>.
            </p>
            <p style="margin: 0;">
                Agradecemos que, em resposta a este email, nos façam chegar a
                <strong>FINE / simulação</strong> com as condições que conseguem apresentar. Ficamos ao
                dispor para qualquer esclarecimento ou documento adicional que precisem.
            </p>
        </td>
    </tr>
    @endif

    {{-- ============ NOTA DA GESTORA ============ --}}
    <tr>
        <td style="padding: 4px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E6E6E6; border-radius: 12px; background-color: #F7F7F7;">
                <tr>
                    <td style="padding: 16px 20px; color: #000000; font-size: 14px; line-height: 1.7; white-space: pre-wrap;">{{ $noteText }}</td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ ANEXOS (só quando o email leva mesmo o ZIP — o lembrete
         diário não anexa nada) ============ --}}
    @if (!empty($hasAttachment))
    <tr>
        <td style="padding: 18px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #FCF3DA; border-radius: 12px;">
                <tr>
                    <td style="padding: 14px 20px; color: #7A5B00; font-size: 13px; line-height: 1.6;">
                        <span style="font-weight: 900;">📎 Em anexo:</span> os documentos do processo para análise.
                    </td>
                </tr>
            </table>
        </td>
    </tr>
    @endif

    {{-- ============ DESPEDIDA ============ --}}
    <tr>
        <td style="padding: 20px 32px 0; color: #000000; font-size: 14px; line-height: 1.6;">
            <p style="margin: 0;">Com os melhores cumprimentos,<br><strong>Gestão de Crédito — Grupo L&amp;F</strong></p>
        </td>
    </tr>
@endsection
