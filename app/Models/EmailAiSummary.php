<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class EmailAiSummary extends Model
{
    protected $guarded = [];

    protected $casts = ['criteria' => 'array', 'coverage' => 'array', 'generated_at' => 'datetime', 'started_at' => 'datetime'];

    public static function purgeProposal(int $proposalId): void
    {
        $ids = DB::table('email_ai_summary_sources')->where('proposal_id', $proposalId)->pluck('summary_id');
        // A mixed summary is deleted in full, including pending work. Never recreate it.
        static::whereIn('id', $ids)->delete();
        DB::table('email_ai_summary_sources')->whereIn('summary_id', $ids)->delete();
    }
}
