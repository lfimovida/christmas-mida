<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;
use App\Notifications\CustomResetPasswordNotification;


class User extends Authenticatable
{
    use HasFactory, Notifiable, HasRoles;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $guarded = [];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function sendPasswordResetNotification($token)
    {
        $this->notify(new CustomResetPasswordNotification($token));
    }

    public function entryResponsible()
    {
        return $this->belongsTo(User::class, 'entry_responsible_id');
    }

    public function responsibleEntries()
    {
        return $this->hasMany(User::class, 'entry_responsible_id');
    }


    public function supervisor()
    {
        return $this->belongsTo(User::class, 'supervisor_id');
    }

    public function supervisionHistory()
    {
        return $this->hasMany(Supervision::class, 'user_id');
    }

    public function subordinates()
    {
        return $this->hasMany(User::class, 'supervisor_id');
    }

    public function policies()
    {
        return $this->hasMany(Policy::class, 'user_id');
    }

    public function visiblePolicies($endDate = null)
    {
        $query = !$this->unlock_start_date
        ? $this->policies()->with(['paymentSplitting', 'insuranceType', 'user'])
        : $this->policies()->with(['paymentSplitting', 'insuranceType', 'user'])->where('start_date', '>=', $this->unlock_start_date);

        if ($endDate) {
            $query->where('start_date', '<=', $endDate);
        }

        return $query;
    }

    public function visiblePoliciesUpToDate(Carbon $date)
    {
        return !$this->unlock_start_date
            ? $this->policies
            : $this->policies()
            ->where('start_data' ,'<=', $date)
            ->where('start_date', '>=', $this->unlock_start_date);
    }

    public function lostPolicies()
    {
        return !$this->unlock_start_date
            ? $this->policies()->whereRaw('1 = 0')
            : $this->policies()->where('start_date', '<', $this->unlock_start_date);
    }

    public function proposals()
    {
        return $this->hasMany(Proposal::class, 'creator_id');
    }

    public function commissionPolicies()
    {
        return $this->hasMany(CommissionPolicy::class);
    }

    public function fundings() {
        return $this->hasMany(Funding::class);
    }

    public function commissions()
    {
        return $this->hasMany(Commission::class);
    }
}
