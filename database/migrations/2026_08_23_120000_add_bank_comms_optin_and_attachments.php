<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Comunicação com os bancos, segunda volta (feedback da L&F de 19-22/08):
 *
 *  - banks_auto_reminders_enabled — o interruptor por processo dos lembretes
 *    automáticos aos bancos. Fica DESLIGADO por omissão (decisão do André,
 *    23/08, a conciliar a cadência diária pedida pela Margarida com a recusa
 *    da Liliana de automatizar seja o que for na direção dos bancos): a
 *    automação existe, mas nenhum lembrete sai de um processo sem a GC o ter
 *    ligado ali. LF-355 / LF-357.
 *  - banks_first_sent_at — o momento do primeiro envio real aos bancos. É a
 *    âncora da cadência "o primeiro lembrete sai a partir do dia seguinte":
 *    sem ela o lembrete diário disparava no minuto seguinte ao envio e o
 *    histórico ficava com dois registos para uma só ação da GC. LF-355 /
 *    LF-1084.
 *  - scheduled_bank_sends.attachments — os ficheiros anexados a um email
 *    personalizado têm de sobreviver até à hora do envio agendado. LF-356.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            if (!Schema::hasColumn('proposals', 'banks_auto_reminders_enabled')) {
                $table->boolean('banks_auto_reminders_enabled')
                    ->default(false)
                    ->after('banks_daily_reminder_time');
            }
            if (!Schema::hasColumn('proposals', 'banks_first_sent_at')) {
                $table->timestamp('banks_first_sent_at')
                    ->nullable()
                    ->after('banks_auto_reminders_enabled');
            }
        });

        // EVERY process starts with the automation OFF — the column default, no
        // backfill. The tempting version of this migration turned it ON wherever
        // banks_daily_reminder_time was set, reading that hour as "a GC asked
        // for reminders here". It is not: the previous code stamped '09:00' on
        // the proposal at the FIRST send to the banks, with nobody choosing
        // anything (dispatchBankDocuments, before this branch). Carrying it over
        // would have armed daily mail towards the banks on every process that
        // ever sent documentation — precisely the automation the Liliana
        // rejected on 20/08, live on dev the moment this deployed. A GC who
        // wants the cadence turns it on in the box; nobody is opted in behind
        // their back.

        // The cadence refuses to run without an anchor, so give the processes
        // that already talked to a bank the date they did it — the first row in
        // their email ledger. This one IS safe to backfill: it only bounds when
        // a cadence may start, and can never start one.
        if (Schema::hasTable('proposal_email_logs')) {
            \Illuminate\Support\Facades\DB::table('proposals')
                ->whereNull('banks_first_sent_at')
                ->update([
                    'banks_first_sent_at' => \Illuminate\Support\Facades\DB::raw(
                        '(select min(sent_at) from proposal_email_logs'
                        . " where proposal_email_logs.proposal_id = proposals.id"
                        . " and proposal_email_logs.email_type_key = 'documents_sent_to_bank')"
                    ),
                ]);
        }

        if (Schema::hasTable('scheduled_bank_sends')) {
            Schema::table('scheduled_bank_sends', function (Blueprint $table) {
                if (!Schema::hasColumn('scheduled_bank_sends', 'attachments')) {
                    $table->json('attachments')->nullable()->after('document_ids');
                }
            });

            $this->rewritePendingSendsForTheNewDocumentRule();
        }
    }

    /**
     * document_ids changed meaning under this branch: an empty list used to mean
     * "attach every submitted document" and now means "attach none".
     *
     * Rows already sitting in the table were written under the old rule — and
     * the box always wrote an empty list — so a schedule the GC created to send
     * the dossier at 9am tomorrow would fire with no attachment at all and still
     * be marked as sent. Rewrite them to name the documents the old code would
     * have zipped (the same set zipProcessDocuments picks with no selection:
     * ad-hoc files plus submitted slot files). A process with nothing to attach
     * would have failed under the old rule too, so those rows are cancelled with
     * the reason spelled out rather than quietly turned into an empty email.
     */
    private function rewritePendingSendsForTheNewDocumentRule(): void
    {
        $pending = \Illuminate\Support\Facades\DB::table('scheduled_bank_sends')
            ->where('status', 'pending')
            ->get(['id', 'proposal_id', 'document_ids']);

        foreach ($pending as $send) {
            $ids = json_decode((string) $send->document_ids, true);
            if (!empty($ids)) {
                continue; // an explicit selection already means what it says
            }

            $documentIds = \Illuminate\Support\Facades\DB::table('documents')
                ->where('proposal_id', $send->proposal_id)
                ->where(function ($q) {
                    $q->whereNull('funding_required_document_id')
                        ->orWhereNotNull('submitted_at');
                })
                ->pluck('id')
                ->all();

            if (empty($documentIds)) {
                \Illuminate\Support\Facades\DB::table('scheduled_bank_sends')
                    ->where('id', $send->id)
                    ->update([
                        'status'     => 'cancelled',
                        'error'      => 'Cancelado na migração: o agendamento não tinha documentos para enviar.',
                        'updated_at' => now(),
                    ]);
                continue;
            }

            \Illuminate\Support\Facades\DB::table('scheduled_bank_sends')
                ->where('id', $send->id)
                ->update([
                    'document_ids' => json_encode($documentIds),
                    'updated_at'   => now(),
                ]);
        }
    }

    public function down(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            foreach (['banks_auto_reminders_enabled', 'banks_first_sent_at'] as $col) {
                if (Schema::hasColumn('proposals', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        if (Schema::hasTable('scheduled_bank_sends')) {
            Schema::table('scheduled_bank_sends', function (Blueprint $table) {
                if (Schema::hasColumn('scheduled_bank_sends', 'attachments')) {
                    $table->dropColumn('attachments');
                }
            });
        }
    }
};
