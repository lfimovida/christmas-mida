<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The `banks` list spelled Bankinter as "Banco Inter".
 *
 * Two different institutions, and the one L&F works with is Bankinter — the
 * legal disclosure ("Bankinter, S.A. - Sucursal em Portugal"), the bank_contacts
 * registry ("BANKINTER") and BankNameMatcher all say so; this table was the odd
 * one out, and the mismatch surfaced while reconciling the bank lists for
 * LF-267. Confirmed with Ricardo on 01/09.
 *
 * Safe as a plain rename: nothing references `banks` by id (no bank_id column
 * exists anywhere in the schema) and no code compares against the string — the
 * table only feeds the funding-proposal review dropdown.
 */
return new class extends Migration
{
    private const WRONG = 'Banco Inter';
    private const RIGHT = 'Bankinter';

    public function up(): void
    {
        if (!Schema::hasTable('banks')) {
            return;
        }

        // `name` is unique. Only rename when the correct spelling is not already
        // there, so a re-run — or a database where someone fixed it by hand —
        // cannot die on a duplicate key.
        $hasWrong = DB::table('banks')->where('name', self::WRONG)->exists();
        $hasRight = DB::table('banks')->where('name', self::RIGHT)->exists();

        if ($hasWrong && !$hasRight) {
            DB::table('banks')->where('name', self::WRONG)->update(['name' => self::RIGHT]);
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('banks')) {
            return;
        }

        $hasRight = DB::table('banks')->where('name', self::RIGHT)->exists();
        $hasWrong = DB::table('banks')->where('name', self::WRONG)->exists();

        if ($hasRight && !$hasWrong) {
            DB::table('banks')->where('name', self::RIGHT)->update(['name' => self::WRONG]);
        }
    }
};
