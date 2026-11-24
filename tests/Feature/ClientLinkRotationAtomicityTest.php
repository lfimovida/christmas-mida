<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Tests\Support\MidaTestDatabase;

/**
 * Adversarial coverage for LF-100646's email-change recovery contract.
 * Real commits and independent readers; no enclosing test transaction.
 */
class ClientLinkRotationAtomicityTest extends \Tests\TestCase
{
    use DatabaseTruncation;
    use \Tests\Concerns\MakesClientLinkProcesses;
    use \Tests\Concerns\MakesRealEstateProcesses;

    private \App\Models\User $ceo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();
        $this->seed(\Database\Seeders\EmailNotificationTypesSeeder::class);
        \Illuminate\Support\Facades\Storage::fake(\App\Services\DocumentStorageService::DISK);
        $this->ceo = $this->userWithRole('CEO');
        $this->withoutVite();
    }

    public static function tearDownAfterClass(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDownAfterClass();
    }

    protected function beforeTruncatingDatabase(): void
    {
        MidaTestDatabase::confirm(app());
    }

    public function test_failed_rotation_rolls_back_the_email_and_all_tokens(): void
    {
        $proposal = $this->makeCreditProcess();
        $holder = $this->holder($proposal, true);
        $consent = $this->signedConsent($proposal, $holder);
        $original = [$holder->email, $consent->token, $proposal->docs_request_token, $proposal->bank_choice_token];
        $pending = $consent->replicate();
        $pending->forceFill(['signed_at' => null, 'token' => bin2hex(random_bytes(32))])->save();
        $armed = true;
        DB::connection()->beforeExecuting(function ($sql, $bindings, $connection) use (&$armed): void {
            if ($armed && preg_match('/^update.*proposal_rgpd_consents.*token/is', $sql)) {
                $armed = false;
                $connection->statement("SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic rotation failure'");
            }
        });

        try {
            $this->withoutExceptionHandling();
            $this->actingAs($this->ceo)->patch(
                route('process.update-holder', ['proposalId' => $proposal->id, 'holderId' => $holder->id]),
                ['name' => $holder->name, 'email' => 'novo@invalid.example', 'phone' => $holder->phone_number]
            );
            $this->fail('The synthetic token write must fail.');
        } catch (QueryException $exception) {
            // Expected: the transaction must roll every write back.
            $this->assertStringContainsString('synthetic rotation failure', $exception->getMessage());
        } finally {
            $armed = false;
            $this->withExceptionHandling();
        }

        $config = DB::connection()->getConfig();
        $dsn = 'mysql:host='.$config['host'].';port='.$config['port'].';dbname='.$config['database'];
        $peer = new \PDO($dsn, $config['username'], $config['password']);
        $persisted = $peer->query("SELECT email FROM account_holders WHERE id = {$holder->id}")->fetchColumn();
        $this->assertSame($original[0], $persisted);
        $this->assertSame($original[1], $consent->fresh()->token);
        $this->assertSame($original[2], $proposal->fresh()->docs_request_token);
        $this->assertSame($original[3], $proposal->fresh()->bank_choice_token);
        $this->assertNull($pending->fresh()->superseded_at);
        $this->correctEmail($proposal, $holder->fresh(), 'novo@invalid.example')->assertRedirect();
        $this->assertNotNull($pending->fresh()->superseded_at);
        $this->assertSame('novo@invalid.example', $this->peer()->query('SELECT email FROM account_holders WHERE id = '.$holder->id)->fetchColumn());
        auth()->logout();
        $this->get(route('public.rgpd.show', ['token' => $original[1]]))->assertNotFound();
        $this->get(route('public.rgpd.show', ['token' => $consent->fresh()->token]))->assertOk();
        $this->get(route('public.docs.show', ['token' => $original[2]]))->assertNotFound();
        $this->get(route('public.docs.show', ['token' => $proposal->fresh()->docs_request_token]))->assertOk();
    }

    public function test_unchanged_email_after_success_does_not_rotate_again(): void
    {
        $proposal = $this->makeCreditProcess();
        $holder = $this->holder($proposal, true);
        $consent = $this->signedConsent($proposal, $holder);

        $this->correctEmail($proposal, $holder, 'novo@invalid.example')->assertRedirect();
        $first = [$consent->fresh()->token, $proposal->fresh()->docs_request_token];
        $this->correctEmail($proposal, $holder->fresh(), 'novo@invalid.example')->assertRedirect();

        $this->assertSame($first[0], $consent->fresh()->token);
        $this->assertSame($first[1], $proposal->fresh()->docs_request_token);
    }

    public function test_credit_email_change_keeps_existing_authorization_boundary(): void
    {
        $proposal = $this->makeCreditProcess();
        $holder = $this->holder($proposal, true);
        $other = $this->userWithRole('Consultant');

        $this->actingAs($other)->patch(
            route('process.update-holder', ['proposalId' => $proposal->id, 'holderId' => $holder->id]),
            ['name' => $holder->name, 'email' => 'blocked@invalid.example', 'phone' => $holder->phone_number]
        )->assertForbidden();

        $this->assertSame($holder->email, $holder->fresh()->email);
    }

    public function test_real_estate_email_change_keeps_existing_authorization_boundary(): void
    {
        $process = $this->ownerProcess();
        $other = $this->userWithRole('Consultant');

        $this->actingAs($other)->patch(
            route('real-estate.process.update-owner', ['id' => $process->id]),
            ['owner_name' => $process->owner_name, 'owner_email' => 'blocked@invalid.example', 'owner_phone' => $process->owner_phone]
        )->assertNotFound();

        $this->assertSame($process->owner_email, $process->fresh()->owner_email);
    }

    public static function concurrentChanges(): array
    {
        return ['credit same email' => ['credit', true], 'credit different emails' => ['credit', false],
            'owner same email' => ['owner', true], 'owner different emails' => ['owner', false]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('concurrentChanges')]
    public function test_two_real_requests_serialize_email_changes(string $kind, bool $same): void
    {
        if ($kind === 'credit') {
            $process = $this->makeCreditProcess();
            $holder = $this->holder($process, true);
            $consent = $this->signedConsent($process, $holder);
            $url = route('process.update-holder', ['proposalId' => $process->id, 'holderId' => $holder->id]);
            $data = ['name' => $holder->name, 'phone' => $holder->phone_number];
            $emailField = 'email';
            $table = 'proposals';
            $notification = \App\Notifications\RgpdConsentConfirmedNotification::class;
            $show = 'public.rgpd.show';
        } else {
            $process = $this->ownerProcess();
            $consent = $process->activeRgpdConsent();
            $this->openContract($process);
            $url = route('real-estate.process.update-owner', ['id' => $process->id]);
            $data = ['owner_name' => $process->owner_name, 'owner_phone' => $process->owner_phone];
            $emailField = 'owner_email';
            $table = 'real_estate_processes';
            $notification = \App\Notifications\RealEstateRgpdConsentConfirmedNotification::class;
            $show = 'public.real-estate-rgpd.show';
        }
        $old = $consent->token;
        $directory = storage_path('framework/testing/client-links-'.bin2hex(random_bytes(8)));
        \Illuminate\Support\Facades\File::ensureDirectoryExists($directory);
        $workers = [];
        foreach ([1, 2] as $number) {
            $email = $number === 1 || $same ? 'first@invalid.example' : 'last@invalid.example';
            $input = ['user_id' => $this->ceo->id, 'table' => $table, 'url' => $url,
                'notification' => $notification, 'data' => $data + [$emailField => $email],
                'hold' => $number === 1, 'attempted' => $directory.'/'.$number.'.attempted',
                'locked' => $directory.'/'.$number.'.locked', 'release' => $directory.'/release',
                'result' => $directory.'/'.$number.'.result'];
            file_put_contents($directory.'/'.$number.'.json', json_encode($input, JSON_THROW_ON_ERROR));
            $workers[$number] = new \Symfony\Component\Process\Process([PHP_BINARY,
                base_path('tests/Support/clientLinkRotationWorker.php'), $directory.'/'.$number.'.json'],
                base_path(), MidaTestDatabase::workerEnvironment(app()), timeout: 120);
        }
        try {
            $workers[1]->start();
            $this->waitForFile($workers[1], $directory.'/1.locked');
            $workers[2]->start();
            $this->waitForFile($workers[2], $directory.'/2.attempted');
            $this->assertTrue($workers[2]->isRunning());
            $this->assertFileDoesNotExist($directory.'/2.result');
            file_put_contents($directory.'/release', 'release');
            foreach ($workers as $worker) {
                $this->assertSame(0, $worker->wait(), $worker->getErrorOutput().$worker->getOutput());
            }
            $one = json_decode(file_get_contents($directory.'/1.result'), true, flags: JSON_THROW_ON_ERROR);
            $two = json_decode(file_get_contents($directory.'/2.result'), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(302, $one['status']);
            $this->assertSame(302, $two['status']);
            $connectionIds = array_map(fn ($number) => json_decode(file_get_contents($directory.'/'.$number.'.locked'), true)['connection_id'], [1, 2]);
            $this->assertNotSame($connectionIds[0], $connectionIds[1]);
            $tokens = array_merge($one['tokens'], $two['tokens']);
            $this->assertCount($same ? 1 : 2, $tokens);
            $this->assertSame($tokens[count($tokens) - 1], $consent->fresh()->token);
            $notices = array_merge($one['notices'], $two['notices']);
            if ($same) {
                $this->assertCount(1, $notices);
            }
            foreach ($notices as $notice) {
                if ($notice['email'] === ($same ? 'first@invalid.example' : 'last@invalid.example')) {
                    $this->assertStringContainsString($consent->fresh()->token, $notice['data']['rgpd_withdraw_url']);
                }
            }
            $email = $kind === 'credit' ? $holder->fresh()->email : $process->fresh()->owner_email;
            $this->assertSame($same ? 'first@invalid.example' : 'last@invalid.example', $email);
            auth()->logout();
            $this->get(route($show, ['token' => $old]))->assertNotFound();
            $this->get(route($show, ['token' => $consent->fresh()->token]))->assertOk();
            if ($kind === 'credit') {
                $this->get(route('public.docs.show', ['token' => $process->docs_request_token]))->assertNotFound();
                $this->get(route('public.docs.show', ['token' => $process->fresh()->docs_request_token]))->assertOk();
            }
        } finally {
            file_put_contents($directory.'/release', 'release');
            foreach ($workers as $worker) {
                if ($worker->isRunning()) {
                    $worker->wait();
                }
            }
            \Illuminate\Support\Facades\File::deleteDirectory($directory);
        }
    }

    private function waitForFile(\Symfony\Component\Process\Process $worker, string $path): void
    {
        $deadline = microtime(true) + 45;
        while (! is_file($path)) {
            if (! $worker->isRunning() || microtime(true) > $deadline) {
                $this->fail('Worker did not reach '.$path.': '.$worker->getErrorOutput().$worker->getOutput());
            }
            usleep(10000);
        }
    }

    public function test_failure_writing_credit_docs_rolls_back_rotated_consent_and_can_retry(): void
    {
        $proposal = $this->makeCreditProcess();
        $holder = $this->holder($proposal, true);
        $consent = $this->signedConsent($proposal, $holder);
        $original = [$holder->email, $consent->token, $proposal->docs_request_token];
        $armed = true;
        DB::connection()->beforeExecuting(function ($sql, $bindings, $connection) use (&$armed): void {
            if ($armed && preg_match('/^update.*`proposals`.*`docs_request_token`/is', $sql)) {
                $armed = false;
                $connection->statement("SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic docs failure'");
            }
        });
        try {
            $this->withoutExceptionHandling();
            $this->correctEmail($proposal, $holder, 'retry@invalid.example');
            $this->fail('The docs write must fail.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('synthetic docs failure', $exception->getMessage());
        } finally {
            $armed = false;
            $this->withExceptionHandling();
        }
        $this->assertSame($original, [$this->peer()->query('SELECT email FROM account_holders WHERE id = '.$holder->id)->fetchColumn(),
            $consent->fresh()->token, $proposal->fresh()->docs_request_token]);
        $this->correctEmail($proposal, $holder->fresh(), 'retry@invalid.example')->assertRedirect();
        $this->assertNotSame($original[1], $consent->fresh()->token);
        $this->assertNotSame($original[2], $proposal->fresh()->docs_request_token);
    }

    public function test_owner_sql_failure_rolls_back_earlier_contract_rotation_and_retry_recovers(): void
    {
        $process = $this->ownerProcess();
        $consent = $process->activeRgpdConsent();
        $contract = $this->openContract($process);
        $original = [$process->owner_email, $consent->token, $contract->token];
        $armed = true;
        DB::connection()->beforeExecuting(function ($sql, $bindings, $connection) use (&$armed): void {
            if ($armed && preg_match('/^update.*`real_estate_rgpd_consents`.*`token`/is', $sql)) {
                $armed = false;
                $connection->statement("SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic owner failure'");
            }
        });
        $data = ['owner_name' => $process->owner_name, 'owner_email' => 'retry-owner@invalid.example', 'owner_phone' => $process->owner_phone];
        $url = route('real-estate.process.update-owner', ['id' => $process->id]);
        try {
            $this->withoutExceptionHandling();
            $this->actingAs($this->ceo)->patch($url, $data);
            $this->fail('The owner consent write must fail.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('synthetic owner failure', $exception->getMessage());
        } finally {
            $armed = false;
            $this->withExceptionHandling();
        }
        $this->assertSame($original, [$this->peer()->query('SELECT owner_email FROM real_estate_processes WHERE id = '.$process->id)->fetchColumn(),
            $consent->fresh()->token, $contract->fresh()->token]);
        $this->actingAs($this->ceo)->patch($url, $data)->assertRedirect();
        $this->assertNotSame($original[1], $consent->fresh()->token);
        $this->assertNotSame($original[2], $contract->fresh()->token);
        $tokens = [$consent->fresh()->token, $contract->fresh()->token];
        $this->actingAs($this->ceo)->patch($url, $data)->assertRedirect();
        $this->assertSame($tokens, [$consent->fresh()->token, $contract->fresh()->token]);
    }

    private function peer(): \PDO
    {
        MidaTestDatabase::confirm(app());
        $config = DB::connection()->getConfig();

        return new \PDO('mysql:host='.$config['host'].';port='.$config['port'].';dbname='.$config['database'],
            $config['username'], $config['password']);
    }

    public function test_a_notice_only_leaves_after_the_new_email_and_token_are_committed(): void
    {
        $proposal = $this->makeCreditProcess();
        $holder = $this->holder($proposal, true);
        $consent = $this->signedConsent($proposal, $holder);
        $notices = 0;
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Mail\Events\MessageSending::class,
            function ($event) use ($holder, $consent, &$notices): void {
                $addresses = array_map(fn ($address) => $address->getAddress(), $event->message->getTo());
                if (! in_array('committed@invalid.example', $addresses, true)) {
                    return;
                }
                $peer = $this->peer();
                $this->assertSame('committed@invalid.example', $peer->query('SELECT email FROM account_holders WHERE id = '.$holder->id)->fetchColumn());
                $this->assertSame($consent->fresh()->token, $peer->query('SELECT token FROM proposal_rgpd_consents WHERE id = '.$consent->id)->fetchColumn());
                $notices++;
            });
        // The listener asserts, through a second connection, that both writes are committed at send time.
        $this->correctEmail($proposal, $holder, 'committed@invalid.example')->assertRedirect();
        $this->assertSame(1, $notices);
    }

    public function test_a_superseded_notice_cannot_send_an_obsolete_token(): void
    {
        $proposal = $this->makeCreditProcess();
        $holder = $this->holder($proposal, true);
        $consent = $this->signedConsent($proposal, $holder);
        $this->correctEmail($proposal, $holder, 'first-notice@invalid.example')->assertRedirect();
        $stale = $consent->fresh();
        $this->correctEmail($proposal, $holder->fresh(), 'last-notice@invalid.example')->assertRedirect();
        \Illuminate\Support\Facades\Notification::fake();
        // Current address: only the token check can stop the stale link.
        $this->assertNull($stale->sendLinkReissuedEmail('last-notice@invalid.example'));
        \Illuminate\Support\Facades\Notification::assertNothingSent();
    }

    public static function obsoleteDocsRequests(): array
    {
        return ['funding upload' => [false, 'upload'], 'property upload' => [true, 'upload'],
            'funding delete' => [false, 'delete'], 'property delete' => [true, 'delete'],
            'funding submit' => [false, 'submit'], 'property submit' => [true, 'submit']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('obsoleteDocsRequests')]
    public function test_docs_requests_loaded_before_correction_cannot_write_after_it(bool $property, string $action): void
    {
        $process = $this->makeCreditProcess(['property_docs_requested_at' => now()]);
        $holder = $this->holder($process, true);
        $this->signedConsent($process, $holder);
        $this->signedConsent($process, $this->holder($process, false));
        $type = \App\Models\FundingProposal::where('proposal_id', $process->id)->value('financing_type');
        \App\Models\FundingRequiredDocument::forType($type)->ccSlot()->delete();
        $slot = \App\Models\FundingRequiredDocument::create([
            'financing_type' => $property ? '*' : $type, 'kind' => $property ? 'imovel' : null,
            'title' => 'Synthetic evidence', 'is_per_holder' => false, 'is_required' => true, 'order' => 999,
        ]);
        $document = null;
        if ($action !== 'upload') {
            $document = \App\Models\Document::create([
                'proposal_id' => $process->id, 'funding_required_document_id' => $slot->id,
                'name' => 'synthetic.pdf', 'path' => 'synthetic/evidence.pdf', 'size' => 8,
                'url' => '', 'is_public' => false, 'is_sensitive' => false,
            ]);
            \Illuminate\Support\Facades\Storage::disk(\App\Services\DocumentStorageService::DISK)->put($document->path, '%PDF-1.4');
        }
        $oldToken = $process->docs_request_token;
        $interleaved = false;
        \App\Models\Proposal::retrieved(function ($loaded) use ($process, $holder, &$interleaved): void {
            if ($interleaved || $loaded->id !== $process->id) {
                return;
            }
            $interleaved = true;
            auth()->setUser($this->ceo);
            try {
                $request = \Illuminate\Http\Request::create('/', 'PATCH', ['name' => $holder->name,
                    'email' => 'corrected-during-docs@invalid.example', 'phone' => $holder->phone_number]);
                app(\App\Http\Controllers\ProcessManagementController::class)->updateAccountHolder($request, (string) $process->id, (string) $holder->id);
            } finally {
                auth()->logout();
            }
        });
        $send = function (string $token) use ($property, $action, $slot, $document) {
            $route = 'public.docs.'.($property && $action === 'submit' ? 'property-submit' : $action);
            $url = route($route, ['token' => $token]);
            if ($action === 'delete') {
                return $this->delete($url, ['document_id' => $document->id]);
            }

            return $this->post($url, $action === 'upload' ? ['required_document_id' => $slot->id,
                'file' => \Illuminate\Http\UploadedFile::fake()->create('synthetic.pdf', 10, 'application/pdf')] : []);
        };
        auth()->logout();
        $send($oldToken)->assertNotFound();
        $this->assertTrue($interleaved);
        $peer = $this->peer();
        $this->assertSame('corrected-during-docs@invalid.example', $peer->query('SELECT email FROM account_holders WHERE id = '.$holder->id)->fetchColumn());
        $this->assertSame($action === 'upload' ? 0 : 1, (int) $peer->query('SELECT COUNT(*) FROM documents WHERE proposal_id = '.$process->id)->fetchColumn());
        $this->assertNull($process->fresh()->docs_submitted_at);
        $this->assertNull($process->fresh()->property_docs_submitted_at);
        $newToken = $peer->query('SELECT docs_request_token FROM proposals WHERE id = '.$process->id)->fetchColumn();
        $this->assertNotSame($oldToken, $newToken);
        $this->get(route('public.docs.show', ['token' => $oldToken]))->assertNotFound();
        $send($newToken)->assertRedirect()->assertSessionHasNoErrors();
        if ($action === 'submit') {
            $this->assertNotNull($process->fresh()->getAttribute($property ? 'property_docs_submitted_at' : 'docs_submitted_at'));
        } else {
            $this->assertSame($action === 'upload' ? 1 : 0, (int) $peer->query('SELECT COUNT(*) FROM documents WHERE proposal_id = '.$process->id)->fetchColumn());
        }
    }

    public static function obsoleteConsentRequests(): array
    {
        return ['credit signature' => ['credit', 'accept'], 'owner signature' => ['owner', 'accept'],
            'credit refusal' => ['credit', 'reject'], 'owner refusal' => ['owner', 'reject'],
            'credit withdrawal' => ['credit', 'withdraw'], 'owner withdrawal' => ['owner', 'withdraw'],
            'credit WhatsApp permission' => ['credit', 'whatsapp']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('obsoleteConsentRequests')]
    public function test_a_public_request_loaded_before_correction_cannot_write_after_it(string $kind, string $action): void
    {
        $signed = in_array($action, ['withdraw', 'whatsapp'], true);
        if ($kind === 'credit') {
            $process = $this->makeCreditProcess();
            $holder = $this->holder($process, true);
            $consent = $this->signedConsent($process, $holder);
            $consent->update(['signed_at' => $signed ? now() : null, 'client_nif' => '123456789']);
            $model = \App\Models\ProposalRgpdConsent::class;
            $url = route('public.rgpd.'.($action === 'withdraw' ? 'reject' : $action), ['token' => $consent->token]);
        } else {
            $process = $this->ownerProcess();
            $consent = $process->activeRgpdConsent();
            $consent->update(['signed_at' => $signed ? now() : null, 'client_nif' => '123456789']);
            $model = \App\Models\RealEstateRgpdConsent::class;
            $url = route('public.real-estate-rgpd.'.$action, ['token' => $consent->token]);
        }
        $interleaved = false;
        $model::retrieved(function ($loaded) use ($kind, $process, $consent, &$interleaved): void {
            if ($interleaved || $loaded->id !== $consent->id) {
                return;
            }
            $interleaved = true;
            auth()->setUser($this->ceo);
            try {
                if ($kind === 'credit') {
                    $holder = $this->holder($process, true);
                    $request = \Illuminate\Http\Request::create('/', 'PATCH', ['name' => $holder->name,
                        'email' => 'corrected-during-request@invalid.example', 'phone' => $holder->phone_number]);
                    app(\App\Http\Controllers\ProcessManagementController::class)->updateAccountHolder($request, (string) $process->id, (string) $holder->id);
                } else {
                    $request = \Illuminate\Http\Request::create('/', 'PATCH', ['owner_name' => $process->owner_name,
                        'owner_email' => 'corrected-during-request@invalid.example', 'owner_phone' => $process->owner_phone]);
                    app(\App\Http\Controllers\RealEstateProcessController::class)->updateOwner($request, (string) $process->id);
                }
            } finally {
                auth()->logout();
            }
        });
        auth()->logout();
        $this->post($url, ['name' => 'Synthetic Client', 'email' => 'obsolete@invalid.example',
            'nif' => '123456789', 'phone' => '912345678', 'terms_accepted' => true, 'whatsapp_opt_in' => true])->assertNotFound();
        $this->assertTrue($interleaved);
        $signed ? $this->assertNotNull($consent->fresh()->signed_at) : $this->assertNull($consent->fresh()->signed_at);
        $this->assertNull($consent->fresh()->rejected_at);
        $email = $kind === 'credit' ? $holder->fresh()->email : $process->fresh()->owner_email;
        $this->assertSame('corrected-during-request@invalid.example', $email);
    }

    public static function withdrawalKinds(): array
    {
        return ['credit' => ['credit'], 'owner' => ['owner']];
    }

    /**
     * The rotation keeps the consent row and the code is keyed by that row and the
     * address, so the code the holder gets at the corrected address is the one a
     * request loaded before the correction would check. That request must answer
     * 404 before the check, or it spends the holder's code.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('withdrawalKinds')]
    public function test_a_withdrawal_loaded_before_correction_cannot_spend_the_new_address_code(string $kind): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $newEmail = 'corrected-during-request@invalid.example';
        if ($kind === 'credit') {
            $process = $this->makeCreditProcess();
            (new \App\Models\ProposalStatus)->forceFill(['slug' => 'funding-rgpd-rejected', 'name' => 'Recusado RGPD', 'business_sector_id' => 2])->save();
            $consent = $this->signedConsent($process, $this->holder($process, true));
            $model = \App\Models\ProposalRgpdConsent::class;
            $route = 'public.rgpd.reject';
        } else {
            $process = $this->ownerProcess();
            $consent = $process->activeRgpdConsent();
            $model = \App\Models\RealEstateRgpdConsent::class;
            $route = 'public.real-estate-rgpd.withdraw';
        }
        $consent->update(['signed_at' => now(), 'client_nif' => '123456789']);
        $oldToken = $consent->token;
        // The holder's code for the corrected address (keyed by row + address only).
        $this->assertNull(\App\Services\RgpdWithdrawalCode::send($consent, $newEmail, null, null, $kind === 'owner', ''));
        $code = null;
        \Illuminate\Support\Facades\Notification::assertSentOnDemand(\App\Notifications\RgpdWithdrawalCodeNotification::class, function ($n) use (&$code) {
            $code = $n->logData()['code'];

            return true;
        });
        $interleaved = false;
        $model::retrieved(function ($loaded) use ($kind, $process, $consent, $newEmail, &$interleaved): void {
            if ($interleaved || $loaded->id !== $consent->id) {
                return;
            }
            $interleaved = true;
            auth()->setUser($this->ceo);
            try {
                if ($kind === 'credit') {
                    $holder = $this->holder($process, true);
                    app(\App\Http\Controllers\ProcessManagementController::class)->updateAccountHolder(\Illuminate\Http\Request::create('/', 'PATCH',
                        ['name' => $holder->name, 'email' => $newEmail, 'phone' => $holder->phone_number]), (string) $process->id, (string) $holder->id);
                } else {
                    app(\App\Http\Controllers\RealEstateProcessController::class)->updateOwner(\Illuminate\Http\Request::create('/', 'PATCH',
                        ['owner_name' => $process->owner_name, 'owner_email' => $newEmail, 'owner_phone' => $process->owner_phone]), (string) $process->id);
                }
            } finally {
                auth()->logout();
            }
        });

        $this->post(route($route, ['token' => $oldToken]), ['code' => $code])->assertNotFound();
        $this->assertTrue($interleaved);
        $this->assertNull($consent->fresh()->rejected_at);
        $this->assertSame(0, DB::table('rgpd_withdrawal_requests')->where('consent_id', $consent->id)->count());

        $newToken = $consent->fresh()->token;
        $this->assertNotSame($oldToken, $newToken);
        $this->post(route($route, ['token' => $newToken]), ['code' => $code])->assertRedirect()->assertSessionHasNoErrors();
        $kind === 'credit'
            ? $this->assertNotNull($consent->fresh()->rejected_at)
            : $this->assertSame(1, DB::table('rgpd_withdrawal_requests')->where('consent_id', $consent->id)->count());
    }
}
