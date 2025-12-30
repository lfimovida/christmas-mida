<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class RealEstateLead extends Model
{
    use HasFactory;
    
    protected $fillable = [
        'house_id',
        'agent_id',
        'assigned_id',
        'source',
        'ip_address',
        'user_agent',
        'name',
        'email',
        'phone',
        'inquiry_date',
        'status',
        'notes',
        'follow_up_date',
    ];
    
    protected $casts = [
        'inquiry_date' => 'date',
        'follow_up_date' => 'date',
    ];
    
    // Relationships
    public function house()
    {
        return $this->belongsTo(House::class);
    }
    
    public function agent()
    {
        return $this->belongsTo(User::class, 'agent_id');
    }
    
    public function assignedTo()
    {
        return $this->belongsTo(User::class, 'assigned_id');
    }
}
