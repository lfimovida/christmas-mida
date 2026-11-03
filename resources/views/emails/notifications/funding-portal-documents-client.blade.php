@extends('emails.layouts.gold-email')

{{-- LF-1560 (fatia 2) — aviso ao titular depois do «Obter automaticamente»:
     documento a documento, o que entrou no processo (já submetido à equipa)
     e o que tem de carregar à mão na mesma página. --}}

@section('title', 'Documentos obtidos do portal')
@section('preheader', 'O resultado do pedido automático dos teus documentos.')

@section('content')
    @php
        $obtained = (!empty($data['obtained_documents']) && is_array($data['obtained_documents'])) ? $data['obtained_documents'] : [];
        $failed = (!empty($data['failed_documents']) && is_array($data['failed_documents'])) ? $data['failed_documents'] : [];
    @endphp

    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">Documentos</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Obtidos automaticamente</p>
        </td>
    </tr>

    <tr>
        <td style="padding: 20px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 16px;">
                <tr>
                    <td align="center" style="padding: 26px 28px;">
                        <p style="margin: 0 0 12px; color: #000000; font-size: 17px; font-weight: bold;">Olá{{ !empty($data['client_name']) ? ', ' . $data['client_name'] : '' }}!</p>
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">
                            @if(count($obtained) && !count($failed))
                                Obtivemos do portal todos os documentos que pediste. Já seguiram para a nossa equipa de crédito: não precisas de fazer mais nada com eles.
                            @elseif(count($obtained))
                                Obtivemos do portal parte dos documentos que pediste, e esses já seguiram para a nossa equipa de crédito. Os restantes tens de os carregar à mão na página dos documentos.
                            @else
                                Não conseguimos obter do portal os documentos que pediste. Podes carregá-los à mão na página dos documentos.
                            @endif
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    <tr>
        <td style="padding: 14px 32px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E6E6E6; border-radius: 12px;">
                <tr>
                    <td style="padding: 16px 20px; color: #000000; font-size: 13px; line-height: 1.7;">
                        @foreach($obtained as $line)
                            ✅ {{ $line }} — obtido<br>
                        @endforeach
                        @foreach($failed as $line)
                            ⚠️ {{ $line }} — carrega-o à mão<br>
                        @endforeach
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    @if(!empty($data['docs_url']) && count($failed))
        <tr>
            <td align="center" style="padding: 22px 32px 0;">
                <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                    <tr>
                        <td style="background-color: #E2A90C; border-radius: 30px;">
                            <a href="{{ $data['docs_url'] }}" style="display: inline-block; padding: 14px 32px; color: #000000; font-size: 15px; font-weight: bold; text-decoration: none;">Carregar os documentos em falta</a>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    @endif

    <tr>
        <td align="center" style="padding: 20px 32px 0;">
            <p style="margin: 0; color: #555555; font-size: 12px; line-height: 1.6;">
                A tua palavra-passe do portal não foi vista nem guardada por nós: foste tu que entraste diretamente no portal.
            </p>
        </td>
    </tr>
@endsection
