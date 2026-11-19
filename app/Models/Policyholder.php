<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Str;

class Policyholder extends Model
{
    use HasFactory;

    protected $fillable = [
        'entity_type',
        'resides_in_portugal',
        'residence_country',
    ];

    protected $casts = [
        'resides_in_portugal' => 'boolean',
    ];

    /**
     * LF-1773: the client's contact-preferences link is their proof of
     * identity on the public page. Staff pages serialise the policyholder
     * whole (proposal page toArray()), so it must never be part of it.
     */
    protected $hidden = ['contact_preferences_token'];

    protected static function booted(): void
    {
        // LF-1773 — the contact answers and the email log go with the
        // policyholder (no FKs: the consents table is polymorphic and the
        // log has none because of the MyISAM tables on dev/prod).
        static::deleted(function (Policyholder $holder) {
            $holder->contactConsents()->delete();
            InsuranceClientEmailLog::where('policyholder_id', $holder->id)->delete();
        });
    }

    public function insuranceProposal()
    {
        return $this->belongsTo(InsuranceProposal::class);
    }

    public function gender()
    {
        return $this->belongsTo(Gender::class);
    }

    /** LF-1773: the client's answers on being contacted by email / WhatsApp. */
    public function contactConsents(): MorphMany
    {
        return $this->morphMany(ClientContactConsent::class, 'consentable');
    }

    /**
     * LF-1773: the policyholder captured in the app for this policy, through
     * its own proposal. Policies imported from Real Vida without an in-app
     * proposal have none.
     */
    public static function forPolicy(Policy $policy): ?self
    {
        if (! $policy->proposal_id) {
            return null;
        }

        return self::query()
            ->whereHas('insuranceProposal', fn ($q) => $q->where('proposal_id', $policy->proposal_id))
            ->orderByDesc('id')
            ->first();
    }

    /**
     * LF-1773: how the client messages greet this policyholder — the first
     * name, or the company's name (a company has no «first name»).
     */
    public function greetingName(): ?string
    {
        if ($this->entity_type === 'company') {
            return trim((string) $this->name) ?: null;
        }

        $first = strtok(trim((string) $this->name), ' ');

        return $first !== false && $first !== '' ? $first : null;
    }

    /**
     * LF-1773: the token of the client's contact-preferences page, created on
     * first use. The same link keeps working, so the client can come back and
     * change the answers.
     */
    public function contactPreferencesToken(): string
    {
        if (! $this->contact_preferences_token) {
            $this->forceFill(['contact_preferences_token' => Str::random(64)])->save();
        }

        return $this->contact_preferences_token;
    }
}
