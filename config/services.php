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

    // WhatsApp Business Platform — Meta Cloud API (graph.facebook.com).
    // Outbound transactional channel (LF-152 Phase 1). INERT by default: the
    // WhatsAppService sends NOTHING unless `enabled` is true, the credentials
    // are set AND the target client has opted in. Mirrors the Mida gate pattern.
    'whatsapp' => [
        'enabled' => env('WHATSAPP_ENABLED', false),
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
        'token' => env('WHATSAPP_TOKEN'),
        'api_version' => env('WHATSAPP_API_VERSION', 'v21.0'),
        // Locale of the Meta-approved templates (templates are per-locale).
        'language' => env('WHATSAPP_TEMPLATE_LANGUAGE', 'pt_PT'),
        // App secret used to verify inbound webhook signatures (X-Hub-Signature-256).
        'app_secret' => env('WHATSAPP_APP_SECRET'),
        // Token echoed back during Meta's webhook verification handshake (GET).
        'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),
        // How long an inbound message we could not attach to a process is kept
        // in `whatsapp_unmatched_messages` before `whatsapp:purge-unmatched`
        // deletes it. Those rows hold a stranger's phone number and whatever he
        // typed, with no consent behind either, so the default is deliberately
        // short: 90 days is long enough for someone to notice a client writing
        // from a new number and fix the contact on the process, and short
        // enough that the table never becomes a quiet archive of other people's
        // messages. Raise it only with a reason.
        'unmatched_retention_days' => (int) env('WHATSAPP_UNMATCHED_RETENTION_DAYS', 90),
        // Maps our notification type keys → Meta-approved template names.
        //
        // Single source of truth: templateName() and the Email/Email+WhatsApp
        // selector on /admin/definicoes-email both read this same array, so a
        // type only becomes routable through WhatsApp once it has a line here —
        // and the admin toggle appears the moment it does.
        //
        // This list is deliberately NOT shown to the credit team. It used to be
        // printed in the process conversation panel, where eight Meta template
        // names answered an integration question nobody on that screen had
        // asked. If it is ever surfaced again, the place is /admin.
        //
        // An entry whose template is NOT yet approved on the WABA is inert but
        // noisy: the send is refused and logged ("No WhatsApp template mapped"
        // is the missing-entry case; an unapproved NAME comes back from Meta as
        // an error on the ledger row). The channel toggle is per type, so the
        // safe order is: approve on Meta → turn the type's channel to "both".
        'templates' => [
            // Phase 1 — approved and in use.
            'rgpd_consent_request' => env('WHATSAPP_TEMPLATE_RGPD_CONSENT', 'rgpd_consent_request'),
            'funding_documents_request' => env('WHATSAPP_TEMPLATE_DOCS_REQUEST', 'funding_documents_request'),

            // The rest of the client-facing credit flow. Each has a trigger
            // point wired; each still needs L&F to create and get the template
            // approved on their own Meta account (guia-app-whatsapp, Passo 13)
            // before the admin routes the type through WhatsApp.
            'rgpd_consent_reminder' => env('WHATSAPP_TEMPLATE_RGPD_REMINDER', 'rgpd_consent_reminder'),
            'funding_documents_reminder' => env('WHATSAPP_TEMPLATE_DOCS_REMINDER', 'funding_documents_reminder'),
            'funding_documents_rejected' => env('WHATSAPP_TEMPLATE_DOCS_REJECTED', 'funding_documents_rejected'),
            'funding_documents_approved' => env('WHATSAPP_TEMPLATE_DOCS_APPROVED', 'funding_documents_approved'),
            'funding_approved_client' => env('WHATSAPP_TEMPLATE_CREDIT_APPROVED', 'funding_approved_client'),
            'funding_deeded_client' => env('WHATSAPP_TEMPLATE_DEEDED', 'funding_deeded_client'),
        ],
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
