@extends('emails.layouts.gold-email')

@section('title', 'Gestor(a) de Crédito do teu processo')
@section('preheader', 'O teu processo de crédito já tem Gestor(a) de Crédito.')

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Crédito</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">@if(!empty($data['previous_gc_name']))O teu processo mudou de Gestor(a) de Crédito@else Já há Gestor(a) de Crédito para o teu processo @endif</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Gestor(a) de Crédito</span>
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
                        @if(!empty($data['previous_gc_name']))
                            <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">O processo de crédito abaixo passou a ser acompanhado por <strong>{{ $data['gc_name'] ?? 'N/A' }}</strong>. Passa a ser com ela que deves falar sobre este processo.</p>
                        @else
                            <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">O processo de crédito abaixo já tem Gestor(a) de Crédito atribuída e vai avançar. É com ela que deves falar sobre este processo.</p>
                        @endif
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ DETALHES ============ --}}
    <tr>
        <td style="padding: 18px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E6E6E6; border-radius: 12px;">
                <tr>
                    <td style="padding: 16px 20px; color: #000000; font-size: 13px; line-height: 1.7;">
                        <p style="margin: 0 0 8px; font-size: 12px; font-weight: 900; color: #E2A90C; text-transform: uppercase;">Detalhes</p>
                        @if(!empty($data['proposal_number']))
                        <strong>Número:</strong> {{ $data['proposal_number'] }}<br>
                        @endif
                        @if(!empty($data['client_name']))
                        <strong>Cliente:</strong> {{ $data['client_name'] }}<br>
                        @endif
                        <strong>Gestor(a) de Crédito:</strong> <span style="color: #E2A90C; font-weight: bold;">{{ $data['gc_name'] ?? 'N/A' }}</span><br>
                        @if(!empty($data['previous_gc_name']))
                        <strong>Anterior Gestor(a) de Crédito:</strong> {{ $data['previous_gc_name'] }}
                        @endif
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    @if(!empty($data['detail_url']))
    {{-- ============ BOTÃO ============ --}}
    <tr>
        <td align="center" style="padding: 22px 32px 0;">
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px;">
                        <a href="{{ $data['detail_url'] }}" style="display: inline-block; padding: 14px 32px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Abrir processo</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
    @endif

    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 12px; line-height: 1.5;">Esta mensagem foi gerada automaticamente pelo sistema de processos.</p>
        </td>
    </tr>
@endsection
