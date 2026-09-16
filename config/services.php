<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    /*
     * Real Vida — credenciais do simulador SOAP (Vida Habitação / Vida
     * Protecção). Aqui, e NÃO com env() dentro de um serviço: `config:cache`
     * salta o LoadEnvironmentVariables, e nesse dia as credenciais lidas fora
     * de config/ passariam a vir VAZIAS. O simulador do seguro de vida é
     * chamado a partir do Mapa de Simulações e uma cotação falhada deixa a
     * célula do Seguro de Vida em branco — a origem exata do total
     * incomparável que este PR corrige (H1), mas em todos os processos ao mesmo
     * tempo. É uma mina, não uma questão de estilo.
     *
     * Os pares _VH/_VP recuam para as credenciais gerais quando não existem,
     * exatamente como sempre fizeram.
     */
    'real_vida' => [
        'vh' => [
            'username' => env('RV_USERNAME_VH', env('RV_USERNAME')),
            'password' => env('RV_PASSWORD_VH', env('RV_PASSWORD')),
        ],
        'vp' => [
            'username' => env('RV_USERNAME_VP', env('RV_USERNAME')),
            'password' => env('RV_PASSWORD_VP', env('RV_PASSWORD')),
        ],
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'pdf_compression' => [
        'enabled' => env('PDF_COMPRESSION_ENABLED', true),
        'gs_binary' => env('GS_BINARY', '/bin/gs'),
        'gs_preset' => env('GS_PRESET', '/ebook'),
    ],

    // Mida — internal AI agent for LF Seguros staff. Backed by Azure OpenAI.
    // Disabled unless explicitly enabled AND a provider key/endpoint is set, so
    // the widget never renders in environments that aren't wired up.
    'mida' => [
        'enabled' => env('MIDA_ENABLED', false),
        'provider' => env('MIDA_PROVIDER', 'azure'),
        // When on, Mida knows her own origin story (created by Francisco with
        // his daughter Luana's help) and tells it when asked where she came
        // from. Flag-gated so it can be turned on/off per environment.
        'origin_story' => env('MIDA_ORIGIN_STORY', false),

        // Quem, de entre quem VÊ a Mida (Definições Gerais → «Quem vê a Mida»),
        // tem também o avatar 3D e a voz (microfone + leitura em voz alta).
        // Listas de cargos Spatie separadas por vírgula, definidas na Coolify por
        // ambiente. Só contam para quem já passa a lista de visibilidade: um
        // cargo aqui que não vê a Mida continua sem a ver.
        // `?:` e não o default do env(): a Coolify passa uma variável não
        // definida como "", e o default do env() só vale para chave AUSENTE —
        // sem isto um deploy sem a variável deixava toda a gente sem avatar/voz.
        // Valor literal `none` = ninguém (a única forma de desligar de todo).
        'avatar_roles' => env('MIDA_AVATAR_ROLES') ?: 'CEO,MarketingDirector',
        'voice_roles' => env('MIDA_VOICE_ROLES') ?: 'CEO,MarketingDirector',

        // Azure Speech (wave 2): neural pt-PT voice + cloud recognition for the
        // avatar. Separate resource from the OpenAI one (lf-mida-speech, LF tenant).
        // Enabled implicitly when a key is present; the browser only ever gets a
        // 10-minute token minted by MidaController::speechToken.
        'speech' => [
            // `?:` not the env default: Coolify passes an unset compose var as "",
            // and env()'s default only applies to a MISSING key (see FINE_PDFTOTEXT_BIN).
            'key' => env('MIDA_SPEECH_KEY') ?: null,
            'region' => env('MIDA_SPEECH_REGION') ?: 'swedencentral',
            'voice' => env('MIDA_SPEECH_VOICE') ?: 'pt-PT-RaquelNeural',
            // Optional emotion style (mstts:express-as). Only some voices support one — the
            // MAI-Voice-2 family does, the plain pt-PT neural voices do not, and sending a style
            // a voice does not know makes Azure fall back to neutral rather than fail.
            'style' => env('MIDA_SPEECH_STYLE') ?: null,

            // Voices offered in Definições Gerais, keyed by option id — two options can share the
            // same Azure voice with different prosody, which is the only expressive control the
            // pt-PT voices accept.
            //
            // Only European Portuguese NATIVE voices are listed on purpose. The high-definition
            // multilingual voices sound far more alive but speak Brazilian Portuguese, which is
            // wrong for L&F. Microsoft's single new-generation pt-PT voice (Rui) is male, so there
            // is no natural-sounding female pt-PT option today; these are the best available.
            'voices' => [
                'fernanda_warm' => [
                    'label' => 'Fernanda — ritmo e tom ajustados (recomendada)',
                    'voice' => 'pt-PT-FernandaNeural',
                    'rate' => '-4%',
                    'pitch' => '+6%',
                    'styles' => [],
                ],
                'fernanda' => [
                    'label' => 'Fernanda — natural',
                    'voice' => 'pt-PT-FernandaNeural',
                    'rate' => '+2%',
                    'pitch' => '0%',
                    'styles' => [],
                ],
                'raquel_warm' => [
                    'label' => 'Raquel — ritmo e tom ajustados',
                    'voice' => 'pt-PT-RaquelNeural',
                    'rate' => '-4%',
                    'pitch' => '+8%',
                    'styles' => [],
                ],
                'raquel' => [
                    'label' => 'Raquel — natural',
                    'voice' => 'pt-PT-RaquelNeural',
                    'rate' => '+2%',
                    'pitch' => '0%',
                    'styles' => [],
                ],
            ],
        ],

        'azure' => [
            'endpoint' => env('MIDA_AZURE_ENDPOINT'),
            'api_key' => env('MIDA_AZURE_API_KEY'),
            'deployment' => env('MIDA_AZURE_DEPLOYMENT', 'gpt-4-1'),
            'api_version' => env('MIDA_AZURE_API_VERSION', '2024-10-21'),
            // Embeddings deployment for the product-docs knowledge base. Shares
            // the same endpoint / api_key / api_version as the chat deployment.
            'embedding_deployment' => env('MIDA_AZURE_EMBEDDING_DEPLOYMENT', 'text-embedding-3-small'),
        ],

        // Product-docs knowledge base (RVS IPC/CG documents) retrieval tuning.
        'knowledge' => [
            'top_k' => (int) env('MIDA_KNOWLEDGE_TOP_K', 5),
            'min_score' => (float) env('MIDA_KNOWLEDGE_MIN_SCORE', 0.25),
        ],

        // User-manual (how-to articles) retrieval tuning.
        'manual' => [
            'top_k' => (int) env('MIDA_MANUAL_TOP_K', 4),
            'min_score' => (float) env('MIDA_MANUAL_MIN_SCORE', 0.25),
        ],

        'max_tokens' => (int) env('MIDA_MAX_TOKENS', 2048),
        'temperature' => (float) env('MIDA_TEMPERATURE', 0.4),
        // Hard ceilings on the agentic tool loop (mirrors TheCalendar guardrails).
        'max_tool_iterations' => (int) env('MIDA_MAX_TOOL_ITERATIONS', 6),
        'timeout_seconds' => (int) env('MIDA_TIMEOUT_SECONDS', 90),
    ],

    // Correlação dos emails com os bancos (LF-100095 / LF-1094 / LF-1095).
    'bank_email' => [
        // A auto-resposta a emails sem assunto/ID ainda NÃO existe: a rejeição
        // ao nível do servidor descrita na linha 1094 não pode correr no
        // alojamento partilhado onde vive o MX do lfimovida.pt, e a alternativa
        // (auto-resposta da aplicação) depende da caixa bancos@. Enquanto isto
        // estiver desligado, o aviso aos bancos não promete uma devolução
        // automática que ninguém faz.
        'auto_reply_enabled' => env('BANK_EMAIL_AUTO_REPLY_ENABLED', false),
    ],

    // FINE (Ficha de Informação Normalizada Europeia) auto-analysis. Reuses the
    // Mida Azure OpenAI deployment for extraction — no separate AI stack. Inert
    // until FINE_EXTRACTION_ENABLED is on AND Mida's Azure endpoint/key are set.
    'fine' => [
        'enabled' => env('FINE_EXTRACTION_ENABLED', false),
        // Confidence below this threshold flags a field for GC review in the UI.
        // `?:` (not the env default) so a present-but-empty env — docker-compose
        // passing `FINE_LOW_CONFIDENCE_THRESHOLD: ${...}` when unset expands to
        // "" and `(float) "" === 0.0`, which would silently flag NOTHING (0 is
        // not nullish, so the controller/Detail.jsx fallbacks never rescue it).
        'low_confidence_threshold' => (float) (env('FINE_LOW_CONFIDENCE_THRESHOLD') ?: 0.7),
        // LF-1165 — limite de tokens da RESPOSTA do modelo na extração da FINE,
        // separado do da Mida (MIDA_MAX_TOKENS, 2048). Uma FINE com vários
        // cenários produz um JSON bem maior.
        // LF-100211 (R1) — 4000, não 16000: o Azure desconta `max_tokens` da
        // quota por minuto ANTES de responder, e 16000 + um prompt de 20–30k
        // passava sozinho os 30k TPM do deployment de dev (429 na chamada
        // seguinte durante ~87 s). Medido a 10/09: ≈ 100 + 310 tokens por
        // cenário (1 cenário ≈ 420, 5 cenários 1 631); 4000 cobre ~12 cenários
        // e a resposta cortada continua a dar o erro explícito.
        // `?:` pela mesma razão do threshold acima (env presente-mas-vazio).
        'max_tokens' => (int) (env('FINE_MAX_TOKENS') ?: 4000),
        // LF-100211 (R1) — só a FINE espera mais tempo por um 429 (a Mida fica
        // com 3 × Retry-After): até este total de espera, cada espera = a maior
        // indicação do Azure (Retry-After / x-ratelimit-reset-*) + jitter, e no
        // máximo este número de pedidos. Cabe no pedido web (Apache Timeout 300).
        // Revisão L-9: `is_numeric` e não `?:` — com `?:` um 0 explícito (desligar
        // a espera) virava o valor por omissão; vazio continua a dar o omisso.
        'rate_limit_budget_seconds' => is_numeric(env('FINE_RATE_LIMIT_BUDGET_SECONDS')) ? (int) env('FINE_RATE_LIMIT_BUDGET_SECONDS') : 120,
        'rate_limit_max_attempts' => is_numeric(env('FINE_RATE_LIMIT_MAX_ATTEMPTS')) ? (int) env('FINE_RATE_LIMIT_MAX_ATTEMPTS') : 5,
        // LF-100211 (N1) — extração determinística: com a temperatura da Mida
        // (0.4) a mesma FINE mudava de spread/TAN entre execuções (2 de 8 FINEs
        // reais no stress test de 10/09). Vazio → 0.
        'temperature' => (float) (env('FINE_TEMPERATURE') ?: 0),
        // Path to the pdftotext binary (poppler-utils). Text extraction step.
        // `?:` (not the env default) so an env that is present-but-empty — e.g.
        // docker-compose passing `FINE_PDFTOTEXT_BIN: ${FINE_PDFTOTEXT_BIN}`
        // when the var is unset, which expands to "" — still falls back to the
        // binary on PATH instead of trying to run an empty command.
        'pdftotext_bin' => trim((string) env('FINE_PDFTOTEXT_BIN')) ?: 'pdftotext',
        // Max characters of extracted FINE text sent to the model. Real bank
        // FINEs run 18–29 pages / ~50k–125k chars (the offer table, seguros and
        // reembolso antecipado sit deep, past page 10), so the whole document
        // must reach the model — the previous 24k cap dropped the tail sections.
        // 200k chars is ~50k tokens worst case, well inside gpt-4o's 128k window
        // (~$0.06–0.12/call); the cap only guards against pathological uploads.
        'max_chars' => (int) env('FINE_MAX_CHARS', 200000),
    ],

];
