<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Document extends Model
{
    use HasFactory;
    protected $guarded = [];

    /**
     * Get the user who created this document
     */
    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Get the users assigned to this document
     */
    public function assignedUsers()
    {
        return $this->belongsToMany(User::class, 'document_user')
            ->withTimestamps();
    }

    /**
     * Get the proposal this document belongs to
     */
    public function proposal()
    {
        return $this->belongsTo(Proposal::class);
    }

    /**
     * Get the account holder this document belongs to (for funding proposals)
     */
    public function accountHolder()
    {
        return $this->belongsTo(AccountHolder::class);
    }

    /**
     * Get the policyholder this document belongs to (for insurance proposals)
     */
    public function policyholder()
    {
        return $this->belongsTo(Policyholder::class);
    }

    /**
     * Get the insured person this document belongs to (for insurance proposals)
     */
    public function insuredPerson()
    {
        return $this->belongsTo(InsuredPerson::class);
    }

    /**
     * Get the commission this document belongs to (for commission receipts)
     */
    public function commission()
    {
        return $this->belongsTo(Commission::class);
    }

    /**
     * Get the salary payment this document belongs to (for salary receipts)
     */
    public function salaryPayment()
    {
        return $this->belongsTo(SalaryPayment::class);
    }

    /**
     * Get the academy candidate this document belongs to
     */
    public function academyCandidate()
    {
        return $this->belongsTo(AcademyCandidate::class, 'candidate_id');
    }

    /**
     * Get the academy trainee this document belongs to
     */
    public function academyTrainee()
    {
        return $this->belongsTo(AcademyTrainee::class, 'trainee_id');
    }

    /**
     * Get the house this document belongs to
     */
    public function house()
    {
        return $this->belongsTo(House::class);
    }

    /**
     * Scope a query to only include public documents
     */
    public function scopePublic($query)
    {
        return $query->where('is_public', true);
    }

    /**
     * Scope a query to only include academy-specific documents
     */
    public function scopeAcademy($query)
    {
        return $query->where('academy_specific', true);
    }

    /**
     * Scope a query to filter by category
     */
    public function scopeCategory($query, $category)
    {
        return $query->where('category', $category);
    }

    /**
     * Scope a query to filter by assigned role
     */
    public function scopeAssignedRole($query, $role)
    {
        return $query->where('assigned_role', $role);
    }

    /**
     * Scope a query to only include private documents
     */
    public function scopePrivate($query)
    {
        return $query->where('is_public', false);
    }

    /**
     * Scope a query to only include documents assigned to a specific user
     */
    public function scopeAssignedTo($query, $userId)
    {
        return $query->whereHas('assignedUsers', function ($q) use ($userId) {
            $q->where('users.id', $userId);
        });
    }

    /**
     * Scope a query to include documents accessible by a user
     * (public documents OR documents assigned to the user)
     */
    public function scopeAccessibleBy($query, $userId)
    {
        return $query->where(function ($q) use ($userId) {
            $q->where('is_public', true)
              ->orWhereHas('assignedUsers', function ($subQ) use ($userId) {
                  $subQ->where('users.id', $userId);
              });
        });
    }

    /**
     * Scope a query to only include sensitive documents
     */
    public function scopeSensitive($query)
    {
        return $query->where('is_sensitive', true);
    }

    /**
     * Get the titular (holder) associated with this document
     * Returns the appropriate model based on which titular field is set
     */
    public function getTitular()
    {
        if ($this->account_holder_id) {
            return $this->accountHolder;
        }
        if ($this->policyholder_id) {
            return $this->policyholder;
        }
        if ($this->insured_person_id) {
            return $this->insuredPerson;
        }
        return null;
    }

    /**
     * Get the titular type (account_holder, policyholder, or insured_person)
     */
    public function getTitularType()
    {
        if ($this->account_holder_id) {
            return 'account_holder';
        }
        if ($this->policyholder_id) {
            return 'policyholder';
        }
        if ($this->insured_person_id) {
            return 'insured_person';
        }
        return null;
    }

    /**
     * Boot the model and add validation
     */
    protected static function boot()
    {
        parent::boot();

        static::saving(function ($document) {
            // Ensure only one titular type is set
            $titularCount = 0;
            if ($document->account_holder_id) $titularCount++;
            if ($document->policyholder_id) $titularCount++;
            if ($document->insured_person_id) $titularCount++;

            if ($titularCount > 1) {
                throw new \InvalidArgumentException('A document can only be associated with one titular type.');
            }
        });
    }
}
