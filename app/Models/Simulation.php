<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Simulation extends Model
{
    use HasFactory;

    /**
     * LF-100637 — public simulations left without lead_id because their contact
     * did not prove the lead (LeadCaptureService), so an erasure reaches them by
     * the lead's email or normalised phone. A contact another open lead still
     * holds stays out: those simulations may be that person's.
     *
     * @param  iterable<Lead>  $leads  with id, email and phone_normalized loaded
     * @return array<int,int>
     */
    public static function unlinkedIdsForLeadContacts(iterable $leads): array
    {
        $leads = collect($leads);
        $isFree = fn (string $column, string $value) => ! Lead::query()
            ->whereNotIn('id', $leads->pluck('id'))
            ->whereNotIn('status', ['ganho', 'perdido'])
            ->where($column, $value)
            ->exists();

        $emails = $leads->map(fn (Lead $lead) => Str::lower(trim((string) $lead->email)))
            ->filter()->unique()->filter(fn ($email) => $isFree('email', $email))->values()->all();
        $phones = $leads->pluck('phone_normalized')
            ->filter()->unique()->filter(fn ($phone) => $isFree('phone_normalized', $phone))->values()->all();

        if ($emails === [] && $phones === []) {
            return [];
        }

        // The column holds the phone as typed, so it is compared here.
        return static::query()
            ->whereNull('lead_id')
            ->whereNull('user_id')
            ->where('is_public', true)
            ->where(fn ($query) => $query->whereIn('email', $emails)->when($phones !== [], fn ($q) => $q->orWhereNotNull('phone')))
            ->get(['id', 'email', 'phone'])
            ->filter(fn (self $simulation) => in_array(Str::lower(trim((string) $simulation->email)), $emails, true)
                || in_array(Lead::normalisePhone($simulation->phone), $phones, true))
            ->pluck('id')
            ->all();
    }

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
     * form_data / api_response are deliberately NOT hidden: the staff detail
     * page (Simulations/View) renders them. Their exposure is fixed at the
     * boundary that leaked them, not by blinding the whole model — since
     * LF-100637 the public pages get SimulateController::publicDetail().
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
    public function assignedTo()
    {
        return $this->belongsTo(User::class, 'assigned_id');
    }

    /** LF-100249 — the Lead Centre lead this public simulation created or updated. */
    public function lead()
    {
        return $this->belongsTo(Lead::class, 'lead_id');
    }
}
