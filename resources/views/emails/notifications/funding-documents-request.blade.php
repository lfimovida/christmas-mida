@extends('emails.layouts.gold-email')

@section('title', 'Documentos necessários')
@section('preheader', 'Reúne os documentos abaixo para avançarmos com a análise e simulações do teu financiamento.')

@section('content')
    @php
        $financingType = !empty($data['financing_type']) ? $data['financing_type'] : 'Financiamento';
        $uploadUrl     = $data['upload_url'] ?? '#';
        $documents     = (!empty($data['documents']) && is_array($data['documents'])) ? $data['documents'] : [];

        // Texto por omissão: o que se escreve a um tipo que não está no mapa —
        // os processos antigos com tipo em texto livre («Transferência BBVA»,
        // «Construção - Linha de Crédito»). Deixou de ser o Crédito Pessoal
        // (LF-1142): esse passou a ter texto próprio do Novo Banco, e herdá-lo
        // por omissão poria o nome de um banco no email de quem não o escolheu.
        $fallback = [
            'pill'  => 'Análise de Crédito',
            'intro' => 'Para avançarmos com a análise e simulações do teu financiamento, solicitamos o envio dos seguintes documentos.',
        ];

        // Pill e intro variam por tipo de financiamento (texto retirado do XD).
        $byType = [
            'Crédito Pessoal' => [
                // O pill é o TIPO DE SERVIÇO, não o nome do produto — o produto
                // já vai no cabeçalho, logo acima.
                'pill'  => 'Análise de Crédito',
                // Só este tipo precisa de cabeçalho próprio: é vendido através
                // de um único banco, e a aplicação escreve-o em todo o lado como
                // «Crédito Pessoal (Novo Banco)» (ver resources/js/lib/
                // financingTypes.js). Sem isto o email era a única superfície a
                // dizê-lo de outra maneira.
                'heading' => 'Crédito Pessoal (Novo Banco)',
                'intro' => 'Para avançarmos com a análise do teu crédito pessoal junto do Novo Banco, solicitamos o envio dos seguintes documentos.',
            ],
            'Financiamento a 100%' => [
                'pill'  => 'Análise de Crédito',
                'intro' => 'Após a submissão do RGPD, necessitamos agora da seguinte documentação para que possamos apresentar o processo às Instituições Bancárias e verificar o valor máximo de financiamento disponível.',
            ],
            'Transferência' => [
                'pill'  => 'Transferência de Crédito',
                'intro' => 'Para avançarmos com a transferência do teu crédito habitação e apresentarmos propostas junto das Instituições Bancárias, necessitamos da seguinte documentação.',
            ],
            'Nova Aquisição' => [
                'pill'  => 'Análise de Crédito',
                'intro' => 'Para avançarmos com a análise do teu crédito habitação para a aquisição do imóvel, solicitamos o envio dos seguintes documentos.',
            ],
            // Produto empresarial (LF-1142), sem banco exclusivo — por isso não
            // leva cabeçalho próprio: escreve-se como está guardado.
            'Crédito ao Consumo' => [
                'pill'  => 'Análise de Crédito',
                'intro' => 'Para avançarmos com a análise do teu crédito ao consumo, solicitamos o envio dos seguintes documentos.',
            ],
            // LF-1494: crédito a empresa com hipoteca; os documentos são da
            // empresa e dos sócios-gerentes.
            'Crédito Empresarial' => [
                'pill'  => 'Análise de Crédito',
                'intro' => 'Para avançarmos com a análise do crédito da empresa junto das Instituições Bancárias, solicitamos o envio dos seguintes documentos.',
            ],
        ];
        $cfg       = $byType[$financingType] ?? $fallback;
        $pillLabel = $cfg['pill'];
        // Sem 'heading' o tipo escreve-se como está guardado — o que vale para
        // todos os tipos menos um, e mantém legíveis os processos antigos com
        // texto livre («Transferência BBVA», «Construção - Linha de Crédito»).
        //
        // Lido do tipo EXATO, nunca do $cfg: o $cfg cai no texto por omissão
        // quando o tipo não está no mapa, e um cabeçalho herdado por essa via
        // poria o nome do produto errado no email de um processo antigo.
        // The screen label («Crédito Empresarial (Hipotecário)», «Crédito ao Consumo
        // (Empresarial)»…); legacy free-text types read as stored.
        $headingType = $byType[$financingType]['heading'] ?? \App\Support\FinancingType::labelOrGeneric($financingType, 'Financiamento');
        $intro     = $cfg['intro'];
    @endphp

    {{-- ============ TÍTULO + TIPO ============ --}}
    <tr>
        <td align="center" style="padding: 4px 32px 0;">
            <p style="margin: 0 0 6px; font-size: 13px; font-weight: 900;"><span style="color: #E2A90C;">#</span><span style="color: #000000;">{{ $headingType }}</span></p>
            <p style="margin: 0 0 14px; color: #000000; font-size: 20px; font-weight: 900;">Documentos necessários para</p>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto;">
                <tr>
                    <td style="background-color: #E2A90C; border-radius: 30px; padding: 12px 36px;">
                        <span style="color: #000000; font-size: 22px; font-weight: 900;">{{ $pillLabel }}</span>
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
                        <p style="margin: 0; color: #000000; font-size: 14px; line-height: 1.6;">{{ $intro }}</p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>

    @php
        // Every holder's name (LF-1494: a company process has N managing
        // partners); older payloads only carry the 2º titular's name.
        $holderNames = array_values(array_filter($data['holder_names'] ?? [], fn ($n) => trim((string) $n) !== ''));
        if (count($holderNames) < 2 && !empty($data['has_second_holder']) && !empty($data['second_holder_name'])) {
            $holderNames = array_values(array_filter([$data['client_name'] ?? null, $data['second_holder_name']]));
        }
        $holderNounPlural = $data['holder_noun_plural'] ?? 'titulares';
    @endphp
    @if(count($holderNames) > 1)
        {{-- ============ NOTA VÁRIOS TITULARES ============ --}}
        <tr>
            <td style="padding: 14px 32px 0;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #E2A90C; border-radius: 12px;">
                    <tr>
                        <td style="padding: 12px 18px; color: #000000; font-size: 13px; line-height: 1.5;">
                            Esta proposta tem <strong>{{ count($holderNames) }} {{ $holderNounPlural }}</strong>. Vais precisar de carregar os documentos de cada um: <strong>{!! implode('</strong>, <strong>', array_map('e', $holderNames)) !!}</strong>.
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    @endif

    {{-- ============ INTRO DA LISTA ============ --}}
    <tr>
        <td align="center" style="padding: 22px 32px 4px;">
            <p style="margin: 0; color: #000000; font-size: 14px;">Reúne os documentos abaixo para iniciarmos as simulações:</p>
        </td>
    </tr>

    {{-- ============ LISTA DE DOCUMENTOS ============ --}}
    @if(count($documents))
        <tr>
            <td style="padding: 8px 32px 0;">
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
                                            <p style="margin: 0; color: #000000; font-size: 14px; font-weight: bold;">{{ $doc['title'] ?? '' }}</p>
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

    {{-- ============ BANNER MARKETING (Transferência) ============ --}}
    @if($financingType === 'Transferência')
        <tr>
            <td style="padding: 22px 32px 0;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #E2A90C; border-radius: 16px;">
                    <tr>
                        <td align="center" style="padding: 26px 28px;">
                            <p style="margin: 0; color: #000000; font-size: 18px; font-weight: 900; line-height: 1.4;">Já ajudámos cerca de <span style="font-size: 22px;">50 pessoas</span> a poupar no seu financiamento com a transferência!</p>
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
                Sem este passo o teu pedido fica parado. Caso tenhas alguma dúvida na obtenção dos documentos, a nossa equipa pode ajudar.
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
        @include('emails.partials.internal-copy-no-link')
    @endif

    {{-- ============ PRAZO 30 DIAS ============ --}}
    <tr>
        <td align="center" style="padding: 20px 32px 0;">
            <p style="margin: 0; color: #000000; font-size: 13px; line-height: 1.6;">
                Tens <strong>30 dias</strong> para enviar e submeter os documentos. Após esse período, o processo é <strong>cancelado automaticamente</strong>.
            </p>
        </td>
    </tr>

    @include('emails.partials.rgpd-withdraw-footer')
@endsection
