@extends('emails.layouts.gold-email')

@section('title', 'Documentos para validação')
@section('preheader', 'O cliente submeteu a documentação e aguarda validação da equipa.')

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Documentos</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Documentos para</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Validação</span>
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
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                            O cliente
                            @if(!empty($data['client_name']))<strong>{{ $data['client_name'] }}</strong>@endif
                            @if(!empty($data['signed_reply']))
                                respondeu ao email @if(!empty($data['email_subject']))«{{ $data['email_subject'] }}»@endif com
                                <strong>{{ $data['documents_count'] ?? 1 }} {{ ($data['documents_count'] ?? 1) == 1 ? 'documento assinado' : 'documentos assinados' }}</strong>,
                                que já estão nos documentos do processo para validar.
                            @elseif(!empty($data['is_resubmission']))
                                adicionou mais documentos
                            @else
                                submeteu a documentação
                            @endif
                            @if(!empty($data['documents_total']))(<strong>{{ $data['documents_count'] ?? 0 }} de {{ $data['documents_total'] }}</strong>)@endif
                            @if(empty($data['signed_reply']))e está a aguardar validação. Revejam os ficheiros no detalhe da proposta e aprovem (ou rejeitem com uma nota a explicar o que o cliente precisa de corrigir).@endif
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ DETALHES ============ --}}
    @if(!empty($data['proposal_id']) || !empty($data['financing_type']) || !empty($data['submitted_at_formatted']) || !empty($data['documents_count']))
        <tr>
            <td style="padding: 14px 32px 0;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E6E6E6; border-radius: 12px;">
                    <tr>
                        <td style="padding: 16px 20px; color: #000000; font-size: 13px; line-height: 1.7;">
                            @if(!empty($data['proposal_number']) || !empty($data['proposal_id']))<strong>Número da Proposta:</strong> {{ !empty($data['proposal_number']) ? $data['proposal_number'] : '#'.$data['proposal_id'] }}<br>@endif
                            @include('emails.partials.consultant-info')
                            @if(!empty($data['financing_type']))<strong>Tipo:</strong> {{ $data['financing_type'] }}<br>@endif
                            @if(!empty($data['submitted_at_formatted']))<strong>Submetido em:</strong> {{ $data['submitted_at_formatted'] }}<br>@endif
                            @if(!empty($data['documents_total']))<strong>Documentos entregues:</strong> {{ $data['documents_count'] ?? 0 }} de {{ $data['documents_total'] }}@elseif(!empty($data['documents_count']))<strong>Total de ficheiros:</strong> {{ $data['documents_count'] }}@endif
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    @endif

    {{-- ============ NOTA DE ESTADO ============ --}}
    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 13px; line-height: 1.6;">
                @if(!empty($data['signed_reply']))
                    A etapa do processo não muda. Os ficheiros aparecem como <strong>Documento assinado</strong>, pendentes de validação, no cartão «Notas sobre o processo» e nos documentos do titular que respondeu.
                @else
                O processo está em <strong>Documentos em validação</strong> até confirmarem a aprovação. Após aprovação, passa a <strong>Documentos Aprovados</strong> e o cliente é notificado automaticamente.
                @endif
            </p>
        </td>
    </tr>

    {{-- ============ BOTÃO ============ --}}
    @if(!empty($data['proposal_detail_url']))
        <tr>
            <td align="center" style="padding: 22px 32px 0;">
                <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                    <tr>
                        <td style="background-color: #E2A90C; border-radius: 30px;">
                            <a href="{{ $data['proposal_detail_url'] }}" style="display: inline-block; padding: 14px 32px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Ver detalhe da proposta</a>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    @endif
@endsection
