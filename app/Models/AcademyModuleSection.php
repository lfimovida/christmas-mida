<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Secção de um módulo da Academia (LF-271). Agrupa vídeos ordenados dentro de
 * um módulo — reflecte a barra lateral "Conteúdo da Formação" do XD.
 */
class AcademyModuleSection extends Model
{
    use HasFactory;

    protected $fillable = [
        'module_id',
        'titulo',
        'ordem',
    ];

    protected $casts = [
        'ordem' => 'integer',
    ];

    public function module()
    {
        return $this->belongsTo(AcademyModule::class, 'module_id');
    }

    public function videos()
    {
        return $this->hasMany(AcademyModuleVideo::class, 'section_id')->orderBy('ordem');
    }
}
