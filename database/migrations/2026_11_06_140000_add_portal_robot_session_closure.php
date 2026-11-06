<?php

use App\Models\EmailNotificationType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1628 — the portal robot's entry and exit in the process history, and the
 * client email that confirms the access was closed, on every outcome.
 *
 *  - `entry_logged_at` / `exit_logged_at`: when the history row for the robot's
 *    entry / exit was written (each written once per session).
 *  - `logout_status`: what the stream service reported about the portal
 *    session when the browser was destroyed: ok | failed | none (nobody was
 *    logged in). Null = the service never reported (the sweep closed it).
 *  - `client_notified_at`: the closure email went out (once per session).
 *
 * Sessions that already ended before this deploy (or are past the 20-minute
 * ceiling but still read as active) are stamped as closed and notified, so
 * the first sweep does not email clients about old sessions. Live ones are
 * left alone: they get the new behaviour.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('portal_robot_sessions', function (Blueprint $table) {
            if (! Schema::hasColumn('portal_robot_sessions', 'entry_logged_at')) {
                $table->timestamp('entry_logged_at')->nullable()->after('authenticated_at');
            }
            if (! Schema::hasColumn('portal_robot_sessions', 'exit_logged_at')) {
                $table->timestamp('exit_logged_at')->nullable()->after('finished_at');
            }
            if (! Schema::hasColumn('portal_robot_sessions', 'logout_status')) {
                $table->string('logout_status', 8)->nullable()->after('exit_logged_at');
            }
            if (! Schema::hasColumn('portal_robot_sessions', 'client_notified_at')) {
                $table->timestamp('client_notified_at')->nullable()->after('logout_status');
            }
        });

        // ended, or still «active» on paper but past the platform's ceiling (status is only refreshed on read)
        DB::table('portal_robot_sessions')
            ->whereNull('exit_logged_at')
            ->where(fn ($q) => $q->whereNotIn('status', ['starting', 'waiting', 'streaming', 'collecting'])->orWhere('expires_at', '<', now()))
            ->update([
                'exit_logged_at'     => DB::raw('COALESCE(finished_at, updated_at)'),
                'client_notified_at' => DB::raw('COALESCE(finished_at, updated_at)'),
            ]);

        // Only the description: whatever an administrator set in Email Settings stays.
        EmailNotificationType::where('key', 'funding_portal_documents_client')->update([
            'description' => self::DESCRIPTION,
        ]);
    }

    public function down(): void
    {
        Schema::table('portal_robot_sessions', function (Blueprint $table) {
            foreach (['entry_logged_at', 'exit_logged_at', 'logout_status', 'client_notified_at'] as $column) {
                if (Schema::hasColumn('portal_robot_sessions', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        EmailNotificationType::where('key', 'funding_portal_documents_client')->update([
            'description' => 'Email ao titular depois de o robô dos portais (AT / Segurança Social) recolher os documentos que ele pediu na página do pedido de documentos: o que foi obtido e o que tem de carregar à mão.',
        ]);
    }

    public const DESCRIPTION = 'Email ao titular quando termina uma sessão do robô dos portais (AT / Segurança Social) aberta na página do pedido de documentos: o que foi obtido, o que tem de carregar à mão, as horas de entrada e saída e a confirmação de que o acesso ao portal foi encerrado. Também quando a sessão é cancelada, expira ou é recusada.';
};
