<?php

namespace Tests\Unit\Mida;

use App\Services\Mida\MidaRealtimeSession;
use Tests\TestCase;

/**
 * LF-1919 — the pure parts of the gpt-realtime voice option: the config
 * defaults (unset = today's chain), every variable's override, the normalisers
 * and the conversion of the chat's tool definitions to realtime session tools.
 * No database.
 */
class MidaRealtimeSessionTest extends TestCase
{
    /** Every LF-1919 variable → [its key in services.mida.realtime, a non-default value]. */
    private const OVERRIDES = [
        'MIDA_VOICE_ENGINE' => ['engine', 'realtime'],
        'MIDA_REALTIME_SPEECH' => ['speech', 'realtime'],
        'MIDA_HYBRID_AZURE_VOICE' => ['hybrid_azure_voice', 'pt-PT-FernandaNeural'],
        'MIDA_REALTIME_ENDPOINT' => ['endpoint', 'https://rt-res.openai.azure.com'],
        'MIDA_REALTIME_API_KEY' => ['api_key', 'rt-key'],
        'MIDA_REALTIME_DEPLOYMENT' => ['deployment', 'gpt-realtime-x'],
        'MIDA_REALTIME_VOICES' => ['voices', 'cedar,marin'],
        'MIDA_REALTIME_VOICE' => ['voice', 'cedar'],
        'MIDA_REALTIME_INSTRUCTIONS_EXTRA' => ['instructions_extra', 'Fale devagar.'],
        'MIDA_REALTIME_TURN_DETECTION' => ['turn_detection', 'semantic_vad'],
        'MIDA_REALTIME_VAD_THRESHOLD' => ['vad_threshold', '0.7'],
        'MIDA_REALTIME_VAD_PREFIX_PADDING_MS' => ['vad_prefix_padding_ms', '200'],
        'MIDA_REALTIME_VAD_SILENCE_MS' => ['vad_silence_ms', '600'],
        'MIDA_REALTIME_VAD_EAGERNESS' => ['vad_eagerness', 'low'],
        'MIDA_REALTIME_TRANSCRIPTION_MODEL' => ['transcription_model', 'gpt-4o-transcribe-lf'],
        'MIDA_REALTIME_TRANSCRIPTION_LANGUAGE' => ['transcription_language', 'pt-PT'],
        'MIDA_USER_TRANSCRIPTION' => ['user_transcription', 'realtime'],
        'MIDA_REALTIME_SECRET_TTL' => ['secret_ttl', '300'],
        'MIDA_REALTIME_MINT_TIMEOUT' => ['mint_timeout', '5'],
        'MIDA_REALTIME_TOOL_TIMEOUT' => ['tool_timeout', '20'],
        'MIDA_REALTIME_CONNECT_TIMEOUT' => ['connect_timeout', '8'],
        'MIDA_REALTIME_MAX_OUTPUT_TOKENS' => ['max_output_tokens', '500'],
        'MIDA_REALTIME_FALLBACK' => ['fallback', 'none'],
        'MIDA_REALTIME_RATE_PER_MINUTE' => ['rate_per_minute', '12'],
        'MIDA_REALTIME_EXCLUDED_TOOLS' => ['excluded_tools', 'remember,forget'],
        'MIDA_REALTIME_LIPSYNC_SILENCE' => ['lipsync_silence', '0.02'],
        'MIDA_REALTIME_LIPSYNC_LOW' => ['lipsync_low', '0.05'],
        'MIDA_REALTIME_LIPSYNC_MID' => ['lipsync_mid', '0.1'],
        'MIDA_REALTIME_LIPSYNC_HIGH' => ['lipsync_high', '0.2'],
        'MIDA_REALTIME_BREAKER_FAILURES' => ['breaker_failures', '5'],
        'MIDA_REALTIME_BREAKER_COOLDOWN' => ['breaker_cooldown', '120'],
        'MIDA_REALTIME_USAGE_RATE_PER_MINUTE' => ['usage_rate_per_minute', '20'],
        'MIDA_REALTIME_USAGE_MAX_TOKENS' => ['usage_max_tokens', '50000'],
        'MIDA_REALTIME_TURNS_RATE_PER_MINUTE' => ['turns_rate_per_minute', '20'],
        'MIDA_REALTIME_REPORT_WINDOW' => ['report_window', '600'],
    ];

