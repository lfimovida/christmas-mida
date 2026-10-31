<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100133 — o histórico de envios aos bancos passa a saber QUE banco foi,
 * não só como se chamava no dia do envio.
 *
 * Até aqui proposal_email_logs guardava só recipient_name (o nome do banco no
 * cadastro, bank_contacts) e tudo o que pergunta «este banco já foi
 * contactado?» comparava esse texto com o nome atual: renomear um banco em
 * Bancos Mutuantes fazia-o parecer nunca contactado na grelha, no contador, no
 * pedido de simulações do primeiro envio e na cadência de lembretes.
 *
 * Sem chave estrangeira: dev tem tabelas MyISAM (o cascade seria um no-op) e um
 * banco apagado do cadastro não pode apagar o histórico de quem lhe escreveu.
 * recipient_name fica — é o que o histórico mostra e o recurso para as linhas
 * que a reposição não consiga ligar.
 *
 * A reposição é idempotente: só toca linhas ainda sem id e liga pelo nome
 * exato, depois sem distinguir maiúsculas nem espaços nas pontas. Um nome que
 * não corresponde a nenhum banco (ou a mais do que um) fica por ligar.
 */
return new class extends Migration
{
    private const BANK_TYPES = ['documents_sent_to_bank', 'bank_email_failed'];

    public function up(): void
    {
        if (!Schema::hasTable('proposal_email_logs')) {
            return;
        }

        Schema::table('proposal_email_logs', function (Blueprint $table) {
            if (!Schema::hasColumn('proposal_email_logs', 'bank_contact_id')) {
                $table->unsignedBigInteger('bank_contact_id')->nullable()->after('recipient_name')->index();
            }
        });

        if (!Schema::hasTable('bank_contacts')) {
            return;
        }

        $byExact = [];
        $byLoose = [];
        foreach (DB::table('bank_contacts')->get(['id', 'bank_name']) as $bc) {
            $exact = (string) $bc->bank_name;
            $loose = mb_strtolower(trim($exact));
            $byExact[$exact] = array_key_exists($exact, $byExact) ? null : (int) $bc->id;
            $byLoose[$loose] = array_key_exists($loose, $byLoose) ? null : (int) $bc->id;
        }

        // Linha a linha (por blocos) e não por nome em SQL: a colação da BD
        // não distingue maiúsculas, e «Santander» e «SANTANDER» têm de ser
        // decididos cada um pelas suas regras.
        DB::table('proposal_email_logs')
            ->whereIn('email_type_key', self::BANK_TYPES)
            ->whereNull('bank_contact_id')
            ->whereNotNull('recipient_name')
            ->select(['id', 'recipient_name'])
            ->chunkById(500, function ($rows) use ($byExact, $byLoose) {
                $ids = [];
                foreach ($rows as $row) {
                    $name = (string) $row->recipient_name;
                    $bankId = array_key_exists($name, $byExact)
                        ? $byExact[$name]
                        : ($byLoose[mb_strtolower(trim($name))] ?? null);
                    if ($bankId !== null) {
                        $ids[$bankId][] = $row->id;
                    }
                }
                foreach ($ids as $bankId => $rowIds) {
                    DB::table('proposal_email_logs')->whereIn('id', $rowIds)->update(['bank_contact_id' => $bankId]);
                }
            });
    }

    public function down(): void
    {
        if (!Schema::hasTable('proposal_email_logs')) {
            return;
        }

        Schema::table('proposal_email_logs', function (Blueprint $table) {
            if (Schema::hasColumn('proposal_email_logs', 'bank_contact_id')) {
                $table->dropIndex(['bank_contact_id']);
                $table->dropColumn('bank_contact_id');
            }
        });
    }
};
