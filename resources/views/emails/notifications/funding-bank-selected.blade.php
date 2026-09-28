@extends('emails.layouts.gold-email')

@php
    $bank = $data['bank_name'] ?? 'banco';
    $number = $data['proposal_number'] ?? '';
    $client = $data['client_name'] ?? null;
    $detailUrl = $data['proposal_detail_url'] ?? url('/');
@endphp

@section('title', 'Cliente escolheu o banco — Processo ' . $number)
@section('preheader', 'O cliente confirmou a escolha do banco ' . $bank . ' no processo ' . $number)

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Gestão de Crédito</span></p>
            <p style="margin: 0; color: #000000; font-size: 20px; font-weight: 900;">O cliente escolheu o banco</p>
        </td>
    </tr>

    {{-- ============ PILL COM O BANCO ============ --}}
    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%">
                <tr>
                    <td align="center" style="background-color: #E2A90C; border-radius: 999px; padding: 14px 28px; color: #000000; font-size: 22px; font-weight: 900;">
                        {{ $bank }}
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ CARD DE INTRO ============ --}}
    <tr>
        <td style="padding: 22px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 16px;">
                <tr>
                    <td align="center" style="padding: 22px 28px;">
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                            Processo de crédito <strong>{{ $number }}</strong>{!! $client ? '<br>Cliente: <strong>'.e($client).'</strong>' : '' !!}{!! !empty($data['selected_at']) ? '<br>Escolha registada em <strong>'.e($data['selected_at']).'</strong>' : '' !!}
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ CORPO ============ --}}
    <tr>
        <td style="padding: 22px 32px 0; color: #000000; font-size: 14px; line-height: 1.7;">
            <p style="margin: 0;">O cliente confirmou a escolha na página de Simulações e Comparações e o processo avançou para <strong>Banco Selecionado</strong>. O próximo passo é formalizar o crédito junto do banco escolhido.</p>
        </td>
    </tr>

    {{-- ============ CTA ============ --}}
    <tr>
        <td align="center" style="padding: 24px 32px 0;">
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px;">
                        <a href="{{ $detailUrl }}" style="display: inline-block; padding: 14px 32px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Abrir o processo</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ DESPEDIDA ============ --}}
    <tr>
        <td style="padding: 20px 32px 0; color: #000000; font-size: 14px; line-height: 1.6;">
            <p style="margin: 0;">Com os melhores cumprimentos,<br><strong>Grupo L&amp;F</strong></p>
        </td>
    </tr>
@endsection
