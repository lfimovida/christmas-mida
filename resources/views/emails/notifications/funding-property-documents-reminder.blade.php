@extends('emails.layouts.gold-email')

{{-- LF-1460 — lembrete dos documentos do imóvel em falta (aos 30 dias, ou o
     «Lembrar cliente» da gestora). Só o que falta, como o LF-1461 faz para os
     documentos da análise. Sem prazo nem cancelamento: este pedido não tem
     janela que feche o processo. --}}

@section('title', 'Documentos do imóvel em falta')
@section('preheader', 'Ainda faltam documentos do imóvel para o banco pedir a avaliação.')

@section('content')
    @php
        $uploadUrl = $data['upload_url'] ?? '#';
        $missing   = (!empty($data['missing_documents']) && is_array($data['missing_documents'])) ? $data['missing_documents'] : [];
    @endphp

    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Documentos do Imóvel</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Lembrete</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Documentos em falta</span>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    <tr>
        <td style="padding: 28px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 16px;">
                <tr>
                    <td align="center" style="padding: 26px 28px;">
                        <p style="margin: 0 0 12px; color: #000000; font-size: 17px; font-weight: bold;">Olá{{ !empty($data['client_name']) ? ', ' . $data['client_name'] : '' }}!</p>
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                            Para o banco pedir a avaliação do imóvel, ainda nos faltam os documentos abaixo.
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    @if(count($missing))
        <tr>
            <td style="padding: 22px 32px 0;">
                @foreach($missing as $label)
                    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin-bottom: 8px;">
                        <tr>
                            <td style="background-color: #E2A90C; border-radius: 12px; padding: 10px 18px; color: #000000; font-size: 14px; font-weight: bold;">{{ $label }}</td>
                        </tr>
                    </table>
                @endforeach
            </td>
        </tr>
    @endif

    {{-- LF-100646: uma cópia interna nunca leva o link pessoal do cliente. --}}
    @if(empty($data['client_link_removed']))
    <tr>
        <td align="center" style="padding: 22px 32px 0;">
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px;">
                        <a href="{{ $uploadUrl }}" style="display: inline-block; padding: 14px 32px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Enviar documentos do imóvel</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <p style="margin: 0 0 10px; color: #000000; font-size: 13px; font-weight: bold;">Se o botão não funcionar, utiliza o link abaixo:</p>
            <p style="margin: 0; font-size: 12px; word-break: break-all;"><a href="{{ $uploadUrl }}" style="color: #555555; text-decoration: none;">{{ $uploadUrl }}</a></p>
        </td>
    </tr>
    @else
        @include('emails.partials.internal-copy-no-link')
    @endif

    @include('emails.partials.rgpd-withdraw-footer')
@endsection
