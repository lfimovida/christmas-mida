@extends('emails.layouts.gold-email')

@php
    // LF-100078 — a metade "seguros" do pedido de feedback. A metade "créditos"
    // é o funding-deeded-client (LF-256), com o mesmo layout do XD "Email -
    // Pedido de Feedback"; aqui muda o motivo (apólice emitida em vez de
    // escritura) e o agradecimento, porque nos seguros não há Gestor(a) de
    // Crédito — só o consultor responsável.
    //
    // O consultor é resolvido por relação a partir da apólice (policies.user_id),
    // nunca por nome — há utilizadores homónimos. Query explícita porque o
    // construtor da notificação faz unsetRelations() antes de ir para a fila.
    $fbPolicy     = ($relatedModel ?? null) instanceof \App\Models\Policy ? $relatedModel : null;
    $fbConsultant = $fbPolicy?->user()->first()?->name;
    $fbNumber     = $data['policy_number'] ?? null;
    $reviewUrl    = config('app.google_review_url');
    // LF-101130: issued today, cover starting later — say when, not «já está ativo».
    $fbStart      = \App\Notifications\PolicyCreatedClientNotification::laterStart($data ?? []);
@endphp

@section('title', $fbStart ? 'Apólice emitida' : 'Seguro ativo')
@section('preheader', $fbStart ? 'A tua apólice já está emitida. Gostávamos de saber a tua opinião.' : 'O teu seguro já está ativo. Gostávamos de saber a tua opinião.')

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">{{ $fbStart ? 'Apólice Emitida' : 'Seguro Ativo' }}</span></p>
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
                            @if($fbStart)
                                A tua apólice {!! $fbNumber ? '<strong>' . e($fbNumber) . '</strong> ' : '' !!}já está emitida e o teu seguro começa a <strong>{{ $fbStart->format('d/m/Y') }}</strong>. A partir dessa data ficas protegido, e é para isso que cá estamos.
                            @else
                                @if($fbNumber) O teu seguro já está ativo, com a apólice <strong>{{ $fbNumber }}</strong>. @else O teu seguro já está ativo. @endif Ficas desde já protegido, e é para isso que cá estamos.
                            @endif
                        </p>
                        <p style="margin: 0 0 14px; color: #000000; font-size: 14px; line-height: 1.6;">
                            Foi um gosto para toda a equipa do Grupo L&amp;F tratar deste processo contigo.@if($fbConsultant) Um agradecimento especial em nome de <strong>{{ $fbConsultant }}</strong>.@endif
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

    {{-- ============ PREFERÊNCIAS DE CONTACTO (LF-1773) ============ --}}
    {{-- Only in the client's own copy and only while email is not «Não»
         (LF-1773, 19/11: also to clients who never answered): the link lets
         the client confirm or change it. --}}
    @if(!empty($data['contact_preferences_url']))
    <tr>
        <td style="padding: 24px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #FDF5DC; border: 2px solid #E2A90C; border-radius: 16px;">
                <tr>
                    <td align="center" style="padding: 22px 28px;">
                        <p style="margin: 0 0 8px; color: #000000; font-size: 15px; font-weight: bold;">Como preferes ser contactado?</p>
                        <p style="margin: 0 0 16px; color: #000000; font-size: 14px; line-height: 1.6;">Podemos contactar-te por email. Podes confirmar ou mudar esta escolha, também para o WhatsApp, a qualquer momento.</p>
                        <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto; background-color: #E2A90C; border-radius: 30px;">
                            <tr>
                                <td align="center" style="padding: 12px 24px;">
                                    <a href="{{ $data['contact_preferences_url'] }}" target="_blank" rel="noopener noreferrer" style="color: #000000; font-size: 14px; font-weight: bold; text-decoration: none;">Confirmar ou alterar as minhas preferências de contacto</a>
                                </td>
                            </tr>
                        </table>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
    @endif

    @include('emails.partials.social-follow')

    {{-- ============ NOTA DE AJUDA ============ --}}
    <tr>
        <td align="center" style="padding: 24px 32px 0;">
            <p style="margin: 0; color: #000000; font-size: 13px; font-weight: bold; line-height: 1.5;">Caso tenhas alguma dúvida sobre o teu seguro, a nossa equipa poderá ajudar.</p>
        </td>
    </tr>

    @include('emails.partials.contact-pills')

    @include('emails.partials.rgpd-withdraw-footer')
@endsection
