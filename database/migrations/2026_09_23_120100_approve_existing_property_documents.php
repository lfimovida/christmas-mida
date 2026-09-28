<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * From now on only APPROVED property documents count towards the checklist:
 * what the owner sends by link waits for the consultant. Every property
 * document that exists before this migration was uploaded by a consultant and
 * has always counted, but `documents.review_status` defaults to 'pending'
 * (credit's column) — without this backfill those processes would silently
 * lose delivered documents.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('documents')
            ->where('document_type', 'property_document')
            ->where('review_status', '!=', 'approved')
            ->update([
                'review_status' => 'approved',
                'reviewed_at' => DB::raw('created_at'),
                'reviewed_by' => DB::raw('created_by'),
            ]);
    }

    public function down(): void
    {
        // Nothing to undo: 'approved' is what these rows always meant.
    }
};
