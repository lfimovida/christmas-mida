<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Traits\HasRoles;
use App\Notifications\CustomResetPasswordNotification;
use App\Casts\PasswordCast;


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
            'password' => PasswordCast::class,
            'is_interno' => 'boolean',
        ];
    }

    /**
     * Boot the model and register event listeners for password change tracking
     */
    protected static function boot()
    {
        parent::boot();

        // Prevent password rehashing and log password changes
        static::saving(function ($user) {
            if ($user->isDirty('password')) {
                $originalPassword = $user->getOriginal('password');
                $newPassword = $user->getAttribute('password');
                
                // If the new password is the same as the original (already hashed), 
                // prevent the save by reverting the change
                if ($originalPassword && $newPassword === $originalPassword) {
                    $user->attributes['password'] = $originalPassword;
                    $user->syncOriginal();
                    return;
                }
                
                // If password is being set to an empty value, prevent it
                if (empty($newPassword) && !$user->exists) {
                    // Only allow empty passwords for new users (they'll set it later)
                    return;
                }
                
                if (empty($newPassword) && $user->exists) {
                    // Don't allow clearing passwords for existing users
                    $user->attributes['password'] = $originalPassword;
                    $user->syncOriginal();
                    Log::warning('Attempt to clear password prevented', [
                        'user_id' => $user->id,
                        'user_email' => $user->email,
                    ]);
                    return;
                }
                
                // Log legitimate password changes
                $isCreating = !$user->exists;
                $stackTrace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 15);
                
                $route = request()?->route()?->getName() ?? 'unknown';
                $controller = null;
                $method = null;
                
                foreach ($stackTrace as $trace) {
                    if (isset($trace['class']) && str_contains($trace['class'], 'Controller')) {
                        $controller = class_basename($trace['class']);
                        $method = $trace['function'] ?? null;
                        break;
                    }
                }
                
                Log::warning('PASSWORD CHANGE DETECTED', [
                    'user_id' => $user->id,
                    'user_email' => $user->email,
                    'is_creating' => $isCreating,
                    'route' => $route,
                    'controller' => $controller,
                    'method' => $method,
                    'request_method' => request()?->method(),
                    'request_url' => request()?->fullUrl(),
                    'request_ip' => request()?->ip(),
                    'user_agent' => request()?->userAgent(),
                    'authenticated_user_id' => auth()->id(),
                    'timestamp' => now()->toIso8601String(),
                ]);
            }
        });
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

    /**
     * Get direct subordinates (users directly under this user)
     */
    public function getDirectSubordinates()
    {
        return $this->subordinates()->with('roles')->get();
    }

    /**
     * Get all subordinates in hierarchy (recursive)
     */
    public function getAllSubordinates()
    {
        $subordinates = collect();
        $directSubs = $this->getDirectSubordinates();

        foreach ($directSubs as $subordinate) {
            $subordinates->push($subordinate);
            $subordinates = $subordinates->merge($subordinate->getAllSubordinates());
        }

        return $subordinates;
    }

    /**
     * Get team members based on user role
     */
    public function getTeamMembers()
    {
        $userRole = $this->roles->first()?->name;

        switch ($userRole) {
            case 'Consultant':
                // Consultants have no team members
                return collect();

            case 'TeamDirector':
                // Team Directors see their Consultants
                return $this->getDirectSubordinates();

            case 'JuniorDistrictDirector':
                // DDJs see their Team Directors + their Consultants
                return $this->getAllSubordinates();

            case 'Coordinator':
            case 'NationalCoordinator':
            case 'CEO':
            case 'OperationsDirector':
            case 'FinancialDirector':
                // Higher roles see everyone under them
                return $this->getAllSubordinates();

            default:
                return collect();
        }
    }

    /**
     * Check if user can view another user's performance
     */
    public function canViewUserPerformance($targetUserId)
    {
        $teamMembers = $this->getTeamMembers();
        return $teamMembers->contains('id', $targetUserId);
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

    public function academyTrainee()
    {
        return $this->hasOne(AcademyTrainee::class, 'user_id');
    }
}
