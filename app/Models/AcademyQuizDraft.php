<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class AcademyQuizDraft extends Model
{
    use HasFactory;

    protected $fillable = [
        'formador_id',
        'module_id',
        'titulo',
        'descricao',
        'pontuacao_maxima',
        'last_edited_at',
    ];

    protected $casts = [
        'pontuacao_maxima' => 'decimal:2',
        'last_edited_at' => 'datetime',
    ];

    public function trainer()
    {
        return $this->belongsTo(AcademyTrainer::class, 'formador_id');
    }

    public function module()
    {
        return $this->belongsTo(AcademyModule::class, 'module_id');
    }

    public function sections()
    {
        return $this->hasMany(AcademyQuizDraftSection::class, 'draft_id')->orderBy('ordem');
    }

    public function questions()
    {
        return $this->hasMany(AcademyQuizDraftQuestion::class, 'draft_id')->orderBy('ordem');
    }

    /**
     * Convert this draft to a final quiz
     */
    public function convertToFinalQuiz()
    {
        // Eager-load the nested relations up front. The app runs with
        // Model::preventLazyLoading() in non-production, so iterating these
        // relations lazily (e.g. $draftQuestion->options) throws a
        // LazyLoadingViolationException → 500 mid-conversion.
        $this->loadMissing(['sections', 'questions.options']);

        // Wrap the whole conversion in a transaction so a failure never leaves
        // a half-built quiz behind (and the draft is only removed on success).
        return DB::transaction(function () {
            // Create the final quiz
            $quiz = AcademyQuiz::create([
                'module_id' => $this->module_id,
                'formador_id' => $this->formador_id,
                'titulo' => $this->titulo,
                'descricao' => $this->descricao,
                'pontuacao_maxima' => $this->pontuacao_maxima,
                'is_active' => true,
            ]);

            // Map section IDs
            $sectionMap = [];
            foreach ($this->sections as $draftSection) {
                $section = $quiz->sections()->create([
                    'titulo' => $draftSection->titulo,
                    'descricao' => $draftSection->descricao,
                    'ordem' => $draftSection->ordem,
                ]);
                $sectionMap[$draftSection->id] = $section->id;
            }

            // Map question and option IDs
            foreach ($this->questions as $draftQuestion) {
                $question = $quiz->questions()->create([
                    'pergunta' => $draftQuestion->pergunta,
                    'tipo' => $draftQuestion->tipo,
                    'pontuacao' => $draftQuestion->pontuacao,
                    'ordem' => $draftQuestion->ordem,
                    'section_id' => $sectionMap[$draftQuestion->draft_section_id] ?? null,
                ]);

                // Create options
                foreach ($draftQuestion->options as $draftOption) {
                    $question->options()->create([
                        'opcao' => $draftOption->opcao ?? '',
                        'is_correct' => $draftOption->is_correct,
                        'is_other_option' => $draftOption->is_other_option,
                        'ordem' => $draftOption->ordem,
                    ]);
                }
            }

            // Delete the draft
            $this->delete();

            return $quiz;
        });
    }
}
