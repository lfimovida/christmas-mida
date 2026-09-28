<?php

namespace App\Http\Controllers;

use App\Models\AcademyModule;
use App\Models\AcademyModuleVideo;
use App\Models\AcademyTrainee;
use App\Models\AcademyVideoFeedback;
use App\Models\AcademyVideoNote;
use App\Models\AcademyVideoQuestion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

/**
 * Área do Formando — interações da página da Formação (LF-100057): Q&A por
 * vídeo (pergunta do formando + resposta do formador/Diretor da Academia),
 * Observações privadas e Feedback (1-5 estrelas) por vídeo.
 *
 * A página em si ("A Minha Formação", XD "Formando - Detalhe do Vídeo") é
 * servida por AcademyTraineeModulesController::show — o dono das mecânicas
 * no-skip/gating (LF-271) — que embute os payloads deste controller.
 */
class AcademyTraineeFormacaoController extends Controller
{
    /**
     * Papéis que podem responder às perguntas dos formandos no Q&A.
     */
    public const REPLY_ROLES = ['Trainer', 'AcademyDirector', 'CEO', 'SuperAdmin'];

    /**
     * Q&A de um vídeo: perguntas (parent null) com respostas, para o separador
     * "Perguntas e Respostas". Visível a todos os formandos — é o Q&A
     * partilhado da formação.
     */
    public static function qaPayloadFor(int $videoId)
    {
        return AcademyVideoQuestion::where('video_id', $videoId)
            ->whereNull('parent_id')
            ->with(['user:id,name', 'replies.user:id,name', 'replies.user.roles'])
            ->orderByDesc('created_at')
            ->get()
            ->map(fn ($q) => [
                'id' => $q->id,
                'body' => $q->body,
                'author' => $q->user?->name,
                'is_mine' => $q->user_id === Auth::id(),
                'created_at' => $q->created_at?->toISOString(),
                'replies' => $q->replies->map(fn ($r) => [
                    'id' => $r->id,
                    'body' => $r->body,
                    'author' => $r->user?->name,
                    'author_role' => self::replyAuthorRoleLabel($r->user),
                    'created_at' => $r->created_at?->toISOString(),
                ])->values(),
            ])->values();
    }

    /**
     * O formando coloca uma pergunta sobre um vídeo da sua formação.
     */
    public function storeQuestion(Request $request, $videoId)
    {
        $user = Auth::user();
        $video = $this->videoForTraineeOrFail($user->id, $videoId);

        $validated = $request->validate([
            'body' => 'required|string|max:2000',
        ], [
            'body.required' => 'Escreve a tua pergunta.',
            'body.max' => 'A pergunta não pode ter mais de 2000 caracteres.',
        ]);

        AcademyVideoQuestion::create([
            'video_id' => $video->id,
            'user_id' => $user->id,
            'body' => $validated['body'],
        ]);

        return back(303)->with('success', 'Pergunta enviada.');
    }

    /**
     * Formador / Diretor da Academia responde a uma pergunta.
     */
    public function storeReply(Request $request, $questionId)
    {
        $user = Auth::user();
        if (!$user->hasAnyRole(self::REPLY_ROLES)) {
            abort(403);
        }

        $question = AcademyVideoQuestion::whereNull('parent_id')->findOrFail($questionId);

        $validated = $request->validate([
            'body' => 'required|string|max:2000',
        ], [
            'body.required' => 'Escreve a resposta.',
            'body.max' => 'A resposta não pode ter mais de 2000 caracteres.',
        ]);

        AcademyVideoQuestion::create([
            'video_id' => $question->video_id,
            'user_id' => $user->id,
            'parent_id' => $question->id,
            'body' => $validated['body'],
        ]);

        return back(303)->with('success', 'Resposta enviada.');
    }

    /**
     * Guarda (upsert) a observação privada do formando sobre um vídeo.
     * Enviar vazio apaga a nota.
     */
    public function saveNote(Request $request, $videoId)
    {
        $user = Auth::user();
        $video = $this->videoForTraineeOrFail($user->id, $videoId);

        $validated = $request->validate([
            'body' => 'nullable|string|max:5000',
        ]);

        $body = trim((string) ($validated['body'] ?? ''));

        if ($body === '') {
            AcademyVideoNote::where('user_id', $user->id)->where('video_id', $video->id)->delete();
            return back(303)->with('success', 'Observação removida.');
        }

        AcademyVideoNote::updateOrCreate(
            ['user_id' => $user->id, 'video_id' => $video->id],
            ['body' => $body]
        );

        return back(303)->with('success', 'Observação guardada.');
    }