    /** services.mida.realtime booted from a clean environment holding only $variables. */
    private static function realtimeConfig(array $variables): array
    {
        $code = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->loadEnvironmentFrom('.env.mida-realtime-test-none');
            $app->bootstrapWith([
                Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables::class,
                Illuminate\Foundation\Bootstrap\LoadConfiguration::class,
            ]);
            echo json_encode($app['config']->get('services.mida.realtime'), JSON_PRESERVE_ZERO_FRACTION);
            PHP;

        // env -i: an empty value must reach the child as "" (proc_open's env array drops it).
        $command = ['/usr/bin/env', '-i', 'PATH='.getenv('PATH'), 'APP_CONFIG_CACHE=/nonexistent/mida-realtime-test.php'];
        foreach ($variables as $name => $value) {
            $command[] = $name.'='.$value;
        }
        array_push($command, PHP_BINARY, '-d', 'error_reporting=0', '-r', $code);

        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        proc_close($process);

        $config = json_decode($stdout, true);
        self::assertIsArray($config, 'config boot failed: '.$stderr);

        return $config;
    }

    public function test_unset_variables_keep_todays_speech_chain_and_the_documented_defaults(): void
    {
        $this->assertSame([
            'engine' => 'speech',
            'speech' => 'azure',
            'hybrid_azure_voice' => '',
            'endpoint' => null,
            'api_key' => null,
            'deployment' => 'gpt-realtime-2.1',
            'voices' => 'marin,cedar,coral,shimmer',
            'voice' => 'marin',
            'instructions_extra' => '',
            'turn_detection' => 'server_vad',
            'vad_threshold' => '',
            'vad_prefix_padding_ms' => '',
            'vad_silence_ms' => '',
            'vad_eagerness' => '',
            'transcription_model' => 'gpt-4o-mini-transcribe',
            'transcription_language' => 'pt',
            'user_transcription' => '',
            'secret_ttl' => '',
            'mint_timeout' => 10,
            'tool_timeout' => 60,
            'connect_timeout' => 15,
            'max_output_tokens' => '',
            'fallback' => 'speech',
            'rate_per_minute' => 30,
            'excluded_tools' => '',
            'lipsync_silence' => 0.015,
            'lipsync_low' => 0.04,
            'lipsync_mid' => 0.08,
            'lipsync_high' => 0.14,
            'breaker_failures' => 3,
            'breaker_cooldown' => 300,
            'usage_rate_per_minute' => 60,
            'usage_max_tokens' => 100000,
            'turns_rate_per_minute' => 60,
            'report_window' => 7200,
        ], self::realtimeConfig([]));
    }

    public function test_empty_compose_variables_are_the_same_as_unset(): void
    {
        $all = array_merge(array_keys(self::OVERRIDES), ['MIDA_AZURE_ENDPOINT', 'MIDA_AZURE_API_KEY']);
        $this->assertSame(self::realtimeConfig([]), self::realtimeConfig(array_fill_keys($all, '')));
    }

    public function test_every_variable_overrides_its_key(): void
    {
        $config = \Illuminate\Support\Arr::dot(self::realtimeConfig(array_map(fn ($pair) => $pair[1], self::OVERRIDES)));

        foreach (self::OVERRIDES as $variable => [$key, $value]) {
            $this->assertSame($value, (string) $config[$key], $variable);
        }
        $this->assertSame(array_keys($config), array_map(fn ($pair) => $pair[0], array_values(self::OVERRIDES)),
            'every key of services.mida.realtime has its variable in OVERRIDES');
    }

    public function test_every_variable_is_passed_by_docker_compose(): void
    {
        $compose = file_get_contents(dirname(__DIR__, 3).'/docker-compose.yml');
        foreach (array_keys(self::OVERRIDES) as $variable) {
            $this->assertStringContainsString($variable.': ${'.$variable.'}', $compose, $variable);
        }
    }

