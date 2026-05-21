<?php

namespace App\Http\Controllers;

use App\Models\PostTrainingNote;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class PostTrainingFollowupNotesController extends Controller
{
    /**
     * Notes are write-only operations — restricted to admin roles even though
     * the parent route group also lets viewers in for the read endpoints.
     */
    private function checkAdminAccess(): void
    {
        $user = Auth::user();

        if (!$user->hasAnyRole(['CEO', 'SuperAdmin', 'AcademyDirector'])) {
            abort(403, 'Acesso negado. Apenas CEO, SuperAdmin ou Diretor de Academia podem aceder.');
        }
    }

    /**
     * Store a new note
     */
    public function store(Request $request)
    {
        $this->checkAdminAccess();

        $validated = $request->validate([
            'submission_id' => 'required|exists:post_training_form_submissions,id',
            'note' => 'required|string|max:5000',
        ]);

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
        $this->checkAdminAccess();

        $note = PostTrainingNote::findOrFail($id);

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
        $this->checkAdminAccess();

        $note = PostTrainingNote::findOrFail($id);

        // Verify user owns the note
        if ($note->user_id !== Auth::id()) {
            abort(403, 'Apenas pode eliminar as suas próprias notas.');
        }

        $note->delete();

        return redirect()->back()
            ->with('success', 'Nota eliminada com sucesso.');
    }
}
