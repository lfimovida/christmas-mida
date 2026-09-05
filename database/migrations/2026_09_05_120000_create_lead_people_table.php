<?php

use App\Models\Lead;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * LF-1137 (decisão do André, 05/09, tarde) — «better to treat leads as
 * separate entities but they can be linked to a single person».
 *
 * `lead_people` é a PESSOA: nome, email e telefone normalizados. `leads`
 * ganha `person_id` (nullable, FK com nullOnDelete): cada lead é um cartão
 * próprio, e a pessoa é o que liga os cartões da mesma pessoa. Substitui a
 * «reabertura» de leads fechadas: uma pessoa que volta a simular com a lead
 * fechada ganha uma lead NOVA ligada à mesma pessoa, e a antiga (e o
 * consultor que a ganhou) fica intocada.
 *
 * BACKFILL idempotente: só as leads com `person_id` a NULL. Agrupa por email
 * OU telefone normalizado (a regra de dedupe do #267), em qualquer origem.
 * Uma lead cujo email casa com uma pessoa e o telefone com OUTRA fica ligada
 * à do email e deixa um aviso no log — as duas pessoas NÃO se fundem. Uma
 * lead sem email nem telefone fica sem pessoa (não há por onde a
 * reencontrar). Um contacto que uma pessoa ainda não tinha é acrescentado;
 * o que já tinha nunca é reescrito. Correr duas vezes não muda nada.
 *
 * `backfill()` é público de propósito: o teste chama-o diretamente para
 * verificar a idempotência e o caso do conflito sem passar pelo DDL.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('lead_people')) {
            Schema::create('lead_people', function (Blueprint $table) {
                $table->id();
                $table->string('name')->nullable();
                $table->string('email')->nullable()->index();
                // E.164 para mostrar; phone_normalized é a chave de dedupe
                // (Lead::normalisePhone: só dígitos, sem 00/+351).
                $table->string('phone')->nullable();
                $table->string('phone_normalized', 32)->nullable()->index();
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('leads', 'person_id')) {
            Schema::table('leads', function (Blueprint $table) {
                $table->foreignId('person_id')->nullable()->after('id')->constrained('lead_people')->nullOnDelete();
            });
        }

        $this->backfill();
    }

    public function down(): void
    {
        if (Schema::hasColumn('leads', 'person_id')) {
            Schema::table('leads', function (Blueprint $table) {
                $table->dropConstrainedForeignId('person_id');
            });
        }

        Schema::dropIfExists('lead_people');
    }

    /**
     * Liga cada lead sem pessoa à sua pessoa (existente ou nova).
     *
     * @return array{attached:int, created:int, conflicts:int, skipped:int}
     */
    public function backfill(): array
    {
        $stats = ['attached' => 0, 'created' => 0, 'conflicts' => 0, 'skipped' => 0];

        DB::table('leads')
            ->whereNull('person_id')
            ->orderBy('id')
            ->chunkById(200, function ($rows) use (&$stats) {
                foreach ($rows as $row) {
                    $this->attachRow($row, $stats);
                }
            });

        return $stats;
    }

    private function attachRow(object $row, array &$stats): void
    {
        $email = $this->normaliseEmail($row->email ?? null);
        $phoneKey = ($row->phone_normalized ?? null) ?: Lead::normalisePhone($row->phone ?? null);
        // «Sem nome» é o marcador das capturas públicas, não um nome (revisão v2 do #286).
        $name = (string) \App\Models\LeadPerson::cleanName($row->name ?? null);

        if ($email === null && $phoneKey === null) {
            $stats['skipped']++;

            return;
        }

        $byEmail = $email !== null ? DB::table('lead_people')->where('email', $email)->orderBy('id')->first() : null;
        $byPhone = $phoneKey !== null ? DB::table('lead_people')->where('phone_normalized', $phoneKey)->orderBy('id')->first() : null;

        if ($byEmail && $byPhone && $byEmail->id !== $byPhone->id) {
            Log::warning('LF-1137 (backfill): o email e o telefone da lead apontam para pessoas diferentes — fica a do email, sem fundir.', [
                'lead_id' => $row->id,
                'person_by_email' => $byEmail->id,
                'person_by_phone' => $byPhone->id,
            ]);
            $stats['conflicts']++;
        }

        $person = $byEmail ?? $byPhone;
        $now = now();

        if ($person === null) {
            $personId = DB::table('lead_people')->insertGetId([
                'name' => $name !== '' ? $name : null,
                'email' => $email,
                'phone' => $phoneKey !== null ? (Lead::normaliseE164($row->phone) ?? $row->phone) : null,
                'phone_normalized' => $phoneKey,
                'created_at' => $row->created_at ?? $now,
                'updated_at' => $now,
            ]);
            $stats['created']++;
        } else {
            $personId = $person->id;

            // Acrescentar o que a pessoa ainda não tem — e só se o contacto
            // não for já de outra pessoa (isso seria fundir as duas).
            $update = [];
            if ($person->email === null && $email !== null && $byEmail === null) {
                $update['email'] = $email;
            }
            if ($person->phone_normalized === null && $phoneKey !== null && $byPhone === null) {
                $update['phone'] = Lead::normaliseE164($row->phone) ?? $row->phone;
                $update['phone_normalized'] = $phoneKey;
            }
            if ($person->name === null && $name !== '') {
                $update['name'] = $name;
            }
            if ($update) {
                DB::table('lead_people')->where('id', $personId)->update($update + ['updated_at' => $now]);
            }
        }

        DB::table('leads')->where('id', $row->id)->update(['person_id' => $personId]);
        $stats['attached']++;
    }

    private function normaliseEmail(?string $email): ?string
    {
        $email = $email !== null ? Str::lower(trim($email)) : '';

        return $email !== '' ? $email : null;
    }
};
