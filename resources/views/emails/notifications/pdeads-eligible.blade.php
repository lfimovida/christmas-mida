@extends('emails.layouts.gold-email')

@section('title', 'Consultor Elegível para PDEADS')
@section('preheader', 'Um consultor atingiu as 5 apólices ativas e está elegível para o curso PDEADS.')

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Apólices</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Consultor Elegível para PDEADS</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">PDEADS</span>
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
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">Um consultor atingiu as 5 apólices ativas e está elegível para participar no curso PDEADS.</p>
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
                        @if(isset($data['consultant_name']))
                        <strong>Consultor(a):</strong> {{ $data['consultant_name'] }}<br>
                        @endif
                        @if(isset($data['active_policies_count']))
                        <strong>Apólices Ativas:</strong> {{ $data['active_policies_count'] }}<br>
                        @endif
                        @if(isset($data['eligible_since']))
                        <strong>Data de Elegibilidade:</strong> {{ $data['eligible_since'] }}
                        @endif
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    <tr>
        <td align="center" style="padding: 20px 32px 0;">
            <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">Por favor, tome as devidas ações para inscrever este consultor no curso PDEADS.</p>
        </td>
    </tr>

    <tr>
        <td align="center" style="padding: 16px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 12px; line-height: 1.5;">Esta mensagem foi gerada automaticamente pelo sistema de gestão de apólices.<br>GRUPO LIBERDADE FINANCEIRA, UNIPESSOAL LDA &mdash; NIF 515326720</p>
        </td>
    </tr>
@endsection
