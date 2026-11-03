@extends('emails.layouts.gold-email')

@php
    // Layout do XD "Email - Pedido de Feedback" (financiamento escriturado).
    // Nomes dinâmicos resolvidos por relação/role, nunca por nome (há
    // utilizadores homónimos): consultor responsável (assignee → criador) e
    // Gestor(a) de Crédito da estrutura desse consultor (CreditTeamManager na
    // cadeia de supervisores, com fallback para o Super Gestor — ver
    // Proposal::responsibleCreditManager). array_unique evita agradecer duas
    // vezes à mesma pessoa quando o consultor é a própria gestora.
    $fbProposal   = ($relatedModel ?? null) instanceof \App\Models\Proposal ? $relatedModel : null;
    $fbConsultant = $fbProposal?->responsibleConsultant()?->name;
    $fbManager    = $fbProposal?->responsibleCreditManager()?->name;
    $fbNames      = array_values(array_unique(array_filter([$fbConsultant, $fbManager])));
    $reviewUrl    = 'https://g.page/r/CQLkQnd1G_lBEBI/review';
@endphp

@section('title', 'Financiamento escriturado')
@section('preheader', 'Muitos parabéns pela escritura! Gostávamos de saber a tua opinião.')

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Financiamento Escriturado</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 22px; font-weight: 900;">Gostávamos de saber</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">A Tua Opinião</span>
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
                        <p style="margin: 0 0 14px; color: #000000; font-size: 14px; line-height: 1.6;">
                            Muitos parabéns pela escritura da tua nova casa!
                        </p>
                        <p style="margin: 0 0 14px; color: #000000; font-size: 14px; line-height: 1.6;">
                            Foi um enorme gosto para toda a equipa do Grupo L&amp;F acompanhar-te ao longo desta importante etapa.@if(count($fbNames) === 2) Um agradecimento especial em nome de <strong>{{ $fbNames[0] }}</strong> e de <strong>{{ $fbNames[1] }}</strong>.@elseif(count($fbNames) === 1) Um agradecimento especial em nome de <strong>{{ $fbNames[0] }}</strong>.@endif
                        </p>
                        <p style="margin: 0 0 14px; color: #000000; font-size: 14px; line-height: 1.6;">
                            O nosso maior objetivo é garantir a melhor experiência aos nossos clientes.
                        </p>
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                            Podes tirar apenas 1 minuto para avaliar o nosso trabalho no Google?
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ GOOGLE + ESTRELAS ============ --}}
    <tr>
        <td align="center" style="padding: 26px 32px 0;">
            <a href="{{ $reviewUrl }}" target="_blank" rel="noopener noreferrer">
                <img src="{{ asset('img/email/google-review-stars.png') }}" alt="Google ★★★★★" width="140" style="display: block; margin: 0 auto; width: 140px; height: auto; border: 0;">
            </a>
        </td>
    </tr>

    {{-- ============ BOTÃO ============ --}}
    <tr>
        <td align="center" style="padding: 22px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E2A90C; border-radius: 30px;">
                <tr>
                    <td align="center" style="padding: 13px 24px;">
                        <a href="{{ $reviewUrl }}" target="_blank" rel="noopener noreferrer" style="color: #000000; font-size: 14px; font-weight: bold; text-decoration: none;">Deixar avaliação no Google</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ LINK DE FALLBACK ============ --}}
    <tr>
        <td align="center" style="padding: 20px 32px 0;">
            <p style="margin: 0 0 10px; color: #000000; font-size: 13px; font-weight: bold;">Se o botão não funcionar, utiliza o link abaixo:</p>
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 30px;">
                <tr>
                    <td width="44" align="center" style="padding: 8px 0 8px 10px; vertical-align: middle;">
                        <table role="presentation" cellpadding="0" cellspacing="0" border="0">
                            <tr>
                                <td align="center" style="background-color: #FFFFFF; border-radius: 50%; width: 30px; height: 30px; vertical-align: middle;">
                                    <a href="{{ route('public.copy-link', ['url' => $reviewUrl]) }}" target="_blank" rel="noopener noreferrer" style="display: block;">
                                        <img src="{{ asset('img/email/copy.png') }}" alt="Copiar link" width="14" style="display: inline-block; width: 14px; height: auto; border: 0; vertical-align: middle;">
                                    </a>
                                </td>
                            </tr>
                        </table>
                    </td>
                    <td align="center" style="padding: 12px 14px 12px 8px; vertical-align: middle;">
                        <a href="{{ $reviewUrl }}" target="_blank" rel="noopener noreferrer" style="color: #000000; font-size: 13px; text-decoration: underline; word-break: break-all;">{{ $reviewUrl }}</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ CARD DE DESPEDIDA ============ --}}
    <tr>
        <td style="padding: 24px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 16px;">
                <tr>
                    <td align="center" style="padding: 22px 28px;">
                        <p style="margin: 0 0 14px; color: #000000; font-size: 14px; line-height: 1.6;">Ficamos a aguardar o envio do teu feedback. Obrigado por nos ajudares a melhorar!</p>
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">Obrigada pela confiança e até breve,<br>Equipa L&amp;F</p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    @include('emails.partials.social-follow')

    {{-- ============ NOTA DE AJUDA ============ --}}
    <tr>
        <td align="center" style="padding: 24px 32px 0;">
            <p style="margin: 0; color: #000000; font-size: 13px; font-weight: bold; line-height: 1.5;">Caso tenhas alguma dúvida sobre o teu processo, a nossa equipa poderá ajudar.</p>
        </td>
    </tr>

    @include('emails.partials.contact-pills')
    {{-- LF-252: a retirada do consentimento em todos os emails ao cliente. --}}
    @include('emails.partials.rgpd-withdraw-footer')
@endsection
