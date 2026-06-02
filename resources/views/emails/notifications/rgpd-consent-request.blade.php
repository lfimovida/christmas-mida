@extends('emails.layouts.gold-email')

@section('title', 'Recebemos o teu pedido')
@section('preheader', 'Precisamos do teu consentimento para tratamento de dados e dar seguimento ao teu pedido de crédito.')

@section('content')
    @php
        $financingType = !empty($data['financing_type']) ? $data['financing_type'] : 'Análise de Crédito';
        $signingUrl    = $data['signing_url'] ?? '#';
        $hasConsultant = !empty($data['consultant_name']);
    @endphp

    {{-- ============ TÍTULO + TIPO DE FINANCIAMENTO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Tratamento de Dados</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Recebemos o teu pedido de</p>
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
                            @if($hasConsultant)
                                No âmbito do teu pedido de análise de crédito, submetido
                                pelo consultor <strong>{{ $data['consultant_name'] }}</strong>,
                                necessitamos
                            @else
                                Recebemos o teu pedido de análise de crédito, submetido por ti
                                através do nosso site. Para darmos seguimento, necessitamos
                            @endif
                            do teu consentimento para tratamento dos teus dados pessoais
                            e dos documentos que venhas a fornecer para esta análise.
                            Sem este consentimento, não poderemos prosseguir com a análise do teu processo.
                        </p>
                        @unless($hasConsultant)
                            <p style="margin: 12px 0 0; color: #000000; font-size: 13px; line-height: 1.6;">
                                O teu pedido será atribuído a um <strong>consultor especialista</strong>,
                                que ficará responsável por te acompanhar ao longo de todo o processo.
                            </p>
                        @endunless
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
                        <a href="{{ $signingUrl }}" style="display: inline-block; padding: 14px 30px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Autorizar Tratamento de Dados</a>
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
                        <a href="{{ route('public.copy-link', ['url' => $signingUrl]) }}" target="_blank" rel="noopener noreferrer" style="display: block;">
                            <img src="{{ asset('img/email/copy.png') }}" alt="Copiar link" width="20" style="display: block; width: 20px; height: auto; border: 0;">
                        </a>
                    </td>
                    <td style="padding: 10px 14px; vertical-align: middle;">
                        <a href="{{ $signingUrl }}" style="color: #555555; font-size: 12px; text-decoration: none; word-break: break-all;">{{ $signingUrl }}</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ LISTA DE DADOS ============ --}}
    <tr>
        <td style="padding: 26px 32px 0;">
            <p style="margin: 0 0 12px; color: #000000; font-size: 14px; font-weight: bold; text-align: center;">Lista de dados que vais consentir que tratemos*</p>
            @foreach (['Nome', 'NIF', 'Email', 'Contacto Telefónico'] as $field)
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin-bottom: 8px;">
                    <tr>
                        <td align="center" style="background-color: #E6E6E6; border-radius: 30px; padding: 11px 16px; color: #000000; font-size: 13px;">{{ $field }}</td>
                    </tr>
                </table>
            @endforeach
            <p style="margin: 10px 0 0; color: #888888; font-size: 11px; text-align: center;">*Este consentimento poderá ser revogado a qualquer momento</p>
        </td>
    </tr>

    {{-- ============ AVISO AUTOMÁTICO ============ --}}
    <tr>
        <td align="center" style="padding: 22px 32px 0;">
            <p style="margin: 0; color: #E2A90C; font-size: 11px; line-height: 1.5;">| Este email foi gerado <strong>automaticamente</strong>. Caso tenha recebido este email por engano, ignore e <strong>elimine esta mensagem</strong>. |</p>
        </td>
    </tr>

    {{-- ============ PRAZO 7 DIAS + ASSINATURA ============ --}}
    <tr>
        <td style="padding: 16px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 16px;">
                <tr>
                    <td align="center" style="padding: 22px 28px;">
                        <p style="margin: 0 0 16px; color: #000000; font-size: 13px; line-height: 1.6;">Este pedido está disponível para assinatura durante <strong>7 dias</strong>. Após esse período, expira automaticamente. Ficamos a aguardar o teu consentimento.</p>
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
