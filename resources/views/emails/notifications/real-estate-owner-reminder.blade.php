@extends('emails.layouts.gold-email')
{{-- Real-estate footer and contacts, not the credit ones. --}}
@php
    $emailBrand = 'real_estate';
@endphp

@section('title', 'Lembrete do teu processo de imobiliário')
@section('preheader', 'O processo do teu imóvel aguarda a tua ação.')

@section('content')
    @php
        $items = $data['pending_items'] ?? [];
        $signingUrl = $data['signing_url'] ?? null;
        $contractUrl = $data['contract_url'] ?? null;
        $documentsUrl = $data['documents_url'] ?? null;
    @endphp

    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Imobiliário</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 22px; font-weight: 900;">O teu processo aguarda a tua</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Ação</span>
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
                        <p style="margin: 0 0 12px; font-size: 17px; font-weight: bold;">Olá{{ !empty($data['client_name']) ? ', ' . $data['client_name'] : '' }}!</p>
                        <p style="margin: 0 0 12px;">
                            O processo de mediação do teu imóvel
                            @if(!empty($data['property_label']))(<strong>{{ $data['property_label'] }}</strong>)@endif
                            está na etapa <strong>{{ $data['stage'] ?? '' }}</strong> e precisa de ti para continuar:
                        </p>
                        @if(count($items))
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                                @foreach($items as $item)
                                    <tr>
                                        <td width="18" style="vertical-align: top; color: #E2A90C; font-weight: 900;">&bull;</td>
                                        <td style="padding-bottom: 6px;">{{ $item }}</td>
                                    </tr>
                                @endforeach
                            </table>
                        @else
                            <p style="margin: 0;">O teu consultor entrará em contacto contigo com os próximos passos.</p>
                        @endif
                        @if(!empty($data['consultant_name']))
                            <p style="margin: 12px 0 0; color: #555555; font-size: 13px;">O teu consultor: <strong>{{ $data['consultant_name'] }}</strong>@if(!empty($data['consultant_phone'])) · {{ $data['consultant_phone'] }}@endif</p>
                        @endif
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    @if($signingUrl)
        <tr>
            <td align="center" style="padding: 26px 32px 0;">
                <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                    <tr>
                        <td style="background-color: #E2A90C; border-radius: 30px;">
                            <a href="{{ $signingUrl }}" style="display: inline-block; padding: 14px 30px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Autorizar Tratamento de Dados</a>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    @endif

    {{-- The contract is only asked for after the RGPD is signed, so the two
         buttons never appear together: the owner always has exactly one thing
         to do, and the email points at it. --}}
    @if($contractUrl)
        <tr>
            <td align="center" style="padding: 26px 32px 0;">
                <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                    <tr>
                        <td style="background-color: #E2A90C; border-radius: 30px;">
                            <a href="{{ $contractUrl }}" style="display: inline-block; padding: 14px 30px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Ver e Enviar o Contrato</a>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    @endif

    {{-- «Requisição de Documentos»: the link where the owner sends what the
         list above names (LF-100242, 23/09/2026). --}}
    @if($documentsUrl)
        <tr>
            <td align="center" style="padding: 26px 32px 0;">
                <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                    <tr>
                        <td style="background-color: #E2A90C; border-radius: 30px;">
                            <a href="{{ $documentsUrl }}" style="display: inline-block; padding: 14px 30px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Enviar Documentos</a>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    @endif

    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <p style="margin: 0; color: #555555; font-size: 13px; line-height: 1.6;">Se já trataste disto nas últimas horas, por favor desconsidera esta mensagem.</p>
        </td>
    </tr>

    @include('emails.partials.help-contacts', ['helpIntro' => 'Caso tenhas alguma dúvida, a nossa equipa poderá ajudar.'])

    <tr>
        <td align="center" style="padding: 22px 32px 0;">
            <p style="margin: 0; color: #E2A90C; font-size: 11px; line-height: 1.5;">| Este email foi gerado <strong>automaticamente</strong>. |</p>
        </td>
    </tr>
    {{-- LF-252: a retirada do consentimento em todos os emails ao cliente. --}}
    @include('emails.partials.rgpd-withdraw-footer')
@endsection
