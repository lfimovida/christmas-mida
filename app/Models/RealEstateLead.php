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

    /**
     * LF-100644, revisões #65/#80 — um pedido (linha de real_estate_leads) só é
     * da pessoa da lead com dois de email/telefone/nome iguais (um deles um
     * contacto, dos que contam: $email/$phone) e nenhum identificador preenchido
     * dos dois lados diferente. A ligação real_estate_lead_id não é prova: o
     * dedupe da captura liga a uma lead o pedido de outra pessoa que só partilha
     * um contacto. Usado no apagamento da lead e na retirada de consentimento.
     *
     * Revisão t3y 17/11 (#916):
     *  - $linked e o pedido não traz nome, email nem telefone (o pedido do
     *    tracker do site: só IP e user agent) → é da lead. O dedupe só liga por
     *    um contacto partilhado, por isso um pedido sem contactos ligado à lead
     *    foi criado com ela; ficava com o IP/UA para sempre.
     *  - o mesmo email E o mesmo telefone com um nome completado ou corrigido
     *    («Ana» / «Ana Silva»: as palavras de um contidas nas do outro) não é
     *    conflito. Um nome sem palavras em comum continua a ser.
     */
    public static function isPersonOfLead(object $row, Lead $lead, string $email, ?string $phone, bool $linked = false): bool
    {
        $name = fn ($value) => mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $value)));
        $rowEmail = mb_strtolower(trim((string) $row->email));
        $rowPhone = (string) Lead::normalisePhone($row->phone);
        if ($linked && $rowEmail === '' && $rowPhone === '' && $name($row->name) === '') {
            return true;
        }
        $pairs = [[mb_strtolower(trim((string) $lead->email)), $rowEmail], [(string) Lead::normalisePhone($lead->phone), $rowPhone], [$name($lead->name), $name($row->name)]];
        $emailHit = $email !== '' && $rowEmail === $email;
        $phoneHit = $phone && $rowPhone === $phone;
        $differs = fn ($p) => $p[0] !== '' && $p[1] !== '' && $p[0] !== $p[1];
        if ($differs($pairs[0]) || $differs($pairs[1])) {
            return false;
        }
        if ($differs($pairs[2]) && ! ($emailHit && $phoneHit && self::namesNest($pairs[2][0], $pairs[2][1]))) {
            return false;
        }
        $nameHit = $pairs[2][0] !== '' && $pairs[2][1] !== '';

        return ($emailHit || $phoneHit) && $emailHit + $phoneHit + $nameHit >= 2;
    }

    /**
     * As palavras de um nome todas contidas nas do outro («ana» ⊂ «ana silva»),
     * com o mesmo primeiro nome. Revisão 17/11 (#916): numa casa com o mesmo
     * email e telefone, «Silva» ⊂ «Maria Silva» pode ser outra pessoa; sem o
     * primeiro nome igual o pedido fica para confirmação.
     */
    private static function namesNest(string $a, string $b): bool
    {
        $wa = array_unique(explode(' ', $a));
        $wb = array_unique(explode(' ', $b));

        return $wa[0] === $wb[0] && (array_diff($wa, $wb) === [] || array_diff($wb, $wa) === []);
    }
}