    public function test_endpoint_and_key_reuse_the_chat_resource_unless_overridden(): void
    {
        $shared = self::realtimeConfig([
            'MIDA_AZURE_ENDPOINT' => 'https://chat-res.openai.azure.com/',
            'MIDA_AZURE_API_KEY' => 'chat-key',
            'MIDA_REALTIME_ENDPOINT' => '',
            'MIDA_REALTIME_API_KEY' => '',
        ]);
        $this->assertSame('https://chat-res.openai.azure.com/', $shared['endpoint']);
        $this->assertSame('chat-key', $shared['api_key']);

        $own = self::realtimeConfig([
            'MIDA_AZURE_ENDPOINT' => 'https://chat-res.openai.azure.com/',
            'MIDA_AZURE_API_KEY' => 'chat-key',
            'MIDA_REALTIME_ENDPOINT' => 'https://rt-res.openai.azure.com',
            'MIDA_REALTIME_API_KEY' => 'rt-key',
        ]);
        $this->assertSame('https://rt-res.openai.azure.com', $own['endpoint']);
        $this->assertSame('rt-key', $own['api_key']);
    }

    public function test_only_the_exact_word_realtime_switches_the_engine(): void
    {
        foreach (['realtime' => 'realtime', ' Realtime ' => 'realtime', 'speech' => 'speech', '' => 'speech',
            'real-time' => 'speech', 'gpt-realtime' => 'speech', 'true' => 'speech'] as $raw => $expected) {
            config()->set('services.mida.realtime.engine', $raw);
            $this->assertSame($expected, MidaRealtimeSession::engine(), "«{$raw}»");
        }
        config()->set('services.mida.realtime.engine', null);
        $this->assertSame('speech', MidaRealtimeSession::engine());
        $this->assertFalse(MidaRealtimeSession::enabled());
    }

    public function test_voice_must_be_in_the_configured_list_else_the_first_of_it(): void
    {
        config()->set('services.mida.realtime.voices', 'marin,cedar,coral,shimmer');
        foreach (['marin' => 'marin', 'CEDAR' => 'cedar', 'coral' => 'coral', 'shimmer' => 'shimmer',
            'alloy' => 'marin', '' => 'marin', 'pt-PT-RaquelNeural' => 'marin'] as $raw => $expected) {
            config()->set('services.mida.realtime.voice', $raw);
            $this->assertSame($expected, MidaRealtimeSession::voice(), "«{$raw}»");
        }

        config()->set('services.mida.realtime.voices', ' Cedar , coral ,');
        config()->set('services.mida.realtime.voice', 'marin');
        $this->assertSame(['cedar', 'coral'], MidaRealtimeSession::voices());
        $this->assertSame('cedar', MidaRealtimeSession::voice(), 'not offered → the first offered');
        config()->set('services.mida.realtime.voices', '');
        $this->assertSame(MidaRealtimeSession::DEFAULT_VOICES, MidaRealtimeSession::voices());
    }

    public function test_endpoint_is_reduced_to_scheme_and_host_and_calls_url_follows_it(): void
    {
        config()->set('services.mida.realtime.endpoint', 'https://lf-res.openai.azure.com/openai/deployments/x?api-version=1');
        $this->assertSame('https://lf-res.openai.azure.com', MidaRealtimeSession::endpoint());
        $this->assertSame('https://lf-res.openai.azure.com/openai/v1/realtime/calls', MidaRealtimeSession::callsUrl());

        config()->set('services.mida.realtime.api_key', 'k');
        $this->assertTrue(MidaRealtimeSession::configured());
        config()->set('services.mida.realtime.api_key', '');
        $this->assertFalse(MidaRealtimeSession::configured());
        config()->set('services.mida.realtime.api_key', 'k');
        config()->set('services.mida.realtime.endpoint', 'not a url');
        $this->assertSame('', MidaRealtimeSession::endpoint());
        $this->assertFalse(MidaRealtimeSession::configured());
    }

