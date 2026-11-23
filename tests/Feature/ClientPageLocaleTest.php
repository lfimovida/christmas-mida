<?php

namespace Tests\Feature;

use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use Illuminate\Http\UploadedFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesPropertyDocsProcesses;
use Tests\TestCase;

/**
 * LF-1814 fase 1b — o servidor responde na língua da página do cliente.
 *
 * A página /docs/{token} manda X-Client-Lang (ou o link traz ?lang=); o
 * ClientPageLocale aplica-o SÓ se a língua estiver ligada em
 * CLIENT_PAGE_TRANSLATION, e lang/en.json tem a frase. Sem flag, sem
 * cabeçalho, ou com uma língua que não existe, tudo fica em português.
 */
class ClientPageLocaleTest extends TestCase
{
    use MakesPropertyDocsProcesses;
    use RefreshDatabase;

    private const PT_CLOSED = 'Este pedido já foi encerrado. Se precisares de ajuda, fala com o teu consultor.';
    private const EN_CLOSED = 'This request has been closed. If you need help, please contact your consultant.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPropertyDocs();
    }

    protected function tearDown(): void
    {
        config()->set('features', require config_path('features.php'));
        parent::tearDown();
    }

    private function submitClosed(array $languages, array $headers = [], array $query = []): \Illuminate\Testing\TestResponse
    {
        config()->set('features.client_page_languages', $languages);
        $proposal = $this->makeProcess(stage: 'Cancelado');

        return $this->withHeaders($headers)
            ->from(route('public.docs.show', ['token' => $proposal->docs_request_token]))
            ->post(route('public.docs.submit', ['token' => $proposal->docs_request_token] + $query));
    }

    public static function cases(): array
    {
        return [
            'flag en + cabeçalho en' => [['en'], ['X-Client-Lang' => 'en'], [], self::EN_CLOSED],
            'flag en + link ?lang=en' => [['en'], [], ['lang' => 'en'], self::EN_CLOSED],
            'flag en, sem cabeçalho' => [['en'], [], [], self::PT_CLOSED],
            'flag en + cabeçalho pt' => [['en'], ['X-Client-Lang' => 'pt'], [], self::PT_CLOSED],
            'flag desligada + cabeçalho en' => [[], ['X-Client-Lang' => 'en'], [], self::PT_CLOSED],
            'flag en + língua que não existe' => [['en'], ['X-Client-Lang' => 'fr'], [], self::PT_CLOSED],
            'flag en + lixo no cabeçalho' => [['en'], ['X-Client-Lang' => '../en'], [], self::PT_CLOSED],
        ];
    }

    #[DataProvider('cases')]
    public function test_the_refusal_comes_back_in_the_page_language(array $languages, array $headers, array $query, string $expected): void
    {
        $this->submitClosed($languages, $headers, $query)
            ->assertRedirect()
            ->assertSessionHasErrors(['submit' => $expected]);
    }

    public function test_the_holder_list_is_translated_inside_the_sentence(): void
    {
        config()->set('features.client_page_languages', ['en']);
        $this->assertSame(
            'The GDPR consent of Ana and Rui has not been signed yet. Once it is signed, you can submit your documents.',
            $this->inLocale('en', fn () => __(
                'Ainda falta a assinatura do RGPD de :holders. Assim que estiver assinada, podes submeter a documentação.',
                ['holders' => __(':list e :last', ['list' => 'Ana', 'last' => 'Rui'])]
            ))
        );
        // Em português a frase é exatamente a de antes (a concatenação antiga).
        $this->assertSame(
            'Ainda falta a assinatura do RGPD de Ana e Rui. Assim que estiver assinada, podes submeter a documentação.',
            __('Ainda falta a assinatura do RGPD de :holders. Assim que estiver assinada, podes submeter a documentação.', ['holders' => __(':list e :last', ['list' => 'Ana', 'last' => 'Rui'])])
        );
    }

    public function test_the_locale_goes_back_to_portuguese_after_the_request(): void
    {
        $this->submitClosed(['en'], ['X-Client-Lang' => 'en'])->assertSessionHasErrors(['submit' => self::EN_CLOSED]);

        $this->assertSame('pt', app()->getLocale(), 'a língua do cliente ficava agarrada ao processo');
    }

    public function test_the_validation_messages_follow_the_language_too(): void
    {
        config()->set('features.client_page_languages', ['en']);
        // Etapa da janela de documentos: fora dela analysisClosedRefusal() responde
        // antes do validate() (revisão t44).
        $proposal = $this->makeProcess(stage: 'Documentos requisitados', attributes: ['docs_approved_at' => null, 'docs_submitted_at' => null]);

        $this->withHeaders(['X-Client-Lang' => 'en'])
            ->from(route('public.docs.show', ['token' => $proposal->docs_request_token]))
            ->post(route('public.docs.upload', ['token' => $proposal->docs_request_token]), [])
            ->assertSessionHasErrors(['file' => 'The file field is required.']);
    }

    public function test_the_file_type_message_follows_the_language_too(): void
    {
        config()->set('features.client_page_languages', ['en']);
        $proposal = $this->makeProcess(stage: 'Documentos requisitados', attributes: ['docs_approved_at' => null, 'docs_submitted_at' => null]);
        $slot = FundingRequiredDocument::forType('Nova Aquisição')->where('is_per_holder', true)->firstOrFail();
        $holderId = $proposal->proposalDetails()->first()->accountHolders()->value('id');

        $this->withHeaders(['X-Client-Lang' => 'en'])
            ->from(route('public.docs.show', ['token' => $proposal->docs_request_token]))
            ->post(route('public.docs.upload', ['token' => $proposal->docs_request_token]), [
                'required_document_id' => $slot->id,
                'account_holder_id' => $holderId,
                'file' => UploadedFile::fake()->create('notas.txt', 2, 'text/plain'),
            ])
            ->assertSessionHasErrors(['file' => 'The document must be a PDF or a photo (JPG or PNG).']);
    }

    private function inLocale(string $locale, \Closure $fn): string
    {
        $previous = app()->getLocale();
        app()->setLocale($locale);
        try {
            return $fn();
        } finally {
            app()->setLocale($previous);
        }
    }
}
