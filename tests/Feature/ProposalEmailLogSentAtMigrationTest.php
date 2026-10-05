<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * LF-100448, migration level. The deployed servers have ON UPDATE
 * CURRENT_TIMESTAMP on proposal_email_logs.sent_at; this class puts it back on
 * the test column to reproduce them. That DDL implicitly commits
 * RefreshDatabase's transaction, so tearDown cleans up by hand (same quirk as
 * CreditProcessNumberingMigrationTest).
 */
class ProposalEmailLogSentAtMigrationTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        DB::statement('ALTER TABLE proposal_email_logs MODIFY sent_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP');
        DB::table('proposal_email_logs')->delete();
        DB::table('proposals')->delete();

        parent::tearDown();
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_10_01_180000_drop_on_update_from_proposal_email_logs_sent_at.php');
    }

    private function sentAtExtra(): string
    {
        return strtolower((string) DB::table('information_schema.COLUMNS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'proposal_email_logs')
            ->where('COLUMN_NAME', 'sent_at')
            ->value('EXTRA'));
    }

    private function proposal(): int
    {
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => 'funding-pending-validation',
                'name'               => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        return Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'stage'              => 'Novo',
            'priority'           => 'media',
        ])->id;
    }

    private function log(int $proposalId, string $key, ?string $messageId, string $sentAt, string $createdAt): int
    {
        return DB::table('proposal_email_logs')->insertGetId([
            'proposal_id'     => $proposalId,
            'email_type_key'  => $key,
            'recipient_email' => 'x@exemplo.pt',
            'message_id'      => $messageId,
            'sent_at'         => $sentAt,
            'created_at'      => $createdAt,
            'updated_at'      => $createdAt,
        ]);
    }

    public function test_it_drops_on_update_and_gives_shifted_rows_their_send_time_back(): void
    {
        DB::statement('ALTER TABLE proposal_email_logs MODIFY sent_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP');
        $this->assertStringContainsString('on update', $this->sentAtExtra());

        $p = $this->proposal();
        $bank = $this->log($p, 'documents_sent_to_bank', 'lf.1.a@lfimovida.pt', '2026-08-25 15:19:42', '2026-08-25 16:19:42');
        $note = $this->log($p, 'process_note_alert', 'lf.1.b@lfimovida.pt', '2026-10-01 16:37:04', '2026-10-01 17:37:04');
        $winter = $this->log($p, 'documents_sent_to_bank', 'lf.1.c@lfimovida.pt', '2026-01-10 10:00:00', '2026-01-10 10:00:00');
        // A reminder whose send time was legitimately re-stamped later, with no Message-ID: not ours to touch.
        $other = $this->log($p, 'funding_documents_reminder', null, '2026-09-01 09:00:00', '2026-09-01 10:00:00');

        $this->migration()->up();

        $this->assertStringNotContainsString('on update', $this->sentAtExtra());
        $sent = DB::table('proposal_email_logs')->pluck('sent_at', 'id')->map(fn ($v) => substr((string) $v, 0, 19));
        $this->assertSame('2026-08-25 16:19:42', $sent[$bank]);
        $this->assertSame('2026-10-01 17:37:04', $sent[$note]);
        $this->assertSame('2026-01-10 10:00:00', $sent[$winter]);
        $this->assertSame('2026-09-01 09:00:00', $sent[$other]);

        // And a later UPDATE no longer moves the time.
        DB::table('proposal_email_logs')->where('id', $note)->update(['subject' => 'x']);
        $this->assertSame('2026-10-01 17:37:04', substr((string) DB::table('proposal_email_logs')->where('id', $note)->value('sent_at'), 0, 19));
    }
}
