@extends('emails.layouts.gold-email')

{{--
    LF-100307 — uma mensagem por consultor por sincronização RVS, com a lista
    das apólices que entraram em risco nessa sincronização ($data['policies']).
    Sem contactos do cliente: só o nome do tomador que a Real Vida escreve.
--}}
@php
    $policies = $data['policies'] ?? [[
        'policy_number' => $data['policy_number'] ?? null,
        'holder_name'   => $data['holder_name'] ?? null,
        'report_label'  => $data['status_label'] ?? null,
        'days_overdue'  => $data['days_overdue'] ?? 0,
        'amount'        => null,
    ]];
    $count = count($policies);
    $intro = $count === 1
        ? 'Uma apólice da sua carteira entrou em risco de cancelamento na última sincronização com a Real Vida.'
        : "{$count} apólices da sua carteira entraram em risco de cancelamento na última sincronização com a Real Vida.";
    $link = !empty($data['url']) ? url($data['url']) : route('reminders.at-risk');

    // LF-100330: os destinatários vêm de Admin → Definições de Email, por isso
    // o email pode chegar a quem não é o dono da carteira (um papel, um
    // endereço, o superior). Para esses, o texto diz de quem é a carteira.
    $ownerId = $data['owner_user_id'] ?? null;
    $isCopy = $ownerId !== null
        && ! (($notifiable ?? null) instanceof \App\Models\User && (int) $notifiable->id === (int) $ownerId);
    if ($isCopy) {
        $who = $data['owner_name'] ?? 'um consultor';
        $intro = $count === 1
            ? "Uma apólice da carteira de {$who} entrou em risco de cancelamento na última sincronização com a Real Vida."
            : "{$count} apólices da carteira de {$who} entraram em risco de cancelamento na última sincronização com a Real Vida.";
    }

    // Revisão do PR #400: com os destinatários do Admin (papel ou «incluir
    // superior»), a cópia pode chegar a um coordenador — e os coordenadores
    // não veem o cliente das carteiras dos outros (ClientContactVisibility::
    // NEVER_ROLES, LF-100324). Para eles vai só o número da apólice.
    // LF-100353 — o dono vê os seus clientes seja qual for o cargo: a mesma
    // função que a lista «Apólices em Risco» usa linha a linha.
    $hideClient = \App\Notifications\PolicyPaymentAtRiskNotification::hidesClientFrom($notifiable ?? null, $data);
@endphp

@section('title', 'Apólices em Risco')
@section('preheader', $intro)

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Apólices</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">{{ $count === 1 ? 'Apólice em Risco de Cancelamento' : 'Apólices em Risco de Cancelamento' }}</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">{{ $count === 1 ? 'Em Risco' : $count . ' em risco' }}</span>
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
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">{{ $intro }}</p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ LISTA ============ --}}
    @foreach($policies as $p)
    <tr>
        <td style="padding: 12px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #D0342C; border-radius: 12px;">
                <tr>
                    <td style="padding: 12px 20px; color: #000000; font-size: 13px; line-height: 1.7;">
                        <strong>Apólice:</strong> {{ $p['policy_number'] ?? 'N/A' }}<br>
                        @if(!$hideClient && !empty($p['holder_name']))
                        <strong>Cliente:</strong> {{ $p['holder_name'] }}<br>
                        @endif
                        @if(!empty($p['report_label']))
                        <strong>Situação:</strong> {{ $p['report_label'] }}<br>
                        @endif
                        @if(($p['days_overdue'] ?? 0) > 0)
                        <strong>Dias em atraso:</strong> {{ $p['days_overdue'] }}<br>
                        @endif
                        @if(($p['amount'] ?? null) !== null)
                        <strong>Valor:</strong> {{ number_format((float) $p['amount'], 2, ',', '.') }} €
                        @endif
                    </td>
                </tr>
            </table>
        </td>
    </tr>
    @endforeach

    {{-- ============ BOTÃO ============ --}}
    <tr>
        <td align="center" style="padding: 24px 32px 0;">
            <a href="{{ $link }}" style="background-color: #000000; color: #FFFFFF; padding: 12px 30px; text-decoration: none; border-radius: 25px; font-weight: bold; display: inline-block;">
                {{ $count === 1 ? 'Ver a apólice' : 'Ver as apólices em risco' }}
            </a>
        </td>
    </tr>

    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 12px; line-height: 1.5;">Esta mensagem foi gerada automaticamente pelo sistema de lembretes.</p>
        </td>
    </tr>
@endsection
