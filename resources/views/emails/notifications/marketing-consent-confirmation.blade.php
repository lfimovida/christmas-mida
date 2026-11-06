@extends('emails.layouts.gold-email')

@section('title', 'Confirma a tua subscrição')
@section('preheader', 'Falta só um passo para começares a receber as nossas comunicações.')

@section('content')
    {{-- Passou do HTML azul solto do #209 para o layout dourado dos restantes
         emails, e do tratamento por «você» para «tu», que é o do resto do fluxo.
         Este email chega segundos depois de o cliente sair de um ecrã dourado em
         tu-form; a incoerência lia-se no mesmo minuto.

         Nota: este email deixou de sair para quem marca a caixa na assinatura do
         RGPD de um processo de crédito — aí a ligação viaja dentro do «Consentimento
         registado», para o cliente não receber dois emails ao mesmo segundo. Continua
         a ser o email dos formulários públicos. --}}

    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Comunicações de Marketing</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 22px; font-weight: 900;">Falta só um passo</p>
        </td>
    </tr>

    {{-- ============ CARD DE INTRO ============ --}}
    <tr>
        <td style="padding: 20px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 16px;">
                <tr>
                    <td align="center" style="padding: 26px 28px;">
                        <p style="margin: 0 0 12px; color: #000000; font-size: 17px; font-weight: bold;">Olá{{ !empty($data['name']) ? ', ' . $data['name'] : '' }}!</p>
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                            Recebemos um pedido para subscrever, com o endereço
                            <strong>{{ $data['email'] ?? '' }}</strong>, as nossas comunicações de
                            marketing e ofertas comerciais.
                        </p>
                        <p style="margin: 12px 0 0; color: #000000; font-size: 14px; line-height: 1.6;">
                            Para proteger o teu endereço, esta subscrição só fica ativa depois de a
                            confirmares.
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- LF-100646: uma cópia interna nunca leva o link pessoal do cliente. --}}
    @if(empty($data['client_link_removed']))
    {{-- ============ BOTÃO ============ --}}
    <tr>
        <td align="center" style="padding: 28px 32px 0;">
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px;">
                        <a href="{{ $data['confirm_url'] ?? '#' }}" style="display: inline-block; padding: 14px 30px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Confirmar subscrição</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
    @else
        @include('emails.partials.internal-copy-no-link')
    @endif

    {{-- ============ SE NÃO FOSTE TU ============ --}}
    <tr>
        <td align="center" style="padding: 20px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 12px; line-height: 1.6;">
                Se não foste tu a pedir esta subscrição, não precisas de fazer nada — sem esta
                confirmação, não enviamos comunicação de marketing nenhuma para este endereço.
            </p>
        </td>
    </tr>

    {{-- Sem ligação de anulação aqui, de propósito: esta subscrição ainda está
         pendente, não há nada de que sair, e um botão de anulação a um clique ao
         lado do de confirmação é exatamente o que um leitor automático de links
         dispara. A anulação pertence aos envios de marketing propriamente ditos. --}}
    <tr>
        <td align="center" style="padding: 14px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 12px; line-height: 1.6;">
                Podes retirar este consentimento quando quiseres, pela ligação presente em
                qualquer comunicação de marketing que te enviarmos.
            </p>
        </td>
    </tr>

    {{-- ============ AVISO AUTOMÁTICO ============ --}}
    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <p style="margin: 0; color: #E2A90C; font-size: 11px; line-height: 1.5;">| Este email foi gerado <strong>automaticamente</strong>. Não é preciso responderes. |</p>
        </td>
    </tr>
@endsection
