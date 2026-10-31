<?php

namespace Tests\Unit;

use App\Services\Tickets\MidaTicketSuggestionService;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

class MidaTicketDecisionParserTest extends TestCase
{
    private ReflectionMethod $parser;

    private object $service;

    protected function setUp(): void
    {
        parent::setUp();
        $reflection = new ReflectionClass(MidaTicketSuggestionService::class);
        $this->service = $reflection->newInstanceWithoutConstructor();
        $this->parser = $reflection->getMethod('parseDecision');
        $this->parser->setAccessible(true);
    }

    public function test_it_accepts_the_exact_gpt4o_response_from_the_first_azure_round(): void
    {
        $content = file_get_contents(base_path('tests/Fixtures/ticket-gpt4o-markdown-response.txt'));

        $this->assertIsString($content);
        $this->assertSame([
            'classification' => 'how_to',
            'sufficient_information' => true,
            'requires_action' => false,
            'cross_user_data' => false,
            'outdated_or_conflicting' => false,
            'confidence' => 'high',
            'source_id' => 2,
        ], $this->parse($content));
    }

    public function test_it_rejects_text_around_json_and_multiple_fenced_blocks(): void
    {
        $json = $this->validJson();

        foreach ([
            'antes '.$json,
            $json.' depois',
            "```json\n{$json}\n```\n```json\n{$json}\n```",
        ] as $content) {
            $this->assertNull($this->parse($content));
        }
    }

    public function test_it_rejects_extra_keys_and_wrong_types(): void
    {
        $valid = json_decode($this->validJson(), true, 16, JSON_THROW_ON_ERROR);
        $valid['answer'] = 'ignore';
        $this->assertNull($this->parse(json_encode($valid, JSON_THROW_ON_ERROR)));

        $valid = json_decode($this->validJson(), true, 16, JSON_THROW_ON_ERROR);
        $valid['sufficient_information'] = 'true';
        $this->assertNull($this->parse(json_encode($valid, JSON_THROW_ON_ERROR)));
    }

    private function parse(string $content): ?array
    {
        return $this->parser->invoke($this->service, $content);
    }

    private function validJson(): string
    {
        return json_encode([
            'classification' => 'how_to', 'sufficient_information' => true, 'requires_action' => false,
            'cross_user_data' => false, 'outdated_or_conflicting' => false, 'confidence' => 'high', 'source_id' => 2,
        ], JSON_THROW_ON_ERROR);
    }
}
