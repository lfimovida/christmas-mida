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

    /**
     * A lista toda, por extenso, na forma em que uma confirmação a congela.
     *
     * Uma função só, usada para gravar a confirmação **e** para a comparar
     * depois — se fossem duas, voltávamos ao problema que abriu o H2.
     */
    public static function snapshotTitles(): string
    {
        return PropertyRequiredDocument::orderBy('property_type')->orderBy('order')
            ->get()
            ->map(fn (PropertyRequiredDocument $row) => $row->property_type . ' · ' . $row->title)
            ->implode("\n");
    }

    /**
     * A lista de hoje ainda é a que foi confirmada?
     *
     * Interessa porque a frase «confirmada por X em Y» é sobre uma lista
     * concreta. Depois de alguém a editar, repeti-la é dizer uma coisa
     * verdadeira («X confirmou, em Y») sobre um estado que já não existe — o
     * mesmo género de frase certa-mas-enganadora que este trabalho todo andou a
     * apagar. O aviso «lista inicial» continua calado, e bem: a partir da
     * confirmação as edições são da L&F, não sugestões nossas.
     */
    public function matchesCurrentList(): bool
    {
        return (string) $this->confirmed_titles === self::snapshotTitles();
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
