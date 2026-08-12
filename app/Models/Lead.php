<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Lead extends Model
{
    use HasFactory;

    /** Pipeline stages, in display order. */
    public const STATUSES = ['novo', 'contactado', 'qualificado', 'proposta', 'ganho', 'perdido'];

    public const SOURCES = ['site_simulador', 'imobiliario', 'manual', 'indicacao'];

    public const INTERESTS = ['seguro', 'financiamento', 'imobiliario'];

    protected $fillable = [
        'source',
        'name',
        'email',
        'phone',
        'phone_normalized',
        'interest',
        'status',
        'owner_id',
        'assigned_consultant_id',
        'created_by_id',
        'notes',
        'real_estate_lead_id',
        'proposal_id',
        'last_contacted_at',
    ];

    protected $casts = [
        'last_contacted_at' => 'datetime',
    ];

    /**
     * Portuguese digits-only normalisation: strip everything but digits, and
     * drop a leading 00 / +351 country prefix so local and international forms
     * of the same number collapse together. This is the DEDUP KEY (stored in
     * `phone_normalized`) — a bare 9-digit national number when the input is a
     * recognisable PT number, so "+351 912 653 866", "912653866" and
     * "00351912653866" all collapse to "912653866".
     */
    public static function normalisePhone(?string $phone): ?string
    {
        if (! $phone) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone);

        if ($digits === '' || $digits === null) {
            return null;
        }

        $digits = preg_replace('/^00/', '', $digits);
        $digits = preg_replace('/^351/', '', $digits);

        return $digits !== '' ? $digits : null;
    }

    /**
     * PT E.164 normalisation for the value we actually STORE and display in
     * `phone`. "912 653 866" → "+351912653866". A 12-digit 351-prefixed number
     * collapses to the same. Foreign / unrecognised numbers keep their digits
     * with a leading "+". Returns null for empty input so the caller can fall
     * back to the raw value.
     */
    public static function normaliseE164(?string $phone): ?string
    {
        if (! $phone) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone);
        if ($digits === '' || $digits === null) {
            return null;
        }

        $digits = preg_replace('/^00/', '', $digits);

        // 351 + 9 national digits, or a bare 9-digit PT number.
        if (preg_match('/^351(\d{9})$/', $digits, $m)) {
            return '+351' . $m[1];
        }
        if (preg_match('/^(\d{9})$/', $digits, $m)) {
            return '+351' . $m[1];
        }

        // Foreign / unknown shape — keep the digits in E.164-ish form.
        return '+' . $digits;
    }

    /**
     * Mutator: the phone column carries the normalised E.164 form so a number is
     * never persisted raw (e.g. with spaces), while `phone_normalized` carries
     * the dedup key. Runs on BOTH create and update because it fires on every
     * assignment to `phone`.
     */
    public function setPhoneAttribute($value): void
    {
        $this->attributes['phone'] = self::normaliseE164($value) ?? $value;
        $this->attributes['phone_normalized'] = self::normalisePhone($value);
    }

    // Relationships -------------------------------------------------------

    public function owner()
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function assignedConsultant()
    {
        return $this->belongsTo(User::class, 'assigned_consultant_id');
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function activities()
    {
        return $this->hasMany(LeadActivity::class)->latest();
    }

    public function proposal()
    {
        return $this->belongsTo(Proposal::class, 'proposal_id');
    }

    public function realEstateLead()
    {
        return $this->belongsTo(RealEstateLead::class, 'real_estate_lead_id');
    }

    // Helpers -------------------------------------------------------------

    /** Log a timeline entry for this lead. */
    public function logActivity(string $event, ?int $authorId = null, ?string $note = null, ?array $meta = null): LeadActivity
    {
        return $this->activities()->create([
            'author_id' => $authorId,
            'event' => $event,
            'note' => $note,
            'meta' => $meta,
        ]);
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            'novo' => 'Novo',
            'contactado' => 'Contactado',
            'qualificado' => 'Qualificado',
            'proposta' => 'Proposta',
            'ganho' => 'Ganho',
            'perdido' => 'Perdido',
            default => Str::ucfirst($status),
        };
    }
}
