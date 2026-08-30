<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Remember which identity document a holder was registered with (Cartão de
 * Cidadão, passaporte, título de residência, other).
 *
 * Until now that choice only lived on the uploaded documents themselves, so
 * deleting them lost it: the process detail page then had to assume "cc" and
 * would offer front/back slots to a holder who actually carries a passport.
 * `people` already has this column; this brings account_holders in line.
 *
 * It also records that identification was part of the process at creation,
 * which is what makes the "Documentos de Identificação" panel show up.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('account_holders', 'identity_document_type')) {
            Schema::table('account_holders', function (Blueprint $table) {
                $table->string('identity_document_type')->nullable()->after('nif');
            });
        }

        // Backfill from the documents already stored for each holder. Legacy rows
        // predate identity_document_type and were always CC, hence the fallback.
        DB::table('account_holders')
            ->whereNull('identity_document_type')
            ->orderBy('id')
            ->chunkById(500, function ($holders) {
                foreach ($holders as $holder) {
                    $type = DB::table('documents')
                        ->where('account_holder_id', $holder->id)
                        ->where('is_sensitive', true)
                        ->where(function ($q) {
                            $q->whereNotNull('identity_document_type')
                              ->orWhere('document_type', 'cc');
                        })
                        ->orderBy('id')
                        ->value('identity_document_type');

                    $hasIdentity = DB::table('documents')
                        ->where('account_holder_id', $holder->id)
                        ->where('is_sensitive', true)
                        ->where(function ($q) {
                            $q->whereNotNull('identity_document_type')
                              ->orWhere('document_type', 'cc');
                        })
                        ->exists();

                    if ($hasIdentity) {
                        DB::table('account_holders')
                            ->where('id', $holder->id)
                            ->update(['identity_document_type' => $type ?: 'cc']);
                    }
                }
            });
    }

    public function down(): void
    {
        if (Schema::hasColumn('account_holders', 'identity_document_type')) {
            Schema::table('account_holders', function (Blueprint $table) {
                $table->dropColumn('identity_document_type');
            });
        }
    }
};
