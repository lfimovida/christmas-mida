<?php

use App\Models\GeneralSetting;
use App\Support\ProcessEmailAccess;
use Illuminate\Database\Migrations\Migration;

/**
 * LF-100539 (André, 20/10) — a caixa de email abre em produção ao CEO e ao
 * SuperAdmin. A linha gravada pelo deploy 11 (2026_10_09_120000) é ['CEO'];
 * só essa, intocada, passa a ['CEO', 'SuperAdmin']. Uma lista editada nas
 * Definições é de quem a editou e fica como está; sem linha vale
 * DEFAULT_ROLES, que já inclui o SuperAdmin.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->swap(['CEO'], ['CEO', 'SuperAdmin']);
    }

    public function down(): void
    {
        $this->swap(['CEO', 'SuperAdmin'], ['CEO']);
    }

    private function swap(array $from, array $to): void
    {
        $row = GeneralSetting::where('key', ProcessEmailAccess::SETTING_KEY)->first();
        if (! $row) {
            return;
        }
        $value = json_decode((string) $row->value, true);
        if ($value === $from) {
            $row->update(['value' => json_encode($to)]);
        }
    }
};
