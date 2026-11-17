@extends('emails.layouts.gold-email')
{{-- Real-estate footer and contacts, not the credit ones. --}}
@php
    $emailBrand = 'real_estate';
@endphp

@php
    // LF-252: o proprietário retirou o consentimento depois de assinar.
    $withdrawn = !empty($data['withdrawn']);
@endphp
@section('title', $withdrawn ? 'RGPD retirado' : (!empty($data['rejected']) ? 'RGPD recusado' : 'RGPD assinado'))
@section('preheader', $withdrawn ? 'O proprietário retirou o consentimento RGPD.' : (!empty($data['rejected']) ? 'O proprietário recusou o consentimento RGPD.' : 'O proprietário assinou o consentimento RGPD.'))

@section('content')
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Imobiliário</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Consentimento</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">{{ $withdrawn ? 'RGPD retirado' : (!empty($data['rejected']) ? 'RGPD recusado' : 'RGPD assinado') }}</span>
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
                        @if($withdrawn)
                            O proprietário <strong>{{ $data['client_name'] ?? '' }}</strong> <strong>retirou</strong> o consentimento RGPD que tinha dado. O marketing já parou. Cabe-te tratar da eliminação dos dados dele que o contrato de angariação, o CPCV ou a lei não obriguem a guardar, e responder-lhe no prazo de um mês.
                        @elseif(!empty($data['rejected']))
                            O proprietário <strong>{{ $data['client_name'] ?? '' }}</strong> recusou o consentimento RGPD na página pública. O processo passou a <strong>Recusado</strong>.
                        @else
                            O proprietário <strong>{{ $data['client_name'] ?? '' }}</strong> assinou o consentimento RGPD. Falta apenas o contrato de angariação assinado para o processo poder avançar.
                        @endif
                        <br><br>
                        @if(!empty($data['process_number']))<strong>Processo:</strong> {{ $data['process_number'] }}<br>@endif
                        @if(!empty($data['property_label']))<strong>Imóvel:</strong> {{ $data['property_label'] }}<br>@endif
                        @if(!empty($data['signed_at_formatted']))<strong>Em:</strong> {{ $data['signed_at_formatted'] }}@endif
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
