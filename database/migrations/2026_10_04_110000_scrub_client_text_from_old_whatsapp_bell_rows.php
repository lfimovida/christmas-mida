<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * LF-1462 — as linhas do sino anteriores a esta alteração guardavam o texto do
 * cliente (`data.message`) e o nome dele (`data.client_name`). O sino novo nunca
 * os tem; isto tira-os das antigas (a Mida lê o `data` cru). Feito em PHP, não
 * com JSON_REMOVE, para não depender do motor (MyISAM/MariaDB). Idempotente.
 */
return new class extends Migration
{
    private const TYPE = 'App\\Notifications\\WhatsappClientRepliedNotification';

    public function up(): void
    {
        DB::table('notifications')
            ->where('type', self::TYPE)
            ->orderBy('created_at')
            ->select('id', 'data')
            ->chunk(200, function ($rows) {
                foreach ($rows as $row) {
                    $data = json_decode($row->data, true);
                    if (! is_array($data) || ! is_array($data['data'] ?? null)) {
                        continue;
                    }
                    if (! array_key_exists('message', $data['data']) && ! array_key_exists('client_name', $data['data'])) {
                        continue;
                    }
                    unset($data['data']['message'], $data['data']['client_name']);
                    DB::table('notifications')->where('id', $row->id)->update([
                        'data' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    ]);
                }
            });
    }

    public function down(): void
    {
        // O texto e o nome do cliente não se recuperam (e não devem).
    }
};
