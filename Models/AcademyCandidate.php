<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AcademyCandidate extends Model
{
    use HasFactory;

    protected $fillable = [
        'nome_completo',
        'email',
        'contacto',
        'data_nascimento',
        'morada',
        'codigo_postal',
        'nif',
        'numero_cc',
        'validade_cc',
        'telemovel',
        'cargo_pretendido',
        'nome_de',
        'nome_ddj',
        'nome_coordenador',
        'localidade',
        'status',
    ];

    protected $casts = [
        'data_nascimento' => 'date',
        'validade_cc' => 'date',
    ];

    public function trainee()
    {
        return $this->hasOne(AcademyTrainee::class, 'candidate_id');
    }

    public function documents()
    {
        return $this->hasMany(Document::class, 'candidate_id');
    }

    public function emailHistory()
    {
        return $this->hasMany(AcademyEmailHistory::class, 'candidate_id');
    }

    public function register()
    {
        // Create user and trainee
        $user = User::create([
            'name' => $this->nome_completo,
            'email' => $this->email,
            'password' => \Hash::make(\Str::random(16)),
            'register_date' => now(),
        ]);

        $user->assignRole('Formando');

        $trainee = AcademyTrainee::create([
            'candidate_id' => $this->id,
            'user_id' => $user->id,
            'registration_date' => now(),
            'status' => 'registered',
        ]);

        $this->update(['status' => 'registered']);

        return $trainee;
    }

    public function reject()
    {
        $this->update(['status' => 'rejected']);
    }
}




