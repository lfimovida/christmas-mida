<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * LF-100330 — os recibos anulados que a Real Vida já mostrou, para sempre.
     *
     * A regra do Francisco (23/09) diz que um recibo anulado dá razão para ver o
     * contacto do cliente PARA SEMPRE. O ClientContactVisibility (#383) só a
     * cumpria com policy_payments, que é escrito no fecho de comissões: um
     * recibo anulado que aparecesse numa «Sincronização RVS» e saísse do
     * relatório antes do fecho seguinte perdia-se (o snapshot é substituído).
     *
     * Tabela própria, e não policy_payments: policy_payments é a contabilidade
     * das comissões (estado da apólice, data de anulação, estornos), e a
     * sincronização RVS garante por construção que não lhe toca. Aqui só se
     * guarda que o recibo foi visto anulado.
     *
     * receipt_number '' quando a Real Vida não o escreve, para o UNIQUE valer
     * (em MariaDB um NULL nunca colide).
     */
    public function up(): void
    {
        if (! Schema::hasTable('rvs_cancelled_receipts')) {
            Schema::create('rvs_cancelled_receipts', function (Blueprint $table) {
                $table->id();
                $table->string('policy_number', 191)->index();
                $table->string('receipt_number', 191)->default('');
                $table->unsignedBigInteger('policy_id')->nullable()->index();
                $table->unsignedBigInteger('first_rvs_sync_id')->nullable();
                $table->unsignedBigInteger('last_rvs_sync_id')->nullable();
                $table->timestamps();

                $table->unique(['policy_number', 'receipt_number']);
            });
        }

        // O que o snapshot atual já mostra anulado fica guardado desde já —
        // sem isto, o primeiro recibo a perder-se seria um dos que lá estão.
        if (Schema::hasTable('rvs_snapshot_receipts')) {
            $now = now();
            DB::table('rvs_snapshot_receipts')
                ->where('report', 'cancelled')
                ->whereNotNull('policy_number')
                ->orderBy('id')
                ->select(['policy_number', 'receipt_number', 'policy_id', 'rvs_sync_id'])
                ->chunk(1000, function ($rows) use ($now) {
                    DB::table('rvs_cancelled_receipts')->insertOrIgnore($rows->map(fn ($r) => [
                        'policy_number'     => trim((string) $r->policy_number),
                        'receipt_number'    => trim((string) $r->receipt_number),
                        'policy_id'         => $r->policy_id,
                        'first_rvs_sync_id' => $r->rvs_sync_id,
                        'last_rvs_sync_id'  => $r->rvs_sync_id,
                        'created_at'        => $now,
                        'updated_at'        => $now,
                    ])->all());
                });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('rvs_cancelled_receipts');
    }
};
