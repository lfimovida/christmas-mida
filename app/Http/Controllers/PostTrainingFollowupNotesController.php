<?php

namespace App\Http\Controllers;

use App\Models\PostTrainingNote;
use App\Models\PostTrainingFormSubmission;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class PostTrainingFollowupNotesController extends Controller
{
    /**
     * Check if user has access (has AcademyDirector or MarketingDirector role)
     */
    private function checkUserAccess(): void
    {
        $user = Auth::user();
        
        // Check if user has any of the required roles
        if (!$user->hasAnyRole(['AcademyDirector', 'MarketingDirector'])) {
            abort(403, 'Acesso negado. Apenas Diretores de Academia ou Marketing podem aceder.');
        }
    }

    /**
     * Get the allowed question set type based on user role
     */
    private function getAllowedType(): string
    {
        $user = Auth::user();
        if ($user->hasRole('AcademyDirector')) {
            return 'academy';
        } elseif ($user->hasRole('MarketingDirector')) {
            return 'marketing';
        }
        
        abort(403, 'Acesso negado.');
    }

    /**
     * Store a new note
     */
    public function store(Request $request)
    {
        $this->checkUserAccess();
        $allowedType = $this->getAllowedType();
        
        $validated = $request->validate([
            'submission_id' => 'required|exists:post_training_form_submissions,id',
            'note' => 'required|string|max:5000',
        ]);

        // Verify submission belongs to director's type
        $submission = PostTrainingFormSubmission::with('version.questionSet')
            ->findOrFail($validated['submission_id']);
        
        if ($submission->version->questionSet->type !== $allowedType) {
            abort(403, 'Acesso negado a esta submissão.');
        }

        $note = PostTrainingNote::create([
            'submission_id' => $validated['submission_id'],
            'user_id' => Auth::id(),
            'note' => $validated['note'],
        ]);

        $note->load('user');

        return redirect()->back()
            ->with('success', 'Nota adicionada com sucesso.');
    }

    /**
     * Update a note
     */
    public function update(Request $request, $id)
    {
        $this->checkUserAccess();
        $allowedType = $this->getAllowedType();
        
        $note = PostTrainingNote::with('submission.version.questionSet')
            ->findOrFail($id);

        // Verify submission belongs to director's type
        if ($note->submission->version->questionSet->type !== $allowedType) {
            abort(403, 'Acesso negado a esta nota.');
        }

        // Verify user owns the note
        if ($note->user_id !== Auth::id()) {
            abort(403, 'Apenas pode editar as suas próprias notas.');
        }

        $validated = $request->validate([
            'note' => 'required|string|max:5000',
        ]);

        $note->update([
            'note' => $validated['note'],
        ]);

        return redirect()->back()
            ->with('success', 'Nota atualizada com sucesso.');
    }

    /**
     * Delete a note
     */
    public function destroy($id)
    {
        $this->checkUserAccess();
        $allowedType = $this->getAllowedType();
        
        $note = PostTrainingNote::with('submission.version.questionSet')
            ->findOrFail($id);

        // Verify submission belongs to director's type
        if ($note->submission->version->questionSet->type !== $allowedType) {
            abort(403, 'Acesso negado a esta nota.');
        }

        // Verify user owns the note
        if ($note->user_id !== Auth::id()) {
            abort(403, 'Apenas pode eliminar as suas próprias notas.');
        }

        $note->delete();

        return redirect()->back()
            ->with('success', 'Nota eliminada com sucesso.');
    }
}
