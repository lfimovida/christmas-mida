<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class House extends Model
{
    use HasFactory, SoftDeletes;
    
    protected $fillable = [
        'title', 'listing_type', 'location', 'city', 'district',
        'property_type', 'price', 'bedrooms', 'bathrooms', 'area',
        'lot_size', 'year_built', 'energy_rating', 'description',
        'location_description', 'is_highlighted', 'highlight_message',
        'is_active', 'agent_id', 'agent_photo', 'agent_name',
        'agent_rating', 'agent_max_rating', 'latitude', 'longitude',
        'status', 'pending_changes', 'private_notes'
    ];
    
    protected $casts = [
        'price' => 'decimal:2',
        'area' => 'decimal:2',
        'lot_size' => 'decimal:2',
        'latitude' => 'decimal:8',
        'longitude' => 'decimal:8',
        'agent_rating' => 'decimal:1',
        'is_highlighted' => 'boolean',
        'is_active' => 'boolean',
        'year_built' => 'integer',
        'bedrooms' => 'integer',
        'bathrooms' => 'integer',
        'pending_changes' => 'array',
    ];
    
    // Relationships
    public function agent()
    {
        return $this->belongsTo(User::class, 'agent_id');
    }
    
    public function images()
    {
        return $this->hasMany(HouseImage::class)->orderBy('order');
    }
    
    public function leads()
    {
        return $this->hasMany(RealEstateLead::class);
    }
    
    public function documents()
    {
        return $this->hasMany(Document::class)->orderBy('created_at', 'desc');
    }
    
    public function publicDocuments()
    {
        return $this->hasMany(Document::class)->where('is_public', true)->orderBy('created_at', 'desc');
    }
    
    // Accessors
    public function getFormattedPriceAttribute()
    {
        return number_format($this->price, 0, ',', '.') . '€';
    }
    
    public function getFormattedAreaAttribute()
    {
        return number_format($this->area, 0, ',', '.') . ' m²';
    }
    
    public function getFormattedLotSizeAttribute()
    {
        return $this->lot_size ? number_format($this->lot_size, 0, ',', '.') . ' m²' : null;
    }
    
    // Scopes
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
    
    public function scopeHighlighted($query)
    {
        return $query->where('is_highlighted', true);
    }
    
    public function scopePending($query)
    {
        return $query->where('status', 'pending');
    }
    
    public function scopeApproved($query)
    {
        return $query->where('status', 'approved');
    }
    
    public function hasPendingChanges()
    {
        return !empty($this->pending_changes);
    }
}
