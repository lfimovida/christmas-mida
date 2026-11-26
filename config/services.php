<?php

use App\Support\EnvDefault;
use Illuminate\Support\Env;

/*
 * LF-100406 — a específica (_VH/_VP) se tiver conteúdo, senão a geral. Vazia OU
 * só com espaços conta como não definida: um espaço colado na Coolify não pode
 * esconder as credenciais gerais. Lê-se a string CRUA do ambiente (não o
 * env()/EnvDefault, que converte "true"/"false"/"null"): uma credencial é
 * sempre texto e sai tal e qual, sem trim nem conversões.
 */
$realVida = static function (string $specific, string $general): ?string {
    foreach ([$specific, $general] as $var) {
        $value = Env::getRepository()->get($var);
        if (filled($value)) {
            return (string) $value;
        }
    }

    return null;
};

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
     * Os pares _VH/_VP recuam para as credenciais gerais quando não existem.
     * LF-100406: pelo $realVida do topo (vazio conta como não definido), porque o docker-compose passa os quatro
     * _VH/_VP como string VAZIA quando não estão definidos na Coolify — com
     * env() o recuo nunca acontecia e as cotações saíam com credenciais vazias.
     * Sem nenhuma das duas, fica null e o RealVidaCredentials recusa ir lá fora.
     * ATENÇÃO: o docker-compose.yml só passa os quatro _VH/_VP; RV_USERNAME e
     * RV_PASSWORD só chegam ao contentor se a Coolify os injectar por outra via
     * (confirmar com printenv antes de contar com o recuo).
     */
    'real_vida' => [
        'vh' => [
            'username' => $realVida('RV_USERNAME_VH', 'RV_USERNAME'),
            'password' => $realVida('RV_PASSWORD_VH', 'RV_PASSWORD'),
        ],
        'vp' => [
            'username' => $realVida('RV_USERNAME_VP', 'RV_USERNAME'),
            'password' => $realVida('RV_PASSWORD_VP', 'RV_PASSWORD'),
        ],
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'pdf_compression' => [
        // LF-100120 (revisão HIGH-3) — env() de propósito: vazia continua DESLIGADA,
        // como hoje. O serviço reescreve o PDF carregado NO SÍTIO (8 chamadores,
        // incluindo documentos de clientes): o /ebook reamostra digitalizações a
        // 150 dpi e o pdfwrite invalida assinaturas digitais. Ligar a compressão é
        // uma decisão própria — define-se PDF_COMPRESSION_ENABLED explicitamente.
        // Razão em EMPTY_IS_NOT_UNSET, tests/Unit/ComposeEnvDefaultsTest.php.
        'enabled' => env('PDF_COMPRESSION_ENABLED', true),
        'gs_binary' => EnvDefault::get('GS_BINARY', '/bin/gs'),
        'gs_preset' => env('GS_PRESET', '/ebook'),
    ],

    // Mida — internal AI agent for LF Seguros staff. Backed by Azure OpenAI.
    // Disabled unless explicitly enabled AND a provider key/endpoint is set, so
    // the widget never renders in environments that aren't wired up.
    // LF-100512 — o worker Node das reuniões da Mida (Recall, Azure STT/TTS,
    // avatar). URL e token vazios por omissão: sem URL o painel diz «worker
    // não configurado» e não cria reuniões. O token é o mesmo nos dois
    // sentidos do contrato; as chaves da Recall/Azure vivem só no worker.
    'mida_meet' => [
        'worker_url' => EnvDefault::get('MIDA_MEET_WORKER_URL', ''),
        'worker_token' => EnvDefault::get('MIDA_MEET_WORKER_TOKEN', ''),
        // Local pilot: expose callbacks only, while the platform UI stays private.
        'callback_origin' => EnvDefault::get('MIDA_MEET_CALLBACK_ORIGIN', ''),
        'timeout' => (int) EnvDefault::get('MIDA_MEET_WORKER_TIMEOUT', 15),
        // Pilot safety (Francisco 17/11): in a meeting Mida only reads unless
        // this is on. Off = no write tool is offered or executed in a meeting
        // turn, and a spoken «sim» confirms nothing (MeetingAssistant).
        'voice_writes' => EnvDefault::get('MIDA_MEET_VOICE_WRITES', false),
        // O POST de criação: o worker responde 202 enquanto a Recall cria o bot
        // (até ~5 min) e a plataforma repete; corre fora do pedido do ecrã.
        // Desistir ao fim de `create_give_up_minutes` sem bot.
        'create_timeout' => (int) EnvDefault::get('MIDA_MEET_CREATE_TIMEOUT', 120),
        'create_give_up_minutes' => (int) EnvDefault::get('MIDA_MEET_CREATE_GIVE_UP_MINUTES', 15),
        // Retenção (dias depois do fim da reunião) — mida-meetings:purge. A ata
        // não tem prazo (André, 09/10): fica enquanto a reunião existir.
        'retention' => [
            'recording_days' => (int) EnvDefault::get('MIDA_MEET_RECORDING_DAYS', 30),
            'transcript_days' => (int) EnvDefault::get('MIDA_MEET_TRANSCRIPT_DAYS', 90),
        ],
    ],

    // LF-100445 — o worker que faz os vídeos de formação da Mida a partir de um
    // guião (repositório lf-seguros-motion-graphics, formacao/worker.mjs). URL
    // e token vazios por omissão: sem URL o botão «Gerar vídeo» explica que o
    // gerador não está configurado e nenhum pedido sai. O token é o mesmo nos
    // dois sentidos só para ENTRAR no worker; o worker volta à plataforma com o
    // token de cada pedido (guardado só como sha256). A chave da voz (Azure)
    // vive só no worker.
    'academy_video' => [
        'worker_url' => EnvDefault::get('ACADEMY_VIDEO_WORKER_URL', ''),
        'worker_token' => EnvDefault::get('ACADEMY_VIDEO_WORKER_TOKEN', ''),
        'timeout' => (int) EnvDefault::get('ACADEMY_VIDEO_WORKER_TIMEOUT', 15),
        // Um pedido que o worker nunca aceitou desiste ao fim disto; um aceite
        // que nunca volta (worker reiniciado a meio) falha ao fim de
        // `stale_hours`. Um capítulo de 3 min demora ~1 min a gerar.
        'give_up_minutes' => (int) EnvDefault::get('ACADEMY_VIDEO_GIVE_UP_MINUTES', 60),
        'stale_hours' => (int) EnvDefault::get('ACADEMY_VIDEO_STALE_HOURS', 6),
    ],

    // LF-100391 — cada ticket da plataforma cria (e acompanha) um card no
    // ProjectsTasks. Inerte enquanto o URL ou o segredo estiverem vazios: sem
    // eles nada sai da plataforma. O segredo é o TICKETS_INGEST_SECRET do
    // quadro; nunca vive no repositório.
    'projectstasks' => [
        'tickets_url' => EnvDefault::get('PROJECTSTASKS_TICKETS_URL'),
        'tickets_secret' => EnvDefault::get('PROJECTSTASKS_TICKETS_SECRET'),
        'tickets_project' => EnvDefault::get('PROJECTSTASKS_TICKETS_PROJECT', 'lf-seguros'),
    ],

    'mida' => [
        // LF-1843 — a porta de canais (Discord, depois WhatsApp/Telegram): um OpenClaw
        // sem modelo reencaminha cada mensagem para POST /mida/channel/inbound, assinada
        // com esta chave. Desligada, ou sem chave, a rota responde 503.
        'channel_doorway' => [
            'enabled' => EnvDefault::get('MIDA_CHANNEL_DOORWAY_ENABLED', false),
            'key' => EnvDefault::get('MIDA_CHANNEL_DOORWAY_KEY', ''),
        ],
        // LF-101089 — a Mida ao telefone com clientes (rotas /mida/phone/*, assinadas
        // com a chave da porta de canais). numbers: vazio = nenhum número, lista de
        // números = só esses (fase de teste, André 19/11), «*» = todos.
        'phone_clients' => [
            'enabled' => EnvDefault::get('MIDA_PHONE_CLIENTS_ENABLED', false),
            'numbers' => EnvDefault::get('MIDA_PHONE_CLIENT_NUMBERS', ''),
            'daily_turns' => EnvDefault::get('MIDA_PHONE_CLIENT_DAILY_TURNS', 60),
            'office_contact' => EnvDefault::get('MIDA_PHONE_OFFICE_CONTACT', ''),
            'retention_days' => EnvDefault::get('MIDA_PHONE_CALL_RETENTION_DAYS', 90),
        ],
        'email_context_enabled' => EnvDefault::get('MIDA_EMAIL_CONTEXT_ENABLED', false),
        'enabled' => EnvDefault::get('MIDA_ENABLED', false),
        // LF-1559 — a Mida age na plataforma: contexto da página aberta (registo
        // verificado no servidor), open_page (abrir uma página/formulário para a
        // pessoa rever, sem submeter) e get_house. Desligado: tudo como antes.
        'platform_actions_enabled' => EnvDefault::get('MIDA_PLATFORM_ACTIONS_ENABLED', false),
        // Approved 90-day quarantine window; normal conversation scope is pending.
        // Keep the effective purge off until scope approval and the first dry-run.
        'retention_days' => EnvDefault::get('MIDA_CONVERSATION_RETENTION_DAYS', 90),
        'retention_purge_enabled' => EnvDefault::get('MIDA_RETENTION_PURGE_ENABLED', false),
        // LF-100457: manual generation by existing ticket managers; never automatic sending.
        'ticket_drafts_enabled' => EnvDefault::get('MIDA_TICKET_DRAFTS_ENABLED', false),

        'visual_assets_enabled' => EnvDefault::get('MIDA_VISUAL_ASSETS_ENABLED', false),
        // LF-1661 — enviar PDFs e fotografias no chat da Mida (upload, extração
        // no servidor, CC só com o consentimento do titular assinado). Desligado:
        // as rotas de anexos dão 404 e as mensagens recusam attachment_ids.
        'chat_uploads_enabled' => EnvDefault::get('MIDA_CHAT_UPLOADS_ENABLED', false),
        // LF-1661 (#996, C1) — o que UM pedido de upload pode gastar a extrair
        // texto (todos os ficheiros juntos): segundos e chamadas à visão do Azure.
        'chat_uploads_budget_seconds' => (int) EnvDefault::get('MIDA_CHAT_UPLOADS_BUDGET_SECONDS', 90),
        'chat_uploads_budget_vision_calls' => (int) EnvDefault::get('MIDA_CHAT_UPLOADS_BUDGET_VISION_CALLS', 10),
        // LF-1676 fase 1 (demo 12/11) — a Mida conduz um separador do Chrome da
        // pessoa (extensão tools/mida-browser-extension) nos hosts da lista, com
        // a sessão dela. Desligado: a ferramenta não existe e as rotas dão 404.
        'browser_enabled' => EnvDefault::get('MIDA_BROWSER_ENABLED', false),
        'browser_hosts' => EnvDefault::get('MIDA_BROWSER_HOSTS', 'online.realvidaseguros.pt'),
        'browser_start_url' => EnvDefault::get('MIDA_BROWSER_START_URL', 'https://online.realvidaseguros.pt/AreaReservada/'),
        // André 11/11 (R1 a): as ligações __doPostBack do portal contam como navegação.
        'browser_allow_postback' => EnvDefault::get('MIDA_BROWSER_ALLOW_POSTBACK', true),
        'browser_roles' => EnvDefault::get('MIDA_BROWSER_ROLES', 'CEO,AdministrativeCoordinator'),
        'browser_max_steps' => (int) EnvDefault::get('MIDA_BROWSER_MAX_STEPS', 25),
        // LF-1676 — sites PÚBLICOS de seguradoras onde a Mida pode ir buscar os
        // documentos de um produto (browser_fetch_site_documents). A lista em
        // vigor edita-se em Admin → Definições Gerais (mida_browser_sites); este
        // é o valor por omissão quando a definição não existe (hosts separados
        // por vírgulas). O portal das apólices (browser_hosts) não muda.
        'browser_sites' => EnvDefault::get('MIDA_BROWSER_SITES', 'www.realvidaseguros.pt'),
        // LF-100716 — `list` (por omissão): só os sites da lista acima. `smart`
        // («modo inteligente», André 12-13/11): qualquer site https fora da lista
        // de bloqueio (MidaBrowser::DENIED_DOMAINS), depois de o modelo julgar que
        // o pedido é útil para o trabalho na L&F. Só vale com a opção «Permitir a
        // web inteira» também ligada na extensão; senão aplicam-se as regras da lista.
        'browser_web_mode' => EnvDefault::get('MIDA_BROWSER_WEB_MODE', 'list'),
        // LF-100716 (TOConline, André 13/11) — `host=Papel1|Papel2, …` (ex.:
        // `app.toconline.pt=FinancialDirector|CEO`): no modo inteligente, para quem
        // tem um desses papéis, o host passa mesmo que esteja nos sites com sessão ou
        // no portal das apólices. Nunca a plataforma, o correio web, IPs nem nomes
        // privados. Vazio por omissão.
        'browser_web_allow' => EnvDefault::get('MIDA_BROWSER_WEB_ALLOW', ''),
        // LF-100059 — fornecedor de IA por funcionalidade de TEXTO: `azure` (por
        // omissão) ou `fireworks`. MIDA_PROVIDER é o nome antigo do do chat e
        // continua a valer quando MIDA_AI_PROVIDER não está definida. A OCR do
        // CC e os embeddings ficam sempre no Azure; a FINE tem o seu
        // (MIDA_FINE_PROVIDER, abaixo).
        'provider' => strtolower(trim((string) EnvDefault::get('MIDA_AI_PROVIDER', fn () => EnvDefault::get('MIDA_PROVIDER', 'azure')))),
        // Resumos de email e rascunhos de tickets levam dados de clientes: só
        // mudam com uma decisão explícita, nunca por arrasto do chat.
        'email_summary_provider' => strtolower(trim((string) EnvDefault::get('MIDA_EMAIL_SUMMARY_PROVIDER', 'azure'))),
        'ticket_drafts_provider' => strtolower(trim((string) EnvDefault::get('MIDA_TICKET_DRAFTS_PROVIDER', 'azure'))),
        // LF-100612 (decisão André, 04/11) — quem lê a FINE: `azure` (por
        // omissão desde 05/11: ~3× mais rápido nas FINEs reais) ou `fireworks`. No Fireworks, se a resposta vier cortada, com
        // erro, fora de tempo ou sem JSON válido, a mesma leitura repete-se no
        // Azure. Sem FIREWORKS_API_KEY a FINE vai ao Azure (MidaProviderFactory::forFine).
        'fine_provider' => strtolower(trim((string) EnvDefault::get('MIDA_FINE_PROVIDER', 'azure'))),
        // Se o Fireworks falhar (429/5xx/sem ligação, depois das suas tentativas),
        // repetir no Azure — só com isto a true e o Azure configurado.
        'fallback_azure' => filter_var(EnvDefault::get('MIDA_AI_FALLBACK_AZURE', false), FILTER_VALIDATE_BOOLEAN),
        // LF-1846 — fornecedor + modelo + alternativa POR funcionalidade, sem
        // mexer em código (MidaProviderFactory). `*_provider`: azure (por
        // omissão) | fireworks | mistral | openai_compatible. `*_model`: vazio =
        // o modelo por omissão do fornecedor (no Azure, o deployment). `*_fallback`:
        // `none` (por omissão) ou outro fornecedor, tentado só depois de uma falha
        // do fornecedor. Os quatro interruptores mais antigos (chat, resumos de
        // email, rascunhos de tickets, FINE) mantêm os nomes e os valores de sempre.
        // embeddings e imagens: declarados, mas os clientes só falam Azure — outro
        // valor não é aplicado enquanto não houver cliente.
        'chat_model' => trim((string) EnvDefault::get('MIDA_CHAT_MODEL', '')),
        'chat_fallback' => strtolower(trim((string) EnvDefault::get('MIDA_CHAT_FALLBACK', 'none'))),
        'email_summary_model' => trim((string) EnvDefault::get('MIDA_EMAIL_SUMMARY_MODEL', '')),
        'email_summary_fallback' => strtolower(trim((string) EnvDefault::get('MIDA_EMAIL_SUMMARY_FALLBACK', 'none'))),
        'ticket_drafts_model' => trim((string) EnvDefault::get('MIDA_TICKET_DRAFTS_MODEL', '')),
        'ticket_drafts_fallback' => strtolower(trim((string) EnvDefault::get('MIDA_TICKET_DRAFTS_FALLBACK', 'none'))),
        'fine_model' => trim((string) EnvDefault::get('MIDA_FINE_MODEL', '')),
        // A FINE sempre repetiu no Azure quando o outro fornecedor falha: mantém-se.
        'fine_fallback' => strtolower(trim((string) EnvDefault::get('MIDA_FINE_FALLBACK', 'azure'))),
        'triage_provider' => strtolower(trim((string) EnvDefault::get('MIDA_TRIAGE_PROVIDER', 'azure'))),
        'triage_model' => trim((string) EnvDefault::get('MIDA_TRIAGE_MODEL', '')),
        'triage_fallback' => strtolower(trim((string) EnvDefault::get('MIDA_TRIAGE_FALLBACK', 'none'))),
        'real_estate_text_provider' => strtolower(trim((string) EnvDefault::get('MIDA_REAL_ESTATE_TEXT_PROVIDER', 'azure'))),
        'real_estate_text_model' => trim((string) EnvDefault::get('MIDA_REAL_ESTATE_TEXT_MODEL', '')),
        'real_estate_text_fallback' => strtolower(trim((string) EnvDefault::get('MIDA_REAL_ESTATE_TEXT_FALLBACK', 'none'))),
        'fine_report_provider' => strtolower(trim((string) EnvDefault::get('MIDA_FINE_REPORT_PROVIDER', 'azure'))),
        'fine_report_model' => trim((string) EnvDefault::get('MIDA_FINE_REPORT_MODEL', '')),
        'fine_report_fallback' => strtolower(trim((string) EnvDefault::get('MIDA_FINE_REPORT_FALLBACK', 'none'))),
        'browser_provider' => strtolower(trim((string) EnvDefault::get('MIDA_BROWSER_PROVIDER', 'azure'))),
        'browser_model' => trim((string) EnvDefault::get('MIDA_BROWSER_MODEL', '')),
        'browser_fallback' => strtolower(trim((string) EnvDefault::get('MIDA_BROWSER_FALLBACK', 'none'))),
        'vision_cc_provider' => strtolower(trim((string) EnvDefault::get('MIDA_VISION_CC_PROVIDER', 'azure'))),
        'vision_cc_model' => trim((string) EnvDefault::get('MIDA_VISION_CC_MODEL', '')),
        'vision_cc_fallback' => strtolower(trim((string) EnvDefault::get('MIDA_VISION_CC_FALLBACK', 'none'))),
        'vision_accounting_provider' => strtolower(trim((string) EnvDefault::get('MIDA_VISION_ACCOUNTING_PROVIDER', 'azure'))),
        'vision_accounting_model' => trim((string) EnvDefault::get('MIDA_VISION_ACCOUNTING_MODEL', '')),
        'vision_accounting_fallback' => strtolower(trim((string) EnvDefault::get('MIDA_VISION_ACCOUNTING_FALLBACK', 'none'))),
        'embeddings_provider' => strtolower(trim((string) EnvDefault::get('MIDA_EMBEDDINGS_PROVIDER', 'azure'))),
        'embeddings_model' => trim((string) EnvDefault::get('MIDA_EMBEDDINGS_MODEL', '')),
        'embeddings_fallback' => strtolower(trim((string) EnvDefault::get('MIDA_EMBEDDINGS_FALLBACK', 'none'))),
        'images_provider' => strtolower(trim((string) EnvDefault::get('MIDA_IMAGES_PROVIDER', 'azure'))),
        'images_model' => trim((string) EnvDefault::get('MIDA_IMAGES_MODEL', '')),
        'images_fallback' => strtolower(trim((string) EnvDefault::get('MIDA_IMAGES_FALLBACK', 'none'))),
        // Mistral (API da UE) e um anfitrião OpenAI-compatível qualquer: o mesmo
        // cliente do Fireworks (OpenAiCompatibleProvider), a chave só aqui (env).
        'mistral' => [
            'api_key' => env('MISTRAL_API_KEY'),
            'base_url' => EnvDefault::get('MISTRAL_BASE_URL', 'https://api.mistral.ai/v1'),
            'model' => EnvDefault::get('MISTRAL_MODEL', 'mistral-small-latest'),
            'timeout' => (int) EnvDefault::get('MISTRAL_TIMEOUT', 60),
            'stream_timeout' => (int) EnvDefault::get('MISTRAL_STREAM_TIMEOUT', 120),
            'connect_timeout' => (int) EnvDefault::get('MISTRAL_CONNECT_TIMEOUT', 10),
        ],
        'openai_compatible' => [
            'api_key' => env('MIDA_OPENAI_COMPATIBLE_API_KEY'),
            'base_url' => EnvDefault::get('MIDA_OPENAI_COMPATIBLE_BASE_URL', ''),
            'model' => EnvDefault::get('MIDA_OPENAI_COMPATIBLE_MODEL', ''),
            'timeout' => (int) EnvDefault::get('MIDA_OPENAI_COMPATIBLE_TIMEOUT', 60),
            'stream_timeout' => (int) EnvDefault::get('MIDA_OPENAI_COMPATIBLE_STREAM_TIMEOUT', 120),
            'connect_timeout' => (int) EnvDefault::get('MIDA_OPENAI_COMPATIBLE_CONNECT_TIMEOUT', 10),
        ],
        'fireworks' => [
            'api_key' => env('FIREWORKS_API_KEY'),
            'base_url' => EnvDefault::get('FIREWORKS_BASE_URL', 'https://api.fireworks.ai/inference/v1'),
            'model' => EnvDefault::get('FIREWORKS_MODEL', 'accounts/fireworks/models/deepseek-v4p1-flash'),
            // Segundo modelo no Fireworks quando o primeiro falha (vazio = nenhum).
            'fallback_model' => EnvDefault::get('FIREWORKS_FALLBACK_MODEL', ''),
            // Os mesmos tempos do Azure: 60 s por pedido, 120 s em streaming, 10 s para ligar.
            'timeout' => (int) EnvDefault::get('FIREWORKS_TIMEOUT', 60),
            'stream_timeout' => (int) EnvDefault::get('FIREWORKS_STREAM_TIMEOUT', 120),
            'connect_timeout' => (int) EnvDefault::get('FIREWORKS_CONNECT_TIMEOUT', 10),
        ],
        // When on, Mida knows her own origin story (created by Francisco with
        // his daughter Luana's help) and tells it when asked where she came
        // from. Flag-gated so it can be turned on/off per environment.
        'origin_story' => env('MIDA_ORIGIN_STORY', false),

        // LF-1737 — o «modo evento» (jantar de Natal da L&F, 27/11): só para as
        // contas de MIDA_EVENT_ACCOUNTS (emails separados por vírgulas), seja
        // qual for o papel. Nesse modo a Mida não tem ferramentas da plataforma
        // (só greet_guest, que não escreve nada) nem memórias, e a página
        // /mida/evento existe; a conta fica confinada a essa página
        // (RestrictMidaEventAccount). Desligado: as rotas dão 404 e o prompt é
        // o de sempre, e uma conta ainda na lista só pode sair.
        'event_mode_enabled' => filter_var(EnvDefault::get('MIDA_EVENT_MODE_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'event_accounts' => (string) EnvDefault::get('MIDA_EVENT_ACCOUNTS', ''),
        // O vídeo do ensaio, para «Se a internet falhar». Vazio = sem botão.
        'event_fallback_video_url' => (string) EnvDefault::get('MIDA_EVENT_FALLBACK_VIDEO_URL', ''),
        // A janela do evento (hora de Lisboa, ex. «2026-11-26 12:00» / «2026-11-27»):
        // fora dela o modo está desligado e a conta só pode sair, sem ninguém mexer.
        'event_from' => (string) EnvDefault::get('MIDA_EVENT_FROM', ''),
        'event_until' => (string) EnvDefault::get('MIDA_EVENT_UNTIL', ''),
        // Mudar este valor invalida as ligações de entrada já dadas (mida:event-link).
        'event_link_nonce' => (string) EnvDefault::get('MIDA_EVENT_LINK_NONCE', ''),
        // Os jogos que a Mida dinamiza (MidaEventGames): JSON, ou JSON em base64.
        // Vazio = resources/mida/event-games.json.
        'event_games' => (string) EnvDefault::get('MIDA_EVENT_GAMES', ''),
        // O tempo máximo do árbitro dos jogos (segundos, mínimo 6), antes do «done» do palco.
        'event_referee_timeout_seconds' => (int) EnvDefault::get('MIDA_EVENT_REFEREE_TIMEOUT', 8),

        // Quem, de entre quem VÊ a Mida (Definições Gerais → «Quem vê a Mida»),
        // tem também o avatar 3D e a voz (microfone + leitura em voz alta).
        // Listas de cargos Spatie separadas por vírgula, definidas na Coolify por
        // ambiente. Só contam para quem já passa a lista de visibilidade: um
        // cargo aqui que não vê a Mida continua sem a ver.
        // `?:` e não o default do env(): a Coolify passa uma variável não
        // definida como "", e o default do env() só vale para chave AUSENTE —
        // sem isto um deploy sem a variável deixava toda a gente sem avatar/voz.
        // Valor literal `none` = ninguém (a única forma de desligar de todo).
        'avatar_roles' => env('MIDA_AVATAR_ROLES') ?: 'CEO,MarketingDirector,3D Designer',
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
            // newer voice families do, the plain pt-PT neural voices do not, and sending a style
            // a voice does not know makes Azure fall back to neutral rather than fail.
            'style' => env('MIDA_SPEECH_STYLE') ?: null,

            // LF-1465 — transcrição a pedido das notas de voz do WhatsApp. Usa a
            // MESMA chave e região acima (um só recurso Azure Speech); só o
            // idioma e os tempos são próprios. Nada disto é segredo.
            'stt' => [
                'locale' => EnvDefault::get('MIDA_SPEECH_STT_LOCALE', 'pt-PT'),
                'timeout' => (int) EnvDefault::get('MIDA_SPEECH_STT_TIMEOUT', 60),
            ],

            // Voices offered in Definições Gerais, keyed by option id — two options can share the
            // same Azure voice with different prosody, which is the only expressive control the
            // older pt-PT voices accept.
            //
            // Only FEMALE voices that speak European Portuguese are listed, on purpose. Listened
            // to on 24/10/2026 (LF-100553), same sentence, swedencentral:
            //  - en-US-Ava:DragonHDLatestNeural speaks pt-PT as a secondary locale and sounds
            //    natural and Portuguese; the browser wraps the text in <lang xml:lang="pt-PT">
            //    for any voice whose own locale is not pt-PT (useMidaAzureVoice.buildSsml).
            //  - pt-PT-Harper (MAI-Voice-2.1-Flash) was offered until LF-100580: Azure retires the
            //    MAI-voice models on 31/12/2026, so it was removed. A setting that still names
            //    «harper_flash» falls back to the first entry like any unknown option.
            //  - de-DE-Seraphina:DragonHDLatestNeural does not sound native: left out.
            //  - Rui and Grant are male: left out.
            // The new voices are Azure "Preview" (no SLA, may change); the older Fernanda and
            // Raquel options stay so the setting can fall back to a GA voice without a deploy.
            // The first entry is the fallback when the setting is empty or names an option that
            // no longer exists (MidaController::speechToken).
            'voices' => [
                'ava' => [
                    'label' => 'Ava — multilingue HD, português europeu (recomendada)',
                    'voice' => 'en-US-Ava:DragonHDLatestNeural',
                    'rate' => '0%',
                    'pitch' => '0%',
                    'styles' => [],
                ],
                'fernanda_warm' => [
                    'label' => 'Fernanda — ritmo e tom ajustados',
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

        // LF-1919 — Mida's voice through Azure OpenAI gpt-realtime (speech-to-speech over
        // WebRTC, tools run on the server), as a configuration option. Everything about it
        // is here; MidaRealtimeSession only normalises (an invalid value falls back to the
        // default written below, never to something else). The key only leaves the server
        // as the Azure request header: the browser gets an ephemeral client secret plus the
        // non-secret values it needs, in the session response (MidaController::realtimeSession).
        'realtime' => [
            // `speech` (today's chain: Azure Speech STT → the chat → Azure TTS with visemes),
            // `realtime` (gpt-realtime listens, thinks and speaks) or `hybrid` (gpt-realtime
            // listens and thinks in text; MIDA_REALTIME_SPEECH speaks it). Anything else,
            // "" and `chain` included, is `speech`.
            'engine' => EnvDefault::get('MIDA_VOICE_ENGINE', 'speech'),
            // Hybrid only: who speaks Mida's answer, `azure` (the chain's pt-PT neural voice,
            // sentence by sentence) or `realtime` (the model's voice). azure needs MIDA_SPEECH_KEY.
            'speech' => EnvDefault::get('MIDA_REALTIME_SPEECH', 'azure'),
            // Hybrid + azure: the Azure voice name (e.g. pt-PT-RaquelNeural). "" = the chain's
            // voice (Definições Gerais → MIDA_SPEECH_VOICE).
            'hybrid_azure_voice' => EnvDefault::get('MIDA_HYBRID_AZURE_VOICE', ''),
            // Endpoint and key reuse the chat's Azure OpenAI resource unless overridden.
            'endpoint' => EnvDefault::get('MIDA_REALTIME_ENDPOINT', fn () => EnvDefault::get('MIDA_AZURE_ENDPOINT')),
            'api_key' => EnvDefault::get('MIDA_REALTIME_API_KEY', fn () => EnvDefault::get('MIDA_AZURE_API_KEY')),
            'deployment' => EnvDefault::get('MIDA_REALTIME_DEPLOYMENT', 'gpt-realtime-2.1'),
            // The voices offered (comma-separated) and the one used; a voice outside the
            // list falls back to the first of the list.
            'voices' => EnvDefault::get('MIDA_REALTIME_VOICES', 'marin,cedar,coral,shimmer'),
            'voice' => EnvDefault::get('MIDA_REALTIME_VOICE', 'marin'),
            // Appended after the European-Portuguese rule, for tuning by ear without a deploy.
            'instructions_extra' => EnvDefault::get('MIDA_REALTIME_INSTRUCTIONS_EXTRA', ''),
            // server_vad | semantic_vad | none (none: the person ends each turn with the
            // mic button). The VAD numbers apply to server_vad, eagerness to semantic_vad;
            // empty = Azure's own default.
            'turn_detection' => EnvDefault::get('MIDA_REALTIME_TURN_DETECTION', 'server_vad'),
            'vad_threshold' => EnvDefault::get('MIDA_REALTIME_VAD_THRESHOLD', ''),
            'vad_prefix_padding_ms' => EnvDefault::get('MIDA_REALTIME_VAD_PREFIX_PADDING_MS', ''),
            'vad_silence_ms' => EnvDefault::get('MIDA_REALTIME_VAD_SILENCE_MS', ''),
            'vad_eagerness' => EnvDefault::get('MIDA_REALTIME_VAD_EAGERNESS', ''),
            // Optional transcription deployment for what the person says (shown in the chat).
            // Empty = off; Mida's own words are always shown.
            // LF-1919: without it Azure never transcribes the person, so the chat showed only Mida's side.
            // Accepted by the gpt-realtime-2.1 resource (client_secrets 200 on DEV, 20/11). An unset or empty
            // variable gives this default (EnvDefault); to turn transcription OFF write `(empty)` or a single space.
            'transcription_model' => EnvDefault::get('MIDA_REALTIME_TRANSCRIPTION_MODEL', 'gpt-4o-mini-transcribe'),
            'transcription_language' => EnvDefault::get('MIDA_REALTIME_TRANSCRIPTION_LANGUAGE', 'pt'),
            // LF-1919 FAIL 1: who transcribes the person. `speech` = the browser, with the chain's
            // Azure Speech pt-PT recogniser (MIDA_SPEECH_KEY; then no transcription model is sent
            // to Azure OpenAI); `realtime` = the transcription model above. Empty = `speech` where
            // the Speech key exists, else `realtime` (MidaRealtimeSession::userTranscription).
            'user_transcription' => EnvDefault::get('MIDA_USER_TRANSCRIPTION', ''),
            // Seconds the ephemeral secret lives (sent as expires_after; 10..7200). Empty =
            // Azure's default, and the browser then assumes the shortest plausible life.
            'secret_ttl' => EnvDefault::get('MIDA_REALTIME_SECRET_TTL', ''),
            // Timeouts, in seconds: the server's mint call to Azure, the browser's wait on
            // the tool endpoint and on the WebRTC SDP exchange.
            'mint_timeout' => EnvDefault::get('MIDA_REALTIME_MINT_TIMEOUT', 10),
            'tool_timeout' => EnvDefault::get('MIDA_REALTIME_TOOL_TIMEOUT', 60),
            'connect_timeout' => EnvDefault::get('MIDA_REALTIME_CONNECT_TIMEOUT', 15),
            // Cap on each spoken answer (max_output_tokens). Empty = Azure's default ("inf").
            'max_output_tokens' => EnvDefault::get('MIDA_REALTIME_MAX_OUTPUT_TOKENS', ''),
            // speech | none: when the session cannot be minted, the browser falls back to
            // today's speech chain (or the browser voice where there is no Speech key).
            'fallback' => EnvDefault::get('MIDA_REALTIME_FALLBACK', 'speech'),
            // Requests per minute per user on the session and tool endpoints.
            'rate_per_minute' => EnvDefault::get('MIDA_REALTIME_RATE_PER_MINUTE', 30),
            // EXTRA tools not offered by voice (comma-separated). It only adds to the fixed
            // safety list MidaRealtimeSession::ALWAYS_EXCLUDED_TOOLS (memory, navigation,
            // browser, process emails), which no variable can remove. Empty = only that list.
            'excluded_tools' => EnvDefault::get('MIDA_REALTIME_EXCLUDED_TOOLS', ''),
            // Lip-sync from the loudness (RMS 0..1) of her voice: below `silence` the mouth
            // is closed; then nearly closed, half open, open, and wide open above `high`.
            'lipsync_silence' => EnvDefault::get('MIDA_REALTIME_LIPSYNC_SILENCE', 0.015),
            'lipsync_low' => EnvDefault::get('MIDA_REALTIME_LIPSYNC_LOW', 0.04),
            'lipsync_mid' => EnvDefault::get('MIDA_REALTIME_LIPSYNC_MID', 0.08),
            'lipsync_high' => EnvDefault::get('MIDA_REALTIME_LIPSYNC_HIGH', 0.14),
            // Circuit breaker (MidaRealtimeBreaker, app-wide, in the cache): after this many
            // consecutive mint failures/timeouts (browser-reported WebRTC failures count
            // too, at most one per user per cooldown) the session endpoint answers 503 +
            // fallback without calling Azure for `cooldown` seconds, then lets ONE attempt
            // through (half-open): success closes it, failure opens it again.
            'breaker_failures' => EnvDefault::get('MIDA_REALTIME_BREAKER_FAILURES', 3),
            'breaker_cooldown' => EnvDefault::get('MIDA_REALTIME_BREAKER_COOLDOWN', 300),
            // Usage reported by the browser from each response.done (the audio goes browser
            // → Azure, so the server never sees it): requests per minute per user, and the
            // ceiling of any one token count in one response (a larger value is clamped).
            'usage_rate_per_minute' => EnvDefault::get('MIDA_REALTIME_USAGE_RATE_PER_MINUTE', 60),
            'usage_max_tokens' => EnvDefault::get('MIDA_REALTIME_USAGE_MAX_TOKENS', 100000),
            // LF-101111: spoken turns the browser saves in the Mida history, per user per minute.
            'turns_rate_per_minute' => EnvDefault::get('MIDA_REALTIME_TURNS_RATE_PER_MINUTE', 60),
            // Seconds after minting a session during which that person may report usage
            // or a WebRTC failure: no session, nothing to report.
            'report_window' => EnvDefault::get('MIDA_REALTIME_REPORT_WINDOW', 7200),
        ],

        'azure' => [
            'endpoint' => env('MIDA_AZURE_ENDPOINT'),
            'api_key' => env('MIDA_AZURE_API_KEY'),
            'deployment' => EnvDefault::get('MIDA_AZURE_DEPLOYMENT', 'gpt-4-1'),
            'api_version' => EnvDefault::get('MIDA_AZURE_API_VERSION', '2024-10-21'),
            // LF-101015 — gpt-5 / o-series deployments refuse `max_tokens` and `temperature`:
            // they take `max_completion_tokens` (reasoning included) and no temperature.
            // auto = decided by the deployment name; true/false force it. Those models also
            // need MIDA_AZURE_API_VERSION >= 2024-12-01-preview.
            'reasoning_params' => EnvDefault::get('MIDA_AZURE_REASONING_PARAMS', 'auto'),
            // Embeddings deployment for the product-docs knowledge base. Shares
            // the same endpoint / api_key / api_version as the chat deployment.
            'embedding_deployment' => env('MIDA_AZURE_EMBEDDING_DEPLOYMENT', 'text-embedding-3-small'),
        ],

        // Product-docs knowledge base (RVS IPC/CG documents) retrieval tuning.
        'knowledge' => [
            'top_k' => (int) env('MIDA_KNOWLEDGE_TOP_K', 5),
            'min_score' => (float) env('MIDA_KNOWLEDGE_MIN_SCORE', 0.25),
        ],

        // LF-101135 — quando o Azure dos embeddings falha na PERGUNTA (timeout, 5xx,
        // 429, sem configuração), as pesquisas da Mida (produtos, manual, documentos
        // internos, DRE, ASF/BdP/IMPIC) podem cair para uma pesquisa por palavras
        // sobre os mesmos excertos, com os mesmos filtros, em vez de darem erro.
        // Desligado por omissão = o comportamento de sempre (erro / «nada encontrado»).
        // A ingestão e a resposta automática aos tickets nunca usam isto.
        'search_fallback' => [
            'keyword' => filter_var(EnvDefault::get('MIDA_SEARCH_KEYWORD_FALLBACK', false), FILTER_VALIDATE_BOOL),
            // Fração dos termos da pergunta que um excerto tem de conter (0-1).
            'keyword_min_score' => (float) EnvDefault::get('MIDA_SEARCH_KEYWORD_MIN_SCORE', 0.5),
            // Só a pergunta (nunca a ingestão): segundos por pedido e tentativas
            // (429). Por omissão os de sempre; com o fallback ligado, valores baixos
            // fazem a Mida responder logo por palavras em vez de esperar.
            'query_timeout' => (int) EnvDefault::get('MIDA_EMBEDDINGS_QUERY_TIMEOUT', 60),
            'query_attempts' => (int) EnvDefault::get('MIDA_EMBEDDINGS_QUERY_ATTEMPTS', 3),
        ],

        // User-manual (how-to articles) retrieval tuning.
        'manual' => [
            'top_k' => (int) env('MIDA_MANUAL_TOP_K', 4),
            'min_score' => (float) env('MIDA_MANUAL_MIN_SCORE', 0.25),
            // LF-100457: split articles on their markdown headings (MidaManualMarkdownSplitter)
            // instead of the PDF chunker's blind windows. Re-index after changing it.
            'markdown_sections' => (bool) EnvDefault::get('MIDA_MANUAL_MARKDOWN_SECTIONS', false),
        ],

        // Diário da República: official daily RSS/PDF feeds, filtered through
        // an explicit LF relevance policy before any document is downloaded.
        'dre' => [
            'feeds' => [
                [
                    'key' => 'series_i',
                    'url' => env('MIDA_DRE_SERIES_I_FEED_URL', 'https://files.diariodarepublica.pt/rss/serie1.xml'),
                    'series' => 'I',
                    'part' => null,
                ],
                [
                    'key' => 'series_ii_e',
                    'url' => env('MIDA_DRE_SERIES_II_E_FEED_URL', 'https://files.diariodarepublica.pt/rss/serie2&parte=e.xml'),
                    'series' => 'II',
                    'part' => 'E',
                ],
            ],
            'pdftotext_bin' => trim((string) env('MIDA_DRE_PDFTOTEXT_BIN')) ?: 'pdftotext',
            'max_pdf_bytes' => (int) env('MIDA_DRE_MAX_PDF_BYTES', 15 * 1024 * 1024),
            'timeout_seconds' => (int) env('MIDA_DRE_TIMEOUT_SECONDS', 30),
            'connect_timeout_seconds' => (int) env('MIDA_DRE_CONNECT_TIMEOUT_SECONDS', 10),
            'top_k' => (int) env('MIDA_DRE_TOP_K', 5),
            'min_score' => (float) env('MIDA_DRE_MIN_SCORE', 0.25),
            // These are LF defaults, intentionally isolated from the parser and
            // sync pipeline so they can later be replaced per company.
            'relevance' => [
                'series_i' => [
                    'allowed_document_types' => [
                        'Lei', 'Decreto-Lei', 'Decreto Regulamentar', 'Portaria',
                        'Resolução do Conselho de Ministros', 'Lei Orgânica', 'Declaração de Retificação',
                    ],
                    // The RSS concatenates issuer and summary without a field
                    // separator. Only exact, known prefixes are extracted.
                    'origin_institutions' => [
                        'Presidência do Conselho de Ministros',
                        'Assembleia da República',
                        'Finanças',
                    ],
                    'topics' => [
                        'fiscal' => [
                            'imposto municipal sobre as transmissões onerosas', 'cimt',
                            'imposto municipal sobre transmissões', 'imt',
                            'imposto do selo', 'orçamento do estado',
                        ],
                        'insurance' => [
                            'atividade seguradora', 'empresas de seguros', 'contrato de seguro',
                            'contratos de seguro', 'distribuição de seguros', 'mediação de seguros',
                            'mediador de seguros', 'resseguro', 'fundos de pensões',
                            'seguro obrigatório', 'seguros obrigatórios', 'seguro de vida',
                            'seguro de responsabilidade civil',
                        ],
                        'credit' => [
                            'intermediação de crédito', 'intermediário de crédito',
                            'intermediários de crédito', 'crédito aos consumidores',
                            'contratos de crédito', 'crédito à habitação', 'crédito hipotecário',
                        ],
                        'banking_finance' => [
                            'instituições de crédito', 'cliente bancário', 'clientes bancários',
                            'serviços de pagamento', 'contas de pagamento', 'depósitos bancários',
                        ],
                        'real_estate' => [
                            'mediação imobiliária', 'mediador imobiliário', 'atividade imobiliária',
                            'angariação imobiliária',
                        ],
                        'consumer_protection' => [
                            'proteção do consumidor', 'defesa do consumidor',
                            'livro de reclamações', 'resolução alternativa de litígios de consumo',
                        ],
                        'aml_cft' => [
                            'branqueamento de capitais', 'financiamento do terrorismo',
                        ],
                        'data_protection' => [
                            'regulamento geral sobre a proteção de dados', 'proteção de dados pessoais',
                            'tratamento de dados pessoais', 'rgpd',
                        ],
                    ],
                ],
                'series_ii_e' => [
                    'institutions' => [
                        'Autoridade de Supervisão de Seguros e Fundos de Pensões' => [
                            'category' => 'asf_regulatory_act',
                            'allowed_document_types' => ['Norma Regulamentar', 'Declaração de Retificação'],
                            'required_terms' => ['norma regulamentar'],
                            'excluded_terms' => [],
                        ],
                        'Banco de Portugal' => [
                            'category' => 'bdp_regulatory_act',
                            'allowed_document_types' => ['Aviso', 'Declaração de Retificação'],
                            'required_terms' => [
                                'regulamenta', 'regime jurídico', 'regime aplicável', 'requisitos',
                                'intermediação de crédito', 'intermediários de crédito',
                                'crédito aos consumidores', 'crédito à habitação', 'cliente bancário',
                                'clientes bancários', 'serviços de pagamento', 'deveres de informação',
                                'branqueamento de capitais', 'financiamento do terrorismo',
                                'altera o aviso do banco de portugal',
                                'procede à alteração do aviso do banco de portugal',
                                'retifica o aviso do banco de portugal',
                            ],
                            'excluded_terms' => [
                                'entrada em circulação', 'moeda corrente comemorativa',
                                'moeda de coleção', 'procedimento concursal', 'período experimental',
                            ],
                        ],
                    ],
                ],
            ],
        ],

        // Official regulatory sources added after the DRE pilot. Discovery is
        // source-specific; extraction, idempotent persistence and search are shared.
        'external' => [
            'pdftotext_bin' => trim((string) env('MIDA_EXTERNAL_PDFTOTEXT_BIN')) ?: 'pdftotext',
            'max_listing_bytes' => (int) env('MIDA_EXTERNAL_MAX_LISTING_BYTES', 4 * 1024 * 1024),
            'max_pdf_bytes' => (int) env('MIDA_EXTERNAL_MAX_PDF_BYTES', 20 * 1024 * 1024),
            'timeout_seconds' => (int) env('MIDA_EXTERNAL_TIMEOUT_SECONDS', 30),
            'connect_timeout_seconds' => (int) env('MIDA_EXTERNAL_CONNECT_TIMEOUT_SECONDS', 10),
            'top_k' => (int) env('MIDA_EXTERNAL_TOP_K', 5),
            'min_score' => (float) env('MIDA_EXTERNAL_MIN_SCORE', 0.25),
            // BLOCKED, verified 2026-09-21: every path on www.asf.com.pt, robots.txt
            // and sitemap.xml included, answers HTTP 200 with an F5/Shape ("TSPD")
            // JavaScript bot-defense interstitial. ASF documents an RSS service,
            // but no server-to-server endpoint usable by this backend is currently
            // configured. We do not work around the shield; these URLs remain ready
            // for allowlisting or another officially authorised channel.
            'asf' => [
                'listing_urls' => [
                    'https://www.asf.com.pt/regula%C3%A7%C3%A3o/empresas-de-seguros/regime-comportamental',
                    'https://www.asf.com.pt/regula%C3%A7%C3%A3o/empresas-de-seguros/distribui%C3%A7%C3%A3o-de-seguros-e-resseguros',
                    'https://www.asf.com.pt/constitui%C3%A7%C3%A3o-e-funcionamento-dos-fundos-de-pens%C3%B5es-e-entidades-de-fundos-de-pens%C3%B5es',
                ],
            ],
            // BLOCKED, verified 2026-09-21: www.bportugal.pt and
            // clientebancario.bportugal.pt answer HTTP 403 with a Cloudflare managed
            // challenge (Cf-Mitigated: challenge) on the pages needed for discovery.
            // BPstat is out of scope by product decision. Same rule as ASF: the shield
            // is not bypassed; an official feed/API/manifest can be configured later.
            'bdp' => [
                'listing_url' => 'https://www.bportugal.pt/publicacoes',
            ],
            // The only one of the three reachable server-to-server: official HTML
            // listings linking straight to the PDFs under /impic/assets/.
            'impic' => [
                'listing_urls' => [
                    'https://www.impic.pt/impic/pt-pt/circulares-e-informacoes/circulares-informativas',
                    'https://www.impic.pt/impic/pt-pt/circulares-e-informacoes/orientacoes-genericas',
                ],
            ],
        ],

        'max_tokens' => (int) env('MIDA_MAX_TOKENS', 2048),
        'temperature' => (float) env('MIDA_TEMPERATURE', 0.4),
        // Hard ceilings on the agentic tool loop (mirrors TheCalendar guardrails).
        'max_tool_iterations' => (int) env('MIDA_MAX_TOOL_ITERATIONS', 6),
        'timeout_seconds' => (int) env('MIDA_TIMEOUT_SECONDS', 90),
        // LF-100363 — orçamento de tokens do HISTÓRICO enviado ao modelo em cada
        // turno (estimado por caracteres, ver MidaChatService::withinBudget). Sem
        // ele a conversa inteira ia sempre: com mensagens de 4000 caracteres e
        // respostas de 2048 tokens, ~35 turnos passavam a janela de 128k do
        // gpt-4o (o deployment de DEV) e todos os pedidos seguintes davam 400.
        // 16000 deixa folga para o prompt de sistema + ferramentas (~9–12k
        // medidos em DEV) dentro dos 30k TPM do deployment de DEV. Vazio → omisso.
        'history_max_tokens' => max(1000, (int) EnvDefault::get('MIDA_HISTORY_MAX_TOKENS', 16000)),
    ],

    // LF-1468 — push para a app móvel (OneSignal, app «Grupo L&F App»). A app
    // faz OneSignal.Login(users.id), por isso o destinatário é o external_id =
    // users.id. INERTE sem a chave REST, e fora de produção mesmo com ela: o DEV
    // é uma cópia de prod com os mesmos users.id na mesma app OneSignal, e um
    // push de lá chegava a telemóveis reais (ver OneSignalPushService::ready()).
    // A chave tem allowlist de IPs só de prod: noutro sítio a API responde 401.
    'onesignal' => [
        'app_id' => EnvDefault::get('ONESIGNAL_APP_ID', 'c5dac825-5bd0-4508-bcc1-859820e3d54e'),
        'rest_key' => EnvDefault::get('ONESIGNAL_REST_KEY'),
        'api_url' => 'https://api.onesignal.com/notifications',
        // O link do push vai em data.url e a app só segue URLs deste domínio.
        'link_base' => 'https://lfimovida.pt',
        // Além de APP_ENV=production, o APP_URL tem de ser um destes hosts.
        'allowed_hosts' => ['lfimovida.pt', 'www.lfimovida.pt'],
    ],

    // LF-100054 — Leads Fase 3: lead ads da Meta (Facebook/Instagram).
    // DESLIGADO de origem e INERTE sem credenciais: com META_LEADS_ENABLED
    // falso o webhook (/webhooks/meta-leads) responde 404 e o
    // meta-leads:process não chama a Meta. A app Meta (verificação de negócio,
    // acesso à página) é da L&F e ainda não existe; os segredos vivem só no
    // ambiente (Coolify), nunca no repositório.
    'meta_leads' => [
        'enabled' => filter_var(EnvDefault::get('META_LEADS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        // Segredo da app Meta: assina cada POST do webhook (X-Hub-Signature-256).
        'app_secret' => EnvDefault::get('META_LEADS_APP_SECRET'),
        // O token que a Meta devolve no aperto de mão do webhook (GET).
        'verify_token' => EnvDefault::get('META_LEADS_VERIFY_TOKEN'),
        // Token de página com leads_retrieval, para ler cada lead na Graph API.
        'page_access_token' => EnvDefault::get('META_LEADS_PAGE_ACCESS_TOKEN'),
        'api_version' => EnvDefault::get('META_LEADS_API_VERSION', 'v21.0'),
        'graph_url' => EnvDefault::get('META_LEADS_GRAPH_URL', 'https://graph.facebook.com'),
        // Lista (vírgulas) das páginas da L&F; vazia = qualquer página da app.
        'page_ids' => EnvDefault::get('META_LEADS_PAGE_IDS', ''),
        // Interesse da lead por formulário: «formId:financiamento,formId2:seguro».
        'form_interests' => EnvDefault::get('META_LEADS_FORM_INTERESTS', ''),
        'default_interest' => EnvDefault::get('META_LEADS_DEFAULT_INTEREST', 'seguro'),
        // A `key` da caixa de consentimento de marketing no formulário da Meta
        // (custom_disclaimer_responses). Sem ela não se regista consentimento:
        // a pergunta não foi feita.
        'marketing_consent_key' => EnvDefault::get('META_LEADS_MARKETING_CONSENT_KEY'),
        // A frase dessa caixa, por formulário (JSON {"formId": "texto"}), tal como
        // a pessoa a viu na Meta. Sem a frase não se regista consentimento.
        'consent_texts' => EnvDefault::get('META_LEADS_CONSENT_TEXTS', ''),
        // Linhas de meta_lead_events (só ids) tratadas há mais do que isto saem.
        'event_retention_days' => (int) EnvDefault::get('META_LEADS_EVENT_RETENTION_DAYS', 90),
    ],

    // WhatsApp Business Platform — Meta Cloud API (graph.facebook.com).
    // Outbound transactional channel (LF-152 Phase 1). INERT without
    // credentials: the WhatsAppService sends NOTHING unless the credentials are
    // set, the admin switch on /admin/definicoes-email is on (GeneralSetting
    // `whatsapp_enabled`) AND the target client has opted in.
    'whatsapp' => [
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
        // LF-1773: insurance messages leave from their own number on the same
        // WABA. Empty = the number above (configured per environment, never
        // in code).
        'insurance_phone_number_id' => EnvDefault::get('WHATSAPP_INSURANCE_PHONE_NUMBER_ID'),
        'token' => env('WHATSAPP_TOKEN'),
        // LF-1473: outside production on lfimovida.pt (DEV, stagings) a message
        // only leaves to these numbers (comma list, E.164); anything else is
        // recorded as «não enviado (ambiente de testes)». Optional override:
        // every other number is redirected to that single one instead (the
        // WhatsApp twin of MAIL_OVERRIDE_RECIPIENT). Inert in production.
        'dev_allowed_recipients' => EnvDefault::get('WHATSAPP_DEV_ALLOWED_RECIPIENTS'),
        'dev_override_recipient' => EnvDefault::get('WHATSAPP_DEV_OVERRIDE_RECIPIENT'),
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
        // LF-100656: durante quantos dias uma mensagem que enviámos a um número
        // decide para que processo vai a resposta desse número. Sem envio nesta
        // janela e com o número em vários processos abertos, a mensagem fica em
        // «WhatsApp por associar» e a gestora escolhe o processo.
        'reply_routing_days' => (int) EnvDefault::get('WHATSAPP_REPLY_ROUTING_DAYS', 30),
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

            // LF-1460 — documentos do imóvel para a avaliação. Os templates
            // ainda têm de ser criados e aprovados na Meta pela L&F; até lá o
            // canal destes tipos fica em «Email» (o envio é recusado e só fica
            // no log), exatamente como os restantes desta lista.
            'funding_property_documents_request' => env('WHATSAPP_TEMPLATE_PROPERTY_DOCS_REQUEST', 'funding_property_documents_request'),
            'funding_property_documents_reminder' => env('WHATSAPP_TEMPLATE_PROPERTY_DOCS_REMINDER', 'funding_property_documents_reminder'),

            // LF-1773 — the insurance holder's «proposta recebida» message (one
            // link: confirm the data + RGPD, and the contact preferences). L&F
            // creates and gets it approved on their Meta account
            // (docs/features/whatsapp-meta-access.md); until then the type's
            // channel stays «Email».
            'insurance_proposal_received_client' => env('WHATSAPP_TEMPLATE_INSURANCE_PROPOSAL_RECEIVED', 'insurance_proposal_received_client'),
            // LF-101106 — its policy variant, sent by «Reenviar pedido» once the
            // policy is issued. Same path: approved on Meta, then its own row's
            // channel goes to «both».
            'insurance_policy_issued_client' => env('WHATSAPP_TEMPLATE_INSURANCE_POLICY_ISSUED', 'insurance_policy_issued_client'),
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

    // All three gates require an explicit decision before sending CC images to Azure.
    'citizen_card' => [
        'enabled' => EnvDefault::get('CC_EXTRACTION_ENABLED', false),
        'legal_approved' => EnvDefault::get('CC_EXTRACTION_LEGAL_APPROVED', false),
        'provider_approved' => EnvDefault::get('CC_EXTRACTION_PROVIDER_APPROVED', false),
        // LF-1556 — o CC como primeiro passo da emissão de propostas (lê mais
        // campos do que a #691 e antes de haver consentimento RGPD assinado:
        // o consultor confirma que o titular autorizou). Só com os três acima.
        'emission_enabled' => EnvDefault::get('CC_EXTRACTION_EMISSION_ENABLED', false),
    ],

    // LF-1113 fase 1b — consentimento RGPD por pessoa nas propostas de seguro e
    // correção de nome / data de nascimento depois de submetida. Desligados por
    // omissão: desligado = o comportamento de antes, sem linhas nem emails.
    'insurance_rgpd' => [
        // Passo no assistente, cartão no detalhe, página pública, emails e o
        // leitor do CC no detalhe do seguro.
        'consent_enabled' => EnvDefault::get('INSURANCE_RGPD_CONSENT_ENABLED', false),
        // Edição manual do nome / data de nascimento (a edição via CC exige as duas).
        'person_edit_enabled' => EnvDefault::get('INSURANCE_PERSON_EDIT_ENABLED', false),
    ],

    // LF-1773 — the insurance client's contact authorisation: the WhatsApp
    // question in the wizard, the «proposta recebida» message on submit, the
    // contact preferences on the public pages, the email hold-back and the
    // Comunicações gate. Off by default: off = the behaviour before LF-1773.
    'insurance_contact_consent' => [
        'enabled' => EnvDefault::get('INSURANCE_CONTACT_CONSENT_ENABLED', false),
    ],

    // FINE (Ficha de Informação Normalizada Europeia) auto-analysis. Reuses the
    // Mida Azure OpenAI deployment for extraction — no separate AI stack. Inert
    // until FINE_EXTRACTION_ENABLED is on AND Mida's Azure endpoint/key are set.
    'fine' => [
        'enabled' => EnvDefault::get('FINE_EXTRACTION_ENABLED', false),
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
        // LF-100612 — o limite de resposta da FINE no FIREWORKS, separado do do
        // Azure: o DeepSeek V4.1 Flash raciocina antes de responder e esse
        // raciocínio conta para o limite (04/11, 9 FINEs reais: com 4000, 7 de
        // 13 leituras chegaram cortadas; uma precisou de 4697 de raciocínio + ~400
        // de resposta). Não reserva quota nenhuma (o Fireworks não desconta
        // max_tokens à cabeça como o Azure). Mais não ajuda: medido a 04/11, o
        // raciocínio às vezes dispara (16 000 de 16 000 em 77–96 s, na mesma FINE
        // que noutra leitura acabou com 4 678 em 25 s); a ~170–210 tokens/s,
        // 12 000 é o que cabe nos 60 s de FINE_FIREWORKS_TIMEOUT_SECONDS — passado
        // isso, o Azure lê.
        'fireworks_max_tokens' => max(1000, (int) EnvDefault::get('FINE_FIREWORKS_MAX_TOKENS', 12000)),
        // Tempo máximo de UM pedido ao Fireworks na FINE; passado ele, a mesma
        // leitura vai ao Azure (com FINE_REQUEST_TIMEOUT_SECONDS).
        'fireworks_timeout_seconds' => max(10, (int) EnvDefault::get('FINE_FIREWORKS_TIMEOUT_SECONDS', 60)),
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
        // LF-1524 — o texto da FINE lê-se TODO. Real bank FINEs run 18–29 pages /
        // ~50k–125k chars and go in ONE request, as always. A longer text (87
        // pages, processo 5054) is split on page boundaries into parts of at
        // most FINE_CHUNK_MAX_CHARS, read one after the other and merged
        // (FineExtractionService::extractText). Medido: 200k caracteres de uma
        // FINE real ≈ 42k tokens (prod, 26/10); texto denso com quadros ≈ 72k
        // (o antigo «≈ 50k tokens» estava errado). 150k ≈ 32k tokens reais: uma
        // parte + o prompt + a resposta cabem na quota por minuto (prod 150k,
        // dev 50k). `?:`/is_numeric pela mesma razão dos outros (env vazia).
        'chunk_max_chars' => is_numeric(env('FINE_CHUNK_MAX_CHARS')) ? max(1000, (int) env('FINE_CHUNK_MAX_CHARS')) : 150000,
        // Limite de SEGURANÇA do texto todo (antes era o corte de cada FINE, aos
        // 200k). O que passar dele não se lê e o ecrã de revisão diz «Só foram
        // lidas as páginas 1–N de M». 0 = sem limite.
        'max_chars' => is_numeric(env('FINE_MAX_CHARS')) ? max(0, (int) env('FINE_MAX_CHARS')) : 1500000,
        // Num texto que não cabe num pedido, as páginas que são SÓ quadro de
        // amortização (plano financeiro) não vão ao modelo (FineTextChunker).
        'skip_repayment_tables' => filter_var(EnvDefault::get('FINE_SKIP_REPAYMENT_TABLES', true), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true,
        // Tempo máximo de UMA análise (texto, OCR e imagens, todas as partes).
        // Não há fila de trabalhos em produção (QUEUE_CONNECTION=sync, LF-100160):
        // a análise corre no pedido web, e o Apache dá 300 s. Uma parte nova só
        // começa se couber (FINE_PART_MIN_SECONDS, ou a parte mais lenta até ali);
        // senão a análise acaba com o que leu e diz que páginas faltam. 0 = sem prazo.
        'total_budget_seconds' => max(0, (int) EnvDefault::get('FINE_TOTAL_BUDGET_SECONDS', 240)),
        'part_min_seconds' => max(0, (int) EnvDefault::get('FINE_PART_MIN_SECONDS', 30)),
        // A FATIA da quota por minuto do deployment que as FINEs podem usar,
        // partilhada entre análises ao mesmo tempo (cache). Prod: o
        // `thecalendar-openai` tem 150k e é partilhado com o TheCalendar, por isso
        // 100k por omissão (revisão #762); dev (`lf-fines-openai`, 50k): 40000.
        // As partes esperam pela janela em vez de baterem num 429; 0 = só o
        // tratamento do 429 no provider (Retry-After / x-ratelimit-reset-*).
        'tokens_per_minute' => max(0, (int) EnvDefault::get('FINE_TOKENS_PER_MINUTE', 100000)),
        // Estimativa de caracteres por token antes da primeira resposta (depois
        // usa-se o rácio real): 3 é prudente (texto real 4,8; quadros 2,8).
        'chars_per_token' => max(0.5, (float) EnvDefault::get('FINE_CHARS_PER_TOKEN', 3)),
        // LF-1524 — tamanho máximo do PDF carregado, em MB (era 20 fixo; uma FINE
        // de 87 páginas digitalizada a 150 dpi tem ~30 MB). O PHP aceita 2 GB e o
        // Apache 2,2 GB (Dockerfile), por isso só este limite conta.
        'max_upload_mb' => max(1, (int) EnvDefault::get('FINE_MAX_UPLOAD_MB', 40)),
        // LF-100447 — quando o texto do PDF não se lê (vazio, digitalizado, ou
        // fontes Type 3 sem ToUnicode que dão letras trocadas), as páginas vão
        // ao modelo como imagens. pdftoppm é do mesmo poppler-utils que o
        // pdftotext; `?:` pela mesma razão do pdftotext_bin.
        'pdftoppm_bin' => trim((string) env('FINE_PDFTOPPM_BIN')) ?: 'pdftoppm',
        // LF-1524 — limite de SEGURANÇA das páginas lidas por OCR ou como imagem
        // (era 30 e as páginas 31+ perdiam-se com uma linha no log). As páginas
        // leem-se todas, em lotes/partes, até ao prazo da análise; o que ficar
        // por ler aparece no ecrã de revisão. Cada página A4 a 1024 px ≈ 765
        // tokens de entrada (o Azure reserva ~1250).
        'vision_max_pages' => is_numeric(env('FINE_VISION_MAX_PAGES')) ? max(1, (int) env('FINE_VISION_MAX_PAGES')) : 200,
        // Lado maior de cada página, em píxeis (ver FineExtractionService::pdfToImages).
        'vision_scale_to' => is_numeric(env('FINE_VISION_SCALE_TO')) ? max(256, (int) env('FINE_VISION_SCALE_TO')) : 1024,
        // Tokens de entrada que UM pedido de imagens pode pedir (páginas + prompt +
        // resposta máxima, que o Azure reserva à cabeça na quota por minuto). Se a
        // FINE não couber, lê-se em partes sequenciais, cada uma a completar o
        // JSON da anterior. Medido em dev (01/10): ~900 tokens reais por página a
        // 1024 px, mas o Azure reserva ~1250.
        'vision_max_input_tokens' => is_numeric(env('FINE_VISION_MAX_INPUT_TOKENS')) ? max(1000, (int) env('FINE_VISION_MAX_INPUT_TOKENS')) : 36000,
        'vision_tokens_per_page' => is_numeric(env('FINE_VISION_TOKENS_PER_PAGE')) ? max(1, (int) env('FINE_VISION_TOKENS_PER_PAGE')) : 1250,
        // Páginas no máximo em CADA pedido de imagens (FINE_VISION_MAX_PAGES_PER_PART):
        // em dev a 01/10, 20 imagens num só pedido voltaram vazias (chars 0) e 3
        // páginas leram-se bem — por isso cada parte leva poucas, mesmo que no
        // orçamento coubessem mais. Mínimo 2, pela sobreposição de uma página.
        'vision_max_pages_per_part' => is_numeric(env('FINE_VISION_MAX_PAGES_PER_PART')) ? max(2, (int) env('FINE_VISION_MAX_PAGES_PER_PART')) : 6,
        // Tempo máximo de UM pedido ao Azure na FINE (a Mida fica com 60 s): o
        // modelo demora mais a ler 30 imagens do que 100k caracteres de texto.
        'request_timeout_seconds' => is_numeric(env('FINE_REQUEST_TIMEOUT_SECONDS')) ? max(10, (int) env('FINE_REQUEST_TIMEOUT_SECONDS')) : 150,
        // LF-100447 (seguimento) — OCR local antes da leitura por imagens: quando
        // o texto não se lê, as páginas passam por pdftoppm + tesseract e o texto
        // segue pelo caminho de uma FINE legível (um só pedido ao modelo). Só se
        // o OCR falhar, passar o orçamento de tempo ou der texto ilegível é que
        // as páginas vão como imagens. EnvDefault pela mesma razão do `?:` acima.
        // "0", "false", "off" e "no" desligam o OCR; qualquer outra coisa deixa-o ligado.
        'ocr_enabled' => filter_var(EnvDefault::get('FINE_OCR_ENABLED', true), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true,
        'tesseract_bin' => trim((string) EnvDefault::get('FINE_TESSERACT_BIN')) ?: 'tesseract',
        'pdfinfo_bin' => trim((string) EnvDefault::get('FINE_PDFINFO_BIN')) ?: 'pdfinfo',
        'pdfunite_bin' => trim((string) EnvDefault::get('FINE_PDFUNITE_BIN')) ?: 'pdfunite',
        'ocr_lang' => trim((string) EnvDefault::get('FINE_OCR_LANG')) ?: 'por',
        // Lado maior da página renderizada, em píxeis (2400 ≈ A4 a 200 dpi, ~15 s
        // para 27 páginas Type 3). É um limite de píxeis e não uma resolução: uma
        // página enorme (planta, A0) custava gigabytes de memória a 200 dpi.
        'ocr_scale_to' => max(600, (int) EnvDefault::get('FINE_OCR_SCALE_TO', 2400)),
        // Processos de render/OCR ao mesmo tempo NUM pedido (cada um usa 1 CPU):
        // por omissão metade dos CPUs da máquina, no máximo 6 (dev: 12 CPUs -> 6;
        // a caixa de produção tem 4 -> 2).
        'ocr_concurrency' => max(1, (int) EnvDefault::get('FINE_OCR_CONCURRENCY', fn () => max(1, min(6, intdiv(\App\Services\Fine\FineOcr::cpuCount(), 2))))),
        // OCRs ao mesmo tempo no servidor, entre pedidos. Sem lugar livre em 10 s,
        // lêem-se as páginas como imagens.
        'ocr_max_runs' => max(1, (int) EnvDefault::get('FINE_OCR_MAX_RUNS', 2)),
        // Orçamento de tempo de cada LOTE de OCR (FINE_OCR_BATCH_PAGES páginas, 30:
        // uma FINE normal é um lote só, como antes); passado no primeiro, lê-se
        // como imagens. LF-1524 — os lotes seguintes correm até
        // FINE_OCR_TOTAL_BUDGET_SECONDS desde o início da análise (o modelo
        // ainda tem de ler o texto); um que falhe ou não caiba pára o OCR e o
        // ecrã de revisão diz que páginas faltam.
        'ocr_budget_seconds' => max(1, (int) EnvDefault::get('FINE_OCR_BUDGET_SECONDS', 60)),
        'ocr_batch_pages' => max(1, (int) EnvDefault::get('FINE_OCR_BATCH_PAGES', 30)),
        'ocr_total_budget_seconds' => max(1, (int) EnvDefault::get('FINE_OCR_TOTAL_BUDGET_SECONDS', 150)),
        // Segundos a esperar por um lugar de OCR (ver ocr_max_runs) antes de desistir.
        'ocr_slot_wait_seconds' => max(0, (int) EnvDefault::get('FINE_OCR_SLOT_WAIT_SECONDS', 10)),
        // Tempo máximo de UM passo (render ou OCR de uma página); o orçamento acima
        // é o de todo o OCR.
        'ocr_step_timeout_seconds' => max(1, (int) EnvDefault::get('FINE_OCR_STEP_TIMEOUT_SECONDS', 60)),
        // Depois destes segundos desde o início da extração (espera por lugar, OCR e
        // pedido ao modelo incluídos) já não se tenta a leitura por imagem, depois
        // de um OCR que falhou ou de um texto de OCR sem FINE: ela leva 2–4 min e
        // o pedido web tem 300 s. Mais vale a mensagem que diz o que fazer.
        'vision_after_ocr_seconds' => max(0, (int) EnvDefault::get('FINE_VISION_AFTER_OCR_SECONDS', 90)),
        // Diretório do OCR/FINE/CC (páginas de clientes, 0700). Por omissão no
        // volume storage, partilhado pelos contentores app (onde o OCR corre) e
        // scheduler (onde o fine:sweep-ocr-temp varre o que um crash deixou);
        // o /tmp de cada contentor não se vê do outro (#691 F5).
        'ocr_tmp_dir' => trim((string) EnvDefault::get('FINE_OCR_TMP_DIR', fn () => storage_path('app/ocr-tmp'))),
        // `nice` dos processos de OCR (0 = sem nice).
        'ocr_nice' => max(0, min(19, (int) EnvDefault::get('FINE_OCR_NICE', 10))),
    ],

    // LF-100261 — avisos no Discord quando a API da Real Vida cai e quando
    // volta. Vazio = desligado (dev e stagings não enviam nada).
    'rvs_alerts' => [
        'discord_webhook' => (string) EnvDefault::get('DISCORD_ALERTS_WEBHOOK', ''),
        // Histerese: «em baixo» só com N falhas na janela; «recuperada» só com
        // N sucessos seguidos ou X segundos sem falhas desde a última.
        'down_failures' => max(1, (int) EnvDefault::get('RVS_ALERT_DOWN_FAILURES', 2)),
        'down_window_seconds' => max(1, (int) EnvDefault::get('RVS_ALERT_DOWN_WINDOW_SECONDS', 300)),
        'recover_successes' => max(1, (int) EnvDefault::get('RVS_ALERT_RECOVER_SUCCESSES', 3)),
        'recover_quiet_seconds' => max(1, (int) EnvDefault::get('RVS_ALERT_RECOVER_QUIET_SECONDS', 600)),
    ],


    // LF-1558 — Marketing → Estúdio: imagens geradas por IA (post, story, flyer).
    // Desligado por omissão (MARKETING_STUDIO_ENABLED). Sem deployment de imagem
    // configurado o Estúdio abre e diz «indisponível»: nada é pedido ao Azure.
    // O endpoint e a chave caem nos da Mida quando não estão definidos (o
    // gpt-image-1 só existe em algumas regiões; um recurso próprio é o normal).
    'marketing_studio' => [
        'enabled' => filter_var(EnvDefault::get('MARKETING_STUDIO_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'image' => [
            'endpoint' => EnvDefault::get('MARKETING_STUDIO_IMAGE_ENDPOINT', fn () => env('MIDA_AZURE_ENDPOINT')),
            'api_key' => EnvDefault::get('MARKETING_STUDIO_IMAGE_API_KEY', fn () => env('MIDA_AZURE_API_KEY')),
            // Vazio = Estúdio indisponível. Ex.: gpt-image-1.
            'deployment' => EnvDefault::get('MARKETING_STUDIO_IMAGE_DEPLOYMENT', ''),
            'api_version' => EnvDefault::get('MARKETING_STUDIO_IMAGE_API_VERSION', '2025-04-01-preview'),
            // low | medium | high — o custo por imagem depende disto (ver cost_per_image_eur).
            'quality' => EnvDefault::get('MARKETING_STUDIO_IMAGE_QUALITY', 'medium'),
            'timeout' => (int) EnvDefault::get('MARKETING_STUDIO_IMAGE_TIMEOUT', 240),
        ],
        // LF-101136 — segunda via, usada só quando a primeira não responde
        // (ligação/tempo, 429, 5xx). Outro deployment Azure com a mesma API de
        // imagens (generations/edits). Deployment vazio = sem segunda via (hoje).
        'image_fallback' => [
            'endpoint' => EnvDefault::get('MARKETING_STUDIO_IMAGE_FALLBACK_ENDPOINT', ''),
            'api_key' => EnvDefault::get('MARKETING_STUDIO_IMAGE_FALLBACK_API_KEY', ''),
            'deployment' => EnvDefault::get('MARKETING_STUDIO_IMAGE_FALLBACK_DEPLOYMENT', ''),
            'api_version' => EnvDefault::get('MARKETING_STUDIO_IMAGE_FALLBACK_API_VERSION', '2025-04-01-preview'),
            // Vazio = não se envia `quality` (um modelo que não a conhece).
            'quality' => EnvDefault::get('MARKETING_STUDIO_IMAGE_FALLBACK_QUALITY', ''),
            'timeout' => (int) EnvDefault::get('MARKETING_STUDIO_IMAGE_FALLBACK_TIMEOUT', 120),
            // Imagens por pedido (1-4); menos do que as pedidas é aceite.
            'max_n' => (int) EnvDefault::get('MARKETING_STUDIO_IMAGE_FALLBACK_MAX_N', 1),
            // LF-101156 — custo por imagem (EUR) da segunda via, para o teto mensal.
            // Vazio/0 = o valor mais caro de cost_per_image_eur (prudente: nunca
            // reserva menos do que a segunda via pode custar).
            'cost_per_image_eur' => (float) EnvDefault::get('MARKETING_STUDIO_IMAGE_FALLBACK_COST_PER_IMAGE_EUR', 0),
        ],
        // Estimativa por imagem (EUR), por qualidade e formato do pedido
        // (square = 1024x1024; portrait = 1024x1536). Arredondada para cima a
        // partir do preço público do gpt-image-1 em USD; serve o teto global de
        // custo, não a fatura.
        'cost_per_image_eur' => [
            'low' => ['square' => 0.011, 'portrait' => 0.016],
            'medium' => ['square' => 0.042, 'portrait' => 0.063],
            'high' => ['square' => 0.167, 'portrait' => 0.25],
        ],
        // Cada imagem de referência (fotografia da casa, retrato da Mida) entra
        // como tokens de imagem: uma margem fixa por referência.
        'cost_per_reference_eur' => 0.01,
        // Retenção (inventário RGPD): o histórico e os ficheiros saem ao fim
        // deste número de dias (marketing-studio:purge, diário).
        'retention_days' => max(1, (int) EnvDefault::get('MARKETING_STUDIO_RETENTION_DAYS', 365)),
    ],
];
