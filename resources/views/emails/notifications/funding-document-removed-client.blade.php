@extends('emails.layouts.gold-email')

@section('title', 'Documento a reenviar')
@section('preheader', 'Um documento que já tinhas submetido foi removido e precisa de ser enviado novamente.')

@section('content')
    @php
        $financingType = \App\Support\FinancingType::labelOrGeneric($data['financing_type'] ?? null, 'Financiamento');
        $uploadUrl     = $data['upload_url'] ?? null;
        $documentLabel = $data['document_label'] ?? 'um documento';
    @endphp

    {{-- ============ TÍTULO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">{{ $financingType }}</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Documentação</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">A reenviar</span>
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
                            Um documento que já tinhas submetido foi removido do teu processo pela nossa equipa
                            e precisa de ser enviado novamente para continuarmos com a análise.
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    {{-- ============ DOCUMENTO ============ --}}
    <tr>
        <td style="padding: 14px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E2A90C; border-radius: 12px;">
                <tr>
                    <td style="padding: 16px 20px;">
                        <p style="margin: 0 0 8px; font-size: 12px; color: #E2A90C; font-weight: 900; text-transform: uppercase;">Documento a reenviar</p>
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">{{ $documentLabel }}</p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    @if($uploadUrl)
        {{-- ============ INSTRUÇÕES ============ --}}
        <tr>
            <td align="center" style="padding: 20px 32px 0;">
                <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                    Acede novamente à página de documentos, carrega o ficheiro em falta e clica em <strong>"Submeter novos documentos"</strong>.
                </p>
            </td>
        </tr>

        {{-- ============ BOTÃO ============ --}}
        <tr>
            <td align="center" style="padding: 22px 32px 0;">
                <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                    <tr>
                        <td style="background-color: #E2A90C; border-radius: 30px;">
                            <a href="{{ $uploadUrl }}" style="display: inline-block; padding: 14px 32px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Reenviar documento</a>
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
                        <td width="40" align="center" style="padding: 10px 0 10px 14px; vertical-align: middle;">
                            <a href="{{ route('public.copy-link', ['url' => $uploadUrl]) }}" target="_blank" rel="noopener noreferrer" style="display: block;">
                                <img src="{{ asset('img/email/copy.png') }}" alt="Copiar link" width="20" style="display: block; width: 20px; height: auto; border: 0;">
                            </a>
                        </td>
                        <td style="padding: 10px 14px; vertical-align: middle;">
                            <a href="{{ $uploadUrl }}" style="color: #555555; font-size: 12px; text-decoration: none; word-break: break-all;">{{ $uploadUrl }}</a>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    @else
        {{-- Sem link de upload aberto (ex.: processo já noutra fase): pede contacto com o consultor. --}}
        <tr>
            <td align="center" style="padding: 20px 32px 0;">
                <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                    Contacta o consultor responsável pelo teu processo para reenviares este documento.
                </p>
            </td>
        </tr>
    @endif

    {{-- ============ AJUDA ============ --}}
    <tr>
        <td align="center" style="padding: 16px 32px 0;">
            <p style="margin: 0; color: #888888; font-size: 13px; line-height: 1.5;">
                Se tens dúvidas, contacta o consultor responsável pelo teu processo.
            </p>
        </td>
    </tr>

    @include('emails.partials.rgpd-withdraw-footer')
@endsection
