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
    
    /**
     * Atributos ocultos na serialização (toArray/toJson, payloads Inertia e respostas API).
     *
     * `ip_address` e `user_agent` são dados pessoais de visitantes públicos, recolhidos
     * apenas para efeitos técnicos/antifraude. Nenhum ecrã os utiliza, por isso não devem
     * sair para o browser. Defesa em profundidade: os controladores devem, ainda assim,
     * projetar explicitamente as colunas necessárias.
     */
    protected $hidden = [
        'ip_address',
        'user_agent',
    ];

    protected $casts = [
        'inquiry_date' => 'date:Y-m-d',
        'follow_up_date' => 'date:Y-m-d',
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
