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
        if ($this->visibilityResolved) {
            return $this->visibleContent;
        }
        if (($this->attributes['content_format'] ?? 'legacy') !== 'fragments') {
            $emailDependencies = $this->tool_calls['email_dependencies'] ?? [];
            $emailProcesses = $this->tool_calls['email_processes'] ?? [];
            if ($emailDependencies !== [] || $emailProcesses !== []) {
                $ownerId = $this->conversation()->value('user_id');
                $owner = $ownerId ? User::find($ownerId) : null;
                $service = app(\App\Services\Mida\MidaEmailContext::class);
                if (! $owner || ! $service->valid($owner, $emailDependencies)
                    || collect($emailProcesses)->contains(fn ($id) => ! $service->canRead($owner, (int) $id))) {
                    \Illuminate\Support\Facades\DB::table('mida_messages')->where('id', $this->getKey())->update(['content' => 'Removido']);

                    return 'Removido';
                }
            }
            $versions = $this->tool_calls['memory_versions'] ?? [];
            if ($this->getKey() && ! app(\App\Services\Mida\MidaFragmentStore::class)->legacyVisible((int) $this->getKey(), $versions)) {
                return 'Removido';
            }

            return $value;
        }

        return app(\App\Services\Mida\MidaFragmentStore::class)->rendered((int) $this->getKey()) ?: 'Removido';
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
