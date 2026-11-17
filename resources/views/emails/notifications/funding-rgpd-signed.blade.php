@extends('emails.layouts.gold-email')

@section('title', 'RGPD assinado')
@section('preheader', !empty($data['documents_paused'])
    ? 'Todos os ' . (!empty($data['company_name']) ? 'sócios-gerentes' : 'titulares') . ' assinaram o RGPD — o processo aguarda o próximo passo da gestão de crédito.'
    : 'Todos os titulares assinaram o RGPD — o processo avançou para o pedido de documentos.')

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Financiamento</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Consentimento</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">RGPD assinado</span>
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
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                            {{-- Documents paused on Documentos Exigidos: nothing moved on by itself. --}}
                            @if(!empty($data['documents_paused']))
                                Todos os {{ !empty($data['company_name']) ? 'sócios-gerentes' : 'titulares' }}{!! !empty($data['company_name']) ? ' de <strong>' . e($data['company_name']) . '</strong>' : '' !!} assinaram
                                o consentimento <strong>RGPD</strong>. O pedido de documentos deste tipo de financiamento está em pausa, por isso
                                nenhum pedido foi enviado: o processo fica em <strong>RGPD enviado</strong> até decidires o próximo passo.
                            @else
                            @if(!empty($data['client_name']))<strong>{{ $data['client_name'] }}</strong> e os restantes titulares assinaram @else Todos os titulares assinaram @endif
                            o consentimento <strong>RGPD</strong>. O processo avançou automaticamente para <strong>Documentos requisitados</strong> e o cliente já recebeu o pedido de documentos.
                            @endif
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ DETALHES ============ --}}
    @if(!empty($data['proposal_id']) || !empty($data['financing_type']) || !empty($data['signed_at_formatted']))
        <tr>
            <td style="padding: 14px 32px 0;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E6E6E6; border-radius: 12px;">
                    <tr>
                        <td style="padding: 16px 20px; color: #000000; font-size: 13px; line-height: 1.7;">
                            @if(!empty($data['proposal_number']) || !empty($data['proposal_id']))<strong>Nº da Proposta:</strong> {{ !empty($data['proposal_number']) ? $data['proposal_number'] : '#'.$data['proposal_id'] }}<br>@endif
                            @include('emails.partials.consultant-info')
                            @if(!empty($data['financing_type']))<strong>Tipo:</strong> {{ $data['financing_type'] }}<br>@endif
                            @if(!empty($data['signed_at_formatted']))<strong>Assinado em:</strong> {{ $data['signed_at_formatted'] }}@endif
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    @endif

    {{-- ============ NOTA DE ESTADO ============ --}}
    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 13px; line-height: 1.6;">
                @if(!empty($data['documents_paused']))
                    O pedido de documentos deste tipo está em pausa (Administração → Documentos Exigidos).
                @else
                Aguarda-se agora que o cliente submeta os documentos pedidos. Vais receber nova notificação assim que isso acontecer.
                @endif
            </p>
        </td>
    </tr>

    {{-- ============ BOTÃO ============ --}}
    @if(!empty($data['proposal_detail_url']))
        <tr>
            <td align="center" style="padding: 22px 32px 0;">
                <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                    <tr>
                        <td style="background-color: #E2A90C; border-radius: 30px;">
                            <a href="{{ $data['proposal_detail_url'] }}" style="display: inline-block; padding: 14px 32px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Ver detalhe da proposta</a>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    @endif
@endsection
