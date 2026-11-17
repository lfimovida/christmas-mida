@extends('emails.layouts.gold-email')

{{-- LF-1560 (fatia 2) / LF-1628 — o email ao titular quando termina uma sessão
     do «Obter automaticamente»: o que entrou no processo (já submetido à
     equipa), o que tem de carregar à mão, as horas de entrada e saída do
     portal e se o acesso foi encerrado. Um por sessão, em qualquer desfecho
     (obtido, parcial, cancelado, expirado, recusado). Registo formal (André,
     Q4 a). TEXTO PROVISÓRIO: aguarda o OK do André. --}}

@section('title', !empty($data['access_closed']) ? 'Documentos do portal: acesso encerrado' : 'Documentos do portal: sessão terminada')
@section('preheader', 'O resultado da obtenção automática dos seus documentos e a confirmação do fecho do acesso ao portal.')

@section('content')
    @php
        $obtained = (!empty($data['obtained_documents']) && is_array($data['obtained_documents'])) ? $data['obtained_documents'] : [];
        $failed = (!empty($data['failed_documents']) && is_array($data['failed_documents'])) ? $data['failed_documents'] : [];
        $portalIn = $data['portal_in'] ?? 'no portal';
        $outcome = $data['outcome'] ?? (count($obtained) ? (count($failed) ? 'partial' : 'done') : 'none');
        $closedAt = $data['closed_at'] ?? null;
        $reason = $data['reason_label'] ?? null;
        $ref = $data['proposal_number'] ?? (isset($data['proposal_id']) ? '#' . $data['proposal_id'] : null);
        $accessClosed = !empty($data['access_closed']);
        $canUpload = $data['can_upload'] ?? ($outcome !== 'refused');
        $at = $closedAt ? " às {$closedAt}" : '';
        $entry = !empty($data['entered_at']) ? "Entrada no portal: {$data['entered_at']}. " : '';

        $intro = "Informamos que a sessão de obtenção automática de documentos {$portalIn}" . ($ref ? ", relativa ao processo {$ref}," : '') . ' foi concluída.';
        $summary = match ($outcome) {
            // «Saída» only when the service reported it; otherwise just when the session ended
            'done', 'partial' => trim($entry . ($closedAt ? (($data['browser_confirmed'] ?? true) ? "Saída do portal: {$closedAt}." : "Fim da sessão: {$closedAt}.") : '')),
            'cancelled' => "A sessão foi cancelada a seu pedido{$at}. Não foi obtido nenhum documento.",
            'refused' => $entry . "A sessão terminou{$at}. Os documentos não foram integrados no processo" . ($reason ? ": {$reason}" : '') . '.',
            default => $entry . "A sessão terminou{$at} sem que fosse possível obter os documentos" . ($reason ? " ({$reason})" : '') . '.',
        };
        // the service confirmed the browser's end (a `closed` came) or not (the platform closed the session itself)
        $browserGone = $data['browser_confirmed'] ?? true;
        $closure = match (true) {
            $accessClosed => 'Confirmamos que o acesso ao portal foi encerrado: a sessão no portal foi terminada e o navegador seguro utilizado foi eliminado.',
            $browserGone => "O navegador seguro utilizado foi eliminado{$at}. Por precaução, recomendamos que termine a sessão no portal, caso ainda esteja ativa.",
            default => 'O navegador seguro utilizado é eliminado automaticamente, no máximo 20 minutos depois de a sessão ter sido aberta. Por precaução, recomendamos que termine a sessão no portal, caso ainda esteja ativa.',
        };
    @endphp

    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Documentos</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">{{ $accessClosed ? 'Acesso ao portal encerrado' : 'Sessão no portal terminada' }}</p>
        </td>
    </tr>

    <tr>
        <td style="padding: 20px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 16px;">
                <tr>
                    <td style="padding: 26px 28px; color: #000000; font-size: 14px; line-height: 1.6;">
                        <p style="margin: 0 0 12px; font-size: 16px; font-weight: bold;">Exmo.(a) Senhor(a){{ !empty($data['client_name']) ? ' ' . $data['client_name'] : '' }},</p>
                        <p style="margin: 0 0 12px;">{{ $intro }}</p>
                        <p style="margin: 0 0 12px;">{{ $summary }}</p>
                        <p style="margin: 0;">{{ $closure }}</p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    @if(count($obtained) || (count($failed) && $canUpload))
        <tr>
            <td style="padding: 14px 32px 0;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E6E6E6; border-radius: 12px;">
                    <tr>
                        <td style="padding: 16px 20px; color: #000000; font-size: 13px; line-height: 1.7;">
                            @if(count($obtained))
                                <p style="margin: 0 0 6px; font-weight: bold;">Documentos obtidos e já entregues à nossa equipa de crédito:</p>
                                @foreach($obtained as $line)
                                    ✅ {{ $line }}<br>
                                @endforeach
                            @endif
                            @if(count($failed) && $canUpload)
                                <p style="margin: {{ count($obtained) ? '12px' : '0' }} 0 6px; font-weight: bold;">Documentos que não foi possível obter e que solicitamos que carregue na página do pedido de documentos:</p>
                                @foreach($failed as $line)
                                    ⚠️ {{ $line }}<br>
                                @endforeach
                            @endif
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    @endif

    @if(!empty($data['docs_url']) && count($failed) && $canUpload)
        <tr>
            <td align="center" style="padding: 22px 32px 0;">
                <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                    <tr>
                        <td style="background-color: #E2A90C; border-radius: 30px;">
                            <a href="{{ $data['docs_url'] }}" style="display: inline-block; padding: 14px 32px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Carregar os documentos em falta</a>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    @endif

    <tr>
        <td align="center" style="padding: 20px 32px 0;">
            <p style="margin: 0 0 8px; color: #555555; font-size: 12px; line-height: 1.6;">
                A sua palavra-passe e os códigos de confirmação não foram vistos nem guardados pela L&amp;F.
            </p>
            <p style="margin: 0; color: #000000; font-size: 13px; line-height: 1.6;">Com os melhores cumprimentos,<br>A equipa L&amp;F</p>
        </td>
    </tr>
@endsection
