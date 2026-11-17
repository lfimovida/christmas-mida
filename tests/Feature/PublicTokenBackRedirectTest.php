<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\FundingProposal;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use Database\Seeders\EmailNotificationTypesSeeder;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-101053 — the client token pages send no Referer (LF-100874 meta,
 * LF-100876 header), so `back()` after an upload fell back to the session's
 * last full-page GET. After «Ver» (a PDF opened in a new tab) that was the PDF:
 * the Inertia request looped on it and the page showed «O pedido não chegou ao
 * fim». With two links open it was the other link's page. A write on a token
 * page must always come back to that link's own page.
 */
class PublicTokenBackRedirectTest extends TestCase
{
    use RefreshDatabase;

    private User $gc;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\RolesSeeder::class);
        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(FundingRequiredDocumentsSeeder::class);
        $this->seed(EmailNotificationTypesSeeder::class);

        $this->gc = User::factory()->create();
        $this->gc->assignRole('CreditManager');
    }

    /** A live process at «Documentos requisitados» with a signed consent and a docs link. */
    private function process(): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
            $status = new ProposalStatus();
            $status->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente de Validação', 'business_sector_id' => 2])->save();
        }

        $proposal = Proposal::create([
            'business_sector_id' => 2, 'proposal_status_id' => $status->id, 'creator_id' => $this->gc->id,
            'credit_manager_id' => $this->gc->id, 'stage' => 'Documentos requisitados', 'priority' => 'media',
            'number' => 'C-'.Str::random(6),
            'docs_request_token' => Str::random(64), 'docs_request_sent_at' => now()->subDay(),
        ]);
        $details = FundingProposal::create([
            'proposal_id' => $proposal->id, 'financing_type' => 'Nova Aquisição', 'requested_capital' => 100000,
        ]);
        $holder = (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id, 'name' => 'Cliente Ver', 'email' => 'cliente.ver@invalid.example',
            'phone_number' => '912345678', 'first_holder' => true,
        ]);
        $holder->save();
        (new ProposalRgpdConsent())->forceFill([
            'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id, 'client_email' => $holder->email,
            'client_name' => $holder->name, 'token' => Str::random(48), 'sent_at' => now()->subDays(2),
            'signed_at' => now()->subDay(),
        ])->save();

        return $proposal->fresh();
    }

    private function uploadPayload(Proposal $p): array
    {
        $req = FundingRequiredDocument::forType('Nova Aquisição')->get()->first(fn ($r) => ! $r->isCcSlot());

        return [
            'required_document_id' => $req->id,
            'account_holder_id' => AccountHolder::join('funding_proposals', 'funding_proposals.id', '=', 'account_holders.funding_proposal_id')
                ->where('funding_proposals.proposal_id', $p->id)->value('account_holders.id'),
            'file' => UploadedFile::fake()->createWithContent('doc.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF"),
        ];
    }

    /** What the page sends: an Inertia request with the Referer stripped by the no-referrer policy. */
    private function inertiaNoReferer(): static
    {
        return $this->withHeaders(['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'Referer' => '']);
    }

    public function test_an_upload_after_opening_a_file_returns_to_the_link_page(): void
    {
        $p = $this->process();
        $page = "/publico/docs/{$p->docs_request_token}";

        $this->get($page)->assertOk();
        $this->inertiaNoReferer()->post("{$page}/upload", $this->uploadPayload($p))->assertRedirect($page);
        $doc = Document::where('proposal_id', $p->id)->latest('id')->firstOrFail();

        // «👁 Ver»: the PDF opens as a full page, so it becomes the session's last page.
        $this->flushHeaders()->get("{$page}/ver/{$doc->id}")->assertOk();

        $this->inertiaNoReferer()->post("{$page}/upload", $this->uploadPayload($p))
            ->assertRedirect($page);
        $this->assertSame(2, Document::where('proposal_id', $p->id)->count());
    }

    public function test_a_write_on_one_link_never_lands_on_another_link_open_in_the_browser(): void
    {
        $a = $this->process();
        $b = $this->process();

        $this->get("/publico/docs/{$a->docs_request_token}")->assertOk();
        $this->get("/publico/docs/{$b->docs_request_token}")->assertOk();

        $this->inertiaNoReferer()->post("/publico/docs/{$a->docs_request_token}/upload", $this->uploadPayload($a))
            ->assertRedirect("/publico/docs/{$a->docs_request_token}");
    }

    public function test_the_upload_limit_message_also_lands_on_the_link_page(): void
    {
        $p = $this->process();
        $page = "/publico/docs/{$p->docs_request_token}";
        $this->get($page)->assertOk();
        $this->get('/publico/docs/'.Str::random(64).'/ver/1'); // a foreign full GET as the last page

        for ($i = 0; $i < 30; $i++) {
            $this->post("{$page}/upload");
        }
        $this->inertiaNoReferer()->post("{$page}/upload", $this->uploadPayload($p))
            ->assertRedirect($page)
            ->assertSessionHasErrors('file');
        // The limiter's own message (its wording is LF-101052's), not a plain validation error.
        $this->assertStringContainsString('muitos ficheiros seguidos', session('errors')->first('file'));
    }

    public function test_a_removal_after_opening_a_file_returns_to_the_link_page(): void
    {
        $p = $this->process();
        $page = "/publico/docs/{$p->docs_request_token}";
        $this->get($page)->assertOk();
        $this->inertiaNoReferer()->post("{$page}/upload", $this->uploadPayload($p))->assertRedirect($page);
        $doc = Document::where('proposal_id', $p->id)->latest('id')->firstOrFail();
        $this->flushHeaders()->get("{$page}/ver/{$doc->id}")->assertOk();

        $this->inertiaNoReferer()->delete("{$page}/upload", ['document_id' => $doc->id])
            ->assertRedirect($page)
            ->assertSessionHasNoErrors();
        $this->assertNull(Document::find($doc->id), 'the file was really removed');
    }

    /**
     * Every write on a client link (POST/PUT/PATCH/DELETE with {token}) has a
     * GET page at the URI cut after {token}, so the fallback always has a page
     * to return to. A new token write route without one turns this red.
     */
    public function test_every_token_write_route_has_its_link_page(): void
    {
        $missing = collect(app('router')->getRoutes())
            ->filter(fn ($r) => str_contains($r->uri(), '{token}')
                && in_array(\App\Http\Middleware\NoReferrerOnTokenRoutes::class, $r->gatherMiddleware(), true)
                && array_intersect($r->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']))
            ->reject(fn ($r) => \App\Http\Middleware\NoReferrerOnTokenRoutes::linkPageUri($r) !== null)
            ->map(fn ($r) => implode('|', $r->methods()).' '.$r->uri())
            ->values()
            ->all();

        $this->assertSame([], $missing);
    }

    /**
     * The middleware only fills an empty Referer: one the browser does send is
     * left as it is, and a write gets its link page only when it has none.
     * Checked on the middleware itself, whatever a controller then does with it.
     */
    public function test_the_middleware_fills_only_an_empty_referer(): void
    {
        $token = Str::random(64);
        $seen = function (?string $referer) use ($token): ?string {
            $request = \Illuminate\Http\Request::create("/publico/docs/{$token}/upload", 'POST');
            if ($referer !== null) {
                $request->headers->set('referer', $referer);
            }
            $route = app('router')->getRoutes()->getByName('public.docs.upload');
            $route = (clone $route)->bind($request);
            $request->setRouteResolver(fn () => $route);

            $got = null;
            (new \App\Http\Middleware\NoReferrerOnTokenRoutes())->handle($request, function ($r) use (&$got) {
                $got = $r->headers->get('referer');

                return response('');
            });

            return $got;
        };

        $this->assertSame('https://example.test/from-here', $seen('https://example.test/from-here'));
        $this->assertSame(url("/publico/docs/{$token}"), $seen(null));
        $this->assertSame(url("/publico/docs/{$token}"), $seen(''));
    }
}
