<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * LF-1558 — um pedido do Estúdio de Marketing e o seu resultado.
 *
 * `files` são caminhos relativos no disco privado (marketing-studio/{user}/{id}/…),
 * nunca URLs: o descarregar passa pelo controlador, que confirma o dono.
 */
class MarketingStudioGeneration extends Model
{
    public const DISK = 'private';

    public const STATUS_PENDING = 'pending';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    /** formato => [rótulo, tamanho pedido ao modelo, proporção final largura/altura] */
    public const FORMATS = [
        'post' => ['label' => 'Post 1:1', 'size' => '1024x1024', 'ratio' => 1.0],
        'story' => ['label' => 'Story 9:16', 'size' => '1024x1536', 'ratio' => 9 / 16],
        'flyer' => ['label' => 'Flyer A4 (vertical)', 'size' => '1024x1536', 'ratio' => 210 / 297],
    ];

    protected $fillable = [
        'user_id', 'house_id', 'format', 'prompt', 'include_mida', 'variations', 'model',
        'status', 'generation', 'started_at', 'completed_at', 'error_message',
        'estimated_cost_eur', 'files',
    ];

    protected $casts = [
        'include_mida' => 'boolean',
        'variations' => 'integer',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'estimated_cost_eur' => 'float',
        'files' => 'array',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function house(): BelongsTo
    {
        return $this->belongsTo(House::class)->withTrashed();
    }

    public function directory(): string
    {
        return 'marketing-studio/'.$this->user_id.'/'.$this->id;
    }

    /**
     * Apaga os ficheiros e, só se TODOS saíram, a linha. Um disco que não
     * apaga não lança exceção (CLAUDE.md): lê-se o retorno, e uma falha deixa
     * a linha — e o pedido de apagar pode repetir-se — em vez de um ficheiro
     * órfão sem registo.
     */
    public function deleteWithFiles(): bool
    {
        $disk = Storage::disk(self::DISK);

        foreach ((array) $this->files as $path) {
            if ($disk->exists($path) && ! $disk->delete($path)) {
                return false;
            }
        }

        if ($disk->exists($this->directory()) && $disk->allFiles($this->directory()) === []) {
            $disk->deleteDirectory($this->directory());
        }

        return (bool) $this->delete();
    }
}