    /**
     * Guarda (upsert) o feedback do formando (1-5 estrelas + comentário).
     */
    public function saveFeedback(Request $request, $videoId)
    {
        $user = Auth::user();
        $video = $this->videoForTraineeOrFail($user->id, $videoId);

        $validated = $request->validate([
            'rating' => 'required|integer|min:1|max:5',
            'comment' => 'nullable|string|max:2000',
        ], [
            'rating.required' => 'Escolhe uma classificação de 1 a 5.',
        ]);

        AcademyVideoFeedback::updateOrCreate(
            ['user_id' => $user->id, 'video_id' => $video->id],
            ['rating' => $validated['rating'], 'comment' => $validated['comment'] ?? null]
        );

        return back(303)->with('success', 'Feedback enviado. Obrigado!');
    }

    /**
     * Página (formador/DA) com as perguntas dos formandos e formulário de
     * resposta — sem isto as respostas não teriam onde acontecer.
     */
    public function questionsIndex()
    {
        $questions = AcademyVideoQuestion::whereNull('parent_id')
            ->with(['user:id,name', 'replies.user:id,name', 'replies.user.roles', 'video.module:id,nome'])
            ->orderByDesc('created_at')
            ->get()
            ->map(fn ($q) => [
                'id' => $q->id,
                'body' => $q->body,
                'author' => $q->user?->name,
                'created_at' => $q->created_at?->toISOString(),
                'video' => $q->video ? ($q->video->titulo ?: $q->video->original_name) : null,
                'module' => $q->video?->module?->nome,
                'replies' => $q->replies->map(fn ($r) => [
                    'id' => $r->id,
                    'body' => $r->body,
                    'author' => $r->user?->name,
                    'author_role' => self::replyAuthorRoleLabel($r->user),
                    'created_at' => $r->created_at?->toISOString(),
                ])->values(),
            ])->values();

        return Inertia::render('Academy/VideoQuestions', [
            'questions' => $questions,
        ]);
    }

    /**
     * Etiqueta (PT) do papel de quem responde a uma pergunta. As respostas
     * podem vir de Formador, Diretor da Academia, CEO ou Administrador — por
     * ordem de precedência quando o utilizador tem mais do que um papel.
     */
    private static function replyAuthorRoleLabel($user): ?string
    {
        if (!$user) {
            return null;
        }

        $labels = [
            'AcademyDirector' => 'Diretor da Academia',
            'Trainer' => 'Formador',
            'CEO' => 'CEO',
            'SuperAdmin' => 'Administrador',
        ];

        foreach ($labels as $role => $label) {
            if ($user->hasRole($role)) {
                return $label;
            }
        }

        return null;
    }

    /**
     * Garante que o vídeo pertence à formação do formando autenticado (módulo
     * ativo do seu tipo) E que já está DESBLOQUEADO para ele, antes de aceitar
     * perguntas/notas/feedback.
     *
     * O gate de desbloqueio é o mesmo do progresso/conclusão
     * (AcademyTraineeModulesController::videoUnlockedForUser) — sem ele, um
     * formando podia colocar perguntas ou deixar feedback sobre vídeos que a
     * página nem sequer o deixa abrir.
     */
    private function videoForTraineeOrFail(int $userId, $videoId): AcademyModuleVideo
    {
        $trainee = AcademyTrainee::where('user_id', $userId)->with('candidate')->first();
        if (!$trainee) {
            abort(403);
        }

        $video = AcademyModuleVideo::with('module')->findOrFail($videoId);

        $tipo = AcademyModule::tipoForCargo($trainee->candidate?->cargo_pretendido);
        $moduleOk = $video->module
            && $video->module->is_active
            && ($tipo === null || $video->module->tipo === $tipo);

        if (!$moduleOk) {
            abort(403);
        }

        if (!AcademyTraineeModulesController::videoUnlockedForUser($video, $userId)) {
            abort(403, 'Este vídeo ainda está bloqueado.');
        }

        return $video;
    }
}
