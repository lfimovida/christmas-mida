<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class RealEstateSetting extends Model
{
    use HasFactory;
    
    protected $fillable = ['is_simplified_mode', 'hero_text'];
    
    protected $casts = [
        'is_simplified_mode' => 'boolean',
    ];
    
    /**
     * Get the single settings instance (singleton pattern)
     */
    public static function getSettings()
    {
        return static::firstOrCreate(['id' => 1], [
            'is_simplified_mode' => true,
            'hero_text' => 'O Grupo L&F é o teu aliado',
        ]);
    }
}
