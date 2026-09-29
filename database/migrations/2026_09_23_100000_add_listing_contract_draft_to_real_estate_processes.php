<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The prepared listing contract — the document the agency hands the owner to
 * sign. In a Portuguese mediation contract it is the agency that drafts and
 * presents the document; the owner only signs it. Until now the owner's link
 * asked him to "send us the signed contract" without ever giving him one.
 *
 * One per process (Ricardo, 22/09/2026): each contract names that owner and
 * that property, so it lives with the process. Replacing it deletes the old
 * file, as the signed contract already does.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('real_estate_processes', 'listing_contract_draft_document_id')) {
            return;
        }

        Schema::table('real_estate_processes', function (Blueprint $table) {
            $table->unsignedBigInteger('listing_contract_draft_document_id')->nullable()->after('listing_contract_document_id');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('real_estate_processes', 'listing_contract_draft_document_id')) {
            Schema::table('real_estate_processes', function (Blueprint $table) {
                $table->dropColumn('listing_contract_draft_document_id');
            });
        }
    }
};
