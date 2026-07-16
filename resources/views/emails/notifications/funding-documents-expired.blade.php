@extends('emails.layouts.gold-email')

@php
    // Estado + motivo são variáveis para o template servir vários fins de processo
    // (documentos expirados = "Cancelado"; RGPD = "Recusado"; manual = "Descontinuado").
    $status      = $data['status_label'] ?? 'Cancelado';
    $windowDays  = $data['window_days'] ?? 30;
    $requestedAt = $data['requested_at'] ?? null;
    $reason      = $data['reason']
        ?? ('não termos recebido os documentos necessários à análise no prazo de ' . $windowDays . ' dias'
            . ($requestedAt ? ' (pedido enviado a ' . $requestedAt . ')' : ''));
@endphp

@section('title', 'Financiamento ' . mb_strtolower($status))
@section('preheader', 'O teu financiamento foi ' . mb_strtolower($status) . '.')

@section('content')
    @include('emails.partials.funding-terminated-body', ['status' => $status, 'reason' => $reason])

    @include('emails.partials.rgpd-withdraw-footer')
@endsection
