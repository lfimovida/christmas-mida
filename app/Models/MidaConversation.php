<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MidaConversation extends Model
{
    use HasFactory;

    protected $guarded = [];

    /**
     * LF-1424 — apagar uma conversa apaga as mensagens dela, sem depender da
     * base de dados. A migração declara `cascadeOnDelete()`, mas em dev (dump
     * de produção) `mida_conversations` e `mida_messages` são MyISAM: não há
     * chave estrangeira nenhuma e a cascata não existe. O botão «Apagar» do
     * histórico escondia a conversa e deixava o texto todo — notas de processo
     * incluídas (LF-100199) — órfão na tabela.
     */
    protected static function booted(): void
    {
        static::deleting(function (MidaConversation $conversation): void {
            $conversation->messages()->delete();
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(MidaMessage::class, 'conversation_id');
    }
}
