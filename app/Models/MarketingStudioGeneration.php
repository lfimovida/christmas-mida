<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

/**
 * LF-1558 — um pedido do Estúdio de Marketing e o seu resultado.
 *
 * `files` são caminhos relativos no disco privado (marketing-studio/{user}/{id}/…),
 * nunca URLs: o descarregar passa pelo controlador, que confirma o dono.
 */
class MarketingStudioGeneration extends Model
{
    use SoftDeletes;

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
        'estimated_cost_eur', 'files', 'images_count',
    ];

    protected $casts = [
        'include_mida' => 'boolean',
        'variations' => 'integer',
        'images_count' => 'integer',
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
     * Apagar no histórico: os ficheiros saem e, só se TODOS saíram, a linha
     * fica sem prompt, sem casa e sem ficheiros e é marcada apagada (soft
     * delete). Fica o que a quota e o teto do mês contam (formato, variações,
     * imagens guardadas, custo estimado, estado, data): apagar não devolve
     * imagens nem dinheiro. O marketing-studio:purge leva a linha de vez ao fim
     * da retenção.
     *
     * Corrida com uma geração pendente (revisão do #795): esta instância pode
     * ter sido lida antes de a geração acabar, com `files` ainda vazio. Por isso
     *   1. marca-se a linha apagada com UM UPDATE condicional (`deleted_at IS
     *      NULL`). Daqui em diante o UPDATE de conclusão da geração, que também
     *      exige `deleted_at IS NULL`, já não lhe toca e a geração apaga os
     *      ficheiros que acabou de escrever (MarketingStudioService::generate);
     *   2. relê-se a linha DEPOIS de marcada e apagam-se os ficheiros que ela
     *      nomeia agora — os de uma geração que acabou antes do passo 1.
     * Cada passo é uma instrução só, atómica em InnoDB e em MyISAM (o DEV tem
     * tabelas MyISAM, sem transações): não depende de lockForUpdate.
     *
     * Um disco que não apaga não lança exceção (CLAUDE.md): lê-se o retorno, e
     * uma falha volta a pôr a linha visível e intacta — o pedido de apagar pode
     * repetir-se.
     */
    public function deleteWithFiles(): bool
    {
        $deletedAt = $this->getDeletedAtColumn();
        $marked = static::query()->whereKey($this->getKey())->update([$deletedAt => $this->freshTimestamp()]);

        $fresh = static::withTrashed()->find($this->getKey());
        if (! $fresh) {
            return true;
        }
        if ($marked !== 1 && $fresh->files === null) {
            // Já apagada por outro pedido, que tratou dos ficheiros.
            $this->setRawAttributes($fresh->getAttributes(), true);

            return true;
        }

        if (! $fresh->deleteFiles()) {
            if ($marked === 1) {
                static::withTrashed()->whereKey($this->getKey())->update([$deletedAt => null]);
            }

            return false;
        }

        static::withTrashed()->whereKey($this->getKey())
            ->update(['prompt' => '', 'files' => null, 'house_id' => null, 'error_message' => null]);
        $this->setRawAttributes(static::withTrashed()->findOrFail($this->getKey())->getAttributes(), true);

        return true;
    }

    /** Retenção (purge): os ficheiros e a linha, de vez. */
    public function forceDeleteWithFiles(): bool
    {
        return $this->deleteFiles() && (bool) $this->forceDelete();
    }

    private function deleteFiles(): bool
    {
        $disk = Storage::disk(self::DISK);

        foreach ((array) $this->files as $path) {
            if ($disk->exists($path) && ! $disk->delete($path)) {
                return false;
            }
        }

        if ($disk->exists($this->directory()) && $disk->allFiles($this->directory()) === []
            && ! $disk->deleteDirectory($this->directory())) {
            return false;
        }

        return true;
    }
}
