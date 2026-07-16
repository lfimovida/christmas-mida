@extends('emails.layouts.gold-email')

@php
    // Mesmo layout XD para os três estados terminais: Descontinuado, Recusado
    // (RGPD) e Cancelado. O motivo é opcional (cancel_reason) — quando não
    // existe, a frase "Esta ação deveu-se a ..." é omitida.
    $newStage = $data['new_stage'] ?? '';
    $status   = $newStage === 'Descontinuado'
        ? 'Descontinuado'
        : (str_starts_with($newStage, 'Recusado') ? 'Recusado' : 'Cancelado');
    $reason   = $data['cancel_reason'] ?? null;
@endphp

@section('title', 'Financiamento ' . mb_strtolower($status))
@section('preheader', 'O teu financiamento foi ' . mb_strtolower($status) . '.')

@section('content')
    @include('emails.partials.funding-terminated-body', ['status' => $status, 'reason' => $reason])

    @include('emails.partials.rgpd-withdraw-footer')
@endsection
