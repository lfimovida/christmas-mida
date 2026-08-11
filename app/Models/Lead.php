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
     * of the same number collapse together.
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

    public function setPhoneAttribute($value): void
    {
        $this->attributes['phone'] = $value;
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
