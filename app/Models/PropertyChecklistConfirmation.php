<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A L&F confirmou a checklist de documentos do imóvel (LF-100242).
 *
 * Existe porque o aviso «lista inicial, a confirmar pelo Francisco» não se
 * podia calar de outra maneira. Comparar a lista com a que semeámos responde a
 * «é igual à nossa sugestão?», não a «já foi confirmada?» — e se a resposta do
 * Francisco for *«são esses seis, exactamente»*, as duas perguntas dão
 * respostas opostas e não havia forma de calar o aviso sem estragar a lista.
 *
 * Uma vez confirmada, fica confirmada: editar a lista depois disso é a L&F a
 * mexer no que é dela, e não nós a fazer passar uma sugestão nossa por decisão
 * deles — que é o que o aviso existia para evitar.
 */
class PropertyChecklistConfirmation extends Model
{
    protected $guarded = [];

    protected $casts = [
        'confirmed_at' => 'datetime',
        'confirmed_by' => 'integer',
    ];

    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    /** A confirmação que vale: a mais recente. Null = nunca foi confirmada. */
    public static function current(): ?self
    {
        return self::with('confirmer')->latest('confirmed_at')->latest('id')->first();
    }

    public static function isConfirmed(): bool
    {
        return self::query()->exists();
    }

    /**
     * Mostra-se o aviso «lista inicial, a confirmar»?
     *
     * Só quando as DUAS coisas forem verdade: a L&F nunca a confirmou **e** a
     * lista continua a ser exactamente a que semeámos. Se já lhe mexeram, a
     * lista deixou de ser sugestão nossa mesmo sem confirmação formal; se a
     * confirmaram, deixou de o ser mesmo estando igual.
     */
    public static function shouldWarnInitialList(): bool
    {
        return ! self::isConfirmed() && PropertyRequiredDocument::listIsUntouched();
    }
}
