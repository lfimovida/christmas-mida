<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Parceiro(a) de Negócio — contacto reutilizável ("memória de contactos", como
 * os BankContact), NÃO um utilizador da plataforma (decisão da reunião de
 * 13/08): sem login, sem papel, sem acesso. Um contacto pode estar associado a
 * vários processos (proposals.business_partner_id) e serve de destinatário
 * (email) das mensagens do canal do processo. Chave natural: email
 * (updateOrCreate reutiliza o contacto em vez de o duplicar).
 */
class BusinessPartner extends Model
{
    protected $guarded = [];

    public function proposals()
    {
        return $this->hasMany(Proposal::class, 'business_partner_id');
    }
}
