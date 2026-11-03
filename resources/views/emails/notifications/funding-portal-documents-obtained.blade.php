@extends('emails.layouts.gold-email')

{{-- LF-1560 — aviso à equipa: o robô dos portais (AT / Segurança Social)
     arquivou documentos nos documentos de um titular. Pelo artisan (fatia 1)
     ficam por submeter, como os que o cliente carrega; pedidos pelo cliente na
     página (fatia 2) entram já submetidos. Um documento por linha. --}}

@php
    $obtained = (!empty($data['obtained_documents']) && is_array($data['obtained_documents'])) ? $data['obtained_documents'] : [];
    $failed = (!empty($data['failed_documents']) && is_array($data['failed_documents'])) ? $data['failed_documents'] : [];
    $missing = (!empty($data['missing_documents']) && is_array($data['missing_documents'])) ? $data['missing_documents'] : [];
    // Nothing obtained: the notice is about what failed, never «0 documentos obtidos».
    $noneObtained = count($obtained) === 0;
@endphp

@section('title', $noneObtained ? 'Documentos não obtidos do portal' : 'Documentos obtidos automaticamente')
@section('preheader', $noneObtained ? 'O robô dos portais não conseguiu obter documentos para um processo.' : 'O robô dos portais obteve documentos para um processo.')

@section('content')
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Documentos do Processo</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">{{ $noneObtained ? 'Não foi possível obter' : 'Obtidos automaticamente' }}</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        @if($noneObtained)
                            <span style="color: #000000; font-size: 22px; font-weight: 900;">{{ count($failed) }} {{ count($failed) === 1 ? 'documento não obtido' : 'documentos não obtidos' }}</span>
                        @else
                            <span style="color: #000000; font-size: 22px; font-weight: 900;">{{ count($obtained) }} {{ count($obtained) === 1 ? 'documento' : 'documentos' }}</span>
                        @endif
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
                            @if($noneObtained)
                                O robô dos portais não conseguiu obter documentos para
                                @if(!empty($data['client_name']))<strong>{{ $data['client_name'] }}</strong>@else o titular @endif.
                                Nada foi arquivado. Abaixo está o motivo de cada documento.
                            @elseif(!empty($data['auto_submitted']))
                                Documentos obtidos automaticamente do portal para
                                @if(!empty($data['client_name']))<strong>{{ $data['client_name'] }}</strong>@else o titular @endif.
                                O cliente pediu-os na página do pedido de documentos e entrou ele próprio no portal. Já estão submetidos nos documentos do titular, com a origem «obtido automaticamente do portal»: pode revê-los no processo.
                            @else
                                Documentos obtidos automaticamente do portal para
                                @if(!empty($data['client_name']))<strong>{{ $data['client_name'] }}</strong>@else o titular @endif.
                                Ficam nos documentos do titular, com a origem «obtido automaticamente do portal», como se o cliente os tivesse carregado.
                            @endif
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
                        @if(!empty($data['obtained_at_formatted']))<strong>{{ $noneObtained ? 'Tentativa em:' : 'Obtidos em:' }}</strong> {{ $data['obtained_at_formatted'] }}<br>@endif
                        @foreach($obtained as $line)✅ {{ $line }} — obtido<br>@endforeach
                        @foreach($failed as $line)⚠️ {{ $line }}<br>@endforeach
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
