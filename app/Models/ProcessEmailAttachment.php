<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Um anexo de um email de processo (LF-100372). */
class ProcessEmailAttachment extends Model
{
    public const STATUS_STORED = 'stored';
    public const STATUS_REFUSED = 'refused';
    public const STATUS_PURGED = 'purged';

    protected $guarded = [];

    public function email()
    {
        return $this->belongsTo(ProcessEmail::class, 'process_email_id');
    }
}
