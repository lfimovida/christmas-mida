<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Log;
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
     * Apagar no histórico: a linha é marcada apagada (soft delete) e fica sem
     * prompt, sem casa e, quando o disco os apagou, sem ficheiros. Fica o que a
     * quota e o teto do mês contam (formato, variações, imagens guardadas,
     * custo estimado, estado, data): apagar não devolve imagens nem dinheiro.
     * O marketing-studio:purge leva a linha de vez ao fim da retenção.
     *
     * Corridas (revisões do #795). Esta instância pode ter sido lida antes de a
     * geração acabar, com `files` ainda vazio, e pode haver outro DELETE ao
     * mesmo tempo. Por isso:
     *   1. marca-se a linha apagada com UM UPDATE condicional (`deleted_at IS
     *      NULL`). Daqui em diante nem o manifesto nem a conclusão da geração
     *      (ambos exigem `deleted_at IS NULL`) lhe tocam, e a geração apaga o
     *      que escreveu (MarketingStudioService::generate);
     *   2. relê-se a linha DEPOIS de marcada e apagam-se os ficheiros que ela
     *      nomeia agora.
     * Cada passo é uma instrução só, atómica em InnoDB e em MyISAM (o DEV tem
     * tabelas MyISAM, sem transações): não depende de lockForUpdate.
     *
     * Um apagamento nunca se desfaz. Se o disco recusar (CLAUDE.md: lê-se o
     * retorno), a linha fica apagada com o manifesto `files` intacto, fica um
     * aviso no log, e o marketing-studio:purge varre a pasta no dia seguinte.
     * Repor `deleted_at` ressuscitava um pedido que outro DELETE já tinha
     * acabado de apagar.
     */
    public function deleteWithFiles(): bool
    {
        $key = $this->getKey();
        static::query()->whereKey($key)->update([$this->getDeletedAtColumn() => $this->freshTimestamp()]);
        static::withTrashed()->whereKey($key)->update(['prompt' => '', 'house_id' => null, 'error_message' => null]);

        $fresh = static::withTrashed()->find($key);
        if (! $fresh) {
            return true;
        }

        if ($fresh->deleteFiles()) {
            static::withTrashed()->whereKey($key)->update(['files' => null]);
        } else {
            Log::warning('Marketing studio: files left for marketing-studio:purge after a delete', ['id' => $key]);
        }

        $this->setRawAttributes(static::withTrashed()->findOrFail($key)->getAttributes(), true);

        return true;
    }

    /** Retenção (purge): os ficheiros e a linha, de vez. */
    public function forceDeleteWithFiles(): bool
    {
        return $this->deleteFiles() && (bool) $this->forceDelete();
    }

    /**
     * Apagar a conta (User::deleting): as linhas e os ficheiros da pessoa, sem
     * depender da FK em cascata — no DEV a tabela pode ser MyISAM, onde a
     * cascata não existe (CLAUDE.md). As linhas saem mesmo que o disco recuse:
     * o texto não fica para trás, e a pasta sem linha é apagada pelo purge.
     */
    public static function purgeForUser(int $userId): void
    {
        $disk = Storage::disk(self::DISK);

        static::withTrashed()->where('user_id', $userId)->orderBy('id')->each(function (self $row) {
            if (! $row->deleteFiles()) {
                Log::warning('Marketing studio: files left for marketing-studio:purge after an account deletion', ['id' => $row->getKey()]);
            }
            $row->forceDelete();
        });

        $folder = 'marketing-studio/'.$userId;
        if ($disk->exists($folder) && ! $disk->deleteDirectory($folder)) {
            Log::warning('Marketing studio: folder left for marketing-studio:purge after an account deletion', ['user_id' => $userId]);
        }
    }

    public function deleteFiles(): bool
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
