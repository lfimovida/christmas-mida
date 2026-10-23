<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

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
            if (\Illuminate\Support\Facades\Schema::hasTable('mida_message_fragments')) {
                if (\Illuminate\Support\Facades\Schema::hasTable('mida_email_fragment_sources')) {
                    DB::table('mida_email_fragment_sources')->whereIn('fragment_id', DB::table('mida_message_fragments')->whereIn('message_id', $conversation->messages()->pluck('id'))->select('id'))->delete();
                }
                DB::table('mida_message_fragments')->whereIn('message_id', $conversation->messages()->pluck('id'))->delete();
            }
            // As ligações mensagem→processo (LF-100199) também não têm cascata:
            // a tabela não pode ter chave estrangeira para uma `mida_messages` MyISAM.
            DB::table('mida_message_proposals')
                ->whereIn('mida_message_id', $conversation->messages()->pluck('id'))
                ->delete();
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
