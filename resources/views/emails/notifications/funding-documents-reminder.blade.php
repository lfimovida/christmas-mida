@extends('emails.layouts.gold-email')

@section('title', 'Lembrete: documentos em falta')
@section('preheader', 'O teu processo de crédito aguarda o envio dos documentos necessários à análise.')

@section('content')
    @php
        $financingType = !empty($data['financing_type']) ? $data['financing_type'] : 'Análise de Crédito';
        $uploadUrl     = $data['upload_url'] ?? '#';
        $daysLeft      = $data['days_left'] ?? null;
        $isFinalDay    = !empty($data['is_final_day']);
        $deadlineDate  = $data['deadline_date'] ?? null;
        $docsFilled    = $data['documents_filled'] ?? null;
        $docsTotal     = $data['documents_total'] ?? null;
        $hasProgress   = !is_null($docsFilled) && !is_null($docsTotal) && $docsTotal > 0;
    @endphp

    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Documentação</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">
                @if($isFinalDay)
                    Último dia para enviares os documentos do teu
                @else
                    Faltam documentos no teu pedido de
                @endif
            </p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">{{ $financingType }}</span>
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
                            O teu processo de crédito continua a aguardar o envio dos
                            documentos necessários à análise.
                            @if($hasProgress)
                                Até agora recebemos <strong>{{ $docsFilled }} de {{ $docsTotal }}</strong> documentos.
                            @endif
                            @if($isFinalDay)
                                <strong>O prazo termina hoje{{ $deadlineDate ? ' (' . $deadlineDate . ')' : '' }}.</strong>
                                Envia e submete os documentos ainda hoje para que a análise possa avançar.
                            @elseif(!is_null($daysLeft))
                                Tens <strong>{{ $daysLeft }} {{ $daysLeft === 1 ? 'dia' : 'dias' }}</strong>
                                para os enviar{{ $deadlineDate ? ' (até ' . $deadlineDate . ')' : '' }}.
                            @endif
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ BOTÃO ============ --}}
    <tr>
        <td align="center" style="padding: 28px 32px 0;">
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px;">
                        <a href="{{ $uploadUrl }}" style="display: inline-block; padding: 14px 30px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Enviar Documentos</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ LINK DE FALLBACK ============ --}}
    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <p style="margin: 0 0 10px; color: #000000; font-size: 13px; font-weight: bold;">Se o botão não funcionar, utiliza o link abaixo:</p>
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 12px;">
                <tr>
                    <td width="40" align="center" style="padding: 10px 0 10px 14px; vertical-align: middle;">
                        <a href="{{ route('public.copy-link', ['url' => $uploadUrl]) }}" target="_blank" rel="noopener noreferrer" style="display: block;">
                            <img src="{{ asset('img/email/copy.png') }}" alt="Copiar link" width="20" style="display: block; width: 20px; height: auto; border: 0;">
                        </a>
                    </td>
                    <td style="padding: 10px 14px; vertical-align: middle;">
                        <a href="{{ $uploadUrl }}" style="color: #555555; font-size: 12px; text-decoration: none; word-break: break-all;">{{ $uploadUrl }}</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ AVISO AUTOMÁTICO ============ --}}
    <tr>
        <td align="center" style="padding: 22px 32px 0;">
            <p style="margin: 0; color: #E2A90C; font-size: 11px; line-height: 1.5;">| Este email foi gerado <strong>automaticamente</strong>. Caso tenha recebido este email por engano, ignore e <strong>elimine esta mensagem</strong>. |</p>
        </td>
    </tr>

    {{-- ============ ASSINATURA ============ --}}
    <tr>
        <td style="padding: 16px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 16px;">
                <tr>
                    <td align="center" style="padding: 22px 28px;">
                        <p style="margin: 0 0 16px; color: #000000; font-size: 13px; line-height: 1.6;">Se já enviaste e submeteste todos os documentos entretanto, podes ignorar este lembrete.</p>
                        <p style="margin: 0; color: #000000; font-size: 13px; line-height: 1.6;">Com os melhores cumprimentos,<br>Equipa L&amp;F</p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ POLÍTICA DE PRIVACIDADE ============ --}}
    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 12px; line-height: 1.5;">
                Para saberes mais sobre como protegemos os teus dados, consulta a nossa
                <a href="{{ route('privacy-policy') }}" target="_blank" rel="noopener noreferrer" style="color: #E2A90C; text-decoration: none; font-weight: bold;">Política de Privacidade</a>.
            </p>
        </td>
    </tr>

    @include('emails.partials.rgpd-withdraw-footer')
@endsection
