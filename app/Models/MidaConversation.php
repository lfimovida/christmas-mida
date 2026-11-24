<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class MidaConversation extends Model
{
    use HasFactory;

    protected $guarded = [];

    // Runtime-only scope for scheduled retention. Explicit erasure keeps the
    // conservative owner-wide quarantine hook; expiry checks memories separately.
    public bool $purgeOwnerQuarantine = true;

    protected $hidden = ['title_has_messages', 'title_has_unproven', 'title_has_private'];

    /** The history list evaluates title provenance in one query, before serialization. */
    public function scopeWithTitleVisibility(Builder $query): Builder
    {
        return $query->withExists([
            'messages as title_has_messages',
            'messages as title_has_unproven' => fn ($messages) => $messages->where(function ($messages) {
                $messages->whereNull('tool_calls')->orWhereJsonDoesntContainKey('tool_calls->memory_ids')
                    ->orWhereJsonLength('tool_calls->memory_ids', '>', 0)
                    ->orWhereJsonLength('tool_calls->tool_evidence', '>', 0);
            }),
            'messages as title_has_private' => fn ($messages) => $messages->whereExists(fn ($links) => $links
                ->selectRaw('1')->from('mida_message_proposals')
                ->whereColumn('mida_message_proposals.mida_message_id', 'mida_messages.id')),
        ]);
    }

    /** Historical titles can contain the same unproven private text as messages. */
    public function getTitleAttribute(?string $value): ?string
    {
        if (! $this->getKey() || in_array($value, ['Nova conversa', 'New Conversation', 'Consulta de processos', 'Removido'], true)) {
            return $value;
        }
        if (array_key_exists('title_has_messages', $this->attributes)
            && array_key_exists('title_has_unproven', $this->attributes)
            && array_key_exists('title_has_private', $this->attributes)) {
            return $this->attributes['title_has_unproven'] || $this->attributes['title_has_private'] || ! $this->attributes['title_has_messages']
                ? 'Conversa MIDA' : $value;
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
            if ($conversation->purgeOwnerQuarantine && \Illuminate\Support\Facades\Schema::hasTable('mida_memory_lifecycles')) {
                app(\App\Services\Mida\MidaFragmentStore::class)->purgeQuarantinedMemories((int) $conversation->user_id);
            }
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
            // Write confirmations (MidaWriteGate) only make sense inside their
            // conversation; no foreign key either (MyISAM on dev).
            if (\Illuminate\Support\Facades\Schema::hasTable('mida_write_actions')) {
                app(\App\Services\Mida\MidaWriteGate::class)->deleteActions(
                    DB::table('mida_write_actions')->where('conversation_id', $conversation->id)->pluck('id')->all());
            }
            // LF-1661 — os anexos (ficheiro cifrado e texto extraído) saem com a
            // conversa, ficheiro primeiro; um delete que o disco recusou deixa a
            // linha sem nome nem texto para o mida:purge-attachments repetir.
            if (\Illuminate\Support\Facades\Schema::hasTable('mida_attachments')) {
                \App\Services\Mida\Attachments\MidaAttachmentStore::purgeForConversation((int) $conversation->id);
            }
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