    public function test_chat_tool_definitions_become_realtime_function_tools(): void
    {
        config()->set('services.mida.realtime.excluded_tools', '');   // empty = only the fixed safety list
        $defs = [
            ['type' => 'function', 'function' => [
                'name' => 'list_processes',
                'description' => 'Lista os processos.',
                'parameters' => ['type' => 'object', 'properties' => ['status' => ['type' => 'string']]],
            ]],
            ['type' => 'function', 'function' => ['name' => 'get_current_user', 'description' => 'Quem sou.', 'parameters' => []]],
            ['type' => 'function', 'function' => ['name' => 'remember', 'description' => 'x', 'parameters' => ['type' => 'object']]],
            ['type' => 'function', 'function' => ['name' => 'navigate_platform', 'description' => 'x']],
            ['type' => 'function', 'function' => ['name' => 'get_process_email_context', 'description' => 'x']],
            ['type' => 'function', 'function' => ['description' => 'no name']],
        ];

        $tools = MidaRealtimeSession::toRealtimeTools($defs);

        $this->assertSame(['list_processes', 'get_current_user'], array_column($tools, 'name'));
        $this->assertSame([
            'type' => 'function',
            'name' => 'list_processes',
            'description' => 'Lista os processos.',
            'parameters' => ['type' => 'object', 'properties' => ['status' => ['type' => 'string']]],
        ], $tools[0]);
        // No nested `function` key: the realtime session schema is flat.
        $this->assertArrayNotHasKey('function', $tools[1]);
        // An empty schema must still encode as a JSON object, never [].
        $this->assertSame('{"type":"object","properties":{}}', json_encode($tools[1]['parameters']));
    }

    public function test_excluded_tools_follow_the_variable(): void
    {
        config()->set('services.mida.realtime.excluded_tools', 'remember, list_processes');
        $this->assertSame([...MidaRealtimeSession::ALWAYS_EXCLUDED_TOOLS, 'list_processes'], MidaRealtimeSession::excludedTools());
        $tools = MidaRealtimeSession::toRealtimeTools([
            ['type' => 'function', 'function' => ['name' => 'list_processes', 'description' => '']],
            ['type' => 'function', 'function' => ['name' => 'get_current_user', 'description' => '']],
        ]);
        $this->assertSame(['get_current_user'], array_column($tools, 'name'));
        config()->set('services.mida.realtime.excluded_tools', ' , ');
        $this->assertSame(MidaRealtimeSession::ALWAYS_EXCLUDED_TOOLS, MidaRealtimeSession::excludedTools());
    }

    /** a1 MED-1 (#1575): setting the variable must never re-enable a safety-listed tool. */
    public function test_the_variable_only_adds_to_the_safety_list(): void
    {
        config()->set('services.mida.realtime.excluded_tools', 'list_processes');
        $excluded = MidaRealtimeSession::excludedTools();
        foreach (['remember', 'forget', 'navigate_platform', 'open_page', 'get_process_email_context'] as $tool) {
            $this->assertContains($tool, $excluded, "{$tool} must stay out of voice");
        }
        $tools = MidaRealtimeSession::toRealtimeTools([
            ['type' => 'function', 'function' => ['name' => 'remember', 'description' => '']],
            ['type' => 'function', 'function' => ['name' => 'forget', 'description' => '']],
            ['type' => 'function', 'function' => ['name' => 'get_current_user', 'description' => '']],
        ]);
        $this->assertSame(['get_current_user'], array_column($tools, 'name'));
    }

    public function test_every_default_excluded_tool_exists_in_the_registry_labels(): void
    {
        foreach (MidaRealtimeSession::ALWAYS_EXCLUDED_TOOLS as $tool) {
            $this->assertTrue(\App\Services\Mida\MidaToolRegistry::isKnownTool($tool), $tool);
        }
    }

