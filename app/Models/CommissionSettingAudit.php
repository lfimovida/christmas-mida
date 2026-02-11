<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CommissionSettingAudit extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'commission_setting_id',
        'old_value',
        'new_value',
        'changed_by',
        'change_reason',
        'created_at',
    ];

    protected $casts = [
        'created_at' => 'datetime',
    ];

    public function setting()
    {
        return $this->belongsTo(CommissionSetting::class, 'commission_setting_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
