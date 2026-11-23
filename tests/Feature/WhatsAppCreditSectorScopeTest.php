<?php

namespace Tests\Feature;

use App\Models\Proposal;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppUnmatchedMessage;
use App\Services\WhatsAppService;
use Database\Seeders\EmailNotificationTypesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MakesWhatsAppMediaProcesses;
use Tests\TestCase;

/**
 * LF-100389 phase 2, PR 1 — the insurance and real-estate conversations share
 * `whatsapp_messages` with credit. The credit readers that are not tied to one
 * credit process (the reply routing by phone) and the credit screens read only
 * credit rows: a team message to the same number never steers a credit reply
 * nor shows on a credit process.
 */
class WhatsAppCreditSectorScopeTest extends TestCase
{
    use MakesWhatsAppMediaProcesses;
    use RefreshDatabase;

    private const FROM = '351912345678';

    private const E164 = '+351912345678';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWhatsAppMedia();
        $this->seed(EmailNotificationTypesSeeder::class);
    }

    public function test_an_insurance_conversation_on_the_same_number_never_steers_the_credit_reply(): void
    {
        [$a, $aHolder] = $this->makeWaProcess(number: '9001');
        $this->makeWaProcess(number: '9002'); // same number on a second open process: by phone alone it is ambiguous
        WhatsAppMessage::create([
            'direction' => 'outbound', 'wa_message_id' => 'wamid.CREDIT', 'phone' => self::E164,
            'type_key' => WhatsAppService::MANUAL_REPLY_TYPE, 'body' => 'Falta o recibo', 'status' => 'delivered',
            'proposal_id' => $a->id, 'account_holder_id' => $aHolder->id, 'created_at' => now()->subDays(2),
        ]);
        // Later, the insurance team wrote to the same client (the shape a real
        // team reply will have once sending is on): newer than the credit one.
        $insurance = $this->insuranceProposal($a);
        $team = WhatsAppMessage::create([
            'direction' => 'outbound', 'wa_message_id' => 'wamid.INSURANCE', 'phone' => self::E164,
            'type_key' => WhatsAppService::MANUAL_REPLY_TYPE, 'body' => 'Sobre o seu seguro', 'status' => 'delivered',
            'proposal_id' => $insurance->id, 'user_id' => $a->creator_id, 'created_at' => now()->subHour(),
        ]);
        $this->assertSame(WhatsAppMessage::SECTOR_INSURANCE, $team->sector, 'fixture: the ledger tells the insurance row apart');

        $this->deliverWa(['id' => 'wamid.REPLY', 'from' => self::FROM, 'timestamp' => (string) now()->timestamp,
            'type' => 'text', 'text' => ['body' => 'Já enviei o recibo']]);

        $reply = WhatsAppMessage::where('wa_message_id', 'wamid.REPLY')->first();
        $this->assertNotNull($reply, 'the reply is not held as unmatched: ' . WhatsAppUnmatchedMessage::value('reason'));
        $this->assertSame([$a->id, $aHolder->id, WhatsAppMessage::SECTOR_CREDIT], [$reply->proposal_id, $reply->account_holder_id, $reply->sector]);
    }

    public function test_a_non_credit_row_never_opens_the_credit_window(): void
    {
        [$proposal] = $this->makeWaProcess();
        // Defence in depth: even a team row carrying a credit process id stays off the credit screens.
        WhatsAppMessage::create([
            'sector' => WhatsAppMessage::SECTOR_INSURANCE, 'direction' => 'inbound', 'phone' => self::E164,
            'body' => 'Olá', 'status' => WhatsAppMessage::STATUS_SIMULATED, 'proposal_id' => $proposal->id,
        ]);

        $this->assertNull(WhatsAppService::lastInboundFor($proposal));
        $this->assertSame(0, WhatsAppMessage::ofSector(WhatsAppMessage::SECTOR_CREDIT)->where('proposal_id', $proposal->id)->count());
    }

    /** Safe by default: a query that names no sector reads credit; other sectors are asked for. */
    public function test_by_default_the_ledger_reads_credit_only(): void
    {
        [$credit] = $this->makeWaProcess();
        $insurance = $this->insuranceProposal($credit);
        WhatsAppMessage::create(['direction' => 'outbound', 'phone' => self::E164, 'body' => 'crédito', 'status' => 'sent', 'proposal_id' => $credit->id]);
        WhatsAppMessage::create(['direction' => 'outbound', 'phone' => self::E164, 'body' => 'seguro', 'status' => 'sent', 'proposal_id' => $insurance->id, 'type_key' => 'insurance_proposal_received_client']);

        $this->assertSame(['crédito'], WhatsAppMessage::pluck('body')->all());
        $this->assertSame(['crédito'], WhatsAppMessage::where('phone', self::E164)->pluck('body')->all());
        $this->assertSame(2, WhatsAppMessage::allSectors()->count());
        $this->assertSame(['seguro'], WhatsAppMessage::ofSector(WhatsAppMessage::SECTOR_INSURANCE)->pluck('body')->all());
    }

    /** Meta's status callbacks still reach every sector's sends (the insurance templates). */
    public function test_a_status_update_reaches_an_insurance_template_row(): void
    {
        [$credit] = $this->makeWaProcess();
        $insurance = $this->insuranceProposal($credit);
        $row = WhatsAppMessage::create(['direction' => 'outbound', 'wa_message_id' => 'wamid.TPL', 'phone' => self::E164, 'body' => 'Olá',
            'status' => 'sent', 'proposal_id' => $insurance->id, 'type_key' => 'insurance_proposal_received_client']);

        $payload = json_encode(['entry' => [['changes' => [['value' => ['statuses' => [['id' => 'wamid.TPL', 'status' => 'delivered']]]]]]]]);
        $this->call('POST', '/webhooks/whatsapp', [], [], [], [
            'HTTP_X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', $payload, self::WA_SECRET),
            'CONTENT_TYPE' => 'application/json',
        ], $payload)->assertOk();

        $this->assertSame('delivered', $row->fresh()->status);
    }

    /**
     * D (one cleanup on delete): both credit delete doors still remove every
     * WhatsApp row of the process — transcription and media columns with
     * them, whatever the row's sector — and its files, and nothing of a
     * neighbour. Green before and after the cleanup moved to the model hook.
     */
    public function test_both_credit_deletes_still_remove_every_row_and_file_of_that_process_only(): void
    {
        $ceo = $this->makeWaUser('CEO');
        foreach (['process.delete', 'proposal.delete-funding'] as $i => $route) {
            [$proposal, $holder] = $this->makeWaProcess(number: (string) (9100 + $i));
            [$other, $otherHolder] = $this->makeWaProcess(null, '913000000', 'Nova Aquisição', (string) (9200 + $i));
            $mine = $this->storedMedia($proposal, $holder, 'bytes-' . $i, 'image/jpeg');
            $mine->forceFill(['transcription' => 'o cliente disse', 'transcription_status' => 'done'])->save();
            WhatsAppMessage::create(['sector' => WhatsAppMessage::SECTOR_INSURANCE, 'direction' => 'outbound', 'phone' => self::E164,
                'body' => 'mesmo id, outro setor', 'status' => 'sent', 'proposal_id' => $proposal->id]);
            $theirs = $this->storedMedia($other, $otherHolder, 'bytes-other-' . $i, 'image/jpeg');

            $this->actingAs($ceo)->withHeaders(['Accept' => 'application/json'])->delete(route($route, $proposal->id))->assertOk();

            $this->assertSame(0, WhatsAppMessage::allSectors()->where('proposal_id', $proposal->id)->count(), $route);
            $this->assertSame(0, WhatsAppMessage::allSectors()->whereKey($mine->id)->count(), $route . ': no orphan with proposal_id nulled');
            $this->assertSame([], \Illuminate\Support\Facades\Storage::disk('private')->allFiles('whatsapp/' . $proposal->id), $route);
            $this->assertSame(1, WhatsAppMessage::whereKey($theirs->id)->count(), $route);
            $this->assertTrue(\Illuminate\Support\Facades\Storage::disk('private')->exists($theirs->media_path), $route);
        }
    }

    /** The files go only once the delete commits: a rolled-back delete keeps rows and files. */
    public function test_a_rolled_back_delete_keeps_the_conversation_files(): void
    {
        [$proposal, $holder] = $this->makeWaProcess();
        $mine = $this->storedMedia($proposal, $holder, 'bytes', 'image/jpeg');

        try {
            DB::transaction(function () use ($proposal) {
                $proposal->delete();
                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException) {
        }

        $this->assertTrue(\Illuminate\Support\Facades\Storage::disk('private')->exists($mine->media_path));
        $this->assertSame(1, WhatsAppMessage::whereKey($mine->id)->count());

        Proposal::findOrFail($proposal->id)->delete();
        $this->assertFalse(\Illuminate\Support\Facades\Storage::disk('private')->exists($mine->media_path), 'without a transaction they go at once');
    }

    /**
     * C1: an insurance template written by the old container during a deploy
     * is stored as `credito` (column default). It still never shows on a
     * credit process, and a reply quoting it is not routed by it.
     */
    public function test_an_insurance_template_stored_as_credit_never_reaches_a_credit_process(): void
    {
        [$credit, $holder] = $this->makeWaProcess();
        $insurance = $this->insuranceProposal($credit);
        DB::table('whatsapp_messages')->insert(['direction' => 'outbound', 'wa_message_id' => 'wamid.OLDTPL', 'phone' => self::E164,
            'type_key' => 'insurance_proposal_received_client', 'body' => 'Olá', 'status' => 'delivered', 'proposal_id' => $insurance->id,
            'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame([], WhatsAppMessage::where('proposal_id', $credit->id)->pluck('id')->all(), 'not on the credit process conversation');

        $this->deliverWa(['id' => 'wamid.RE', 'from' => self::FROM, 'timestamp' => (string) now()->timestamp,
            'type' => 'text', 'text' => ['body' => 'Respondo ao seguro'], 'context' => ['id' => 'wamid.OLDTPL']]);
        $reply = WhatsAppMessage::allSectors()->where('wa_message_id', 'wamid.RE')->first();
        $this->assertNotSame($insurance->id, $reply?->proposal_id, 'a credit reply is never filed on the insurance proposal');
    }

    private function insuranceProposal(Proposal $like): Proposal
    {
        $sector = DB::table('business_sectors')->where('slug', 'insurances')->value('id')
            ?? DB::table('business_sectors')->insertGetId(['name' => 'Seguros', 'slug' => 'insurances']);

        return Proposal::create([
            'business_sector_id' => $sector, 'proposal_status_id' => $like->proposal_status_id,
            'creator_id' => $like->creator_id, 'stage' => 'Novo', 'priority' => 'media',
        ]);
    }
}
