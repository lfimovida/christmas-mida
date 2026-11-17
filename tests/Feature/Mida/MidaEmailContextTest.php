<?php

namespace Tests\Feature\Mida;

use App\Models\ProcessEmail;
use App\Models\Proposal;
use App\Models\ProposalEmailLog;
use App\Models\User;
use App\Services\Mida\MidaEmailContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

class MidaEmailContextTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        config(['services.mida.email_context_enabled' => true, 'process_email.enabled' => true]);
    }

    private function fixtures(): array
    {
        $user = $this->staff('CreditTeamManager', 'synthetic.'.uniqid().'@lfimovida.test');
        [$proposal] = $this->creditProcess($user, 'SYN-'.uniqid());

        return [$user, $proposal];
    }

    private function email(User $user, Proposal $proposal, string $subject, string $message, int $daysAgo = 2): ProcessEmail
    {
        return ProcessEmail::create([
            'proposal_id' => $proposal->id,
            'user_id' => $user->id,
            'direction' => ProcessEmail::DIRECTION_IN,
            'folder' => 'INBOX',
            'message_id' => '<'.sha1($subject.$message).'>',
            'message_id_hash' => ProcessEmail::hashMessageId('<'.sha1($subject.$message).'>'),
            'from_email' => 'synthetic@example.test',
            'subject' => $subject,
            'body_text' => $message,
            'matched_by' => ProcessEmail::MATCHED_BY_TOKEN,
            'sent_at' => Carbon::now()->subDays($daysAgo),
            'truncated' => false,
        ]);
    }

    public function test_individual_email_is_scoped_to_the_authorised_process(): void
    {
        [$user, $proposal] = $this->fixtures();
        $email = $this->email($user, $proposal, 'Individual', 'Texto local individual.');
        $this->email($user, $proposal, 'Outro', 'Não deve entrar.');
        $args = ['process_id' => $proposal->id, 'source_type' => 'process_email', 'source_id' => $email->id];
        $context = app(MidaEmailContext::class)->read($user, $args);
        $this->assertSame([$email->id], array_column($context['content']['emails'], 'source_id'));
        [, $other] = $this->fixtures();
        $this->expectException(ValidationException::class);
        app(MidaEmailContext::class)->read($user, array_replace($args, ['process_id' => $other->id]));
    }

    public function test_daily_modes_include_midnight_and_exclude_other_days(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-14T12:00:00+01:00'));
        try {
            [$user, $proposal] = $this->fixtures();
            $today = $this->email($user, $proposal, 'Hoje', 'Texto de hoje.');
            $today->update(['sent_at' => Carbon::now()->startOfDay()]);
            $yesterday = $this->email($user, $proposal, 'Ontem', 'Texto de ontem.');
            $yesterday->update(['sent_at' => Carbon::now()->subDay()->startOfDay()]);
            $service = app(MidaEmailContext::class);
            $this->assertSame([$today->id], array_column($service->read($user, ['process_id' => $proposal->id, 'period' => 'today'])['content']['emails'], 'source_id'));
            $this->assertSame([$yesterday->id], array_column($service->read($user, ['process_id' => $proposal->id, 'period' => 'yesterday'])['content']['emails'], 'source_id'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_wrong_process_source_is_rejected_before_loading_private_email_bytes(): void
    {
        [$user, $proposal] = $this->fixtures();
        [$otherUser, $otherProposal] = $this->fixtures();
        $private = $this->email($otherUser, $otherProposal, 'Privado', 'Conteúdo de outro utilizador.');
        $loaded = [];
        ProcessEmail::retrieved(function (ProcessEmail $email) use (&$loaded): void {
            $loaded[] = $email->id;
        });
        try {
            app(MidaEmailContext::class)->read($user, ['process_id' => $proposal->id, 'source_type' => 'process_email', 'source_id' => $private->id]);
            $this->fail('A source from another process must remain unavailable.');
        } catch (ValidationException) {
            $this->assertNotContains($private->id, $loaded);
        }
    }

    public function test_last_visit_is_private_and_reading_does_not_advance_it(): void
    {
        [$user, $proposal] = $this->fixtures();
        $old = $this->email($user, $proposal, 'Anterior', 'Texto anterior.', 3);
        $recent = $this->email($user, $proposal, 'Recente', 'Texto recente.', 1);
        DB::table('email_mailbox_visits')->insert(['user_id' => $user->id, 'visited_at' => Carbon::now()->subDays(2)]);
        $before = DB::table('email_mailbox_visits')->where('user_id', $user->id)->value('visited_at');
        $context = app(MidaEmailContext::class)->read($user, ['process_id' => $proposal->id, 'period' => 'since_last_visit']);
        $this->assertSame([$recent->id], array_column($context['content']['emails'], 'source_id'));
        $this->assertSame($before, DB::table('email_mailbox_visits')->where('user_id', $user->id)->value('visited_at'));
        $this->assertNotContains($old->id, array_column($context['dependencies'], 'source_id'));
        [$other, $otherProposal] = $this->fixtures();
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Não existe uma última visita registada');
        app(MidaEmailContext::class)->read($other, ['process_id' => $otherProposal->id, 'period' => 'since_last_visit']);
    }

    public function test_empty_period_and_unavailable_individual_have_distinct_statuses(): void
    {
        [$user, $proposal] = $this->fixtures();
        $service = app(MidaEmailContext::class);
        $this->assertSame('no_emails', $service->read($user, ['process_id' => $proposal->id])['content']['status']);
        $email = $this->email($user, $proposal, 'Sem corpo', '');
        $context = $service->read($user, ['process_id' => $proposal->id, 'source_type' => 'process_email', 'source_id' => $email->id]);
        $this->assertSame('no_local_content', $context['content']['status']);
        $this->assertSame([], $context['content']['emails']);
        $this->assertSame(1, $context['content']['coverage']['unavailable']);
    }

    public function test_reads_only_authorised_process_emails_with_exact_source_references(): void
    {
        [$user, $proposal] = $this->fixtures();
        $first = $this->email($user, $proposal, 'Documentos em falta', 'Falta o comprovativo de rendimentos.');
        $second = $this->email($user, $proposal, 'Follow-up', 'Podem enviar o documento amanhã?');

        $result = app(MidaEmailContext::class)->read($user, [
            'process_id' => $proposal->id,
            'from' => Carbon::now()->subDays(30)->toIso8601String(),
            'to' => Carbon::now()->toIso8601String(),
        ]);

        $this->assertCount(2, $result['content']['emails']);
        $this->assertSame([$first->id, $second->id], array_column($result['dependencies'], 'source_id'));
        $this->assertSame(['E1', 'E2'], array_column($result['content']['emails'], 'ref'));
        $this->assertTrue($result['content']['coverage']['partial'] === false);
        $this->assertStringContainsString('Anexos não analisados', $result['content']['notice']);
    }

    public function test_bodyless_email_does_not_discard_valid_sources_and_marks_partial_coverage(): void
    {
        [$user, $proposal] = $this->fixtures();
        $empty = $this->email($user, $proposal, 'Apenas anexo sintético', '');
        $empty->update(['has_attachments' => true]);
        $valid = $this->email($user, $proposal, 'Comprovativo', 'Falta o comprovativo.');
        $service = app(MidaEmailContext::class);
        $result = $service->read($user, ['process_id' => $proposal->id]);
        $this->assertSame([$valid->id, $empty->id], array_column($result['dependencies'], 'source_id'));
        $this->assertSame(2, $result['content']['coverage']['total']);
        $this->assertSame(1, $result['content']['coverage']['selected']);
        $this->assertSame(0, $result['content']['coverage']['truncated']);
        $this->assertSame(1, $result['content']['coverage']['unavailable']);
        $this->assertTrue($result['content']['coverage']['partial']);
        $this->assertTrue($service->valid($user, $result['dependencies']));
        $this->assertStringNotContainsString('Apenas anexo', json_encode($result['content']['emails']));
        $valid->update(['body_text' => 'Conteúdo realmente alterado.']);
        $this->assertFalse($service->valid($user, $result['dependencies']));
    }

    public function test_bodyless_duplicate_does_not_hide_a_textual_copy(): void
    {
        [$user, $proposal] = $this->fixtures();
        $empty = $this->email($user, $proposal, 'Sem texto', '');
        $valid = $this->email($user, $proposal, 'Cópia com texto', 'Texto disponível.');
        $valid->update(['message_id' => $empty->message_id]);
        $result = app(MidaEmailContext::class)->read($user, ['process_id' => $proposal->id]);
        $this->assertSame([$valid->id, $empty->id], array_column($result['dependencies'], 'source_id'));
        $this->assertSame(1, $result['content']['coverage']['total']);
        $this->assertFalse($result['content']['coverage']['partial']);
    }

    public function test_deduplicates_same_message_id_and_honours_period_and_ninety_day_limit(): void
    {
        [$user, $proposal] = $this->fixtures();
        $a = $this->email($user, $proposal, 'Mesmo', 'corpo', 3);
        ProposalEmailLog::create([
            'proposal_id' => $proposal->id,
            'email_type_key' => 'documents_sent_to_bank',
            'recipient_email' => 'synthetic@example.test',
            'message_id' => trim($a->message_id, '<>'),
            'subject' => 'Mesmo',
            'context' => ['body_preview' => 'corpo diferente'],
            'sent_at' => Carbon::now()->subDays(2),
        ]);

        $result = app(MidaEmailContext::class)->read($user, [
            'process_id' => $proposal->id,
            'from' => Carbon::now()->subDays(4)->toIso8601String(),
            'to' => Carbon::now()->toIso8601String(),
        ]);
        $this->assertCount(1, $result['content']['emails']);

        $this->expectException(ValidationException::class);
        app(MidaEmailContext::class)->read($user, [
            'process_id' => $proposal->id,
            'from' => Carbon::now()->subDays(91)->toIso8601String(),
            'to' => Carbon::now()->toIso8601String(),
        ]);
    }

    public function test_rejects_other_process_and_invalidates_changed_or_deleted_sources(): void
    {
        [$user, $proposal] = $this->fixtures();
        [$otherUser, $otherProposal] = $this->fixtures();
        $email = $this->email($user, $proposal, 'Privado', 'conteúdo sintético');
        $this->email($otherUser, $otherProposal, 'Outro processo', 'não divulgar');

        try {
            app(MidaEmailContext::class)->read($user, [
                'process_id' => $otherProposal->id,
                'from' => Carbon::now()->subDays(30)->toIso8601String(),
                'to' => Carbon::now()->toIso8601String(),
            ]);
            $this->fail('Cross-user process must be denied.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        $context = app(MidaEmailContext::class)->read($user, [
            'process_id' => $proposal->id,
            'from' => Carbon::now()->subDays(30)->toIso8601String(),
            'to' => Carbon::now()->toIso8601String(),
        ]);
        $this->assertTrue(app(MidaEmailContext::class)->valid($user, $context['dependencies']));
        $email->update(['subject' => 'Alterado']);
        $this->assertFalse(app(MidaEmailContext::class)->valid($user, $context['dependencies']));
    }

    public function test_feature_flag_off_denies_context(): void
    {
        [$user, $proposal] = $this->fixtures();
        config(['services.mida.email_context_enabled' => false]);
        $this->expectException(ValidationException::class);
        app(MidaEmailContext::class)->read($user, ['process_id' => $proposal->id]);
    }

    public function test_read_metadata_preserves_material_versions_and_historical_hashes_fail_closed(): void
    {
        [$user, $proposal] = $this->fixtures();
        $email = $this->email($user, $proposal, 'Leitura', 'texto sintético');
        $service = app(MidaEmailContext::class);
        $context = $service->read($user, ['process_id' => $proposal->id]);
        $sources = app(\App\Services\ProcessEmail\EmailSummarySources::class);
        $original = $sources->select($user, ['source_type' => 'process_email', 'source_id' => $email->id, 'proposal_id' => $proposal->id]);
        $legacy = $context['dependencies'];
        unset($legacy[0]['version_scheme']);
        $legacy[0]['version'] = $original['selected_links'][0]['version'];
        $this->assertTrue($service->valid($user, $legacy));
        $historical = $legacy;
        $stored = $email->fresh();
        $historical[0]['version'] = hash('sha256', json_encode([
            $stored->updated_at?->toIso8601String(), $stored->sent_at?->toIso8601String(), $stored->direction,
            $stored->message_id, $stored->subject, $stored->body_text,
            \App\Services\ProcessEmail\ProcessEmailSummarizer::holderTerms($stored->proposal), (bool) $stored->truncated,
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $this->assertNotSame($legacy[0]['version'], $historical[0]['version']);
        $this->assertFalse($service->valid($user, $historical));
        $this->travel(2)->seconds();
        $email->update(['read_at' => now()]);
        $this->assertTrue($service->valid($user, $context['dependencies']));
        $this->assertTrue($service->valid($user, $legacy));
        $this->assertFalse($service->valid($user, $historical));
        $this->assertSame($context['dependencies'][0]['revision'], app(\App\Services\Mida\MidaEmailLifecycle::class)->revision('process_email', $email->id));
        $this->travel(2)->seconds();
        ProcessEmail::whereKey($email->id)->update(['read_at' => null]);
        $this->assertTrue($service->valid($user, $context['dependencies']));
        $this->assertTrue($service->valid($user, $legacy));
        $email->fresh()->update(['subject' => 'Assunto realmente alterado']);
        $this->assertFalse($service->valid($user, $context['dependencies']));
        $this->assertFalse($service->valid($user, $legacy));
    }

    public function test_role_or_assignment_change_invalidates_existing_dependencies(): void
    {
        [$user, $proposal] = $this->fixtures();
        $email = $this->email($user, $proposal, 'Acesso', 'texto sintético');
        $context = app(MidaEmailContext::class)->read($user, ['process_id' => $proposal->id]);
        Role::findOrCreate('Consultant', 'web');
        $user->syncRoles(['Consultant']);
        $this->assertFalse(app(MidaEmailContext::class)->valid($user, $context['dependencies']));
        $user->syncRoles(['CreditTeamManager']);
        $proposal->forceFill(['assigned_id' => null, 'creator_id' => null, 'credit_manager_id' => null])->saveQuietly();
        $this->assertFalse(app(MidaEmailContext::class)->valid($user, $context['dependencies']));
        $this->assertNotNull($email->fresh());
    }

    public function test_deleted_source_cannot_resurrect_a_valid_context(): void
    {
        [$user, $proposal] = $this->fixtures();
        $email = $this->email($user, $proposal, 'Apagar', 'conteúdo sintético');
        $context = app(MidaEmailContext::class)->read($user, ['process_id' => $proposal->id]);
        $original = $email->getAttributes();
        $email->delete();
        $this->assertFalse(app(MidaEmailContext::class)->valid($user, $context['dependencies']));
        \Illuminate\Support\Facades\DB::table('process_emails')->insert($original);
        $this->assertFalse(app(MidaEmailContext::class)->valid($user, $context['dependencies']), 'Restoring identical bytes must not restore an old source revision.');
    }

    public function test_rolled_back_source_mutation_does_not_restore_old_revision(): void
    {
        [$user, $proposal] = $this->fixtures();
        $email = $this->email($user, $proposal, 'Original', 'synthetic original');
        $context = app(MidaEmailContext::class)->read($user, ['process_id' => $proposal->id]);
        \Illuminate\Support\Facades\DB::beginTransaction();
        try {
            $email->update(['body_text' => 'synthetic replacement']);
        } finally {
            \Illuminate\Support\Facades\DB::rollBack();
        }
        $this->assertSame('synthetic original', $email->fresh()->body_text);
        $this->assertFalse(app(MidaEmailContext::class)->valid($user, $context['dependencies']));
    }

    public function test_context_captured_between_source_events_cannot_resurrect_after_rollback(): void
    {
        [$user, $proposal] = $this->fixtures();
        $email = $this->email($user, $proposal, 'Original', 'synthetic original');
        $captured = null;
        $mutation = new class extends ProcessEmail
        {
            public static ?\Closure $capture = null;

            protected static function booted(): void
            {
                parent::booted();
                self::updating(fn () => (self::$capture)());
            }
        };
        $mutation->setTable('process_emails')->setRawAttributes($email->getAttributes(), true);
        $mutation->exists = true;
        $mutation::$capture = function () use ($user, $proposal, &$captured) {
            $captured = app(MidaEmailContext::class)->read($user, ['process_id' => $proposal->id]);
        };
        \Illuminate\Support\Facades\DB::beginTransaction();
        try {
            $mutation->update(['body_text' => 'synthetic replacement']);
        } finally {
            \Illuminate\Support\Facades\DB::rollBack();
        }
        $this->assertNotNull($captured);
        $this->assertSame('synthetic original', $email->fresh()->body_text);
        $this->assertFalse(app(MidaEmailContext::class)->valid($user, $captured['dependencies']));
    }

    public function test_forty_first_email_reports_partial_coverage_and_only_selected_refs(): void
    {
        [$user, $proposal] = $this->fixtures();
        for ($i = 0; $i < 41; $i++) {
            $this->email($user, $proposal, 'Email '.$i, 'corpo sintético '.$i, 1);
        }
        $context = app(MidaEmailContext::class)->read($user, ['process_id' => $proposal->id]);
        $this->assertCount(40, $context['content']['emails']);
        $this->assertTrue($context['content']['coverage']['partial']);
        $this->assertCount(41, $context['dependencies']);
        $this->assertCount(40, array_filter($context['dependencies'], fn ($source) => isset($source['ref'])));
    }

    public function test_rejects_future_and_invalid_date_bounds(): void
    {
        [$user, $proposal] = $this->fixtures();
        $this->expectException(ValidationException::class);
        app(MidaEmailContext::class)->read($user, ['process_id' => $proposal->id, 'from' => 'not-a-date', 'to' => Carbon::now()->toIso8601String()]);
    }

    public function test_default_period_and_registry_flag_follow_mailbox_access(): void
    {
        [$user, $proposal] = $this->fixtures();
        $this->email($user, $proposal, 'Older', 'Outside default', 31);
        $inside = $this->email($user, $proposal, 'Inside', 'Within default', 1);
        $context = app(MidaEmailContext::class)->read($user, ['process_id' => $proposal->id]);
        $this->assertSame([$inside->id], array_column($context['dependencies'], 'source_id'));
        $registry = app(\App\Services\Mida\MidaToolRegistry::class);
        $this->assertContains('get_process_email_context', array_column(array_column($registry->definitionsForUser($user), 'function'), 'name'));
        config(['services.mida.email_context_enabled' => false]);
        $this->assertNotContains('get_process_email_context', array_column(array_column($registry->definitionsForUser($user), 'function'), 'name'));
    }

    public function test_truncated_body_and_platform_preview_have_distinct_partial_labels(): void
    {
        [$user, $proposal] = $this->fixtures();
        $this->email($user, $proposal, 'Long', str_repeat('synthetic ', 400));
        ProposalEmailLog::create(['proposal_id' => $proposal->id, 'email_type_key' => 'documents_sent_to_bank', 'recipient_email' => 'synthetic@example.test', 'subject' => 'Preview', 'context' => ['body_preview' => 'Only a preview'], 'sent_at' => now()->subDay()]);
        $result = app(MidaEmailContext::class)->read($user, ['process_id' => $proposal->id]);
        $this->assertTrue($result['content']['coverage']['partial']);
        $this->assertLessThanOrEqual(2000, mb_strlen($result['content']['emails'][0]['body']));
        $this->assertStringContainsString('Pr\u00e9via', json_encode($result['content']['emails'][1]['source_notice']));
    }

    public function test_future_offsetless_and_reversed_bounds_are_rejected(): void
    {
        [$user, $proposal] = $this->fixtures();
        foreach ([['from' => 0], ['from' => '2026-02-30T12:00:00Z'], ['to' => now()->addDay()->toIso8601String()], ['from' => '2026-01-01T12:00:00'], ['from' => now()->toIso8601String(), 'to' => now()->subDay()->toIso8601String()]] as $bounds) {
            try {
                app(MidaEmailContext::class)->read($user, ['process_id' => $proposal->id] + $bounds);
                $this->fail('Invalid date bounds accepted.');
            } catch (ValidationException) {
                $this->assertTrue(true);
            }
        }
    }
}
