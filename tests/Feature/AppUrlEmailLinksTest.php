<?php

namespace Tests\Feature;

use App\Models\RealEstatePropertyDocsRequest;
use App\Support\AppUrl;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * LF-100648 — os links que saem por email nos pedidos de documentos e na
 * academia usam o APP_URL, nunca a raiz do pedido em curso (um Host forjado
 * levaria o link, e o token, para outro domínio).
 */
class AppUrlEmailLinksTest extends TestCase
{
    public function test_links_ignore_the_request_root(): void
    {
        $appHost = parse_url(config('app.url'), PHP_URL_HOST);
        URL::forceRootUrl('http://evil.example');

        $docs = AppUrl::route('public.docs.show', ['token' => 'tok']);
        $this->assertSame($appHost, parse_url($docs, PHP_URL_HOST));
        $this->assertStringEndsWith(route('public.docs.show', ['token' => 'tok'], false), $docs);

        $property = (new RealEstatePropertyDocsRequest)->forceFill(['token' => 'tok'])->publicUrl();
        $this->assertSame($appHost, parse_url($property, PHP_URL_HOST));
    }

    /** Nenhum dos sítios que monta estes links voltou ao route() absoluto. */
    public function test_docs_request_and_academy_mail_links_use_app_url(): void
    {
        $tokenLink = "/(?<!::)route\\('public\\.(docs|real-estate-property-docs)\\.show'/";
        $academyLink = "/'(attempt|quiz|schedule|contract|review|login|document)_url' => route\\(/";

        foreach ([
            'app/Services/FundingDocumentRequestService.php' => $tokenLink,
            'app/Services/FundingExtraDocumentRequestService.php' => $tokenLink,
            'app/Services/PropertyDocumentRequestService.php' => $tokenLink,
            'app/Models/RealEstatePropertyDocsRequest.php' => "/return route\\(/",
            'app/Http/Controllers/AcademyQuizAttemptsController.php' => $academyLink,
            'app/Http/Controllers/AcademyQuizzesController.php' => $academyLink,
            'app/Services/Academy/AcademyAbsenceService.php' => $academyLink,
            'app/Services/Academy/AcademyConsultantContractService.php' => $academyLink,
            'app/Services/Academy/AcademyTestAutomationService.php' => $academyLink,
        ] as $file => $absolute) {
            $source = file_get_contents(base_path($file));
            $this->assertDoesNotMatchRegularExpression($absolute, $source, "$file monta um link de email com route() absoluto");
            $this->assertStringContainsString('AppUrl::route(', $source, $file);
        }
    }
}
