@extends('emails.layouts.gold-email')

@section('title', 'Lembrete: documentos em falta')
@section('preheader', 'O teu processo de crédito aguarda o envio dos documentos necessários à análise.')

@section('content')
    @php
        $financingType = !empty($data['financing_type']) ? $data['financing_type'] : 'Análise de Crédito';
        $uploadUrl     = $data['upload_url'] ?? '#';
        $daysLeft      = $data['days_left'] ?? null;
        $reminderDay   = (int) ($data['reminder_day'] ?? 0);
        // 3 níveis de urgência: normal (<25) · a terminar / últimos 5 dias (25-29) · último dia (>=30)
        $tier = $reminderDay >= 30 ? 'last' : ($reminderDay >= 25 ? 'ending' : 'normal');
    @endphp

    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Documentos Pessoais</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 22px; font-weight: 900;">
                @if($tier === 'last')
                    Amanhã o teu processo será
                @elseif($tier === 'ending')
                    O prazo para submissão dos documentos
                @else
                    Relembramos que deves submeter os teus
                @endif
            </p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">
                            @if($tier === 'last')
                                Descontinuado
                            @elseif($tier === 'ending')
                                está a terminar
                            @else
                                Documentos Pessoais
                            @endif
                        </span>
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
                        <p style="margin: 0 0 12px; color: #000000; font-size: 17px; font-weight: bold;">Olá{{ !empty($data['client_name']) ? ', ' . $data['client_name'] : '' }}!</p>
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                            @if($tier === 'last')
                                Por questões de segurança, o teu processo de <strong>{{ $financingType }}</strong> atinge o limite de 30 dias e será descontinuado automaticamente amanhã. Tens apenas as últimas <strong>24 horas</strong> para avançar.<br><br>
                                Se ainda queres avançar, ainda vais a tempo! Só precisas de carregar os documentos aqui:
                            @elseif($tier === 'ending')
                                O prazo de 30 dias para enviares os teus documentos está quase a esgotar-se. Faltam apenas <strong>{{ $daysLeft }} {{ (int) $daysLeft === 1 ? 'dia' : 'dias' }}</strong> para o teu processo expirar no nosso sistema.<br><br>
                                Queremos muito ajudar-te a concluir esta etapa. Para não perderes o que já foi feito, por favor submete os documentos em falta aqui:
                            @else
                                Passamos por aqui apenas para lembrar que o teu processo de <strong>{{ $financingType }}</strong> está a aguardar a submissão dos documentos para podermos avançar.
                            @endif
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ BOTÃO ============ --}}
    <tr>
        <td align="center" style="padding: 26px 32px 0;">
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px;">
                        <a href="{{ $uploadUrl }}" style="display: inline-block; padding: 14px 34px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Enviar documentos</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ CARD DE FECHO ============ --}}
    <tr>
        <td style="padding: 24px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 16px;">
                <tr>
                    <td align="center" style="padding: 24px 28px;">
                        @if($tier === 'normal')
                            <p style="margin: 0 0 14px; color: #000000; font-size: 14px; line-height: 1.6;">Relembramos que o link expira automaticamente e, neste momento, ainda tens <strong>{{ $daysLeft }} {{ (int) $daysLeft === 1 ? 'dia' : 'dias' }}</strong> para anexar os teus documentos.</p>
                            <p style="margin: 0 0 14px; color: #000000; font-size: 14px; line-height: 1.6;">Se já submeteste os documentos nas últimas horas, por favor desconsidera esta mensagem.</p>
                        @else
                            <p style="margin: 0 0 14px; color: #000000; font-size: 14px; line-height: 1.6;">Ficamos a aguardar o envio da documentação solicitada.</p>
                        @endif
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">Com os melhores cumprimentos,<br>Equipa L&amp;F</p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ CONTACTOS ============ --}}
    @include('emails.partials.help-contacts')

    {{-- ============ AVISO AUTOMÁTICO ============ --}}
    <tr>
        <td align="center" style="padding: 22px 32px 0;">
            <p style="margin: 0; color: #E2A90C; font-size: 11px; line-height: 1.5;">| Este email foi gerado <strong>automaticamente</strong>. Caso tenhas recebido este email por engano, ignora e <strong>elimina esta mensagem</strong>. |</p>
        </td>
    </tr>

    {{-- ============ POLÍTICA DE PRIVACIDADE ============ --}}
    <tr>
        <td align="center" style="padding: 16px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 12px; line-height: 1.5;">
                Para saberes mais sobre como protegemos os teus dados, consulta a nossa
                <a href="{{ route('privacy-policy') }}" target="_blank" rel="noopener noreferrer" style="color: #E2A90C; text-decoration: none; font-weight: bold;">Política de Privacidade</a>.
            </p>
        </td>
    </tr>

    @include('emails.partials.rgpd-withdraw-footer')
@endsection
