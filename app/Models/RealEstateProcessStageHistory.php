<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Auditoria de etapa do processo de imobiliário: quem, quando, de → para —
 * e, desde a LF-100242, **se foi pessoa ou máquina** (`trigger_type`).
 *
 * A distinção não é decorativa: com o funil a avançar sozinho até ao marketing
 * (RealEstateStageAutoAdvance), um histórico que não diga quem mexeu deixa de
 * ser depurável. `user_id` null com `trigger_type = 'auto'` é o automatismo;
 * `user_id` null com `trigger_type = 'manual'` é o proprietário na página
 * pública do RGPD.
 */
class RealEstateProcessStageHistory extends Model
{
    protected $guarded = [];

    public function isAutomatic(): bool
    {
        return $this->trigger_type === 'auto';
    }

    public function process(): BelongsTo
    {
        return $this->belongsTo(RealEstateProcess::class, 'real_estate_process_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
