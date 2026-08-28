@extends('emails.layouts.gold-email')

@section('title', 'Nova nota no processo ' . $processNumber)
@section('preheader', 'Foi adicionada uma nova nota ao processo de crédito ' . $processNumber)

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Gestão de Crédito</span></p>
            <p style="margin: 0; color: #000000; font-size: 20px; font-weight: 900;">Nova Nota no Processo</p>
        </td>
    </tr>

    {{-- ============ CARD DE INTRO (número do processo) ============ --}}
    <tr>
        <td style="padding: 22px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 16px;">
                <tr>
                    <td align="center" style="padding: 22px 28px;">
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                            Processo de crédito <strong>{{ $processNumber }}</strong>
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ SAUDAÇÃO + INTRODUÇÃO ============ --}}
    <tr>
        <td style="padding: 22px 32px 0; color: #000000; font-size: 14px; line-height: 1.6;">
            <p style="margin: 0 0 12px;">Exmo(a). Sr(a).{!! $recipientName ? ' <strong>'.e($recipientName).'</strong>' : '' !!},</p>
            <p style="margin: 0;">Foi adicionada uma nova nota ao processo{!! $authorLabel ? ' '.e($authorPreposition ?? 'por').' <strong>'.e($authorLabel).'</strong>' : '' !!}:</p>
        </td>
    </tr>

    {{-- ============ A NOTA (caixa de destaque) ============ --}}
    <tr>
        <td style="padding: 14px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E6E6E6; border-radius: 12px; background-color: #F7F7F7;">
                <tr>
                    <td style="padding: 16px 20px; color: #000000; font-size: 14px; line-height: 1.7; white-space: pre-wrap;">{{ $noteText }}</td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ NOTA RODAPÉ ============ --}}
    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 13px; line-height: 1.6;">
                Esta mensagem foi gerada automaticamente pelo sistema de processos de crédito.
            </p>
        </td>
    </tr>
@endsection
