<?php

namespace Tests\Unit;

use App\Http\Controllers\Concerns\ExtractsCitizenCard;
use App\Services\CitizenCard\CitizenCardExtractionService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class CitizenCardOcrRegressionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'services.citizen_card.enabled' => true,
            'services.citizen_card.legal_approved' => true,
            'services.citizen_card.provider_approved' => true,
            'services.mida.azure.endpoint' => 'https://synthetic.invalid',
            'services.mida.azure.api_key' => 'synthetic-key',
            'services.mida.azure.deployment' => 'synthetic',
        ]);
    }

    private function extract(array $choice): array
    {
        Http::fake(['*' => Http::response(['choices' => [$choice]], 200)]);
        $image = imagecreatetruecolor(2, 2);
        ob_start();
        imagepng($image);
        $bytes = ob_get_clean();
        imagedestroy($image);

        return (new CitizenCardExtractionService)->extract($bytes, 'image/png');
    }

    private function choice(string $name = 'Pessoa Sintética'): array
    {
        return ['finish_reason' => 'stop', 'message' => ['content' => json_encode([
            'name' => ['value' => $name, 'confidence' => 0.95, 'status' => 'readable'],
            'birth_date' => ['value' => '1990-01-02', 'confidence' => 0.95, 'status' => 'readable'],
        ])]];
    }

    public static function names(): array
    {
        return [
            ['--', false], [" .' - ’ ", false], ['..', false], ["\u{0301}\u{0300}", false],
            ['  ', false], ['123', false], ['😀😀', false],
            ['João da Conceição', true], ['Ana-Maria', true], ["D'Ávila", true],
            ['O’Connor', true], ['Łukasz Żółć', true], ['李明', true],
            ["Jose\u{0301} Silva", true], ['  Maria Silva  ', true],
        ];
    }

    #[DataProvider('names')]
    public function test_names_require_letters_without_restricting_legitimate_names(string $name, bool $valid): void
    {
        $result = $this->extract($this->choice($name));
        $this->assertSame($valid ? trim($name) : null, $result['name']['value']);
        $this->assertSame($valid ? 'readable' : 'inconsistent', $result['name']['status']);
        $this->assertSame('1990-01-02', $result['birth_date']['value']);
    }

    public static function incompleteChoices(): array
    {
        return [
            ['missing'], ['reason', null], ['reason', ''], ['reason', 'length'],
            ['reason', 'content_filter'], ['reason', 'tool_calls'], ['reason', 'function_call'],
            ['reason', 'unknown'], ['reason', []], ['reason', true],
            ['content', '{"SYNTHETIC_PRIVATE_TEXT":'], ['content', null], ['content', []],
            ['tools'],
        ];
    }

    #[DataProvider('incompleteChoices')]
    public function test_incomplete_or_unexpected_provider_output_is_rejected(string $kind, mixed $value = null): void
    {
        $choice = $this->choice();
        if ($kind === 'missing') {
            unset($choice['finish_reason']);
        } elseif ($kind === 'reason') {
            $choice['finish_reason'] = $value;
        } elseif ($kind === 'tools') {
            $choice['message']['tool_calls'] = [['id' => 'synthetic', 'function' => ['name' => 'unexpected', 'arguments' => '{}']]];
        } else {
            $choice['message']['content'] = $value;
        }
        try {
            $this->extract($choice);
        } catch (RuntimeException $error) {
            $this->assertNull($error->getPrevious());
            $this->assertStringNotContainsString('SYNTHETIC_PRIVATE_TEXT', (string) $error);

            return;
        }
        $this->fail('Incomplete provider output must not become suggestions.');
    }

    public static function databaseErrors(): array
    {
        return [[1020, 409], [1213, 409], [2006, 503], [1045, 503], [1205, 503], [1064, 503]];
    }

    #[DataProvider('databaseErrors')]
    public function test_database_conflicts_are_distinct_from_infrastructure_failures(int $code, int $status): void
    {
        $previous = new \PDOException('SYNTHETIC_PRIVATE_SQL');
        $previous->errorInfo = ['HY000', $code, 'SYNTHETIC_PRIVATE_SQL'];
        $error = new QueryException('mysql', 'synthetic query', ['SYNTHETIC_PRIVATE_BINDING'], $previous);
        $controller = new class {
            use ExtractsCitizenCard;

            public function respond($error)
            {
                return $this->citizenCardResponse(fn () => throw $error);
            }
        };
        $response = $controller->respond($error);
        $this->assertSame($status, $response->getStatusCode());
        $this->assertStringNotContainsString('SYNTHETIC_PRIVATE', $response->getContent());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }
}
