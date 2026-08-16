<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Dados do Gestor Responsável de um banco NUM processo específico (preenchidos à
 * mão na secção por baixo do mapa de simulações). Independentes do cadastro
 * global do banco (BankContact).
 */
class ProposalBankManager extends Model
{
    protected $guarded = [];

    public function proposal()
    {
        return $this->belongsTo(Proposal::class);
    }
}
