<?php

namespace Tests\Feature;

use App\Models\ProcessEmail;
use App\Models\ProcessEmailAttachment;
use App\Models\ProcessEmailSummary;
use App\Services\ProcessEmail\AttachmentStore;
use App\Services\RgpdConsentWithdrawalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

/**
 * LF-100372 / LF-100393 — a retirada de consentimento alcança os emails do
 * processo, os anexos (no disco) e os resumos por IA; o processo vizinho da
 * mesma gestora fica intacto.
 */
class RgpdProcessEmailPurgeTest extends TestCase
{
    use MakesProcessEmailFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        Storage::fake('private');
    }

    public function test_withdrawal_purges_emails_attachments_and_summaries_of_that_process_only(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal, , $consent] = $this->creditProcess($gc, '5001', 'Joana Martins', '245678913');
        [$neighbour] = $this->creditProcess($gc, '5002', 'Rui Costa', '123456789');

        $mine = $this->emailWithPdf($gc, $proposal, 'cliente', null, 'Joana Martins envia o IBAN PT50…');
        $bank = $this->emailWithPdf($gc, $proposal, 'bpi', 'BPI', 'FINE da Joana Martins');
        $other = $this->emailWithPdf($gc, $neighbour, 'rui', null, 'Rui Costa pergunta');
        foreach ([$proposal, $neighbour] as $p) {
            ProcessEmailSummary::create(['proposal_id' => $p->id, 'day' => now()->toDateString(), 'summary' => 'Resumo de ' . $p->number, 'email_count' => 1, 'last_email_id' => 1]);
        }

        // Âncora: antes da retirada, tudo está lá.
        $this->assertNotEmpty(Storage::disk('private')->allFiles(AttachmentStore::DIRECTORY . '/' . $proposal->id));

        $result = RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));
        $this->assertSame(RgpdConsentWithdrawalService::RESULT_OK, $result);

        foreach ([$mine, $bank] as $email) {
            $email->refresh();
            $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $email->subject);
            $this->assertNull($email->body_text);
            $this->assertNull($email->from_name);
            $this->assertNull($email->to);
            $this->assertNull($email->message_id);
            $this->assertNotNull($email->purged_at);
            // Fica: que houve um email, em que sentido, quando.
            $this->assertSame('in', $email->direction);
            $this->assertNotNull($email->message_id_hash);
        }
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $mine->from_email);
        // O remetente de um banco é contacto profissional e fica.
        $this->assertSame('gestor@bpi.test', $bank->from_email);

        $this->assertSame([], Storage::disk('private')->allFiles(AttachmentStore::DIRECTORY . '/' . $proposal->id));
        foreach (ProcessEmailAttachment::where('proposal_id', $proposal->id)->get() as $attachment) {
            $this->assertSame(ProcessEmailAttachment::STATUS_PURGED, $attachment->status);
            $this->assertNull($attachment->original_name);
            $this->assertNull($attachment->path);
        }
        $this->assertSame(0, ProcessEmailSummary::where('proposal_id', $proposal->id)->count());

        // O vizinho, da mesma gestora, intacto.
        $other->refresh();
        $this->assertSame('Rui Costa pergunta', $other->body_text);
        $this->assertNull($other->purged_at);
        $this->assertCount(1, Storage::disk('private')->allFiles(AttachmentStore::DIRECTORY . '/' . $neighbour->id));
        $this->assertSame(ProcessEmailAttachment::STATUS_STORED, ProcessEmailAttachment::where('proposal_id', $neighbour->id)->value('status'));
        $this->assertSame(1, ProcessEmailSummary::where('proposal_id', $neighbour->id)->count());
    }

    /**
     * Deleting a credit process — from its detail page or from the review
     * page — erases its emails, attachment files and AI summaries; the
     * neighbouring process keeps its own.
     *
     * @testWith ["process.delete"]
     *           ["proposal.delete-funding"]
     */
    public function test_deleting_the_process_deletes_its_emails_files_and_summaries(string $route): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $ceo = $this->staff('CEO', 'ceo@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001', 'Joana Martins', '245678913');
        [$neighbour] = $this->creditProcess($gc, '5002', 'Rui Costa', '123456789');
        $this->emailWithPdf($gc, $proposal, 'cliente', null, 'Joana Martins envia o IBAN');
        $this->emailWithPdf($gc, $neighbour, 'rui', null, 'Rui Costa pergunta');
        foreach ([$proposal, $neighbour] as $p) {
            ProcessEmailSummary::create(['proposal_id' => $p->id, 'day' => now()->toDateString(), 'summary' => 'Resumo de ' . $p->number, 'email_count' => 1, 'last_email_id' => 1]);
        }
        $this->assertNotEmpty(Storage::disk('private')->allFiles(AttachmentStore::DIRECTORY . '/' . $proposal->id));

        $this->actingAs($ceo)->withHeaders(['Accept' => 'application/json'])
            ->delete(route($route, $proposal->id))->assertOk();

        $this->assertSame(0, ProcessEmail::where('proposal_id', $proposal->id)->count());
        $this->assertSame(0, ProcessEmailAttachment::where('proposal_id', $proposal->id)->count());
        $this->assertSame(0, ProcessEmailSummary::where('proposal_id', $proposal->id)->count());
        $this->assertSame([], Storage::disk('private')->allFiles(AttachmentStore::DIRECTORY . '/' . $proposal->id));

        $this->assertSame(1, ProcessEmail::where('proposal_id', $neighbour->id)->count());
        $this->assertCount(1, Storage::disk('private')->allFiles(AttachmentStore::DIRECTORY . '/' . $neighbour->id));
        $this->assertSame(1, ProcessEmailSummary::where('proposal_id', $neighbour->id)->count());
    }

    public function test_a_failure_midway_through_the_attachments_leaves_no_file_behind(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $email = ProcessEmail::create([
            'proposal_id'     => $proposal->id,
            'user_id'         => $gc->id,
            'direction'       => 'in',
            'message_id_hash' => sha1('midway'),
            'subject'         => '[LF-5001] dois anexos',
            'matched_by'      => 'token',
            'sent_at'         => now(),
        ]);
        // The first attachment row is written; the second one fails.
        $rows = 0;
        ProcessEmailAttachment::creating(function () use (&$rows) {
            if (++$rows === 2) {
                throw new \RuntimeException('disco cheio');
            }
        });

        try {
            AttachmentStore::storeFor($email, [
                ['filename' => 'a.pdf', 'mime' => 'application/pdf', 'content' => $this->pdfBytes('A')],
                ['filename' => 'b.pdf', 'mime' => 'application/pdf', 'content' => $this->pdfBytes('B')],
            ]);
            $this->fail('storeFor devia ter falhado');
        } catch (\RuntimeException $e) {
            $this->assertSame('disco cheio', $e->getMessage());
        }

        $this->assertSame([], Storage::disk('private')->allFiles(AttachmentStore::DIRECTORY . '/' . $proposal->id));
    }

    private function emailWithPdf($gc, $proposal, string $tag, ?string $bank, string $body): ProcessEmail
    {
        $email = ProcessEmail::create([
            'proposal_id'     => $proposal->id,
            'user_id'         => $gc->id,
            'direction'       => 'in',
            'message_id'      => $tag . '@x.test',
            'message_id_hash' => ProcessEmail::hashMessageId($tag . $proposal->id . '@x.test'),
            'from_email'      => $bank ? 'gestor@bpi.test' : 'joana@cliente.test',
            'from_name'       => 'Remetente',
            'to'              => [['email' => 'gc.teste@lfimovida.pt', 'name' => null]],
            'subject'         => '[LF-' . $proposal->number . '] ' . $body,
            'body_text'       => $body,
            'matched_by'      => 'token',
            'bank_name'       => $bank,
            'sent_at'         => now(),
        ]);
        AttachmentStore::storeFor($email, [['filename' => $tag . '.pdf', 'mime' => 'application/pdf', 'content' => $this->pdfBytes($tag)]]);

        return $email;
    }
}
