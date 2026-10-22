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

    /** Historical titles can contain the same unproven private text as messages. */
    public function getTitleAttribute(?string $value): ?string
    {
        if (! $this->getKey() || in_array($value, ['Nova conversa', 'New Conversation', 'Consulta de processos', 'Removido'], true)) {
            return $value;
        }
        $messages = DB::table('mida_messages')->where('conversation_id', $this->id);
        $unproven = (clone $messages)->where(function ($query) {
            $query->whereNull('tool_calls')->orWhereJsonDoesntContainKey('tool_calls->memory_ids')
                ->orWhereJsonLength('tool_calls->memory_ids', '>', 0)
                ->orWhereJsonLength('tool_calls->tool_evidence', '>', 0);
        })->exists();
        $private = DB::table('mida_message_proposals')->whereIn('mida_message_id', (clone $messages)->select('id'))->exists();

        return $unproven || $private || ! $messages->exists() ? 'Conversa MIDA' : $value;
    }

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
            // Opaque legacy preferences have no trustworthy conversation anchor.
            // They must not outlive a user's explicit conversation erasure. New
            // validated preferences retain their existing remember/forget policy.
            if (\Illuminate\Support\Facades\Schema::hasTable('mida_memory_lifecycles')) {
                app(\App\Services\Mida\MidaFragmentStore::class)->purgeQuarantinedMemories((int) $conversation->user_id);
            }
            if (\Illuminate\Support\Facades\Schema::hasTable('mida_message_fragments')) {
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