    public function test_turn_detection_shapes(): void
    {
        config()->set('services.mida.realtime.turn_detection', 'server_vad');
        foreach (['vad_threshold', 'vad_prefix_padding_ms', 'vad_silence_ms', 'vad_eagerness'] as $key) {
            config()->set('services.mida.realtime.'.$key, '');
        }
        $this->assertSame(['type' => 'server_vad'], MidaRealtimeSession::turnDetection(), 'unset numbers = Azure defaults');

        config()->set('services.mida.realtime.vad_threshold', '0.55');
        config()->set('services.mida.realtime.vad_prefix_padding_ms', '0');
        config()->set('services.mida.realtime.vad_silence_ms', '650');
        $this->assertSame(['type' => 'server_vad', 'threshold' => 0.55, 'prefix_padding_ms' => 0, 'silence_duration_ms' => 650],
            MidaRealtimeSession::turnDetection());

        config()->set('services.mida.realtime.vad_threshold', '1.5');   // outside 0..1 → not sent
        config()->set('services.mida.realtime.vad_silence_ms', 'abc');
        $this->assertSame(['type' => 'server_vad', 'prefix_padding_ms' => 0], MidaRealtimeSession::turnDetection());

        config()->set('services.mida.realtime.turn_detection', 'semantic_vad');
        config()->set('services.mida.realtime.vad_eagerness', 'HIGH');
        $this->assertSame(['type' => 'semantic_vad', 'eagerness' => 'high'], MidaRealtimeSession::turnDetection());
        config()->set('services.mida.realtime.vad_eagerness', 'turbo');
        $this->assertSame(['type' => 'semantic_vad'], MidaRealtimeSession::turnDetection());

        config()->set('services.mida.realtime.turn_detection', 'none');
        $this->assertNull(MidaRealtimeSession::turnDetection());
        $this->assertSame('none', MidaRealtimeSession::turnDetectionType());

        config()->set('services.mida.realtime.turn_detection', 'push');
        $this->assertSame('server_vad', MidaRealtimeSession::turnDetectionType());
    }

    public function test_numbers_fall_back_to_their_defaults_when_invalid(): void
    {
        foreach (['mint_timeout' => ['0', 10, 'mintTimeout'], 'tool_timeout' => ['x', 60, 'toolTimeout'],
            'connect_timeout' => ['-3', 15, 'connectTimeout'], 'rate_per_minute' => ['', 30, 'ratePerMinute']] as $key => [$raw, $default, $method]) {
            config()->set('services.mida.realtime.'.$key, $raw);
            $this->assertSame($default, MidaRealtimeSession::$method(), $key);
            config()->set('services.mida.realtime.'.$key, '7');
            $this->assertSame(7, MidaRealtimeSession::$method(), $key);
        }

        config()->set('services.mida.realtime.secret_ttl', '');
        $this->assertNull(MidaRealtimeSession::secretTtl());
        config()->set('services.mida.realtime.secret_ttl', '5');      // below the spec's 10
        $this->assertNull(MidaRealtimeSession::secretTtl());
        config()->set('services.mida.realtime.secret_ttl', '600');
        $this->assertSame(600, MidaRealtimeSession::secretTtl());

        config()->set('services.mida.realtime.max_output_tokens', '');
        $this->assertNull(MidaRealtimeSession::maxOutputTokens());
        config()->set('services.mida.realtime.max_output_tokens', '9999');
        $this->assertNull(MidaRealtimeSession::maxOutputTokens());
        config()->set('services.mida.realtime.max_output_tokens', '300');
        $this->assertSame(300, MidaRealtimeSession::maxOutputTokens());
    }

    public function test_fallback_and_lipsync(): void
    {
        foreach (['speech' => 'speech', 'NONE' => 'none', '' => 'speech', 'browser' => 'speech'] as $raw => $expected) {
            config()->set('services.mida.realtime.fallback', $raw);
            $this->assertSame($expected, MidaRealtimeSession::fallback(), "«{$raw}»");
        }

        config()->set('services.mida.realtime.lipsync_silence', '0.01');
        config()->set('services.mida.realtime.lipsync_low', '0.03');
        config()->set('services.mida.realtime.lipsync_mid', '0.09');
        config()->set('services.mida.realtime.lipsync_high', '0.2');
        $this->assertSame(['silence' => 0.01, 'low' => 0.03, 'mid' => 0.09, 'high' => 0.2], MidaRealtimeSession::lipsync());
        config()->set('services.mida.realtime.lipsync_mid', '0.5');   // no longer ascending → all defaults
        $this->assertSame(['silence' => 0.015, 'low' => 0.04, 'mid' => 0.08, 'high' => 0.14], MidaRealtimeSession::lipsync());
    }

