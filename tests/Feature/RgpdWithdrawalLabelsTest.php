<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// LF-1647: nomes dos tipos de email reutilizados pela retirada do RGPD.
class RgpdWithdrawalLabelsTest extends TestCase
{
    use RefreshDatabase;

    private function migration()
    {
        return require base_path('database/migrations/2026_11_07_120000_rename_rgpd_refusal_expiry_withdrawal_email_types.php');
    }

    public function test_migration_renames_old_defaults_and_keeps_custom_text(): void
    {
        $now = now();
        foreach ([
            ['rgpd_consent_rejected', 'Proposta Recusada (RGPD não aceite)', 'Email enviado ao cliente quando 7 dias passam sem aceitação do RGPD.'],
            ['rgpd_consent_expired', 'Nome editado à mão', 'Dispara quando o consentimento RGPD expira sem aceitação (após 7 dias sem resposta do cliente).'],
        ] as [$key, $name, $desc]) {
            DB::table('email_notification_types')->updateOrInsert(['key' => $key], [
                'name' => $name, 'description' => $desc, 'category' => 'financing', 'is_active' => true,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $this->migration()->up();

        $rej = DB::table('email_notification_types')->where('key', 'rgpd_consent_rejected')->first();
        $exp = DB::table('email_notification_types')->where('key', 'rgpd_consent_expired')->first();
        $this->assertSame('Consentimento RGPD Recusado ou Retirado (cliente)', $rej->name);
        $this->assertStringContainsString('retirado', $rej->description);
        $this->assertSame('Nome editado à mão', $exp->name);
        $this->assertStringContainsString('retirado pelo cliente', $exp->description);
    }

    // LF-100600: «retirou» só para quem assinou e saiu; expirado/recusado nunca assinou.
    public function test_closed_refusal_text_says_withdrew_only_for_a_signed_then_withdrawn_consent(): void
    {
        \App\Models\BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $status = new \App\Models\ProposalStatus();
        $status->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente', 'business_sector_id' => 2])->save();
        $mk = fn () => \App\Models\Proposal::create(['business_sector_id' => 2, 'proposal_status_id' => $status->id, 'stage' => 'Recusado RGPD', 'priority' => 'media']);
        $expired = $mk();
        $withdrawn = $mk();
        $now = now();
        $row = fn ($p, $tok, $signed) => DB::table('proposal_rgpd_consents')->insert([
            'proposal_id' => $p->id, 'client_email' => 'c@x.test', 'token' => $tok,
            'signed_at' => $signed ? $now->copy()->subHour() : null, 'rejected_at' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $row($expired, 'tok-exp', false);
        $row($withdrawn, 'tok-wd', true);

        $this->assertSame(\App\Models\Proposal::RGPD_CLOSED_REFUSAL_NOT_GIVEN, \App\Models\Proposal::rgpdClosedRefusalFor($expired->id));
        $this->assertSame(\App\Models\Proposal::RGPD_CLOSED_REFUSAL_WITHDRAWN, \App\Models\Proposal::rgpdClosedRefusalFor($withdrawn->id));
        $this->assertStringNotContainsString('retirou', \App\Models\Proposal::RGPD_CLOSED_REFUSAL_NOT_GIVEN);
    }

    public function test_write_refusal_and_summary_texts_follow_the_same_rule(): void
    {
        \App\Models\BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $status = new \App\Models\ProposalStatus();
        $status->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente', 'business_sector_id' => 2])->save();
        $now = now();
        $mk = function (bool $signed, string $tok) use ($status, $now) {
            $p = \App\Models\Proposal::create(['business_sector_id' => 2, 'proposal_status_id' => $status->id, 'stage' => 'Recusado RGPD', 'priority' => 'media']);
            DB::table('proposal_rgpd_consents')->insert(['proposal_id' => $p->id, 'client_email' => 'c@x.test', 'token' => $tok,
                'signed_at' => $signed ? $now->copy()->subHour() : null, 'rejected_at' => $now, 'created_at' => $now, 'updated_at' => $now]);

            return $p;
        };
        $expired = $mk(false, 'tok-a');
        $withdrawn = $mk(true, 'tok-b');

        $this->assertSame(\App\Models\Proposal::RGPD_WRITE_REFUSAL_NOT_GIVEN, $expired->rgpdRefusedWriteRefusal());
        $this->assertSame(\App\Models\Proposal::RGPD_WRITE_REFUSAL_WITHDRAWN, $withdrawn->rgpdRefusedWriteRefusal());
        $this->assertStringNotContainsString('retirou', \App\Services\ProcessEmail\ProcessEmailSummarizer::closedMessage($expired->id));
        $this->assertStringContainsString('retirou', \App\Services\ProcessEmail\ProcessEmailSummarizer::closedMessage($withdrawn->id));
    }

    /** LF-1647: o motivo chega ao histórico (só nos avisos RGPD, só como código). */
    public function test_the_email_log_keeps_the_rgpd_reason_code_only(): void
    {
        \App\Models\BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $status = new \App\Models\ProposalStatus();
        $status->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente', 'business_sector_id' => 2])->save();
        $p = \App\Models\Proposal::create(['business_sector_id' => 2, 'proposal_status_id' => $status->id, 'stage' => 'Recusado RGPD', 'priority' => 'media']);
        $to = new \Illuminate\Notifications\AnonymousNotifiable();
        $to->route('mail', 'c@x.test');
        $listener = app(\App\Listeners\LogProposalEmail::class);

        $listener->handle(new \Illuminate\Notifications\Events\NotificationSent($to,
            new \App\Notifications\RgpdConsentRejectedNotification(['reason' => 'client_withdrew_post_acceptance'], $p), 'mail'));
        $listener->handle(new \Illuminate\Notifications\Events\NotificationSent($to,
            new \App\Notifications\RgpdConsentRejectedNotification(['reason' => 'Texto livre com espaços'], $p), 'mail'));

        $ctx = \App\Models\ProposalEmailLog::where('proposal_id', $p->id)->orderBy('id')->get()->map(fn ($l) => $l->context['reason'] ?? null)->all();
        $this->assertSame(['client_withdrew_post_acceptance', null], $ctx);
    }
}
