@extends('emails.layouts.gold-email')

@section('title', 'O cliente respondeu por WhatsApp')
@section('preheader', 'Tens 24 horas para responder por WhatsApp — depois disso só saem as mensagens automáticas.')

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Crédito</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">O cliente respondeu por WhatsApp</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">WhatsApp</span>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ O PRAZO ============
         A regra da casa para prazos é dizer a DATA, não só "faltam N horas":
         quem lê o email amanhã de manhã não consegue converter "24 horas" em
         nada útil. Ver emails/partials/docs-deadline-notice.blade.php. --}}
    <tr>
        <td style="padding: 28px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #FFF4D6; border-radius: 16px;">
                <tr>
                    <td align="center" style="padding: 26px 28px;">
                        <p style="margin: 0 0 8px; color: #000000; font-size: 14px; line-height: 1.6;">
                            {{ $data['client_name'] ?? 'O cliente' }} escreveu no processo
                            @if(!empty($data['proposal_number'])) <strong>{{ $data['proposal_number'] }}</strong>@endif.
                        </p>
                        @if(!empty($data['reply_until']))
                            <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                                Podes responder-lhe por WhatsApp até <strong>{{ $data['reply_until'] }}</strong>.
                            </p>
                        @endif
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ A MENSAGEM ============ --}}
    @if(!empty($data['message']))
        <tr>
            <td style="padding: 18px 32px 0;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E6E6E6; border-radius: 12px;">
                    <tr>
                        <td style="padding: 16px 20px; color: #000000; font-size: 13px; line-height: 1.7;">
                            {{ $data['message'] }}
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    @endif

    {{-- ============ COMO RESPONDER ============ --}}
    <tr>
        <td style="padding: 18px 32px 28px;">
            <p style="margin: 0; color: #4A4A4A; font-size: 13px; line-height: 1.7;">
                Responde no processo, em <strong>Notas sobre o processo</strong>: escreve a nota,
                atribui-a ao <strong>Cliente</strong> e escolhe a via <strong>WhatsApp</strong>.
                Passado esse prazo, a Meta só deixa sair as mensagens automáticas do processo —
                para falar com ele terás de usar o email ou o telefone.
            </p>
        </td>
    </tr>
@endsection
