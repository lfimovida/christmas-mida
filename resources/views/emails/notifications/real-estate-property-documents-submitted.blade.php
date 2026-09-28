@extends('emails.layouts.gold-email')
{{-- Real-estate footer and contacts, not the credit ones. --}}
@php
    $emailBrand = 'real_estate';
@endphp

@section('title', 'Documentos por validar')
@section('preheader', 'O proprietário submeteu documentos do imóvel para validares.')

@section('content')
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Imobiliário</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Documentos do imóvel</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Por validar</span>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    <tr>
        <td style="padding: 28px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 16px;">
                <tr>
                    <td style="padding: 26px 28px; color: #000000; font-size: 14px; line-height: 1.7;">
                        O proprietário <strong>{{ $data['client_name'] ?? '' }}</strong> submeteu documentos do imóvel. Abre o processo para os aceitar ou rejeitar — só contam para a checklist depois de os aceitares.
                        @if(!empty($data['submitted']))
                            <br><br><strong>Submetidos agora:</strong>
                            @foreach($data['submitted'] as $title)
                                <br>• {{ $title }}
                            @endforeach
                        @endif
                        @if(!empty($data['still_missing']))
                            <br><br><strong>Ainda em falta:</strong> {{ implode(', ', $data['still_missing']) }}
                        @endif
                        <br><br>
                        @if(!empty($data['process_number']))<strong>Processo:</strong> {{ $data['process_number'] }}<br>@endif
                        @if(!empty($data['property_label']))<strong>Imóvel:</strong> {{ $data['property_label'] }}<br>@endif
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    @if(!empty($data['detail_url']))
        <tr>
            <td align="center" style="padding: 22px 32px 0;">
                <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                    <tr>
                        <td style="background-color: #E2A90C; border-radius: 30px;">
                            <a href="{{ $data['detail_url'] }}" style="display: inline-block; padding: 14px 30px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Abrir o processo</a>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    @endif
@endsection
