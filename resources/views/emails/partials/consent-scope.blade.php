{{--
    «Lista de dados» + «Documentos Abrangidos» — o âmbito do consentimento RGPD,
    tal como o XD «Fluxo 1 › RGPD SEGUIMENTO» o desenha, e igual à prova de
    consentimento do backoffice.

    Usado pelos três emails do fluxo (pedido, lembrete, confirmação) e alimentado
    por App\Support\ConsentDocumentScope, que lê os documentos exigidos do TIPO DE
    FINANCIAMENTO do processo — cada tipo tem os seus.

    No email de PEDIDO o NIF e o telefone ainda não existem: é o cliente que os
    preenche na página de assinatura. Essas linhas saem com «—» em vez de
    desaparecerem, para a lista mostrar o âmbito completo do que vai ser tratado.

    Variáveis (todas opcionais):
      $data['client_name'] $data['client_nif'] $data['client_email'] $data['client_phone']
      $data['scope_documents'] — array de ['title' => string, 'delivered' => bool]
--}}
@php
    $scopeRows = [
        'Nome'                => $data['client_name']  ?? null,
        'NIF'                 => $data['client_nif']   ?? null,
        'Email'               => $data['client_email'] ?? null,
        'Contacto telefónico' => $data['client_phone'] ?? null,
    ];
    $scopeDocuments = $data['scope_documents'] ?? [];
    // Só a confirmação tem resposta ao marketing — no pedido e no lembrete ainda
    // não foi perguntada, e nesse caso a linha não aparece de todo. Sem isto o
    // cliente nunca via, em lado nenhum, a resposta que deu: ficava só no
    // backoffice, para o gestor (LF-225).
    $marketingAnswer = array_key_exists('marketing_consent', $data ?? []) && $data['marketing_consent'] !== null
        ? ($data['marketing_consent'] ? 'Autorizado' : 'Não autorizado')
        : null;
@endphp

{{-- ============ LISTA DE DADOS ============ --}}
<tr>
    <td style="padding: 26px 32px 0;">
        <p style="margin: 0 0 12px; color: #000000; font-size: 14px; font-weight: bold;">Lista de dados que vais consentir que tratemos:</p>
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 12px;">
            @foreach ($scopeRows as $label => $value)
                <tr>
                    <td style="padding: 11px 16px; color: #000000; font-size: 13px; font-weight: bold;">{{ $label }}</td>
                    <td align="right" style="padding: 11px 16px; color: #555555; font-size: 13px; word-break: break-all;">{{ $value ?: '—' }}</td>
                </tr>
            @endforeach
            @if ($marketingAnswer)
                <tr>
                    <td style="padding: 11px 16px; color: #000000; font-size: 13px; font-weight: bold; border-top: 1px solid #D4D4D4;">Comunicações de marketing</td>
                    <td align="right" style="padding: 11px 16px; color: #555555; font-size: 13px; border-top: 1px solid #D4D4D4;">{{ $marketingAnswer }}</td>
                </tr>
            @endif
        </table>
        <p style="margin: 10px 0 0; color: #888888; font-size: 11px;">Este consentimento pode ser retirado a qualquer momento.</p>
    </td>
</tr>

{{-- ============ DOCUMENTOS ABRANGIDOS ============ --}}
@if (!empty($scopeDocuments))
    <tr>
        <td style="padding: 22px 32px 0;">
            <p style="margin: 0 0 10px; color: #000000; font-size: 14px; font-weight: bold;">Lista de documentos que vais consentir que tratemos:</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 8px 8px 0 0; padding: 7px 18px; color: #FFFFFF; font-size: 12px; font-weight: bold;">Documentos Abrangidos</td>
                </tr>
            </table>
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 0 12px 12px 12px;">
                @foreach ($scopeDocuments as $doc)
                    <tr>
                        <td style="padding: 11px 16px; color: #000000; font-size: 13px; font-weight: bold;">{{ $doc['title'] }}</td>
                        <td align="right" style="padding: 11px 16px; color: #555555; font-size: 12px;">{{ !empty($doc['delivered']) ? 'Entregue' : 'A submeter (ainda não entregue)' }}</td>
                    </tr>
                @endforeach
            </table>
        </td>
    </tr>
@endif
