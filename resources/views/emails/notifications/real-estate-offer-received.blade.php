@extends('emails.layouts.gold-email')

@section('title', 'Proposta de compra recebida')
@section('preheader', 'Entrou uma proposta de compra pelo link público — falta registá-la.')

@section('content')
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Imobiliário</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Entrou uma</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Proposta de Compra</span>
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
                        Um comprador enviou uma proposta pelo link público.
                        <br><br>
                        @if(!empty($data['buyer_name']))<strong>Comprador:</strong> {{ $data['buyer_name'] }}<br>@endif
                        @if(!empty($data['amount_formatted']))<strong>Valor:</strong> {{ $data['amount_formatted'] }}<br>@endif
                        <strong>Crédito connosco:</strong> {{ isset($data['wants_our_credit']) ? (!empty($data['wants_our_credit']) ? 'Sim' : 'Não') : 'Não indicado' }}<br>
                        @if(!empty($data['process_number']))<strong>Processo:</strong> {{ $data['process_number'] }}<br>@endif
                        @if(!empty($data['property_label']))<strong>Imóvel:</strong> {{ $data['property_label'] }}<br>@endif
                        @if(!empty($data['received_at_formatted']))<strong>Recebida em:</strong> {{ $data['received_at_formatted'] }}@endif
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- A frase que importa: recebida NÃO é registada. --}}
    <tr>
        <td style="padding: 18px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #FFF8E1; border-radius: 16px;">
                <tr>
                    <td style="padding: 20px 28px; color: #000000; font-size: 14px; line-height: 1.7;">
                        Esta proposta está <strong>recebida, por registar</strong>. Enquanto não a registares no processo, não vai ao proprietário, não pode ser aceite e não faz o processo avançar.
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    @if(!empty($data['detail_url']))
        <tr>
            <td align="center" style="padding: 22px 32px 0;">
                <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                    <tr>
                        <td style="background-color: #E2A90C; border-radius: 30px;">
                            <a href="{{ $data['detail_url'] }}" style="display: inline-block; padding: 14px 30px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Abrir o processo</a>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    @endif
@endsection
