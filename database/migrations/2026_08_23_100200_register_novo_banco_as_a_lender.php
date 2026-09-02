<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LF-267 — register Novo Banco as a lender.
 *
 * "Crédito ao Consumo" is offered exclusively through Novo Banco, but Novo Banco
 * did not exist as a bank anywhere in the application: absent from `banks`,
 * absent from `bank_contacts` (the registry that holds each bank's email and
 * fills the "Enviar aos Bancos" list), present only as a name alias in
 * BankNameMatcher. The consequence was the opposite of the rule — a consumer
 * credit process could be sent to the six contacted banks and could NOT be sent
 * to the one bank that offers the product.
 *
 * The contact row is created with the NAME ONLY. The email and the gestor are
 * real-world data nobody should invent in a migration; they are filled in
 * Gestão dos Bancos Mutuantes, exactly as UCI and Crédito Agrícola sit today.
 * Nothing can go out in the meantime: sendDocumentsToBanks requires a valid
 * email on every recipient, so an unfilled contact simply cannot be dispatched.
 *
 * Idempotent — both inserts are guarded, so a re-run is safe.
 */
return new class extends Migration
{
    private const CONTACT_NAME = 'NOVOBANCO';
    private const BANK_NAME = 'Novo Banco';

    public function up(): void
    {
        // The send registry: bank_names are stored uppercase here (CGD, BPI,
        // SANTANDER, UCI, CA, BANKINTER), so follow that shape.
        if (Schema::hasTable('bank_contacts')) {
            $exists = DB::table('bank_contacts')->where('bank_name', self::CONTACT_NAME)->exists();

            if (!$exists) {
                DB::table('bank_contacts')->insert([
                    'bank_name' => self::CONTACT_NAME,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        // The plain lookup list behind the funding-proposal review dropdown.
        // Written the way that table spells names (BPI, CGD, Santander Totta…).
        if (Schema::hasTable('banks')) {
            $exists = DB::table('banks')->where('name', self::BANK_NAME)->exists();

            if (!$exists) {
                DB::table('banks')->insert(['name' => self::BANK_NAME]);
            }
        }
    }

    public function down(): void
    {
        // Only remove the contact row if it is still untouched. Once someone has
        // filled in the email or the gestor, or a process has been sent through
        // it, dropping the row would take real operational data with it — leave
        // it for a deliberate manual removal instead.
        if (Schema::hasTable('bank_contacts')) {
            $contact = DB::table('bank_contacts')->where('bank_name', self::CONTACT_NAME)->first();

            if ($contact && empty($contact->email) && empty($contact->gestor_nome)) {
                DB::table('bank_contacts')->where('bank_name', self::CONTACT_NAME)->delete();
            }
        }

        if (Schema::hasTable('banks')) {
            DB::table('banks')->where('name', self::BANK_NAME)->delete();
        }
    }
};
