<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Simulation extends Model
{
    use HasFactory;

    /**
     * LF-100637 — what erasing these leads erases: the simulations on them and
     * those whose contact matched them unproven (unconfirmed_lead_id).
     *
     * @param  iterable<int>  $leadIds
     */
    public static function idsForErasedLeads(iterable $leadIds): \Illuminate\Support\Collection
    {
        $leadIds = collect($leadIds)->all();

        return static::query()
            ->whereIn('lead_id', $leadIds)
            ->orWhereIn('unconfirmed_lead_id', $leadIds)
            ->pluck('id');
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
        // LF-100637 — on a public page it would say the contact matched a lead.
        'unconfirmed_lead_id',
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

    /** Roles that see every public simulation (the list's «Públicas» tab and its detail). */
    public const DIRECTOR_ROLES = ['CEO', 'MarketingDirector', 'OperationsDirector'];

    /**
     * LF-100769 — who may open this simulation (simulacoes/{id}/ver, and the
     * Lead Centre's link to it). The list's rule (SimulateController::
     * indexSimulations): the owner; for a public simulation with no owner, the
     * directors, the person it is assigned to, or whoever WORKS the lead it
     * created (LeadController::userMayWorkLead: owner or assigned consultant
     * in scope; a pool or unowned lead does NOT count, or every site lead would
     * open its simulation to everyone). Ids are sequential: anything wider lets
     * a user walk them and read every website visitor's email, phone and NIF.
     */
    public function viewableBy(User $user): bool
    {
        if ($this->user_id !== null) {
            return (int) $this->user_id === (int) $user->id;
        }
        if (! $this->is_public) {
            return false;
        }
        if (in_array($user->getRoleNames()->first(), self::DIRECTOR_ROLES, true)) {
            return true;
        }
        if ($this->assigned_id !== null && (int) $this->assigned_id === (int) $user->id) {
            return true;
        }
        $lead = $this->lead_id ? $this->lead : null;
        // A pool/unowned lead is visible company-wide (and userMayWorkLead says yes to it
        // for COMPANY_WIDE_ROLES), so it never opens the simulation: only a worked lead does.
        if ($lead === null || ($lead->owner_id === null && $lead->assigned_consultant_id === null)) {
            return false;
        }

        return app(\App\Http\Controllers\LeadController::class)->userMayWorkLead($lead, $user);
    }

    /** LF-100249 — the Lead Centre lead this public simulation created or updated. */
    public function lead()
    {
        return $this->belongsTo(Lead::class, 'lead_id');
    }
}
