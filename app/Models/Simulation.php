<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Simulation extends Model
{
    use HasFactory;

    protected $fillable = [
        'simulation_type',
        'is_public',
        'email',
        'phone',
        'user_id',
        'assigned_id',
        'form_data',
        'api_response',
        'premium_total',
        'premium_fractioned',
        'capital',
        'deadline',
        'public_token',
        'wants_contact',
    ];

    protected $casts = [
        'is_public' => 'boolean',
        'wants_contact' => 'boolean',
        'form_data' => 'array',
        'api_response' => 'array',
        'premium_total' => 'decimal:2',
        'premium_fractioned' => 'decimal:2',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($simulation) {
            if ($simulation->is_public && !$simulation->public_token) {
                $simulation->public_token = Str::random(32);
            }
        });
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the user this simulation is assigned to.
     */
    public function assignedTo()
    {
        return $this->belongsTo(User::class, 'assigned_id');
    }
}
