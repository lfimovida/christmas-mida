<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Services\RgpdConsentWithdrawalService;
use App\Services\SecondHolderService;
use App\Services\Speech\SpeechTranscriber;
use App\Services\Speech\SpeechTranscriptionException;
use App\Services\WhatsAppTranscriptionService;
use App\Support\ReleaseClientEarly;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesWhatsAppMediaProcesses;
use Tests\Support\FakeSpeechTranscriber;
use Tests\TestCase;

class WhatsAppTranscriptionLifecycleTest extends TestCase
{
    use MakesWhatsAppMediaProcesses;
    use RefreshDatabase;

    private FakeSpeechTranscriber $speech;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWhatsAppMedia();
        $this->speech = new FakeSpeechTranscriber('SYNTHETIC_TRANSCRIPT_PRIVATE');
        $this->app->instance(SpeechTranscriber::class, $this->speech);
        Cache::flush();
    }

    protected function tearDown(): void
    {
        ReleaseClientEarly::$sapi = null;
        parent::tearDown();
    }

    private function fixture(): array
    {
        [$p, $h, $u] = $this->makeWaProcess();

        return [$p, $h, $u, $this->storedMedia($p, $h, self::OGG_BYTES, 'audio/ogg', 'audio')->fresh()];
    }

    private function endpoint($p, $m): string
    {
        return route('process.whatsapp.transcribe', [$p->id, $m->id]);
    }

    private function consent($p, $h): ProposalRgpdConsent
    {
        return ProposalRgpdConsent::create([
            'proposal_id' => $p->id, 'account_holder_id' => $h->id,
            'client_name' => 'Synthetic Holder', 'client_email' => 'synthetic@example.test',
            'client_nif' => '245678913', 'sent_at' => now()->subDay(), 'signed_at' => now()->subHour(),
        ]);
    }

    private function claim($p, $u, $m): array
    {
        $pending = app(WhatsAppTranscriptionService::class)->authorizeAndStart($u, $p->id, $m->id);
        $callbacks = (new \ReflectionProperty($this->app, 'terminatingCallbacks'))->getValue($this->app);

        return [$pending, end($callbacks)];
    }

    public function test_mod_php_response_is_complete_before_provider_and_polling_never_relaunches(): void
    {
        [$p, $h, $u, $m] = $this->fixture();
        ReleaseClientEarly::$sapi = 'apache2handler';
        $this->actingAs($u);
        $request = Request::create($this->endpoint($p, $m), 'POST', [], [], [], ['HTTP_ACCEPT' => 'application/json']);
        $kernel = app(Kernel::class);
        $response = $kernel->handle($request);
        $this->assertSame(202, $response->getStatusCode());
        $this->assertSame(0, $this->speech->calls, 'Azure não corre no handle/POST');
        $this->assertSame((string) strlen($response->getContent()), $response->headers->get('Content-Length'));
        $this->assertSame('close', $response->headers->get('Connection'));
        $service = app(WhatsAppTranscriptionService::class);
        $this->assertSame('pending', $service->authorizeAndStatus($u, $p->id, $m->id)['status']);
        $second = $service->authorizeAndStart($u, $p->id, $m->id);
        $this->assertSame(json_decode($response->getContent(), true)['attempt'], $second['attempt']);
        $this->assertSame(0, $this->speech->calls);
        $kernel->terminate($request, $response);
        $this->assertSame(1, $this->speech->calls);
        $this->actingAs($u)->getJson($this->endpoint($p, $m))->assertOk()
            ->assertJsonPath('status', 'completed')->assertJsonPath('transcription', $this->speech->text);
        $this->assertSame(1, $this->speech->calls);
    }

    public function test_conversation_and_current_audio_permissions_and_ids_are_required(): void
    {
        [$p, $h, $u, $m] = $this->fixture();
        $consultant = $this->makeWaUser('Consultant');
        $p->update(['creator_id' => $consultant->id]);
        $this->actingAs($consultant)->get(route('process.detail', $p->id))->assertOk();
        $this->get(route('process.whatsapp.media', [$p->id, $m->id]))->assertForbidden();
        foreach (['postJson', 'getJson'] as $method) {
            $this->actingAs($consultant)->$method($this->endpoint($p, $m))->assertNotFound()->assertJsonMissing(['transcription' => $this->speech->text]);
            $unassigned = $this->makeWaUser('CreditTeamManager');
            $this->actingAs($unassigned)->$method($this->endpoint($p, $m))->assertNotFound();
            $technical = $this->makeWaUser('SuperAdmin');
            $this->actingAs($technical)->$method($this->endpoint($p, $m))->assertNotFound();
            [$other, $otherH] = $this->makeWaProcess(null, '913000000', 'Nova Aquisição', '9002');
            $otherM = $this->storedMedia($other, $otherH, self::OGG_BYTES, 'audio/ogg', 'audio');
            $this->actingAs($u)->$method($this->endpoint($p, $otherM))->assertNotFound();
        }
        $this->assertSame(0, $this->speech->calls);
    }

    public function test_cache_revalidates_conversation_audio_path_and_consent(): void
    {
        [$p, $h, $u, $m] = $this->fixture();
        $c = $this->consent($p, $h);
        $m->update(['transcription' => $this->speech->text, 'transcribed_at' => now(), 'transcription_status' => 'completed']);
        $this->actingAs($u)->getJson($this->endpoint($p, $m))->assertOk()->assertJsonPath('cached', true);
        $c->update(['rejected_at' => now()]);
        $this->getJson($this->endpoint($p, $m))->assertStatus(409)->assertJsonMissing(['transcription' => $this->speech->text]);
        $page = $this->get(route('process.detail', $p->id))->assertOk();
        $this->assertStringNotContainsString($this->speech->text, json_encode($page->viewData('page')['props']));
        $c->update(['rejected_at' => null]);
        Storage::disk('private')->delete($m->media_path);
        $this->getJson($this->endpoint($p, $m))->assertNotFound();
        $this->assertSame(0, $this->speech->calls);
    }

    public function test_cache_is_denied_after_role_or_process_access_is_lost(): void
    {
        [$p, $h, $u, $m] = $this->fixture();
        $m->update(['transcription' => $this->speech->text, 'transcribed_at' => now()]);
        $manager = $this->makeWaUser('CreditTeamManager');
        $p->update(['credit_manager_id' => $manager->id]);
        $this->actingAs($manager)->getJson($this->endpoint($p, $m))->assertOk();
        $p->update(['credit_manager_id' => null]);
        $this->getJson($this->endpoint($p, $m))->assertNotFound();
        $u->syncRoles(['Consultant']);
        $this->actingAs($u)->postJson($this->endpoint($p, $m))->assertNotFound();
        $this->assertSame(0, $this->speech->calls);
    }

    public function test_path_traversal_cross_process_and_mime_mismatch_are_denied(): void
    {
        [$p, $h, $u, $m] = $this->fixture();
        $original = $m->media_path;
        foreach (['whatsapp/'.$p->id.'/../outside.ogg', 'whatsapp/999999/other.ogg', 'whatsapp/'.$p->id.'/nested/voice.ogg'] as $path) {
            $m->update(['media_path' => $path]);
            $this->actingAs($u)->postJson($this->endpoint($p, $m))->assertNotFound();
        }
        $m->update(['media_path' => $original, 'media_mime' => 'audio/mpeg']);
        $this->postJson($this->endpoint($p, $m))->assertNotFound();
        $this->assertSame(0, $this->speech->calls);
    }

    public function test_actual_withdrawal_during_provider_purges_and_does_not_resurrect(): void
    {
        [$p, $h, $u, $m] = $this->fixture();
        (new ProposalStatus)->forceFill(['slug' => 'funding-rgpd-rejected', 'name' => 'Recusado RGPD', 'business_sector_id' => 2])->save();
        $c = $this->consent($p, $h);
        $this->speech->during = function () use ($c) {
            $result = RgpdConsentWithdrawalService::withdraw($c, '245678913', Request::create('/', 'POST'));
            $this->assertSame(RgpdConsentWithdrawalService::RESULT_OK, $result);
        };
        $this->actingAs($u)->postJson($this->endpoint($p, $m))->assertStatus(202);
        $row = $m->fresh();
        $this->assertNull($row->transcription);
        $this->assertNull($row->transcription_attempt);
        $this->assertSame('purged', $row->media_status);
        $this->assertSame([], Storage::disk('private')->allFiles('whatsapp/'.$p->id));
    }

    public function test_consent_disappearance_or_rejection_during_provider_blocks_store_before_stage_changes(): void
    {
        foreach (['delete', 'reject', 'supersede'] as $change) {
            [$p, $h, $u, $m] = $this->fixture();
            $c = $this->consent($p, $h);
            $this->speech->during = fn () => match ($change) {
                'delete' => $c->delete(),
                'reject' => $c->update(['rejected_at' => now()]),
                'supersede' => $c->update(['superseded_at' => now()]),
            };
            $this->actingAs($u)->postJson($this->endpoint($p, $m))->assertStatus(202);
            $this->assertNotSame('Recusado RGPD', $p->fresh()->stage);
            $this->assertNull($m->fresh()->transcription);
        }
    }

    public function test_deletion_of_process_during_provider_removes_source_and_text(): void
    {
        [$p, $h, $u, $m] = $this->fixture();
        $this->consent($p, $h);
        $this->speech->during = fn () => $this->actingAs($u)->delete(route('process.delete', $p->id))->assertSuccessful();
        $this->actingAs($u)->postJson($this->endpoint($p, $m))->assertStatus(202);
        $this->assertNull($p->fresh());
        $this->assertNull($m->fresh());
        $this->assertSame([], Storage::disk('private')->allFiles('whatsapp/'.$p->id));
        $this->assertDatabaseMissing('proposal_rgpd_consents', ['proposal_id' => $p->id]);
    }

    public function test_second_holder_purge_preserves_neighbour_and_blocks_in_flight_text(): void
    {
        [$p, $h, $u, $neighbour] = $this->fixture();
        $second = (new AccountHolder)->forceFill([
            'funding_proposal_id' => $h->funding_proposal_id, 'first_holder' => false,
            'name' => 'Synthetic Second', 'email' => 'second@example.test', 'phone_number' => '913000000',
            'added_at' => now(), 'added_by_user_id' => $u->id,
        ]);
        $second->save();
        $m = $this->storedMedia($p, $second, self::OGG_BYTES, 'audio/ogg', 'audio');
        $neighbour->update(['transcription' => 'NEIGHBOUR', 'transcribed_at' => now()]);
        $this->speech->during = fn () => SecondHolderService::remove($p, $second, $u);
        $this->actingAs($u)->postJson($this->endpoint($p, $m))->assertStatus(202);
        $this->assertNull($m->fresh()->transcription);
        $this->assertSame('purged', $m->fresh()->media_status);
        $this->assertSame('NEIGHBOUR', $neighbour->fresh()->transcription);
        $this->assertTrue(Storage::disk('private')->exists($neighbour->media_path));
    }

    public function test_source_or_identity_change_during_provider_blocks_store(): void
    {
        foreach (['path', 'mime', 'sha', 'holder', 'proposal', 'delete-file', 'delete-row'] as $change) {
            [$p, $h, $u, $m] = $this->fixture();
            $this->speech->during = function () use ($change, $p, $m) {
                match ($change) {
                    'path' => $m->update(['media_path' => 'whatsapp/'.$p->id.'/changed.ogg']),
                    'mime' => $m->update(['media_mime' => 'audio/mpeg']),
                    'sha' => $m->update(['media_sha256' => str_repeat('a', 64)]),
                    'holder' => $m->update(['account_holder_id' => null]),
                    'proposal' => $m->update(['proposal_id' => null]),
                    'delete-file' => Storage::disk('private')->delete($m->media_path),
                    'delete-row' => $m->delete(),
                };
            };
            $this->actingAs($u)->postJson($this->endpoint($p, $m))->assertStatus(202);
            $this->assertNull($m->fresh()?->transcription, $change);
        }
    }

    public function test_current_user_authorization_is_rechecked_after_provider(): void
    {
        [$p, $h, $u, $m] = $this->fixture();
        $this->speech->during = fn () => $u->syncRoles(['Consultant']);
        $this->actingAs($u)->postJson($this->endpoint($p, $m))->assertStatus(202);
        $this->assertNull($m->fresh()->transcription);
        $this->getJson($this->endpoint($p, $m))->assertNotFound();
    }

    public function test_double_claim_and_reentrant_callback_call_provider_once_and_preserve_owner(): void
    {
        [$p, $h, $u, $m] = $this->fixture();
        [$a, $work] = $this->claim($p, $u, $m);
        $b = app(WhatsAppTranscriptionService::class)->authorizeAndStart($u, $p->id, $m->id);
        $this->assertSame($a['attempt'], $b['attempt']);
        $this->assertSame(0, $this->speech->calls);
        $this->speech->during = function () use ($p, $u, $m, $work) {
            $work();
            $this->assertSame('pending', app(WhatsAppTranscriptionService::class)->authorizeAndStatus($u, $p->id, $m->id)['status']);
            $other = Cache::lock(WhatsAppTranscriptionService::LOCK_PREFIX.$m->id, 5);
            $this->assertFalse($other->get(), 'callback repetida não pode libertar owner em curso');
        };
        $work();
        $this->assertSame(1, $this->speech->calls);
        $this->assertSame('completed', $m->fresh()->transcription_status);
        $work();
        $this->assertSame(1, $this->speech->calls);
        $lock = Cache::lock(WhatsAppTranscriptionService::LOCK_PREFIX.$m->id, 5);
        $this->assertTrue($lock->get());
        $lock->release();
    }

    public function test_old_attempt_cannot_write_or_release_new_owner_after_expiry_and_retry(): void
    {
        [$p, $h, $u, $m] = $this->fixture();
        [$old, $oldWork] = $this->claim($p, $u, $m);
        $this->travel(WhatsAppTranscriptionService::leaseSeconds() + 1)->seconds();
        [$next, $newWork] = $this->claim($p, $u, $m); // Sem retry devolve failed.
        $this->assertSame('failed', $next['status']);
        $new = app(WhatsAppTranscriptionService::class)->authorizeAndStart($u, $p->id, $m->id, true);
        $this->assertNotSame($old['attempt'], $new['attempt']);
        $callbacks = (new \ReflectionProperty($this->app, 'terminatingCallbacks'))->getValue($this->app);
        $newWork = end($callbacks);
        $oldWork();
        $this->assertSame($new['attempt'], $m->fresh()->transcription_attempt);
        $check = Cache::lock(WhatsAppTranscriptionService::LOCK_PREFIX.$m->id, 5);
        $this->assertFalse($check->get(), 'callback antiga não liberta novo owner');
        $this->assertSame(0, $this->speech->calls);
        $newWork();
        $this->assertSame(1, $this->speech->calls);
        $this->assertSame($this->speech->text, $m->fresh()->transcription);
    }

    public function test_result_of_an_expired_provider_cannot_overwrite_completed_retry(): void
    {
        [$p, $h, $u, $m] = $this->fixture();
        [$old, $oldWork] = $this->claim($p, $u, $m);
        $new = null;
        $this->speech->during = function () use ($p, $u, $m, &$new) {
            $this->travel(WhatsAppTranscriptionService::leaseSeconds() + 1)->seconds();
            $this->speech->during = null;
            $this->speech->text = 'NEW_SYNTHETIC_RESULT';
            $new = app(WhatsAppTranscriptionService::class)->authorizeAndStart($u, $p->id, $m->id, true);
            $callbacks = (new \ReflectionProperty($this->app, 'terminatingCallbacks'))->getValue($this->app);
            end($callbacks)();
            $this->speech->text = 'OLD_SYNTHETIC_RESULT';
        };
        $oldWork();
        $this->assertNotSame($old['attempt'], $new['attempt']);
        $this->assertSame(2, $this->speech->calls, 'Only explicit retry after lease expiry can start a second call');
        $this->assertSame($new['attempt'], $m->fresh()->transcription_attempt);
        $this->assertSame('completed', $m->fresh()->transcription_status);
        $this->assertSame('NEW_SYNTHETIC_RESULT', $m->fresh()->transcription);
    }

    public function test_failed_retry_has_cooldown_and_new_attempt(): void
    {
        [$p, $h, $u, $m] = $this->fixture();
        $this->speech->failure = new SpeechTranscriptionException('rate_limited', 429);
        $first = $this->actingAs($u)->postJson($this->endpoint($p, $m))->assertStatus(202)->json('attempt');
        $this->getJson($this->endpoint($p, $m))->assertOk()->assertJsonPath('status', 'failed');
        $this->postJson($this->endpoint($p, $m), ['retry' => true])->assertStatus(429);
        $this->assertSame(1, $this->speech->calls);
        $this->travel(61)->seconds();
        $this->speech->failure = null;
        $next = $this->postJson($this->endpoint($p, $m), ['retry' => true])->assertStatus(202)->json('attempt');
        $this->assertNotSame($first, $next);
        $this->getJson($this->endpoint($p, $m))->assertOk()->assertJsonPath('status', 'completed');
        $this->assertSame(2, $this->speech->calls);
    }

    public function test_private_provider_and_sql_errors_do_not_escape_or_enter_logs_or_query_events(): void
    {
        [$p, $h, $u, $m] = $this->fixture();
        $records = [];
        Log::shouldReceive('info', 'warning', 'debug', 'error')->andReturnUsing(function ($message, $context = []) use (&$records) {
            $records[] = [$message, $context];
        });
        $connection = DB::connection();
        $queries = [];
        DB::listen(function ($event) use (&$queries) {
            $queries[] = $event->bindings;
        });
        $connection->enableQueryLog();
        $connection->beforeExecuting(function ($sql, $bindings) {
            if (in_array('SYNTHETIC_TRANSCRIPT_PRIVATE', $bindings, true)) {
                throw new QueryException('mysql', $sql, $bindings, new \PDOException('PRIVATE_SQL_MESSAGE'));
            }
        });
        $this->actingAs($u)->postJson($this->endpoint($p, $m))->assertStatus(202);
        $this->getJson($this->endpoint($p, $m))->assertOk()->assertJsonPath('status', 'failed');
        $this->assertNull($m->fresh()->transcription);
        $this->assertStringNotContainsString('SYNTHETIC_TRANSCRIPT_PRIVATE', json_encode([$records, $queries, $connection->getQueryLog()]));
        $this->assertStringNotContainsString('PRIVATE_SQL_MESSAGE', json_encode($records));
        $this->assertTrue($connection->logging(), 'query logging restaurado após falha');
        $before = count($queries);
        DB::select('select 1');
        $this->assertGreaterThan($before, count($queries), 'dispatcher restaurado após falha');
        $this->travel(61)->seconds();
        $this->speech->during = fn () => throw new \RuntimeException('PRIVATE_PROVIDER_PAYLOAD_TOKEN');
        $this->postJson($this->endpoint($p, $m), ['retry' => true])->assertStatus(202);
        $this->assertStringNotContainsString('PRIVATE_PROVIDER_PAYLOAD_TOKEN', json_encode($records));
    }
}
