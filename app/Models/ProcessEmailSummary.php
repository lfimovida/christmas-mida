<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** O resumo por IA dos emails de um processo num dia (LF-100393). */
class ProcessEmailSummary extends Model
{
    protected $guarded = [];

    protected $casts = [
        'day' => 'date',
    ];
}
