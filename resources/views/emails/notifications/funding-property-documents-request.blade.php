@extends('emails.layouts.gold-email')

{{-- LF-1460 — pedido dos documentos do imóvel para a avaliação bancária.
     Estrutura e estilo do funding-documents-request (e do bloco «imóvel» do
     #220, LF-275); não há desenho no XD para este email (verificado a 03/10). --}}

@section('title', 'Documentos do imóvel')
@section('preheader', 'Para o banco pedir a avaliação do imóvel, precisamos dos documentos abaixo.')

@section('content')
    @php
        $uploadUrl = $data['upload_url'] ?? '#';
        $documents = (!empty($data['documents']) && is_array($data['documents'])) ? $data['documents'] : [];
        $bankName  = trim((string) ($data['bank_name'] ?? ''));
    @endphp

    {{-- ============ TÍTULO + PILL ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Documentos do Imóvel</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Documentos necessários para a</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">Avaliação do Imóvel</span>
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
                            @if($bankName !== '')
                                Obrigado por escolheres o <strong>{{ $bankName }}</strong>. Para o banco pedir a avaliação do imóvel, precisamos que nos envies os documentos do imóvel abaixo.
                            @else
                                Para o banco pedir a avaliação do imóvel, precisamos que nos envies os documentos do imóvel abaixo.
                            @endif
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
                                            <p style="margin: 0; color: #000000; font-size: 14px; font-weight: bold;">{{ $doc['title'] ?? '' }}@if(isset($doc['is_required']) && !$doc['is_required']) <span style="font-weight: normal; font-size: 12px;">(se existir)</span>@endif</p>
                                            @if(!empty($doc['subtitle']))
                                                <p style="margin: 3px 0 0; color: #000000; font-size: 12px;">{{ $doc['subtitle'] }}</p>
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

    {{-- ============ NOTA DE AJUDA ============ --}}
    <tr>
        <td align="center" style="padding: 16px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 13px; line-height: 1.5;">
                Usa o mesmo link dos teus documentos: os do imóvel têm uma secção própria, «Imóvel». Caso tenhas alguma dúvida na obtenção dos documentos, a nossa equipa pode ajudar.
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
                        <a href="{{ $uploadUrl }}" style="display: inline-block; padding: 14px 32px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Enviar documentos do imóvel</a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ LINK DE FALLBACK ============ --}}
    <tr>
        <td align="center" style="padding: 18px 32px 0;">
            <p style="margin: 0 0 10px; color: #000000; font-size: 13px; font-weight: bold;">Se o botão não funcionar, utiliza o link abaixo:</p>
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
