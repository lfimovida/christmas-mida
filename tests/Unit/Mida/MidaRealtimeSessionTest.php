<?php

namespace Tests\Unit\Mida;

use App\Services\Mida\MidaRealtimeSession;
use Tests\TestCase;

/**
 * LF-1919 — the pure parts of the gpt-realtime voice option: the config
 * defaults (unset = today's chain), the normalisers and the conversion of the
 * chat's tool definitions to realtime session tools. No database.
 */
class MidaRealtimeSessionTest extends TestCase
{
    private const VARIABLES = ['MIDA_VOICE_ENGINE', 'MIDA_REALTIME_ENDPOINT', 'MIDA_REALTIME_API_KEY',
        'MIDA_REALTIME_DEPLOYMENT', 'MIDA_REALTIME_VOICE', 'MIDA_REALTIME_TRANSCRIPTION_MODEL',
        'MIDA_AZURE_ENDPOINT', 'MIDA_AZURE_API_KEY'];

    /** config('services.mida') booted from a clean environment holding only $variables. */
    private static function midaConfig(array $variables): array
    {
        $code = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->loadEnvironmentFrom('.env.mida-realtime-test-none');
            $app->bootstrapWith([
                Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables::class,
                Illuminate\Foundation\Bootstrap\LoadConfiguration::class,
            ]);
            echo json_encode([
                'voice_engine' => $app['config']->get('services.mida.voice_engine'),
                'realtime' => $app['config']->get('services.mida.realtime'),
            ]);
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
        $config = self::midaConfig([]);

        $this->assertSame('speech', $config['voice_engine']);
        $this->assertSame('gpt-realtime-2.1', $config['realtime']['deployment']);
        $this->assertSame('marin', $config['realtime']['voice']);
        $this->assertNull($config['realtime']['endpoint']);
        $this->assertNull($config['realtime']['api_key']);
        $this->assertSame('', $config['realtime']['transcription_model']);
    }

    public function test_empty_compose_variables_are_the_same_as_unset(): void
    {
        $this->assertSame(self::midaConfig([]), self::midaConfig(array_fill_keys(self::VARIABLES, '')));
    }

    public function test_endpoint_and_key_reuse_the_chat_resource_unless_overridden(): void
    {
        $shared = self::midaConfig([
            'MIDA_AZURE_ENDPOINT' => 'https://chat-res.openai.azure.com/',
            'MIDA_AZURE_API_KEY' => 'chat-key',
            'MIDA_REALTIME_ENDPOINT' => '',
            'MIDA_REALTIME_API_KEY' => '',
        ]);
        $this->assertSame('https://chat-res.openai.azure.com/', $shared['realtime']['endpoint']);
        $this->assertSame('chat-key', $shared['realtime']['api_key']);

        $own = self::midaConfig([
            'MIDA_AZURE_ENDPOINT' => 'https://chat-res.openai.azure.com/',
            'MIDA_AZURE_API_KEY' => 'chat-key',
            'MIDA_REALTIME_ENDPOINT' => 'https://rt-res.openai.azure.com',
            'MIDA_REALTIME_API_KEY' => 'rt-key',
            'MIDA_VOICE_ENGINE' => 'realtime',
            'MIDA_REALTIME_VOICE' => 'cedar',
            'MIDA_REALTIME_DEPLOYMENT' => 'gpt-realtime-x',
        ]);
        $this->assertSame('https://rt-res.openai.azure.com', $own['realtime']['endpoint']);
        $this->assertSame('rt-key', $own['realtime']['api_key']);
        $this->assertSame('realtime', $own['voice_engine']);
        $this->assertSame('cedar', $own['realtime']['voice']);
        $this->assertSame('gpt-realtime-x', $own['realtime']['deployment']);
    }

    public function test_only_the_exact_word_realtime_switches_the_engine(): void
    {
        foreach (['realtime' => 'realtime', ' Realtime ' => 'realtime', 'speech' => 'speech', '' => 'speech',
            'real-time' => 'speech', 'gpt-realtime' => 'speech', 'true' => 'speech'] as $raw => $expected) {
            config()->set('services.mida.voice_engine', $raw);
            $this->assertSame($expected, MidaRealtimeSession::engine(), "«{$raw}»");
        }
        config()->set('services.mida.voice_engine', null);
        $this->assertSame('speech', MidaRealtimeSession::engine());
        $this->assertFalse(MidaRealtimeSession::enabled());
    }

    public function test_voice_is_one_of_the_listened_four_else_marin(): void
    {
        foreach (['marin' => 'marin', 'CEDAR' => 'cedar', 'coral' => 'coral', 'shimmer' => 'shimmer',
            'alloy' => 'marin', '' => 'marin', 'pt-PT-RaquelNeural' => 'marin'] as $raw => $expected) {
            config()->set('services.mida.realtime.voice', $raw);
            $this->assertSame($expected, MidaRealtimeSession::voice(), "«{$raw}»");
        }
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

    public function test_every_excluded_tool_exists_in_the_registry_labels(): void
    {
        foreach (MidaRealtimeSession::EXCLUDED_TOOLS as $tool) {
            $this->assertTrue(\App\Services\Mida\MidaToolRegistry::isKnownTool($tool), $tool);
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
