@extends('emails.layouts.gold-email')

{{-- LF-1460 — aviso à equipa: o cliente carregou em «Enviar à gestora» na
     secção «Imóvel» da página de documentos. Não muda a etapa nem o ciclo dos
     documentos da análise. --}}

@section('title', 'Documentos do imóvel recebidos')
@section('preheader', 'O cliente enviou os documentos do imóvel para a avaliação.')

@section('content')
    @php
        $missing = (!empty($data['missing_documents']) && is_array($data['missing_documents'])) ? $data['missing_documents'] : [];
    @endphp

    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Documentos do Imóvel</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Documentos para a</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Avaliação</span>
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
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                            O cliente
                            @if(!empty($data['client_name']))<strong>{{ $data['client_name'] }}</strong>@endif
                            enviou os documentos do imóvel
                            @if(!empty($data['documents_total']))(<strong>{{ $data['documents_count'] ?? 0 }} de {{ $data['documents_total'] }}</strong> obrigatórios)@endif.
                            Estão nos documentos do processo, na categoria «Imóvel», prontos a anexar ao envio ao banco para pedir a avaliação.
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    <tr>
        <td style="padding: 14px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E6E6E6; border-radius: 12px;">
                <tr>
                    <td style="padding: 16px 20px; color: #000000; font-size: 13px; line-height: 1.7;">
                        @if(!empty($data['proposal_number']) || !empty($data['proposal_id']))<strong>Processo:</strong> {{ !empty($data['proposal_number']) ? $data['proposal_number'] : '#'.$data['proposal_id'] }}<br>@endif
                        @if(!empty($data['bank_name']))<strong>Banco escolhido:</strong> {{ $data['bank_name'] }}<br>@endif
                        @if(!empty($data['submitted_at_formatted']))<strong>Enviado em:</strong> {{ $data['submitted_at_formatted'] }}<br>@endif
                        @if(count($missing))<strong>Ainda em falta:</strong> {{ implode(', ', $missing) }}@endif
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    @if(!empty($data['proposal_detail_url']))
        <tr>
            <td align="center" style="padding: 22px 32px 0;">
                <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                    <tr>
                        <td style="background-color: #E2A90C; border-radius: 30px;">
                            <a href="{{ $data['proposal_detail_url'] }}" style="display: inline-block; padding: 14px 32px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Ver o processo</a>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    @endif
@endsection
