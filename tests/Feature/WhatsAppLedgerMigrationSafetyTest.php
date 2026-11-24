<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\MakesWhatsAppMediaProcesses;
use Tests\TestCase;

/**
 * LF-100389 phase 2 — the merge migration never loses or changes a credit
 * message (Ricardo, 23/11/2026: production credit WhatsApp must survive it).
 *
 * Rows are written on the PRE-migration schema (the migration rolled back):
 * credit inbound with a file and a transcription, a credit outbound reply
 * with an error, an insurance template send and a credit row whose process
 * is gone (proposal_id nulled by the foreign key). up() must keep every row
 * and every original column byte for byte and give each its sector; down()
 * must give them back unchanged, removing only the team-panel simulations.
 *
 * DDL commits implicitly in MySQL, so this runs outside the test transaction
 * on an isolated test_* database (as WhatsAppTranscriptionMyIsamTest) and
 * makes the next test migrate afresh.
 */
class WhatsAppLedgerMigrationSafetyTest extends TestCase
{
    use MakesWhatsAppMediaProcesses;
    use RefreshDatabase;

    protected $connectionsToTransact = [];

    private const MIGRATION = 'database/migrations/2026_11_24_100000_merge_team_whatsapp_into_whatsapp_messages.php';

    public function test_up_and_down_keep_every_credit_and_template_row_unchanged(): void
    {
        $database = (string) DB::connection()->getDatabaseName();
        if (config('app.env') !== 'testing' || config('database.default') !== 'mysql' || ! str_starts_with($database, 'test_')) {
            $this->fail('Requires an isolated mysql test_* database (LF_TEST_DATABASE=test_… DB_DATABASE=test_…).');
        }

        $migration = require base_path(self::MIGRATION);

        try {
            $this->setUpWhatsAppMedia();
            [$credit, $holder, $manager] = $this->makeWaProcess();
            $insuranceSector = DB::table('business_sectors')->where('slug', 'insurances')->value('id')
                ?? DB::table('business_sectors')->insertGetId(['name' => 'Seguros', 'slug' => 'insurances']);
            $insurance = DB::table('proposals')->insertGetId(['business_sector_id' => $insuranceSector,
                'proposal_status_id' => $credit->proposal_status_id, 'creator_id' => $manager->id, 'created_at' => now(), 'updated_at' => now()]);

            // The schema production has today.
            $migration->down();
            $this->assertFalse(Schema::hasColumn('whatsapp_messages', 'sector'), 'premise: pre-migration schema');

            $at = '2026-10-01 10:00:00';
            $rows = [
                'credit inbound with file and transcription' => [
                    'direction' => 'inbound', 'wa_message_id' => 'wamid.IN1', 'phone' => '+351912345678', 'type_key' => null,
                    'template_name' => null, 'body' => 'Segue o recibo', 'status' => 'received', 'error' => null,
                    'proposal_id' => $credit->id, 'account_holder_id' => $holder->id, 'user_id' => null,
                    'media_type' => 'audio', 'media_id' => 'MEDIA-1', 'media_status' => 'stored', 'media_path' => 'whatsapp/' . $credit->id . '/a.ogg',
                    'media_mime' => 'audio/ogg', 'media_size' => 1234, 'media_original_name' => 'voz.ogg', 'media_sha256' => str_repeat('a', 64),
                    'media_attempts' => 2, 'media_next_attempt_at' => null, 'media_error' => null, 'media_document_id' => null,
                    'transcription' => 'Olá, já paguei', 'transcribed_at' => $at, 'transcription_status' => 'done',
                    'transcription_attempt' => null, 'transcription_error' => null, 'transcription_started_at' => $at,
                    'created_at' => $at, 'updated_at' => $at,
                ],
                'credit manual reply with an error' => [
                    'direction' => 'outbound', 'wa_message_id' => 'wamid.OUT1', 'phone' => '+351912345678', 'type_key' => 'manual_reply',
                    'template_name' => null, 'body' => 'Obrigado!', 'status' => 'failed', 'error' => '131047',
                    'proposal_id' => $credit->id, 'account_holder_id' => $holder->id, 'user_id' => $manager->id,
                    'created_at' => $at, 'updated_at' => $at,
                ],
                'insurance template send' => [
                    'direction' => 'outbound', 'wa_message_id' => null, 'phone' => '+351 9•• ••• 678', 'type_key' => 'insurance_proposal_received_client',
                    'template_name' => 'lf_insurance_received', 'body' => 'Olá Diana, a sua proposta foi submetida.', 'status' => 'not_sent_test',
                    'error' => 'Não enviado (ambiente de testes)', 'proposal_id' => $insurance, 'account_holder_id' => null, 'user_id' => $manager->id,
                    'created_at' => $at, 'updated_at' => $at,
                ],
                'credit row whose process is gone' => [
                    'direction' => 'outbound', 'wa_message_id' => 'wamid.OLD', 'phone' => '+351913000000', 'type_key' => 'docs_request',
                    'template_name' => 'docs_request', 'body' => 'Faltam documentos', 'status' => 'read', 'error' => null,
                    'proposal_id' => null, 'account_holder_id' => null, 'user_id' => null,
                    'created_at' => $at, 'updated_at' => $at,
                ],
                // No credit writer records `simulated`; if one ever did, down() must not touch it either.
                'credit row with status simulated' => [
                    'direction' => 'outbound', 'wa_message_id' => null, 'phone' => '+351912345678', 'type_key' => null,
                    'template_name' => null, 'body' => 'teste', 'status' => 'simulated', 'error' => null,
                    'proposal_id' => $credit->id, 'account_holder_id' => null, 'user_id' => null,
                    'created_at' => $at, 'updated_at' => $at,
                ],
            ];
            $ids = [];
            foreach ($rows as $case => $row) {
                $ids[$case] = DB::table('whatsapp_messages')->insertGetId($row);
            }
            $before = $this->snapshot($ids);

            $migration->up();

            $after = $this->snapshot($ids);
            $expectedSector = ['credit inbound with file and transcription' => 'credito', 'credit manual reply with an error' => 'credito',
                'insurance template send' => 'seguros', 'credit row whose process is gone' => 'credito', 'credit row with status simulated' => 'credito'];
            foreach ($before as $case => $original) {
                $this->assertArrayHasKey($case, $after, "{$case}: lost by up()");
                $this->assertSame($original, array_intersect_key($after[$case], $original), "{$case}: a column changed in up()");
                $this->assertSame([$expectedSector[$case], null, null], [$after[$case]['sector'], $after[$case]['subject_type'], $after[$case]['subject_id']], $case);
            }

            // A team-panel simulation written after the deploy: the one kind of row down() removes.
            $panel = DB::table('whatsapp_messages')->insertGetId(['sector' => 'seguros', 'subject_type' => 'policy', 'subject_id' => 1,
                'direction' => 'outbound', 'phone' => null, 'body' => 'Bom dia', 'status' => 'simulated', 'created_at' => $at, 'updated_at' => $at]);

            $migration->down();

            $this->assertTrue(Schema::hasTable('team_whatsapp_messages'));
            $this->assertFalse(DB::table('whatsapp_messages')->where('id', $panel)->exists(), 'the panel simulation goes with down()');
            $this->assertSame($before, $this->snapshot($ids), 'down() gives every credit and template row back unchanged');
        } finally {
            if (! Schema::hasColumn('whatsapp_messages', 'sector')) {
                $migration->up();
            }
            RefreshDatabaseState::$migrated = false;
        }
    }

    /** @return array<string, array<string, mixed>> every column of each row, by case */
    private function snapshot(array $ids): array
    {
        $out = [];
        foreach ($ids as $case => $id) {
            $row = DB::table('whatsapp_messages')->where('id', $id)->first();
            if ($row !== null) {
                $out[$case] = (array) $row;
            }
        }

        return $out;
    }
}
