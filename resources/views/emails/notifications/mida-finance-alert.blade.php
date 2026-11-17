@extends('emails.layouts.gold-email')

@section('title', 'Limite financeiro da Mida')
@section('preheader', 'Preparação de aviso financeiro; entrega desativada.')

@section('content')
<tr><td style="padding: 24px 32px;">
    <p>Limite {{ ($data['status'] ?? null) === 'reached' ? 'atingido' : 'ultrapassado' }}.</p>
    <p>Base: {{ ($data['basis'] ?? null) === 'invoiced' ? 'Faturado' : 'Estimado' }}.
        {{ $data['amount'] ?? 'Desconhecido' }} / {{ $data['threshold'] ?? 'Desconhecido' }} {{ $data['currency'] ?? '' }}.</p>
    <p>Período UTC: {{ $data['from'] ?? 'Desconhecido' }} a {{ $data['until'] ?? 'Desconhecido' }} (fim exclusivo).</p>
    @if($data['incomplete'] ?? false)<p>Base incompleta; o subtotal conhecido não representa o custo total.</p>@endif
    <p>Entrega desativada até aprovação operacional. Dados financeiros sintéticos.</p>
</td></tr>
@endsection
