@extends('emails.layouts.gold-email')

@section('title', ($mode === 'stopped' ? 'Lembretes aos bancos suspensos — Processo ' : 'Algum banco já respondeu? — Processo ') . $processNumber)
@section('preheader', 'Lembretes diários aos bancos no processo ' . $processNumber)

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Gestão de Crédito</span></p>
            <p style="margin: 0; color: #000000; font-size: 20px; font-weight: 900;">
                {{ $mode === 'stopped' ? 'Lembretes aos bancos suspensos' : 'Algum banco já respondeu?' }}
            </p>
        </td>
    </tr>

    {{-- ============ CARD DE INTRO ============ --}}
    <tr>
        <td style="padding: 22px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 16px;">
                <tr>
                    <td align="center" style="padding: 22px 28px;">
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                            Processo de crédito <strong>{{ $processNumber }}</strong><br>
                            Lembretes diários enviados em <strong>{{ $daysSent }}</strong> dia{{ $daysSent === 1 ? '' : 's' }} úteis, sem nenhuma resposta marcada.
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ CORPO ============ --}}
    <tr>
        <td style="padding: 22px 32px 0; color: #000000; font-size: 14px; line-height: 1.7;">
            @if ($mode === 'stopped')
                <p style="margin: 0 0 12px;">O lembrete automático diário deste processo foi <strong>suspenso</strong> ao fim de {{ $daysSent }} dias úteis sem resposta marcada, para não continuar a insistir às cegas.</p>
                <p style="margin: 0 0 12px;">Se algum banco entretanto respondeu por email, marca a resposta na secção <strong>Comunicação com os Bancos</strong>. Se o silêncio for mesmo real, podes reativar o lembrete diário na mesma secção — ou contactar os bancos por outra via.</p>
            @else
                <p style="margin: 0 0 12px;">Os lembretes diários continuam a sair neste processo e <strong>nenhum banco está marcado como tendo respondido</strong>.</p>
                <p style="margin: 0 0 12px;">Confirma a tua caixa de correio: se algum destes bancos já respondeu, marca a resposta na secção <strong>Comunicação com os Bancos</strong> para ele deixar de receber lembretes.</p>
            @endif
        </td>
    </tr>

    {{-- ============ BANCOS EM FALTA ============ --}}
    <tr>
        <td style="padding: 4px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E6E6E6; border-radius: 12px; background-color: #F7F7F7;">
                <tr>
                    <td style="padding: 16px 20px; color: #000000; font-size: 14px; line-height: 1.7;">
                        <span style="font-weight: 900;">Sem resposta marcada:</span><br>
                        {{ implode(', ', $outstandingBanks) }}
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ CTA ============ --}}
    <tr>
        <td align="center" style="padding: 24px 32px 0;">
            <a href="{{ url('/processos/detalhe/' . $processId) }}" style="display: inline-block; background-color: #E2A90C; color: #000000; font-size: 14px; font-weight: 900; text-decoration: none; padding: 13px 30px; border-radius: 999px;">
                Abrir o processo
            </a>
        </td>
    </tr>

    {{-- ============ DESPEDIDA ============ --}}
    <tr>
        <td style="padding: 20px 32px 0; color: #000000; font-size: 14px; line-height: 1.6;">
            <p style="margin: 0;">Com os melhores cumprimentos,<br><strong>Grupo L&amp;F</strong></p>
        </td>
    </tr>
@endsection
