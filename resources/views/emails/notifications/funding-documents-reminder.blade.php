@extends('emails.layouts.gold-email')

@php
    // A devolution is its own message: the client already sent everything and
    // owes corrections, not a first submission. Computed up here because the
    // subject line and the preheader change with it too.
    $isReturned     = !empty($data['is_returned']);
    $rejectionLines = $data['rejection_lines'] ?? [];
    // Fecho da frase que introduz as correções: dois pontos quando há lista a
    // seguir, frase fechada quando a nota não ficou guardada (linhas legadas).
    $correctionTail = !empty($rejectionLines) ? ':' : ' o que te indicámos.';
@endphp

@section('title', $isReturned ? 'Lembrete: documentos por corrigir' : 'Lembrete: documentos em falta')
@section('preheader', $isReturned
    ? 'O teu processo de crédito aguarda a correção dos documentos que te pedimos.'
    : 'O teu processo de crédito aguarda o envio dos documentos necessários à análise.')

@section('content')
    @php
        $financingType = \App\Support\FinancingType::labelOrGeneric($data['financing_type'] ?? null, 'Análise de Crédito');
        $uploadUrl     = $data['upload_url'] ?? '#';
        $daysLeft      = $data['days_left'] ?? null;
        $reminderDay   = (int) ($data['reminder_day'] ?? 0);
        $missing       = $data['missing_documents'] ?? [];
        $filled        = $data['documents_filled'] ?? null;
        $totalDocs     = $data['documents_total'] ?? null;
        $hasPending    = !empty($data['has_pending_uploads']);
        // O aviso de prazo só sai quando o processo está mesmo sujeito ao
        // cancelamento automático (can_expire). Default true para não alterar
        // pré-visualizações antigas que não passam a chave.
        $canExpire = !array_key_exists('can_expire', $data) || $data['can_expire'];
        $deadlineDate = $data['deadline_date'] ?? null;
        // 3 níveis de urgência: normal (<25) · a terminar / últimos 5 dias
        // (25-29) · último dia (>=30). Só sobem quando o processo está mesmo
        // sujeito ao cancelamento automático.
        //
        // $isReturned e $isPartial são ortogonais ao nível, não valores dele:
        // desde a LF-100081 uma submissão parcial também é cancelada aos 30
        // dias, por isso já não pode esconder o prazo — muda só O QUE se pede
        // (o resto do conjunto, não uma primeira submissão). É isto que impede
        // o ultimato de perder o prazo só porque o cliente já enviou parte.
        $isPartial = !empty($data['is_partial']);
        $tier = $canExpire
            ? ($reminderDay >= 30 ? 'last' : ($reminderDay >= 25 ? 'ending' : 'normal'))
            : 'normal';
    @endphp

    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Documentos Pessoais</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 22px; font-weight: 900;">
                @if($tier === 'last')
                    Amanhã o teu processo será
                @elseif($tier === 'ending')
                    @if($isReturned) O prazo para corrigires os documentos @else O prazo para submissão dos documentos @endif
                @elseif($isPartial)
                    Para avançarmos, ainda faltam
                @elseif($isReturned)
                    Continuamos a aguardar as tuas
                @else
                    Relembramos que deves submeter os teus
                @endif
            </p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">
                            @if($tier === 'last')
                                {{-- "Cancelado", não "Descontinuado": é a etapa
                                     para onde o processo vai, é o que fica no
                                     histórico e é a palavra que o corpo deste
                                     mesmo email usa logo a seguir. --}}
                                Cancelado
                            @elseif($tier === 'ending')
                                está a terminar
                            @elseif($isPartial)
                                {{ count($missing) }} {{ count($missing) === 1 ? 'documento' : 'documentos' }}
                            @elseif($isReturned)
                                Correções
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
                                Por questões de segurança, o teu processo de <strong>{{ $financingType }}</strong> atinge o limite de 30 dias e será cancelado automaticamente amanhã. Tens apenas as últimas <strong>24 horas</strong> para avançar.<br><br>
                                @if($isReturned)
                                    Ainda vais a tempo! Só precisas de corrigir{{ $correctionTail }}
                                @elseif($isPartial)
                                    Ainda vais a tempo! Já recebemos parte da documentação — falta-nos apenas:
                                @else
                                    Se ainda queres avançar, ainda vais a tempo! Só precisas de carregar os documentos aqui:
                                @endif
                            @elseif($tier === 'ending')
                                @if($isReturned)
                                    Pedimos-te que corrigisses alguns documentos e ainda não recebemos a nova versão. Faltam apenas <strong>{{ $daysLeft }} {{ (int) $daysLeft === 1 ? 'dia' : 'dias' }}</strong> para o teu processo ser cancelado no nosso sistema.<br><br>
                                    Para não perderes o que já foi feito, falta corrigir{{ $correctionTail }}
                                @elseif($isPartial)
                                    Obrigado pelos documentos que já enviaste — @if($totalDocs)já recebemos <strong>{{ $filled }} de {{ $totalDocs }}</strong>@else já recebemos parte deles @endif. Mas o prazo de 30 dias está quase a esgotar-se: faltam apenas <strong>{{ $daysLeft }} {{ (int) $daysLeft === 1 ? 'dia' : 'dias' }}</strong> para o teu processo ser cancelado no nosso sistema.<br><br>
                                    Para não perderes o que já foi feito, falta-nos receber:
                                @else
                                    O prazo de 30 dias para enviares os teus documentos está quase a esgotar-se. Faltam apenas <strong>{{ $daysLeft }} {{ (int) $daysLeft === 1 ? 'dia' : 'dias' }}</strong> para o teu processo ser cancelado no nosso sistema.<br><br>
                                    Queremos muito ajudar-te a concluir esta etapa. Para não perderes o que já foi feito, por favor submete os documentos em falta aqui:
                                @endif
                            @elseif($isPartial)
                                Obrigado pelos documentos que já enviaste — @if($totalDocs)já recebemos <strong>{{ $filled }} de {{ $totalDocs }}</strong>@else já recebemos parte deles @endif. Para a nossa equipa poder concluir a análise do teu processo de <strong>{{ $financingType }}</strong>, falta-nos ainda receber:
                            @elseif($isReturned)
                                Recebemos os teus documentos e pedimos-te que corrigisses alguns — mas ainda não recebemos a nova versão. Para a nossa equipa poder concluir a análise do teu processo de <strong>{{ $financingType }}</strong>, falta corrigir{{ $correctionTail }}
                            @else
                                Passamos por aqui apenas para lembrar que o teu processo de <strong>{{ $financingType }}</strong> está a aguardar a submissão dos documentos para podermos avançar.
                            @endif
                        </p>

                        {{-- ============ O QUE FALTA ============ --}}
                        {{-- Linhas com bullet em vez de <ul>: é como o email de
                             devolução já lista as correções e passa em todos os
                             clientes de email. --}}
                        @if($isReturned && !empty($rejectionLines))
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin: 16px 0 0;">
                                <tr>
                                    <td align="left" style="background-color: #FFFFFF; border-radius: 12px; padding: 16px 18px;">
                                        @foreach($rejectionLines as $line)
                                            <p style="margin: 0 0 {{ $loop->last ? '0' : '8px' }}; color: #000000; font-size: 14px; line-height: 1.5;">
                                                <span style="color: #E2A90C; font-weight: 900;">•</span> {{ $line }}
                                            </p>
                                        @endforeach
                                    </td>
                                </tr>
                            </table>
                        @endif

                        {{-- Um processo devolvido pode ter as duas coisas ao mesmo
                             tempo: ficheiros a corrigir e outros que nunca chegaram
                             a ser enviados. As duas listas pedem coisas diferentes,
                             por isso não podem ser fundidas numa só. --}}
                        @if(!empty($missing))
                            @if($isReturned)
                                <p style="margin: 16px 0 0; color: #000000; font-size: 14px; line-height: 1.6;">E continuam a faltar-nos estes documentos:</p>
                            @endif
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin: {{ $isReturned ? '10px' : '16px' }} 0 0;">
                                <tr>
                                    <td align="left" style="background-color: #FFFFFF; border-radius: 12px; padding: 16px 18px;">
                                        @foreach($missing as $doc)
                                            <p style="margin: 0 0 {{ $loop->last ? '0' : '8px' }}; color: #000000; font-size: 14px; line-height: 1.5;">
                                                <span style="color: #E2A90C; font-weight: 900;">•</span> {{ $doc }}
                                            </p>
                                        @endforeach
                                    </td>
                                </tr>
                            </table>
                        @endif

                        @if($hasPending)
                            <p style="margin: 16px 0 0; color: #000000; font-size: 13px; line-height: 1.6;">
                                Já tens ficheiros carregados que ainda <strong>não foram submetidos</strong> — carrega em <strong>«Submeter documentos»</strong> na página para a nossa equipa os poder receber.
                            </p>
                        @endif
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
                        <a href="{{ $uploadUrl }}" style="display: inline-block; padding: 14px 34px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">{{ $isReturned ? 'Corrigir documentos' : 'Enviar documentos' }}</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
    @else
        @include('emails.partials.internal-copy-no-link')
    @endif

    {{-- ============ CARD DE FECHO ============ --}}
    <tr>
        <td style="padding: 24px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 16px;">
                <tr>
                    <td align="center" style="padding: 24px 28px;">
                        @if($isPartial)
                            @include('emails.partials.docs-deadline-notice', ['tier' => $tier, 'daysLeft' => $daysLeft, 'deadlineDate' => $deadlineDate, 'what' => 'enviares o que falta'])
                            <p style="margin: 0 0 14px; color: #000000; font-size: 14px; line-height: 1.6;">Assim que recebermos os documentos em falta, a nossa equipa retoma a análise do teu processo.</p>
                            <p style="margin: 0 0 14px; color: #000000; font-size: 14px; line-height: 1.6;">Se já os submeteste nas últimas horas, por favor desconsidera esta mensagem.</p>
                        @elseif($isReturned)
                            @include('emails.partials.docs-deadline-notice', ['tier' => $tier, 'daysLeft' => $daysLeft, 'deadlineDate' => $deadlineDate, 'what' => 'enviares as correções'])
                            <p style="margin: 0 0 14px; color: #000000; font-size: 14px; line-height: 1.6;">Assim que recebermos os documentos corrigidos, a nossa equipa retoma a análise do teu processo.</p>
                            <p style="margin: 0 0 14px; color: #000000; font-size: 14px; line-height: 1.6;">Se já os enviaste nas últimas horas, por favor desconsidera esta mensagem.</p>
                        @elseif($tier === 'normal')
                            @include('emails.partials.docs-deadline-notice', ['tier' => $tier, 'daysLeft' => $daysLeft, 'deadlineDate' => $deadlineDate, 'what' => 'anexares os teus documentos'])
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
