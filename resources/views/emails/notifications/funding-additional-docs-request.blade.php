@extends('emails.layouts.gold-email')

{{-- LF-1101 — a gestora acrescentou ao processo pedidos de documentos
     opcionais («Outros documentos»). Um email por gravação, com a lista toda e
     o mesmo link da página de documentos. Estrutura do
     funding-property-documents-request (família gold). --}}

@section('title', 'Documentação adicional')
@section('preheader', 'A sua gestora solicitou documentação adicional para o seu processo.')

@section('content')
    @php
        $uploadUrl = $data['upload_url'] ?? '#';
        $documents = (!empty($data['documents']) && is_array($data['documents'])) ? $data['documents'] : [];
        $titles = implode(', ', array_filter(array_map(fn ($d) => trim((string) ($d['title'] ?? '')), $documents)));
        // LF-1792 — pedidos com um formulário para descarregar e assinar (o
        // ficheiro fica na página do cliente, nunca vai anexado).
        $withTemplate = array_values(array_filter($documents, fn ($d) => !empty($d['has_template'])));
    @endphp

    {{-- ============ TÍTULO + PILL ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Outros Documentos</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">A sua gestora solicitou</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Documentação adicional</span>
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
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                            A sua gestora solicitou documentação adicional: <strong>{{ $titles }}</strong>. Estes documentos são opcionais e ajudam-nos a apresentar o seu processo aos bancos.
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ LISTA DE DOCUMENTOS ============ --}}
    @if(count($documents))
        <tr>
            <td style="padding: 22px 32px 0;">
                @foreach($documents as $i => $doc)
                    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin-bottom: 10px;">
                        <tr>
                            <td width="46" style="vertical-align: middle; text-align: center;">
                                <span style="font-size: 30px; font-weight: 900; color: #000000;">{{ $i + 1 }}</span>
                            </td>
                            <td style="vertical-align: middle;">
                                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E2A90C; border-radius: 12px;">
                                    <tr>
                                        <td style="padding: 12px 18px;">
                                            <p style="margin: 0; color: #000000; font-size: 14px; font-weight: bold;">{{ $doc['title'] ?? '' }} <span style="font-weight: normal; font-size: 12px;">(opcional)</span></p>
                                            @if(!empty($doc['has_template']))
                                                <p style="margin: 4px 0 0; color: #000000; font-size: 12px;">Tem um formulário para descarregar, assinar e carregar.</p>
                                            @endif
                                        </td>
                                    </tr>
                                </table>
                            </td>
                        </tr>
                    </table>
                @endforeach
            </td>
        </tr>
    @endif

    {{-- ============ FORMULÁRIO PARA ASSINAR (LF-1792) ============ --}}
    @if(count($withTemplate))
        <tr>
            <td style="padding: 16px 32px 0;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 12px;">
                    <tr>
                        <td style="padding: 14px 18px;">
                            <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                                {{ count($withTemplate) === 1 ? 'Há um formulário' : 'Há formulários' }} para descarregar e assinar: abra a página dos seus documentos, carregue em <strong>«Descarregar formulário»</strong>, assine e carregue o documento assinado no mesmo pedido.
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    @endif

    {{-- ============ NOTA DE AJUDA ============ --}}
    <tr>
        <td align="center" style="padding: 16px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 13px; line-height: 1.5;">
                Utilize o mesmo link dos seus documentos: os pedidos novos aparecem na lista, marcados como opcionais. Caso tenha alguma dúvida, a nossa equipa pode ajudar.
            </p>
        </td>
    </tr>

    {{-- LF-100646: uma cópia interna nunca leva o link pessoal do cliente. --}}
    @if(empty($data['client_link_removed']))
    {{-- ============ BOTÃO ============ --}}
    <tr>
        <td align="center" style="padding: 22px 32px 0;">
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px;">
                        <a href="{{ $uploadUrl }}" style="display: inline-block; padding: 14px 32px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Enviar documentos</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ LINK DE FALLBACK ============ --}}
    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <p style="margin: 0 0 10px; color: #000000; font-size: 13px; font-weight: bold;">Se o botão não funcionar, utilize o link abaixo:</p>
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 12px;">
                <tr>
                    <td style="padding: 10px 14px; vertical-align: middle;">
                        <a href="{{ $uploadUrl }}" style="color: #555555; font-size: 12px; text-decoration: none; word-break: break-all;">{{ $uploadUrl }}</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
    @else
        @include('emails.partials.internal-copy-no-link')
    @endif

    @include('emails.partials.rgpd-withdraw-footer')
@endsection