    /** LF-1919 (André on DEV 20/11): with no transcription model the person's words never came back. */
    public function test_the_person_is_transcribed_by_default_and_the_browser_is_told(): void
    {
        $this->assertSame('gpt-4o-mini-transcribe', self::realtimeConfig([])['transcription_model']);

        config()->set('services.mida.speech.key', '');
        config()->set('services.mida.realtime.transcription_model', 'gpt-4o-mini-transcribe');
        $this->assertTrue(MidaRealtimeSession::clientConfig()['transcription']);
        config()->set('services.mida.realtime.transcription_model', '  ');
        $this->assertFalse(MidaRealtimeSession::clientConfig()['transcription'], 'blank = off, and the browser must know it');
        $this->assertSame('', MidaRealtimeSession::transcriptionModel());
    }

    /**
     * LF-1919 FAIL 1 (t34 23/11): on DEV the transcription deployment never existed, so the
     * person's side of the chat stayed empty. Where the Azure Speech key exists the browser
     * transcribes (pt-PT) and Azure OpenAI is asked for no transcription at all.
     */
    public function test_who_transcribes_the_person_follows_the_speech_key_unless_set(): void
    {
        config()->set('services.mida.realtime.transcription_model', 'gpt-4o-mini-transcribe');

        config()->set('services.mida.speech.key', 'speech-key');
        foreach (['', 'speech', 'SPEECH', 'qualquer'] as $value) {
            config()->set('services.mida.realtime.user_transcription', $value);
            $this->assertSame('speech', MidaRealtimeSession::userTranscription(), "«{$value}» with the Speech key");
        }
        $client = MidaRealtimeSession::clientConfig();
        $this->assertSame('speech', $client['user_transcription']);
        $this->assertTrue($client['transcription'], 'the person IS transcribed: the bubble waits for the words');
        // What is sent to Azure: MidaRealtimeVoiceTest::test_the_browser_transcribes_the_person_where_the_speech_key_exists.

        config()->set('services.mida.realtime.user_transcription', 'realtime');
        $this->assertSame('realtime', MidaRealtimeSession::userTranscription());

        // No Speech key: nobody in the browser can transcribe, so it stays with Azure OpenAI.
        config()->set('services.mida.speech.key', '');
        config()->set('services.mida.realtime.user_transcription', 'speech');
        $this->assertSame('realtime', MidaRealtimeSession::userTranscription());
        $this->assertSame('realtime', MidaRealtimeSession::clientConfig()['user_transcription']);
    }

    public function test_the_client_config_holds_no_secret(): void
    {
        config()->set('services.mida.realtime.api_key', 'SEGREDO');
        config()->set('services.mida.realtime.endpoint', 'https://lf-res.openai.azure.com');
        $client = MidaRealtimeSession::clientConfig();
        $this->assertSame(['turn_detection', 'transcription', 'user_transcription', 'speech', 'connect_timeout_ms', 'tool_timeout_ms', 'fallback', 'lipsync'], array_keys($client));
        $this->assertStringNotContainsString('SEGREDO', json_encode($client));
        $this->assertStringNotContainsString('lf-res', json_encode($client));
    }

    /** LF-1919 (André 20/11, opção 2): the accent, in sounds, is part of every realtime session. */
    public function test_the_european_portuguese_rule_describes_the_lisbon_accent_in_sounds(): void
    {
        $rule = MidaRealtimeSession::EUROPEAN_PORTUGUESE_RULE;
        $this->assertStringContainsString(MidaRealtimeSession::EUROPEAN_PORTUGUESE_ACCENT, $rule);
        foreach (['Lisboa', 'nunca com sotaque brasileiro', 'soa «ch»', 'NUNCA «tchi» nem «dji»', 'vogais átonas'] as $needle) {
            $this->assertStringContainsString($needle, $rule);
        }
    }

    public function test_the_european_portuguese_rule_names_the_brazilian_traps(): void
    {
        $rule = MidaRealtimeSession::EUROPEAN_PORTUGUESE_RULE;
        foreach (['telemóvel', 'estou a fazer', 'Português Europeu', 'PT-PT'] as $needle) {
            $this->assertStringContainsStringIgnoringCase($needle, $rule);
        }
        $this->assertStringContainsString('nunca «celular»', $rule);
        $this->assertStringContainsString('estou fazendo', $rule);   // named as the form to avoid
    }
}
