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
        // Maps our notification type keys → Meta-approved template names. Only the
        // two Phase-1 client-facing types are wired; add more as templates are approved.
        'templates' => [
            'rgpd_consent_request' => env('WHATSAPP_TEMPLATE_RGPD_CONSENT', 'rgpd_consent_request'),
            'funding_documents_request' => env('WHATSAPP_TEMPLATE_DOCS_REQUEST', 'funding_documents_request'),
        ],
    ],

];
