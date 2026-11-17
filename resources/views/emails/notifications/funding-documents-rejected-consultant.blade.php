@extends('emails.layouts.gold-email')

@section('title', 'Documentação devolvida ao cliente')
@section('preheader', 'A equipa de crédito devolveu a documentação. O cliente foi notificado.')

@section('content')
    @php
        $financingType = \App\Support\FinancingType::labelOrGeneric($data['financing_type'] ?? null, 'Financiamento');
        $proposalUrl   = $data['proposal_detail_url'] ?? null;
    @endphp

    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">{{ $financingType }}</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Documentação</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Devolvida</span>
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
                            A equipa de crédito devolveu a documentação submetida
                            @if(!empty($data['client_name']))pelo cliente <strong>{{ $data['client_name'] }}</strong>@endif
                            @if(!empty($data['proposal_number']) || !empty($data['proposal_id'])) na proposta <strong>{{ !empty($data['proposal_number']) ? $data['proposal_number'] : '#'.$data['proposal_id'] }}</strong>@endif.
                            O cliente já foi notificado por email com a nota explicativa.
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ NOTA DA EQUIPA ============ --}}
    @if(!empty($data['rejection_note']))
        <tr>
            <td style="padding: 14px 32px 0;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E2A90C; border-radius: 12px;">
                    <tr>
                        <td style="padding: 16px 20px;">
                            <p style="margin: 0 0 8px; font-size: 12px; color: #E2A90C; font-weight: 900; text-transform: uppercase;">Nota enviada ao cliente</p>
                            <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6; white-space: pre-line;">{{ $data['rejection_note'] }}</p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    @endif

    {{-- ============ DETALHES ============ --}}
    @if(!empty($data['proposal_id']) || !empty($data['rejected_at_formatted']))
        <tr>
            <td style="padding: 14px 32px 0;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E6E6E6; border-radius: 12px;">
                    <tr>
                        <td style="padding: 16px 20px; color: #000000; font-size: 13px; line-height: 1.7;">
                            @if(!empty($data['proposal_number']) || !empty($data['proposal_id']))<strong>Número da Proposta:</strong> {{ !empty($data['proposal_number']) ? $data['proposal_number'] : '#'.$data['proposal_id'] }}<br>@endif
                            @include('emails.partials.consultant-info')
                            @if(!empty($data['financing_type']))<strong>Tipo:</strong> {{ \App\Support\FinancingType::label($data['financing_type']) }}<br>@endif
                            @if(!empty($data['rejected_at_formatted']))<strong>Devolvida em:</strong> {{ $data['rejected_at_formatted'] }}@endif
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
                O processo voltou a <strong>Documentos requisitados</strong>. Assim que o cliente reenviar a documentação corrigida, recebes nova notificação.
            </p>
        </td>
    </tr>

    {{-- ============ BOTÃO ============ --}}
    @if($proposalUrl)
        <tr>
            <td align="center" style="padding: 22px 32px 0;">
                <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                    <tr>
                        <td style="background-color: #E2A90C; border-radius: 30px;">
                            <a href="{{ $proposalUrl }}" style="display: inline-block; padding: 14px 32px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Ver detalhe da proposta</a>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    @endif
@endsection
