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

        // Processes already in flight kept the hour they had, so the opt-in has
        // to follow it: switching every live process off would silently stop a
        // cadence the GC had running. New processes start off (column default).
        \Illuminate\Support\Facades\DB::table('proposals')
            ->whereNotNull('banks_daily_reminder_time')
            ->update(['banks_auto_reminders_enabled' => true]);

        // And the cadence now refuses to run without an anchor, so give the
        // processes that already talked to a bank the date they did it — the
        // first row in their email ledger. Without this their running reminders
        // would go quiet the moment this deploys.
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
