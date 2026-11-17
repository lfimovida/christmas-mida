@extends('emails.layouts.gold-email')

{{-- LF-252 — aviso a um banco que recebeu o dossier de um processo retirado
     (RGPD art. 17.º, n.º 2, e art. 19.º). Só sai com o tipo
     rgpd_withdrawal_bank_notice ligado nas Definições de Email (desligado por
     omissão). Identifica o titular pelo nome e NIF que o banco já recebeu, para
     o banco o conseguir encontrar; nada mais. --}}
@section('title', 'Retirada de consentimento RGPD')
@section('preheader', 'Um cliente cujo processo vos foi enviado retirou o consentimento RGPD.')

@section('content')
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Tratamento de Dados</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Consentimento</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Retirado</span>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    <tr>
        <td style="padding: 28px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 16px;">
                <tr>
                    <td style="padding: 26px 28px; color: #000000; font-size: 14px; line-height: 1.7;">
                        Exmos. Senhores,<br><br>
                        Informamos que o cliente
                        @if(!empty($data['client_name']))<strong>{{ $data['client_name'] }}</strong>@endif
                        @if(!empty($data['client_nif']))(NIF {{ $data['client_nif'] }})@endif,
                        cujo processo de crédito vos foi enviado pela L&amp;F, retirou o consentimento para o tratamento dos seus dados pessoais
                        @if(!empty($data['withdrawn_at']))em {{ $data['withdrawn_at'] }}@endif.
                        <br><br>
                        Nos termos dos artigos 17.º, n.º 2, e 19.º do RGPD, pedimos que deixem de tratar os dados deste cliente que vos enviámos e que os apaguem dos vossos sistemas, salvo quando outra base legal vos obrigue a conservá-los.
                        <br><br>
                        @if(!empty($data['proposal_number']))<strong>Processo:</strong> {{ $data['proposal_number'] }}<br>@endif
                        {{-- LF-1755: o número da L&F neste banco. --}}
                        @if(!empty($data['bank_internal_number']))<strong>Nº interno L&amp;F neste banco:</strong> {{ $data['bank_internal_number'] }}<br>@endif
                        @if(!empty($data['bank_name']))<strong>Banco:</strong> {{ $data['bank_name'] }}@endif
                    </td>
                </tr>
            </table>
        </td>
    </tr>
@endsection
