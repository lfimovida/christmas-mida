<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\Document;
use App\Models\FundingRequiredDocument;
use App\Models\GeneralSetting;
use App\Models\WhatsAppMessage;
use App\Services\SecondHolderService;
use App\Services\WhatsAppMediaService;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesWhatsAppMediaProcesses;
use Tests\TestCase;

/**
 * As correções da revisão dupla do LF-100371. Cada teste fica vermelho com a
 * sua correção desfeita.
 */
class WhatsAppMediaReviewFixesTest extends TestCase
{
    use RefreshDatabase;
    use MakesWhatsAppMediaProcesses;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWhatsAppMedia();
    }

    private function inbound(): WhatsAppMessage
    {
        return WhatsAppMessage::where('direction', 'inbound')->firstOrFail();
    }

    // ---------------------------------------------------------------
    // Remover um titular acrescentado leva os ficheiros DELE, não os do outro
    // ---------------------------------------------------------------

    public function test_removing_an_added_titular_deletes_his_files_and_keeps_the_other_titulars(): void
    {
        [$proposal, $first, $cm] = $this->makeWaProcess();
        $added = (new AccountHolder())->forceFill([
            'funding_proposal_id' => $first->funding_proposal_id, 'name' => 'Rui Martins',
            'email' => 'rui@teste.pt', 'phone_number' => '913000000', 'nif' => '123456789',
            'first_holder' => false, 'added_at' => now()->subDay(), 'added_by_user_id' => $cm->id,
        ]);
        $added->save();

        $his = $this->storedMedia($proposal, $added, self::JPEG_BYTES, 'image/jpeg', 'image', 'CC Rui.jpg');
        $hers = $this->storedMedia($proposal, $first, self::PDF_BYTES, 'application/pdf', 'document', 'IRS Joana.pdf');
        $url = fn ($m) => route('process.whatsapp.media', ['proposalId' => $proposal->id, 'messageId' => $m->id]);
        $this->actingAs($cm)->get($url($his))->assertOk();

        SecondHolderService::remove($proposal->fresh(), $added->fresh(), $cm);

        $this->assertFalse(Storage::disk('private')->exists($his->media_path));
        $row = $his->fresh();
        $this->assertSame(WhatsAppMediaService::STATUS_PURGED, $row->media_status);
        $this->assertNull($row->media_path);
        $this->assertNull($row->media_original_name);
        $this->assertNull($row->media_id);
        $this->assertNull($row->media_sha256);
        $this->actingAs($cm)->get($url($his))->assertNotFound();

        // A 1.ª titular fica com o seu ficheiro.
        $this->assertSame(self::PDF_BYTES, Storage::disk('private')->get($hers->media_path));
        $this->assertSame('IRS Joana.pdf', $hers->fresh()->media_original_name);
        $this->actingAs($cm)->get($url($hers))->assertOk();
    }

    public function test_deleting_the_process_deletes_its_conversation_files(): void
    {
        [$proposal, $holder, $cm] = $this->makeWaProcess();
        [$other, $otherHolder] = $this->makeWaProcess(null, '913000000', 'Nova Aquisição', '9002');
        $mine = $this->storedMedia($proposal, $holder, self::JPEG_BYTES, 'image/jpeg');
        $theirs = $this->storedMedia($other, $otherHolder, self::JPEG_BYTES, 'image/jpeg');

        $this->actingAs($cm)->withHeaders(['Accept' => 'application/json'])
            ->delete(route('process.delete', $proposal->id))->assertOk();

        $this->assertSame([], Storage::disk('private')->allFiles('whatsapp/' . $proposal->id));
        $this->assertTrue(Storage::disk('private')->exists($theirs->media_path), 'o processo vizinho fica');
        $this->assertSame(0, WhatsAppMessage::whereKey($mine->id)->count());
    }

    // ---------------------------------------------------------------
    // Descarga: casos que ficavam errados
    // ---------------------------------------------------------------

    public function test_a_document_named_without_an_extension_is_stored_by_its_type_and_signature(): void
    {
        $this->makeWaProcess();
        $this->metaHas('2000000001', self::PDF_BYTES, 'application/pdf');

        $this->deliverWa($this->mediaMessage('wamid.NOEXT', '351912345678', 'document', '2000000001', 'application/pdf', 'Documento digitalizado'));

        $row = $this->inbound();
        $this->assertSame(WhatsAppMediaService::STATUS_STORED, $row->media_status);
        $this->assertStringEndsWith('.pdf', $row->media_path);
        // E sem extensão continua a valer a assinatura: um executável não passa.
        $this->metaHas('2000000002', "MZ\x90\x00programa", 'application/pdf');
        $this->deliverWa($this->mediaMessage('wamid.NOEXT2', '351912345678', 'document', '2000000002', 'application/pdf', 'Documento'));
        $this->assertSame('executable', WhatsAppMessage::where('wa_message_id', 'wamid.NOEXT2')->value('media_error'));
    }

    public function test_an_expired_token_is_retried_not_given_up(): void
    {
        $this->makeWaProcess();
        $this->metaMedia['2000000003'] = ['info' => 401, 'bytes' => 404];

        $this->deliverWa($this->mediaMessage('wamid.401', '351912345678', 'image', '2000000003', 'image/jpeg'));

        $row = $this->inbound();
        $this->assertSame(WhatsAppMediaService::STATUS_PENDING, $row->media_status);
        $this->assertSame('http_401', $row->media_error);
        // Não gasta tentativas: um token caído numa sexta à noite não pode
        // levar os ficheiros do fim de semana.
        $this->assertSame(0, (int) $row->media_attempts);

        for ($i = 0; $i < WhatsAppMediaService::MAX_ATTEMPTS + 3; $i++) {
            $this->travel(61)->minutes();
            $this->artisan('whatsapp:retry-media')->assertSuccessful();
        }
        $this->assertSame(WhatsAppMediaService::STATUS_PENDING, $row->fresh()->media_status);

        // O token foi corrigido: a tentativa seguinte guarda o ficheiro.
        $this->metaHas('2000000003', self::JPEG_BYTES, 'image/jpeg');
        $this->travel(61)->minutes();
        $this->artisan('whatsapp:retry-media')->assertSuccessful();
        $this->assertSame(WhatsAppMediaService::STATUS_STORED, $row->fresh()->media_status);
    }

    public function test_a_token_refused_for_a_week_finally_gives_up(): void
    {
        $this->makeWaProcess();
        $this->metaMedia['2000000011'] = ['info' => 403, 'bytes' => 404];
        $this->deliverWa($this->mediaMessage('wamid.403', '351912345678', 'image', '2000000011', 'image/jpeg'));

        $this->travel(WhatsAppMediaService::AUTH_RETRY_DAYS)->days();
        $this->travel(2)->hours();
        $this->artisan('whatsapp:retry-media')->assertSuccessful();

        $row = $this->inbound();
        $this->assertSame(WhatsAppMediaService::STATUS_FAILED, $row->media_status);
        $this->assertSame('http_403', $row->media_error);
    }

    public function test_the_token_never_travels_over_plain_http(): void
    {
        $this->makeWaProcess();
        $this->metaHas('2000000004', self::JPEG_BYTES, 'image/jpeg', [
            'url' => 'http://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=2000000004',
        ]);

        $this->deliverWa($this->mediaMessage('wamid.HTTP', '351912345678', 'image', '2000000004', 'image/jpeg'));

        $this->assertSame('bad_media_url', $this->inbound()->media_error);
        Http::assertNotSent(fn ($r) => str_starts_with($r->url(), 'http://'));
    }

    public function test_without_credentials_the_message_keeps_the_placeholder_instead_of_waiting_forever(): void
    {
        $this->makeWaProcess();
        $this->metaHas('2000000005', self::JPEG_BYTES, 'image/jpeg');
        config(['services.whatsapp.token' => '']);

        $this->deliverWa($this->mediaMessage('wamid.NOCRED', '351912345678', 'image', '2000000005', 'image/jpeg'));

        $row = $this->inbound();
        $this->assertNull($row->media_status);
        $this->assertStringContainsString('ainda não é guardado', $row->body);
        Http::assertNothingSent();
    }

    public function test_a_text_file_carrying_markup_or_a_script_is_refused(): void
    {
        $this->makeWaProcess();
        $this->metaHas('2000000006', "Olá\n<script>alert(1)</script>", 'text/plain');
        $this->metaHas('2000000007', "Notas do cliente: rendimento 1 850 €\n", 'text/plain');

        $this->deliverWa($this->mediaMessage('wamid.TXT1', '351912345678', 'document', '2000000006', 'text/plain', 'notas.txt'));
        $this->deliverWa($this->mediaMessage('wamid.TXT2', '351912345678', 'document', '2000000007', 'text/plain', 'notas2.txt'));

        $this->assertSame('executable', WhatsAppMessage::where('wa_message_id', 'wamid.TXT1')->value('media_error'));
        $this->assertSame(WhatsAppMediaService::STATUS_STORED, WhatsAppMessage::where('wa_message_id', 'wamid.TXT2')->value('media_status'));
    }

    public function test_a_row_stuck_after_its_last_attempt_is_closed_and_does_not_block_the_queue(): void
    {
        [$proposal, $holder] = $this->makeWaProcess();
        // Um processo morreu a meio da 5.ª tentativa: pending, 5 tentativas, reserva expirada.
        $stuck = WhatsAppMessage::create([
            'direction' => 'inbound', 'wa_message_id' => 'wamid.STUCK', 'phone' => '+351912345678',
            'body' => WhatsAppMediaService::pendingNotice('image'), 'status' => 'received',
            'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id,
            'media_type' => 'image', 'media_id' => '2000000008', 'media_status' => 'pending',
            'media_attempts' => WhatsAppMediaService::MAX_ATTEMPTS, 'media_next_attempt_at' => now()->subMinute(),
        ]);
        $this->assertFalse(WhatsAppMediaService::dueForRetry()->contains($stuck->id));

        $this->artisan('whatsapp:retry-media')->assertSuccessful();

        $row = $stuck->fresh();
        $this->assertSame(WhatsAppMediaService::STATUS_FAILED, $row->media_status);
        $this->assertSame('lease_expired', $row->media_error);
        $this->assertStringContainsString('O ficheiro não foi guardado na plataforma', $row->body);
    }

    public function test_with_the_switch_off_the_retry_command_leaves_pending_rows_alone(): void
    {
        $this->makeWaProcess();
        $this->metaHas('2000000009', self::JPEG_BYTES, 'image/jpeg');
        $this->metaMedia['2000000009']['bytes'] = 503;
        $this->deliverWa($this->mediaMessage('wamid.OFF', '351912345678', 'image', '2000000009', 'image/jpeg'));
        $this->assertSame(1, (int) $this->inbound()->media_attempts);

        GeneralSetting::updateOrCreate(['key' => 'whatsapp_enabled'], ['value' => 'false', 'type' => 'boolean']);
        $this->travel(3)->hours();
        $this->artisan('whatsapp:retry-media')->assertSuccessful();

        $this->assertSame(1, (int) $this->inbound()->media_attempts);
        $this->assertSame(WhatsAppMediaService::STATUS_PENDING, $this->inbound()->media_status);
    }

    public function test_the_webhook_answer_is_closed_so_meta_does_not_wait_for_the_download(): void
    {
        $this->makeWaProcess();
        $this->metaHas('2000000010', self::JPEG_BYTES, 'image/jpeg');

        $response = $this->deliverWa($this->mediaMessage('wamid.CLOSE', '351912345678', 'image', '2000000010', 'image/jpeg'));

        $response->assertJson(['received' => true]);
        $this->assertSame('close', $response->headers->get('Connection'));
        $this->assertSame((string) strlen($response->getContent()), $response->headers->get('Content-Length'));
    }

    // ---------------------------------------------------------------
    // Guardar como documento / anexar: as metades que não tinham teste
    // ---------------------------------------------------------------

    public function test_seeing_the_documents_is_not_enough_to_save_one_uploading_is_required_too(): void
    {
        $admin = $this->makeWaUser('AdministrativeCoordinator', ['is_interno' => true]);
        [$proposal, $holder] = $this->makeWaProcess($admin);
        $m = $this->storedMedia($proposal, $holder, self::PDF_BYTES, 'application/pdf', 'document');
        $slot = FundingRequiredDocument::forType('Nova Aquisição')->where('title', 'Recibos de vencimento')->firstOrFail();
        $url = route('process.whatsapp.media', ['proposalId' => $proposal->id, 'messageId' => $m->id]);

        // Âncora: vê os documentos do processo, e por isso abre o ficheiro.
        $this->actingAs($admin)->get($url)->assertOk();
        $log = $this->actingAs($admin)->get(route('process.detail', $proposal->id))
            ->viewData('page')['props']['proposal']['whatsappLogs'][0];
        $this->assertFalse($log['media']['hidden']);
        $this->assertFalse($log['media']['can_save']);

        $this->actingAs($admin)->withHeaders(['Accept' => 'application/json'])
            ->post(route('process.whatsapp.media.save-document', ['proposalId' => $proposal->id, 'messageId' => $m->id]), [
                'funding_required_document_id' => $slot->id, 'holder_id' => $holder->id,
            ])->assertForbidden();
        $this->assertSame(0, Document::count());
    }

    public function test_only_what_the_client_sent_and_within_16_mb_can_become_a_process_document(): void
    {
        $cm = $this->makeWaUser('CreditManager');
        [$proposal, $holder] = $this->makeWaProcess($cm);
        $slot = FundingRequiredDocument::forType('Nova Aquisição')->where('title', 'Recibos de vencimento')->firstOrFail();
        $save = fn ($m) => $this->actingAs($cm)->withHeaders(['Accept' => 'application/json'])
            ->post(route('process.whatsapp.media.save-document', ['proposalId' => $proposal->id, 'messageId' => $m->id]), [
                'funding_required_document_id' => $slot->id, 'holder_id' => $holder->id,
            ]);

        $sent = $this->storedMedia($proposal, $holder, self::PDF_BYTES, 'application/pdf', 'document');
        $sent->forceFill(['direction' => 'outbound'])->save();
        $save($sent)->assertNotFound();

        $big = $this->storedMedia($proposal, $holder, self::PDF_BYTES, 'application/pdf', 'document');
        $big->forceFill(['media_size' => WhatsAppMediaService::DOCUMENT_MAX_BYTES + 1])->save();
        $save($big)->assertStatus(422);
        $logs = collect($this->actingAs($cm)->get(route('process.detail', $proposal->id))
            ->viewData('page')['props']['proposal']['whatsappLogs']);
        $this->assertFalse($logs->firstWhere('id', $big->id)['media']['can_save']);

        $this->assertSame(0, Document::count());

        // Âncora: um PDF do cliente dentro do limite passa.
        $ok = $this->storedMedia($proposal, $holder, self::PDF_BYTES, 'application/pdf', 'document');
        $save($ok)->assertOk();
        $this->assertSame(1, Document::count());
    }

    public function test_the_attach_option_is_offered_only_to_who_may_send_files(): void
    {
        $consultant = $this->makeWaUser('Consultant');
        [$proposal] = $this->makeWaProcess($consultant);
        $meta = fn ($u) => $this->actingAs($u)->get(route('process.detail', $proposal->id))
            ->viewData('page')['props']['proposal']['whatsappMeta'];

        $this->assertTrue($meta($this->makeWaUser('CreditManager'))['can_attach']);
        $this->assertFalse($meta($consultant)['can_attach']);
    }

    public function test_a_file_is_not_sent_once_the_consent_was_withdrawn(): void
    {
        [$proposal, $holder] = $this->makeWaProcess();
        $proposal->forceFill(['stage' => 'Recusado RGPD'])->save();

        $sent = WhatsAppService::sendMedia(true, '912345678',
            UploadedFile::fake()->createWithContent('simulacao.pdf', self::PDF_BYTES), 'application/pdf', $proposal, $holder->id);

        $this->assertNull($sent);
        $this->assertSame(0, WhatsAppMessage::count());
        $this->assertSame([], Storage::disk('private')->allFiles());
        Http::assertNothingSent();

        // Âncora: o mesmo envio num processo vivo sai.
        [$live, $liveHolder] = $this->makeWaProcess(null, '913000000', 'Nova Aquisição', '9002');
        $ok = WhatsAppService::sendMedia(true, '913000000',
            UploadedFile::fake()->createWithContent('simulacao.pdf', self::PDF_BYTES), 'application/pdf', $live, $liveHolder->id);
        $this->assertSame('sent', $ok->status);
    }

    // ---------------------------------------------------------------
    // 2.ª volta da revisão
    // ---------------------------------------------------------------

    public function test_deleting_the_funding_proposal_from_the_review_page_deletes_rows_and_files(): void
    {
        $ceo = $this->makeWaUser('CEO');
        [$proposal, $holder] = $this->makeWaProcess();
        [$other, $otherHolder] = $this->makeWaProcess(null, '913000000', 'Nova Aquisição', '9002');
        $mine = $this->storedMedia($proposal, $holder, self::JPEG_BYTES, 'image/jpeg');
        $theirs = $this->storedMedia($other, $otherHolder, self::JPEG_BYTES, 'image/jpeg');

        $this->actingAs($ceo)->withHeaders(['Accept' => 'application/json'])
            ->delete(route('proposal.delete-funding', $proposal->id))->assertOk();

        $this->assertFalse(Storage::disk('private')->exists($mine->media_path));
        $this->assertSame(0, WhatsAppMessage::whereKey($mine->id)->count(), 'sem linha órfã com proposal_id nulo');
        $this->assertTrue(Storage::disk('private')->exists($theirs->media_path));
        $this->assertSame(1, WhatsAppMessage::whereKey($theirs->id)->count());
    }

    public function test_a_saved_copy_that_was_deleted_no_longer_counts_and_can_be_saved_again(): void
    {
        $cm = $this->makeWaUser('CreditManager');
        [$proposal, $holder] = $this->makeWaProcess($cm);
        $m = $this->storedMedia($proposal, $holder, self::PDF_BYTES, 'application/pdf', 'document', 'recibo.pdf');
        $slot = FundingRequiredDocument::forType('Nova Aquisição')->where('title', 'Recibos de vencimento')->firstOrFail();
        $save = fn () => $this->actingAs($cm)->withHeaders(['Accept' => 'application/json'])
            ->post(route('process.whatsapp.media.save-document', ['proposalId' => $proposal->id, 'messageId' => $m->id]), [
                'funding_required_document_id' => $slot->id, 'holder_id' => $holder->id,
            ]);
        $media = fn () => $this->actingAs($cm)->get(route('process.detail', $proposal->id))
            ->viewData('page')['props']['proposal']['whatsappLogs'][0]['media'];

        $save()->assertOk();
        $this->assertNotNull($media()['saved_document_id']);
        // Diz onde ficou; com um só titular, sem o prefixo do titular.
        $this->assertSame('Recibos de vencimento', $media()['saved_document_label']);
        $this->assertFalse($media()['can_save']);

        // A gestora apagou a cópia (categoria errada).
        Document::query()->delete();

        $this->assertNull($media()['saved_document_id']);
        $this->assertNull($media()['saved_document_label']);
        $this->assertTrue($media()['can_save']);
        $save()->assertOk();
        $this->assertSame(1, Document::count());
    }

    public function test_a_saved_copy_names_its_category_and_holder_only_to_whoever_sees_the_documents(): void
    {
        $consultant = $this->makeWaUser('Consultant');
        $cm = $this->makeWaUser('CreditManager');
        [$proposal, $first] = $this->makeWaProcess($consultant);
        $second = (new AccountHolder())->forceFill([
            'funding_proposal_id' => $first->funding_proposal_id, 'name' => 'Rui Martins',
            'email' => 'rui@teste.pt', 'phone_number' => '913000000', 'nif' => '123456789',
            'first_holder' => false, 'added_at' => now()->subDay(), 'added_by_user_id' => $cm->id,
        ]);
        $second->save();
        $m = $this->storedMedia($proposal, $second, self::PDF_BYTES, 'application/pdf', 'document', 'recibo Rui.pdf');
        $slot = FundingRequiredDocument::forType('Nova Aquisição')->where('title', 'Recibos de vencimento')->firstOrFail();

        $this->actingAs($cm)->withHeaders(['Accept' => 'application/json'])
            ->post(route('process.whatsapp.media.save-document', ['proposalId' => $proposal->id, 'messageId' => $m->id]), [
                'funding_required_document_id' => $slot->id, 'holder_id' => $second->id,
            ])->assertOk();

        $media = fn ($u) => $this->actingAs($u)->get(route('process.detail', $proposal->id))
            ->viewData('page')['props']['proposal']['whatsappLogs'][0]['media'];

        $this->assertSame('Recibos de vencimento · 2º Titular', $media($cm)['saved_document_label']);

        // O Consultor sabe que houve um ficheiro, não onde foi parar.
        $hidden = $media($consultant);
        $this->assertTrue($hidden['hidden']);
        $this->assertArrayNotHasKey('saved_document_label', $hidden);
    }

    public function test_a_row_purged_while_its_download_was_in_flight_stays_purged(): void
    {
        [$proposal, $holder] = $this->makeWaProcess();
        $this->metaHas('2000000012', self::JPEG_BYTES, 'image/jpeg');
        $purge = function () {
            // A remoção do titular (ou a retirada) acontece a meio da descarga.
            WhatsAppMessage::query()->update(WhatsAppMediaService::PURGED_COLUMNS + ['body' => 'Removido']);
        };
        $this->metaMedia['2000000012']['bytes'] = function () use ($purge) {
            $purge();

            return self::JPEG_BYTES;
        };

        $this->deliverWa($this->mediaMessage('wamid.INFLIGHT', '351912345678', 'image', '2000000012', 'image/jpeg', null, 'CC Joana'));

        $row = $this->inbound();
        $this->assertSame(WhatsAppMediaService::STATUS_PURGED, $row->media_status);
        $this->assertNull($row->media_path);
        $this->assertSame('Removido', $row->body);
        $this->assertSame([], Storage::disk('private')->allFiles());

        // E uma falha que chega depois do expurgo não devolve a legenda do cliente.
        $this->metaMedia['2000000013'] = ['info' => function () use ($purge) {
            $purge();

            return 404;
        }, 'bytes' => 404];
        $this->deliverWa($this->mediaMessage('wamid.INFLIGHT2', '351912345678', 'image', '2000000013', 'image/jpeg', null, 'CC Joana verso'));
        $row2 = WhatsAppMessage::where('wa_message_id', 'wamid.INFLIGHT2')->first();
        $this->assertSame(WhatsAppMediaService::STATUS_PURGED, $row2->media_status);
        $this->assertSame('Removido', $row2->body);
    }

    public function test_a_file_written_by_a_transaction_that_rolled_back_is_removed(): void
    {
        $this->makeWaProcess();
        $this->metaHas('2000000014', self::JPEG_BYTES, 'image/jpeg');
        $thrown = false;
        WhatsAppMessage::updating(function ($m) use (&$thrown) {
            if (! $thrown && $m->media_status === WhatsAppMediaService::STATUS_STORED) {
                $thrown = true;
                throw new \RuntimeException('base de dados caiu');
            }
        });

        $this->deliverWa($this->mediaMessage('wamid.ROLLBACK', '351912345678', 'image', '2000000014', 'image/jpeg'));

        $this->assertTrue($thrown);
        $this->assertSame(WhatsAppMediaService::STATUS_PENDING, $this->inbound()->media_status);
        $this->assertSame([], Storage::disk('private')->allFiles(), 'sem ficheiro órfão');
    }

    public function test_a_file_is_not_given_back_its_meta_id_if_the_row_was_purged_during_the_upload(): void
    {
        [$proposal, $holder] = $this->makeWaProcess(null, '912345678');
        $this->onMetaUpload = fn () => WhatsAppMessage::query()->update(WhatsAppMediaService::PURGED_COLUMNS);

        WhatsAppService::sendMedia(true, '912345678',
            UploadedFile::fake()->createWithContent('simulacao.pdf', self::PDF_BYTES), 'application/pdf', $proposal, $holder->id);

        $row = WhatsAppMessage::firstOrFail();
        $this->assertSame(WhatsAppMediaService::STATUS_PURGED, $row->media_status);
        $this->assertNull($row->media_id);
        $this->assertNull($row->wa_message_id);
    }

    public function test_the_last_attempt_still_downloading_is_not_closed_as_abandoned(): void
    {
        [$proposal, $holder] = $this->makeWaProcess();
        $running = WhatsAppMessage::create([
            'direction' => 'inbound', 'wa_message_id' => 'wamid.RUNNING', 'phone' => '+351912345678',
            'body' => WhatsAppMediaService::pendingNotice('image'), 'status' => 'received',
            'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id,
            'media_type' => 'image', 'media_id' => '2000000015', 'media_status' => 'pending',
            'media_attempts' => WhatsAppMediaService::MAX_ATTEMPTS, 'media_next_attempt_at' => now()->addMinutes(10),
        ]);

        $this->artisan('whatsapp:retry-media')->assertSuccessful();

        $this->assertSame(WhatsAppMediaService::STATUS_PENDING, $running->fresh()->media_status);
    }

    public function test_the_attachment_extension_must_match_what_the_bytes_are(): void
    {
        [$proposal, $holder, $cm] = $this->makeWaProcess();
        WhatsAppMessage::create([
            'direction' => 'inbound', 'wa_message_id' => 'wamid.WIN', 'phone' => '+351912345678',
            'body' => 'Olá', 'status' => 'received', 'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id,
            'created_at' => now()->subHour(), 'updated_at' => now()->subHour(),
        ]);
        $note = fn ($file) => $this->actingAs($cm)
            ->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => \Inertia\Inertia::getVersion()])
            ->post(route('process.add-note', ['id' => $proposal->id]), [
                'note' => 'Segue.', 'assigned_to' => 'cliente', 'delivery_channels' => ['whatsapp'], 'whatsapp_attachment' => $file,
            ]);

        // Um PDF verdadeiro com nome de imagem: o tipo vem dos bytes.
        $note(UploadedFile::fake()->createWithContent('mapa.png', self::PDF_BYTES))
            ->assertSessionHasErrors(['whatsapp_attachment' => 'A extensão do ficheiro não corresponde ao seu conteúdo.']);
        $this->assertSame(0, WhatsAppMessage::whereNotNull('media_type')->count());

        // Âncora: o mesmo PDF com o nome certo segue.
        $note(UploadedFile::fake()->createWithContent('mapa.pdf', self::PDF_BYTES))->assertSessionHasNoErrors();
        $this->assertSame(1, WhatsAppMessage::whereNotNull('media_type')->count());
    }

    public function test_a_filename_with_a_path_is_reduced_to_its_name_and_still_served(): void
    {
        [$proposal, , $cm] = $this->makeWaProcess();
        $this->metaHas('2000000016', self::PDF_BYTES, 'application/pdf');

        $this->deliverWa($this->mediaMessage('wamid.PATHNAME', '351912345678', 'document', '2000000016', 'application/pdf', '../../etc/IRS.pdf'));

        $row = $this->inbound();
        $this->assertSame('IRS.pdf', $row->media_original_name);
        $this->actingAs($cm)->get(route('process.whatsapp.media', ['proposalId' => $proposal->id, 'messageId' => $row->id]))->assertOk();
    }

    public function test_a_media_url_with_a_port_or_credentials_is_refused(): void
    {
        $this->makeWaProcess();
        $this->metaHas('2000000017', self::JPEG_BYTES, 'image/jpeg', [
            'url' => 'https://lookaside.fbsbx.com:8443/whatsapp_business/attachments/?mid=2000000017',
        ]);
        $this->metaHas('2000000018', self::JPEG_BYTES, 'image/jpeg', [
            'url' => 'https://user:pw@lookaside.fbsbx.com/whatsapp_business/attachments/?mid=2000000018',
        ]);

        $this->deliverWa($this->mediaMessage('wamid.PORT', '351912345678', 'image', '2000000017', 'image/jpeg'));
        $this->deliverWa($this->mediaMessage('wamid.USER', '351912345678', 'image', '2000000018', 'image/jpeg'));

        $this->assertSame(['bad_media_url', 'bad_media_url'], WhatsAppMessage::orderBy('id')->pluck('media_error')->all());
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'lookaside'));
    }

    public function test_a_document_without_an_extension_is_offered_for_download_with_one(): void
    {
        $cm = $this->makeWaUser('CreditManager');
        [$proposal, $holder] = $this->makeWaProcess($cm);
        $this->storedMedia($proposal, $holder, self::PDF_BYTES, 'application/pdf', 'document', 'Documento digitalizado');

        $media = $this->actingAs($cm)->get(route('process.detail', $proposal->id))
            ->viewData('page')['props']['proposal']['whatsappLogs'][0]['media'];

        $this->assertSame('Documento digitalizado.pdf', $media['name']);
    }

    public function test_the_cron_does_not_race_the_webhooks_own_first_attempt(): void
    {
        $this->makeWaProcess();
        $this->metaHas('2000000019', self::JPEG_BYTES, 'image/jpeg');
        \Illuminate\Support\Facades\Bus::fake(); // a tentativa depois da resposta não chega a correr

        $this->deliverWa($this->mediaMessage('wamid.GRACE', '351912345678', 'image', '2000000019', 'image/jpeg'));
        $this->artisan('whatsapp:retry-media')->assertSuccessful();
        $this->assertSame(0, (int) $this->inbound()->media_attempts, 'o cron espera pela folga');

        // Se a do webhook morreu, o cron apanha-a passada a folga.
        $this->travel(3)->minutes();
        $this->artisan('whatsapp:retry-media')->assertSuccessful();
        $this->assertSame(WhatsAppMediaService::STATUS_STORED, $this->inbound()->media_status);
    }

    public function test_a_file_stored_by_root_is_handed_to_the_owner_of_the_private_disk(): void
    {
        if (! function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            $this->markTestSkipped('só se prova a correr como root, como o scheduler');
        }
        $this->makeWaProcess();
        $this->metaHas('2000000020', self::JPEG_BYTES, 'image/jpeg');
        $root = rtrim(Storage::disk('private')->path(''), '/');
        chown($root, 33);
        chgrp($root, 33);

        $this->deliverWa($this->mediaMessage('wamid.OWNER', '351912345678', 'image', '2000000020', 'image/jpeg'));

        $path = $this->inbound()->media_path;
        $this->assertNotNull($path);
        foreach ([$path, dirname($path), dirname(dirname($path))] as $p) {
            $this->assertSame(33, fileowner(Storage::disk('private')->path($p)), $p);
        }
    }
}
