@extends('emails.layouts.gold-email')

@php
    // LF-241. Até aqui a etapa "Crédito Aprovado" só disparava o alerta interno
    // (funding_stage_changed); o cliente ficava a saber pelo consultor. Este é o
    // email que lhe dá a notícia.
    //
    // Nomes resolvidos por relação/role, nunca por nome (há homónimos) — o mesmo
    // critério do funding-deeded-client: consultor responsável (atribuído →
    // criador) e Gestor(a) de Crédito da estrutura. array_unique evita repetir
    // a mesma pessoa quando o consultor é a própria gestora.
    $apProposal   = ($relatedModel ?? null) instanceof \App\Models\Proposal ? $relatedModel : null;
    $apConsultant = $apProposal?->responsibleConsultant()?->name;
    $apManager    = $apProposal?->responsibleCreditManager()?->name;
    $apNames      = array_values(array_unique(array_filter([$apConsultant, $apManager])));
    $apNumber     = $data['proposal_number'] ?? null;
@endphp

@section('title', 'Crédito aprovado')
@section('preheader', 'O banco aprovou o teu crédito. Falta apenas a escritura.')

@section('content')
    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Processo de Crédito</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 22px; font-weight: 900;">Temos boas notícias</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Crédito Aprovado</span>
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
                        <p style="margin: 0 0 12px; color: #000000; font-size: 17px; font-weight: bold;">Olá{{ !empty($data['client_name']) ? ', ' . $data['client_name'] : '' }}!</p>
                        <p style="margin: 0 0 14px; color: #000000; font-size: 14px; line-height: 1.6;">
                            O banco aprovou o teu pedido de crédito. É um passo grande e queremos ser os primeiros a dar-te os parabéns!
                        </p>
                        <p style="margin: 0 0 14px; color: #000000; font-size: 14px; line-height: 1.6;">
                            A partir de agora tratamos de preparar a <strong>escritura</strong> contigo. Vamos entrar em contacto para combinar os próximos passos e as datas — não precisas de fazer nada neste momento.
                        </p>
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">@if(count($apNames) === 2)Podes contar com <strong>{{ $apNames[0] }}</strong> e <strong>{{ $apNames[1] }}</strong> para o que precisares até lá.@elseif(count($apNames) === 1)Podes contar com <strong>{{ $apNames[0] }}</strong> para o que precisares até lá.@else A nossa equipa fica ao teu dispor para o que precisares até lá.@endif</p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ REFERÊNCIA DO PROCESSO ============ --}}
    @if($apNumber)
        <tr>
            <td align="center" style="padding: 22px 32px 0;">
                <p style="margin: 0; color: #000000; font-size: 13px; line-height: 1.6;">
                    Sempre que falares connosco sobre este assunto, indica a referência do teu processo:
                    <strong style="color: #E2A90C;">{{ $apNumber }}</strong>
                </p>
            </td>
        </tr>
    @endif

    {{-- ============ CARD DE DESPEDIDA ============ --}}
    <tr>
        <td style="padding: 24px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 16px;">
                <tr>
                    <td align="center" style="padding: 22px 28px;">
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">Obrigada pela confiança e até breve,<br>Equipa L&amp;F</p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    @include('emails.partials.social-follow')

    {{-- ============ NOTA DE AJUDA ============ --}}
    <tr>
        <td align="center" style="padding: 24px 32px 0;">
            <p style="margin: 0; color: #000000; font-size: 13px; font-weight: bold; line-height: 1.5;">Caso tenhas alguma dúvida sobre o teu processo, a nossa equipa poderá ajudar.</p>
        </td>
    </tr>

    @include('emails.partials.contact-pills')

    @include('emails.partials.rgpd-withdraw-footer')
@endsection
