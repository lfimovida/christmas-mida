@extends('emails.layouts.gold-email')

@php
    $cancelled = !empty($data['cancelled']);
@endphp
@section('title', 'Contacto recusado')
@section('preheader', 'O cliente recusou todas as formas de contacto numa proposta de seguro.')

@section('content')
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Seguros</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Formas de contacto</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Todas recusadas</span>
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
                        <strong>{{ $data['client_name'] ?? 'O cliente' }}</strong> recusou o email e o WhatsApp na proposta de seguro
                        @if(!empty($data['proposal_number']))<strong>{{ $data['proposal_number'] }}</strong>@endif.
                        <br><br>
                        @if($cancelled)
                            A proposta foi cancelada automaticamente. Se já foi enviada à Real Vida, avisem a seguradora.
                        @else
                            A apólice {{ $data['policy_number'] ?? '' }} mantém-se: falem com o cliente.
                        @endif
                        @if(!empty($data['at_formatted']))<br><br><strong>Em:</strong> {{ $data['at_formatted'] }}@endif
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
                            <a href="{{ $data['detail_url'] }}" style="display: inline-block; padding: 14px 30px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Abrir a proposta</a>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    @endif
@endsection
