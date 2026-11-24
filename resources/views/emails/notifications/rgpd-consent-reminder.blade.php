@extends('emails.layouts.gold-email')

@section('title', 'Lembrete: consentimento RGPD pendente')
@section('preheader', 'O teu pedido de crédito continua à espera do consentimento para tratamento de dados.')

@section('content')
    @php
        $financingType = !empty($data['financing_type']) ? $data['financing_type'] : 'Análise de Crédito';
        $signingUrl    = $data['signing_url'] ?? '#';
        $isFinalDay    = !empty($data['is_final_day']);
        // A titular added to a process already running is exempt from the
        // 7-day auto-refusal, so this reminder must not threaten a deadline
        // that will never fire. Defaults to true — every other send expires.
        $expires       = !array_key_exists('expires', $data) || $data['expires'];
    @endphp

    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Tratamento de Dados</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 22px; font-weight: 900;">
                @if($isFinalDay)
                    Amanhã o teu processo será
                @else
                    Relembramos que deves dar-nos o teu
                @endif
            </p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">{{ $isFinalDay ? 'Descontinuado' : 'Consentimento' }}</span>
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
                            @if($isFinalDay)
                                O teu pedido de financiamento será descontinuado amanhã. Para evitarmos isso precisamos do teu consentimento para o tratamento de dados e para podermos prosseguir.<br><br>
                                Por questões de segurança e privacidade, o sistema irá descontinuar o processo automaticamente amanhã. Se ainda quiseres avançar, só precisas de autorizar aqui:
                            @else
                                Relembramos que, para podermos dar seguimento ao teu processo de <strong>{{ $financingType }}</strong>, precisamos que assines digitalmente o documento de consentimento para tratamento dos teus dados pessoais enviado anteriormente.
                            @endif
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- LF-100646: uma cópia interna nunca leva o link pessoal do cliente. --}}
    @if(empty($data['client_link_removed']))
    {{-- ============ BOTÃO ============ --}}
    <tr>
        <td align="center" style="padding: 26px 32px 0;">
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px;">
                        <a href="{{ $signingUrl }}" style="display: inline-block; padding: 14px 30px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Autorizar Tratamento de Dados</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ LINK DE FALLBACK ============ --}}
    <tr>
        <td align="center" style="padding: 16px 32px 0;">
            <p style="margin: 0 0 10px; color: #000000; font-size: 13px; font-weight: bold;">Se o botão não funcionar, utiliza o link abaixo:</p>
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 12px;">
                <tr>
                    <td width="40" align="center" style="padding: 10px 0 10px 14px; vertical-align: middle;">
                        <a href="{{ route('public.copy-link', ['url' => $signingUrl]) }}" target="_blank" rel="noopener noreferrer" style="display: block;">
                            <img src="{{ asset('img/email/copy.png') }}" alt="Copiar link" width="20" style="display: block; width: 20px; height: auto; border: 0;">
                        </a>
                    </td>
                    <td style="padding: 10px 14px; vertical-align: middle;">
                        <a href="{{ $signingUrl }}" style="color: #555555; font-size: 12px; text-decoration: none; word-break: break-all;">{{ $signingUrl }}</a>
                    </td>
                </tr>
            </table>
            {{-- A nota da revogação saiu daqui: o bloco do âmbito, mais abaixo, já a
                 dá — e dava-a duas vezes, uma delas com um asterisco sem nota a que
                 pertencer e em «você», quando o resto do email trata por «tu». --}}
        </td>
    </tr>
    @else
        @include('emails.partials.internal-copy-no-link')
    @endif

    {{-- ============ CARD DE FECHO ============ --}}
    <tr>
        <td style="padding: 22px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 16px;">
                <tr>
                    <td align="center" style="padding: 24px 28px;">
                        @if($expires)
                            <p style="margin: 0 0 14px; color: #000000; font-size: 14px; line-height: 1.6;">Por motivos de conformidade legal e segurança dos teus dados, se o documento não for assinado no <strong>prazo de 7 dias após o primeiro contacto</strong>, o teu processo será automaticamente descontinuado por nós.</p>
                        @else
                            <p style="margin: 0 0 14px; color: #000000; font-size: 14px; line-height: 1.6;">Sem esta autorização não podemos tratar os teus dados, e o processo fica <strong>parado à tua espera</strong>. Assim que assinares, seguimos com a documentação.</p>
                        @endif
                        <p style="margin: 0 0 14px; color: #000000; font-size: 14px; line-height: 1.6;">Se já assinaste o documento nas últimas horas, por favor desconsidera esta mensagem.</p>
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">Com os melhores cumprimentos,<br>Equipa L&amp;F</p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ ÂMBITO DO CONSENTIMENTO (dados + documentos) ============ --}}
    {{-- O mesmo bloco do email de pedido: quem recebe o lembrete tem de voltar a
         ver a que está a consentir, não só que falta assinar. --}}
    @include('emails.partials.consent-scope')

    {{-- ============ CONTACTOS ============ --}}
    @include('emails.partials.help-contacts', ['helpIntro' => 'Caso tenhas alguma dúvida, a nossa equipa poderá ajudar.'])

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
