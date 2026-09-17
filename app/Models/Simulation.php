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
        'lead_id',
    ];

    /**
     * LF-100143 — public_token is a credential: it is the only thing standing
     * between the internet and a simulation (publico/simulacoes/{token}) and it
     * never expires. Hiding it means an accidental toArray()/toJson() of a
     * Simulation somewhere cannot ship the credential out with the payload.
     *
     * This is defence in depth ONLY. The real fix is the explicit projection in
     * SimulateController::publicSimulations() — do not lean on this list.
     *
     * form_data / api_response are deliberately NOT hidden: the token-gated
     * detail pages (Simulations/PublicView, Simulations/View) render them back
     * to the person the data belongs to. Their exposure is fixed at the
     * boundary that leaked them, not by blinding the whole model.
     */
    protected $hidden = [
        'public_token',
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
    /** LF-100249 — the Lead Centre lead this public simulation created or updated. */
    public function lead()
    {
        return $this->belongsTo(Lead::class, 'lead_id');
    }

    public function assignedTo()
    {
        return $this->belongsTo(User::class, 'assigned_id');
    }
}
