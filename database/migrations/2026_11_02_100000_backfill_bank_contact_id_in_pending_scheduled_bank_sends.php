<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * LF-1100: the CC of a scheduled send is found through the bank's registry
     * id, which new schedules store in each recipient. Sends still pending when
     * this ships get the id from the bank's current name. A bank renamed
     * between scheduling and this migration cannot be matched (the old name is
     * gone) and keeps the name-only lookup. recipients is JSON text, so no
     * cascade or FK is involved (dev has MyISAM tables).
     */
    public function up(): void
    {
        if (!Schema::hasTable('scheduled_bank_sends')) {
            return;
        }

        $ids = DB::table('bank_contacts')->pluck('id', 'bank_name')
            ->mapWithKeys(fn ($id, $name) => [mb_strtolower(trim((string) $name)) => (int) $id]);

        DB::table('scheduled_bank_sends')->where('status', 'pending')->orderBy('id')->get(['id', 'recipients'])
            ->each(function ($row) use ($ids) {
                $recipients = json_decode((string) $row->recipients, true);
                if (!is_array($recipients)) {
                    return;
                }

                $changed = false;
                foreach ($recipients as &$r) {
                    if (!is_array($r) || !empty($r['bank_contact_id'])) {
                        continue;
                    }
                    $id = $ids[mb_strtolower(trim((string) ($r['bank_name'] ?? '')))] ?? null;
                    if ($id !== null) {
                        $r['bank_contact_id'] = $id;
                        $changed = true;
                    }
                }
                unset($r);

                if ($changed) {
                    DB::table('scheduled_bank_sends')->where('id', $row->id)
                        ->update(['recipients' => json_encode($recipients, JSON_UNESCAPED_UNICODE)]);
                }
            });
    }

    public function down(): void
    {
        // Harmless extra key in recipients; nothing to undo.
    }
};
