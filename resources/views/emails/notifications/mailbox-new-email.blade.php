@extends('emails.layouts.gold-email')

@php($count = (int) ($data['count'] ?? 1))
@section('title', $count > 1 ? $count . ' emails novos na tua caixa' : 'Email novo na tua caixa')
@section('preheader', 'Abre Email na plataforma para os leres e responderes.')

@section('content')
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Email</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">{{ $count > 1 ? $count . ' emails novos na tua caixa' : 'Email novo na tua caixa' }}</p>
        </td>
    </tr>

    <tr>
        <td style="padding: 28px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #FFF4D6; border-radius: 16px;">
                <tr>
                    <td style="padding: 22px 28px;">
                        {{-- Remetente e assunto, nunca o texto do email (LF-100454). --}}
                        @foreach(($data['items'] ?? []) as $item)
                            <p style="margin: 0 0 8px; color: #000000; font-size: 14px; line-height: 1.5;">
                                <strong>{{ $item['from'] ?? '' }}</strong>@if(($item['count'] ?? 1) > 1) ({{ $item['count'] }})@endif<br>
                                {{ $item['subject'] ?? '' }}
                            </p>
                        @endforeach
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    <tr>
        <td style="padding: 18px 32px 28px;">
            <p style="margin: 0; color: #4A4A4A; font-size: 13px; line-height: 1.7;">
                Abre <strong>Email</strong> na plataforma (o ícone do envelope, no topo) para os leres e responderes.
            </p>
        </td>
    </tr>
@endsection
