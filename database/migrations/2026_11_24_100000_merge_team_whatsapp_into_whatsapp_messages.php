<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100389 phase 2, PR 1 — one WhatsApp ledger for the three sectors.
 *
 * `whatsapp_messages` already holds the credit conversation and the insurance
 * template sends («proposta recebida», «apólice emitida»). The team panels of
 * insurance and real estate (phase 1, `team_whatsapp_messages`) move here:
 *
 *  - `sector` (required): credito | seguros | imobiliario, default credito.
 *    The default is what keeps a deploy safe: the old container, still
 *    serving while this runs, writes credit rows without a sector (it has no
 *    model hook), and MariaDB is strict. Existing rows start as credit; the
 *    insurance template sends are then moved to seguros by their proposal's
 *    business sector.
 *  - `subject_type` + `subject_id`: the record a message belongs to when it has
 *    no proposal — a policy without a proposal (legacy import) or a real-estate
 *    process. A message with a proposal belongs to it through `proposal_id`,
 *    as the credit and template rows already do.
 *  - `phone` becomes nullable: a panel message can be written to a client with
 *    no usable number (nothing is sent yet).
 *
 * The phase-1 table is dropped WITHOUT moving its rows (Ricardo, 23/11/2026:
 * phase 1 only ever recorded simulations). The meetings' link to their
 * simulated WhatsApp invite is cleared, so it never points at a row of another
 * table; from now on it holds a `whatsapp_messages` id. The four
 * `general_settings` team keys of the phase-1 migration stay.
 *
 * up() writes nothing to existing whatsapp_messages rows except their sector
 * (the insurance template sends → seguros); it deletes none.
 * down(): recreates the phase-1 table empty, removes the team-panel rows only
 * (status `simulated` AND a sector other than credit) so `phone` can be NOT
 * NULL again, and drops the new columns; credit and template rows stay as
 * they were (WhatsAppLedgerMigrationSafetyTest).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_messages', function (Blueprint $table) {
            // NOT NULL from the start, so no row is ever without one.
            $table->string('sector', 20)->default('credito')->after('direction');
            $table->string('subject_type', 40)->nullable()->after('sector');
            $table->unsignedBigInteger('subject_id')->nullable()->after('subject_type');
            $table->index(['sector', 'subject_type', 'subject_id', 'id'], 'wa_msg_sector_subject_idx');
        });

        $this->backfillSectors();

        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->string('phone')->nullable()->change();
        });

        $this->unlinkMeetingInvites();

        Schema::dropIfExists('team_whatsapp_messages');
    }

    /** Insurance proposal → seguros (the template sends); every other row stays credit (the default). */
    public function backfillSectors(): void
    {
        DB::table('whatsapp_messages')
            ->whereIn('proposal_id', DB::table('proposals')
                ->join('business_sectors', 'business_sectors.id', '=', 'proposals.business_sector_id')
                // = Proposal::INSURANCE_SECTOR_SLUG (a migration keeps its own literal).
                ->where('business_sectors.slug', 'insurances')
                ->select('proposals.id'))
            ->update(['sector' => 'seguros']);
    }

    /** The invites pointed at rows of the dropped table: never at a whatsapp_messages row. */
    public function unlinkMeetingInvites(): void
    {
        if (Schema::hasColumn('team_meetings', 'invite_whatsapp_message_id')) {
            DB::table('team_meetings')->whereNotNull('invite_whatsapp_message_id')->update(['invite_whatsapp_message_id' => null]);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('team_whatsapp_messages')) {
            Schema::create('team_whatsapp_messages', function (Blueprint $table) {
                $table->id();
                $table->string('team', 20);
                $table->string('subject_type', 40);
                $table->unsignedBigInteger('subject_id');
                $table->string('direction', 10);
                $table->string('phone', 20)->nullable();
                $table->string('team_phone', 20)->nullable();
                $table->text('body');
                $table->string('status', 20)->default('simulated');
                $table->string('wa_message_id')->nullable()->unique();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->timestamps();

                $table->index(['subject_type', 'subject_id', 'id'], 'team_wa_subject_idx');
            });
        }

        // Only team-panel simulations: never a credit row, whatever its status.
        $panelIds = DB::table('whatsapp_messages')->where('status', 'simulated')->where('sector', '<>', 'credito')->pluck('id');
        if ($panelIds->isNotEmpty()) {
            DB::table('team_meetings')->whereIn('invite_whatsapp_message_id', $panelIds)->update(['invite_whatsapp_message_id' => null]);
            DB::table('whatsapp_messages')->whereIn('id', $panelIds)->delete();
        }

        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->string('phone')->nullable(false)->change();
            $table->dropIndex('wa_msg_sector_subject_idx');
            $table->dropColumn(['sector', 'subject_type', 'subject_id']);
        });
    }
};
