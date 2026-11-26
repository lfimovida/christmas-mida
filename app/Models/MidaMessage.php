<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MidaMessage extends Model
{
    use HasFactory;

    // Response-only action: replaying history must never trigger navigation again.
    public ?array $navigation = null;

    // LF-1737 — nomes dos convidados desta resposta (evento SSE `guest`); só na resposta, nunca persistido.
    public array $guests = [];

    // LF-1737 — o quadro de pontuação desta resposta (evento SSE `score`); só na resposta, nunca persistido.
    public ?array $scoreboard = null;

    protected $guarded = [];

    protected $hidden = ['content_format', 'tool_calls'];

    private bool $visibilityResolved = false;

    private ?string $visibleContent = null;

    /** Request-local view, never written back as persisted content. */
    public function resolveVisibleContent(?string $content): void
    {
        $this->visibleContent = $content;
        $this->visibilityResolved = true;
    }

    public function setRawAttributes(array $attributes, $sync = false)
    {
        $this->visibilityResolved = false;
        $this->visibleContent = null;

        return parent::setRawAttributes($attributes, $sync);
    }

    public function getContentAttribute(#[\SensitiveParameter] ?string $value): ?string
    {
        if (! $this->getKey()) {
            return $value;
        }
        $store = app(\App\Services\Mida\MidaFragmentStore::class);
        if (! $this->visibilityResolved || ! $store->isReadingMessage((int) $this->getKey())) {
            // A model cache is not a revocation fence. Refresh both legacy and
            // fragment bytes unless the caller is delivering a coordinated batch.
            $store->prepareMessages(new \Illuminate\Database\Eloquent\Collection([$this]));
        }

        $content = $this->visibleContent;
        // Decorate only after the existing visibility fence. Old email replies
        // retain this server-owned footer; do not rewrite historical bytes or
        // infer that user messages or removed content are generated summaries.
        if ($this->role === 'assistant' && is_string($content)
            && str_contains($content, "\n\nFontes consultadas: ")
            && str_contains($content, \App\Services\Mida\MidaChatService::EMAIL_CONTEXT_NOTICE)) {
            return \App\Support\EmailSummaryFidelity::label($content);
        }

        return $content;
    }

    protected $casts = [
        'tool_calls' => 'array',
        'tokens_used' => 'integer',
    ];

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(MidaConversation::class, 'conversation_id');
    }
}
