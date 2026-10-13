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
      $data['scope_documents'] — array de ['title' => string]
      $data['scope_note'] — quando os documentos vão ser pedidos (opcional)
--}}
@php
    $scopeRows = [
        'Nome'                => $data['client_name']  ?? null,
        'NIF'                 => $data['client_nif']   ?? null,
        'Email'               => $data['client_email'] ?? null,
        'Contacto telefónico' => $data['client_phone'] ?? null,
    ];
    $scopeDocuments = $data['scope_documents'] ?? [];
    // Nada de estado de entrega: a lista é o âmbito do consentimento, não o
    // progresso. Quando estes emails saem, o pedido de documentos ainda não foi
    // feito — um «ainda não entregue» sugeria uma falta que não existe. O que o
    // cliente precisa de saber é QUANDO lhos vamos pedir.
    $scopeNote = $data['scope_note'] ?? 'Vamos pedir-te estes documentos depois de autorizares.';
    // Só a confirmação tem resposta ao marketing — no pedido e no lembrete ainda
    // não foi perguntada, e nesse caso a linha não aparece de todo. Sem isto o
    // cliente nunca via, em lado nenhum, a resposta que deu: ficava só no
    // backoffice, para o gestor (LF-225).
    $marketingAnswer = array_key_exists('marketing_consent', $data ?? []) && $data['marketing_consent'] !== null
        ? ($data['marketing_consent'] ? 'Autorizado' : 'Não autorizado')
        : null;
@endphp

{{-- ============ EMPRESA REPRESENTADA (LF-1494) ============
     Only on «Crédito Empresarial (Hipotecário)»: the managing partner consents
     in their own name and the email names the company they represent. --}}
@if (!empty($data['company']['name']))
    <tr>
        <td style="padding: 26px 32px 0;">
            <p style="margin: 0 0 12px; color: #000000; font-size: 14px; font-weight: bold;">Empresa que representas, como sócio-gerente:</p>
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E6E6E6; border-radius: 12px;">
                @foreach (['Empresa' => $data['company']['name'] ?? null, 'NIF da empresa' => $data['company']['nif'] ?? null, 'Email da empresa' => $data['company']['email'] ?? null] as $label => $value)
                    <tr>
                        <td style="padding: 11px 16px; color: #000000; font-size: 13px; font-weight: bold;">{{ $label }}</td>
                        <td align="right" style="padding: 11px 16px; color: #555555; font-size: 13px; word-break: break-all;">{{ $value ?: '—' }}</td>
                    </tr>
                @endforeach
            </table>
        </td>
    </tr>
@endif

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
                    </tr>
                @endforeach
            </table>
            @if ($scopeNote)
                <p style="margin: 10px 0 0; color: #888888; font-size: 11px;">{{ $scopeNote }}</p>
            @endif
        </td>
    </tr>
@endif
