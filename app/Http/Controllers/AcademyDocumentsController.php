<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\User;
use App\Models\AcademyTrainee;
use App\Models\AcademyTrainer;
use App\Models\AcademyClass;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class AcademyDocumentsController extends Controller
{
    protected $categories = [
        'Formações',
        'Acompanhamento',
        'Diverso',
        'Campanhas Ativas',
        'Formulários',
        'Documento Orientador',
        'Diplomas',
    ];

    public function index(Request $request)
    {
        $query = Document::where('academy_specific', true)
            ->with(['creator', 'assignedUsers']);

        // Filter by category
        if ($request->has('category') && $request->category) {
            $query->where('category', $request->category);
        }

        // Filter by assigned role
        if ($request->has('assigned_role') && $request->assigned_role) {
            $query->where('assigned_role', $request->assigned_role);
        }

        // Filter by assigned user
        if ($request->has('assigned_user') && $request->assigned_user) {
            $query->whereHas('assignedUsers', function ($q) use ($request) {
                $q->where('users.id', $request->assigned_user);
            });
        }

        $documents = $query->orderBy('created_at', 'desc')->get();

        // Get trainees and trainers for user filter
        $academyUsers = $this->getAcademyUsers();

        return Inertia::render('Academy/Documents/Index', [
            'documents' => $documents,
            'categories' => $this->categories,
            'filters' => $request->only(['category', 'assigned_role', 'assigned_user']),
            'academyUsers' => $academyUsers,
        ]);
    }

    public function create()
    {
        $academyUsers = $this->getAcademyUsers();

        return Inertia::render('Academy/Documents/Create', [
            'categories' => $this->categories,
            'academyUsers' => $academyUsers,
        ]);
    }

    protected function getAcademyUsers()
    {
        $trainees = AcademyTrainee::with('user')->get()->map(function ($trainee) {
            return [
                'id' => $trainee->user_id,
                'name' => $trainee->user?->name ?? 'N/A',
                'type' => 'trainee',
            ];
        });

        $trainers = AcademyTrainer::with('user')->where('is_active', true)->get()->map(function ($trainer) {
            return [
                'id' => $trainer->user_id,
                'name' => $trainer->user?->name ?? 'N/A',
                'type' => 'trainer',
            ];
        });

        return $trainees->merge($trainers)->unique('id')->values();
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'file' => 'required|file|max:10240',
            'name' => 'nullable|string|max:255',
            'category' => 'required|in:Formações,Acompanhamento,Diverso,Campanhas Ativas,Formulários,Documento Orientador,Diplomas',
            'assigned_role' => 'nullable|string',
            'assigned_user_ids' => 'nullable|array',
            'assigned_user_ids.*' => 'exists:users,id',
            'document_type' => 'nullable|string',
        ]);

        $file = $request->file('file');
        $path = $file->store('academy/documents', 'public');
        $url = asset('storage/' . $path);

        $document = Document::create([
            'name' => $validated['name'] ?? $file->getClientOriginalName(),
            'path' => $path,
            'size' => $file->getSize(),
            'url' => $url,
            'is_public' => false,
            'academy_specific' => true,
            'category' => $validated['category'],
            'assigned_role' => $validated['assigned_role'] ?? null,
            'document_type' => $validated['document_type'] ?? null,
            'created_by' => Auth::id(),
        ]);

        // Assign to specific users if provided
        if (!empty($validated['assigned_user_ids'])) {
            $document->assignedUsers()->sync($validated['assigned_user_ids']);
        } elseif ($validated['assigned_role']) {
            // Otherwise assign to all users with the role
            $users = User::role($validated['assigned_role'])->get();
            $document->assignedUsers()->sync($users->pluck('id'));
        }

        return redirect()->route('academy.documents.index')->with('success', 'Documento carregado com sucesso.');
    }

    public function download($id)
    {
        $document = Document::findOrFail($id);

        if (!Storage::disk('public')->exists($document->path)) {
            abort(404, 'Documento não encontrado.');
        }

        return Storage::disk('public')->download($document->path, $document->name);
    }

    public function destroy($id)
    {
        $document = Document::where('academy_specific', true)->findOrFail($id);

        // Delete the file from storage
        if (Storage::disk('public')->exists($document->path)) {
            Storage::disk('public')->delete($document->path);
        }

        // Remove user associations
        $document->assignedUsers()->detach();

        // Delete the document record
        $document->delete();

        return redirect()->back()->with('success', 'Documento eliminado com sucesso.');
    }

    public function traineeDocuments()
    {
        $user = Auth::user();
        
        $documents = Document::where('academy_specific', true)
            ->where(function ($query) use ($user) {
                $query->where('assigned_role', 'Trainee')
                    ->orWhereHas('assignedUsers', function ($q) use ($user) {
                        $q->where('users.id', $user->id);
                    });
            })
            ->with(['creator'])
            ->orderBy('created_at', 'desc')
            ->get();

        return Inertia::render('Academy/Trainee/Documents', [
            'documents' => $documents,
        ]);
    }

    /**
     * Trainer index - shows documents for their classes
     */
    public function trainerIndex(Request $request)
    {
        $user = Auth::user();
        $trainer = AcademyTrainer::where('user_id', $user->id)->first();

        if (!$trainer) {
            return redirect()->route('homepage')->with('error', 'Não é formador.');
        }

        $trainerClassIds = AcademyClass::where('formador_id', $trainer->id)->pluck('id')->toArray();

        // Get trainees in trainer's classes
        $traineeUserIds = AcademyTrainee::whereHas('enrollments', function ($q) use ($trainerClassIds) {
            $q->whereIn('class_id', $trainerClassIds);
        })->pluck('user_id')->toArray();

        $query = Document::where('academy_specific', true)
            ->where(function ($q) use ($user, $traineeUserIds) {
                // Documents assigned to trainer or to trainees in their classes
                $q->whereHas('assignedUsers', function ($subQ) use ($user, $traineeUserIds) {
                    $subQ->whereIn('users.id', array_merge([$user->id], $traineeUserIds));
                })
                // Or documents for Trainer role
                ->orWhere('assigned_role', 'Trainer');
            })
            ->with(['creator', 'assignedUsers']);

        // Filter by category
        if ($request->has('category') && $request->category) {
            $query->where('category', $request->category);
        }

        $documents = $query->orderBy('created_at', 'desc')->get();

        // Get only trainees in their classes
        $academyUsers = AcademyTrainee::whereHas('enrollments', function ($q) use ($trainerClassIds) {
            $q->whereIn('class_id', $trainerClassIds);
        })->with('user')->get()->map(function ($trainee) {
            return [
                'id' => $trainee->user_id,
                'name' => $trainee->user?->name ?? 'N/A',
                'type' => 'trainee',
            ];
        })->values();

        return Inertia::render('Academy/Documents/Index', [
            'documents' => $documents,
            'categories' => $this->categories,
            'filters' => $request->only(['category']),
            'academyUsers' => $academyUsers,
            'isTrainer' => true,
        ]);
    }

    /**
     * Trainer create page
     */
    public function trainerCreate()
    {
        $user = Auth::user();
        $trainer = AcademyTrainer::where('user_id', $user->id)->first();

        if (!$trainer) {
            return redirect()->route('homepage')->with('error', 'Não é formador.');
        }

        $trainerClassIds = AcademyClass::where('formador_id', $trainer->id)->pluck('id')->toArray();

        $academyUsers = AcademyTrainee::whereHas('enrollments', function ($q) use ($trainerClassIds) {
            $q->whereIn('class_id', $trainerClassIds);
        })->with('user')->get()->map(function ($trainee) {
            return [
                'id' => $trainee->user_id,
                'name' => $trainee->user?->name ?? 'N/A',
                'type' => 'trainee',
            ];
        })->values();

        return Inertia::render('Academy/Documents/Create', [
            'categories' => $this->categories,
            'academyUsers' => $academyUsers,
            'isTrainer' => true,
        ]);
    }
}
