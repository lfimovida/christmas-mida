<!doctype html>
<html lang="pt-PT">
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8">
    <style>
        @page { margin: 72px 56px 58px; }
        body { font-family: DejaVu Sans, sans-serif; color: #333333; font-size: 10.5pt; line-height: 1.45; }
        header { position: fixed; top: -48px; left: 0; right: 0; font-size: 9pt; border-bottom: 2px solid #EAB849; padding-bottom: 8px; }
        h1 { font-size: 20pt; margin: 0 0 8px; }
        h2 { font-size: 13pt; border-bottom: 1px solid #EAB849; padding-bottom: 4px; margin-top: 20px; page-break-after: avoid; }
        .meta { color: #616161; font-size: 9pt; }
        .minutes h1 { font-size: 14pt; margin-top: 20px; }
        .notice { background: #fff8e8; border-left: 3px solid #EAB849; padding: 10px 12px; font-size: 9pt; margin: 16px 0; }
        .utterance { border-bottom: 1px solid #d8d8d8; margin-bottom: 12px; padding-bottom: 8px; }
        .speaker { font-size: 9pt; color: #616161; margin-bottom: 4px; page-break-after: avoid; }
        .speech { margin-top: 0; white-space: pre-line; word-wrap: break-word; }
    </style>
</head>
<body>
    <header>LF Seguros · Reunião da Mida</header>
    <h1>{{ $kind === 'minutes' ? 'Ata da reunião' : 'Transcrição da reunião' }}</h1>
    <p class="meta">{{ $meeting->title ?: 'Reunião' }}<br>
        {{ $meeting->started_at ? 'Início da reunião:' : 'Pedido criado em:' }} {{ ($meeting->started_at ?? $meeting->created_at)?->timezone('Europe/Lisbon')->format('d/m/Y H:i') ?? 'Por confirmar' }}
    </p>
    @if($meeting->participants)
        <p class="meta">Nomes comunicados pela fonte da reunião: {{ implode(', ', $meeting->participants) }}. A identidade das pessoas não foi verificada.</p>
    @endif
    @if($warnings)
        <div class="notice"><strong>Conteúdo recebido para revisão</strong><ul>@foreach($warnings as $warning)<li>{{ $warning }}</li>@endforeach</ul></div>
    @endif
    @if($kind === 'minutes')
        <div class="minutes">{!! $markdown !!}</div>
    @else
        <h2>Transcrição cronológica</h2>
        @forelse($transcript as $row)
            <div class="utterance"><p class="speaker">{{ $row['time'] }} · <strong>{{ $row['speaker'] }}</strong></p><p class="speech">{{ $row['text'] }}</p></div>
        @empty
            <p>Não existem intervenções transcritas nesta fonte.</p>
        @endforelse
    @endif
</body>
</html>
