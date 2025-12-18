<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Spatie\Permission\Models\Role;

class DocumentsController extends Controller
{
    /**
     * Display a listing of documents accessible by the current user
     */
    public function index(Request $request)
    {
        $user = Auth::user();
        
        // Check if user is admin (can manage documents)
        $isAdmin = $user->hasAnyRole(['CEO', 'SuperAdmin', 'OperationsDirector', 'AdministrativeCoordinator', 'MarketingDirector']);
        
        if ($isAdmin) {
            // Admins see all documents
            $query = Document::with(['creator', 'assignedUsers']);
            
            // Filter by user if requested
            if ($request->has('user_id') && $request->user_id) {
                $query->whereHas('assignedUsers', function ($q) use ($request) {
                    $q->where('users.id', $request->user_id);
                });
            }
            
            $documents = $query->orderBy('created_at', 'desc')->get();
        } else {
            // Regular users see only public documents or documents assigned to them
            $documents = Document::accessibleBy($user->id)
                ->with(['creator', 'assignedUsers'])
                ->orderBy('created_at', 'desc')
                ->get();
        }

        // Format documents for frontend
        $formattedDocuments = $documents->map(function ($doc) {
            return [
                'id' => $doc->id,
                'name' => $doc->name,
                'path' => $doc->path,
                'size' => $doc->size,
                'url' => $doc->url,
                'is_public' => $doc->is_public,
                'created_at' => $doc->created_at->format('Y-m-d H:i:s'),
                'updated_at' => $doc->updated_at->format('Y-m-d H:i:s'),
                'creator' => $doc->creator ? $doc->creator->name : null,
                'assigned_users' => $doc->assignedUsers->map(function ($user) {
                    return [
                        'id' => $user->id,
                        'name' => $user->name,
                    ];
                }),
            ];
        });

        return Inertia::render('Documents/DocumentsDisplay', [
            'documents' => $formattedDocuments,
        ]);
    }

    /**
     * Download a document
     */
    public function download($id)
    {
        $user = Auth::user();
        $document = Document::findOrFail($id);
        
        // Check access: public or assigned to user or admin
        $isAdmin = $user->hasAnyRole(['CEO', 'SuperAdmin', 'OperationsDirector', 'AdministrativeCoordinator', 'MarketingDirector']);
        $hasAccess = $document->is_public || 
                     $document->assignedUsers->contains('id', $user->id) ||
                     $isAdmin;

        if (!$hasAccess) {
            abort(403, 'Não tem permissão para descarregar este documento.');
        }

        // Check if file exists
        if (!Storage::disk('public')->exists($document->path)) {
            abort(404, 'Ficheiro não encontrado.');
        }

        // Get extension from the stored file path
        $extension = pathinfo($document->path, PATHINFO_EXTENSION);
        $downloadName = $document->name;
        
        // Append extension if it's not already in the name
        if ($extension && !str_ends_with(strtolower($downloadName), '.' . strtolower($extension))) {
            $downloadName .= '.' . $extension;
        }

        return Storage::disk('public')->download($document->path, $downloadName);
    }

    /**
     * Display a listing of all documents for management (admin only)
     */
    public function manage(Request $request)
    {
        $query = Document::with(['creator', 'assignedUsers']);
        
        // Filter by user if requested
        if ($request->has('user_id') && $request->user_id) {
            $query->whereHas('assignedUsers', function ($q) use ($request) {
                $q->where('users.id', $request->user_id);
            });
        }
        
        $documents = $query->orderBy('created_at', 'desc')->get();
        
        // Get all users for filter dropdown
        $users = User::orderBy('name')->get(['id', 'name']);

        $formattedDocuments = $documents->map(function ($doc) {
            return [
                'id' => $doc->id,
                'name' => $doc->name,
                'path' => $doc->path,
                'size' => $doc->size,
                'url' => $doc->url,
                'is_public' => $doc->is_public,
                'assigned_role' => $doc->assigned_role,
                'created_at' => $doc->created_at->format('Y-m-d H:i:s'),
                'updated_at' => $doc->updated_at->format('Y-m-d H:i:s'),
                'creator' => $doc->creator ? $doc->creator->name : null,
                'assigned_users' => $doc->assignedUsers->map(function ($user) {
                    return [
                        'id' => $user->id,
                        'name' => $user->name,
                    ];
                }),
            ];
        });

        return Inertia::render('Documents/Index', [
            'documents' => $formattedDocuments,
            'users' => $users,
        ]);
    }

    /**
     * Show the form for creating a new document
     */
    public function create()
    {
        $users = User::orderBy('name')->get(['id', 'name']);
        
        // Get available roles for assignment (excluding some system roles)
        $excludedRoles = ['SuperAdmin'];
        $roles = Role::whereNotIn('name', $excludedRoles)
            ->orderBy('display_name')
            ->get(['id', 'name', 'display_name']);

        return Inertia::render('Documents/Create', [
            'users' => $users,
            'roles' => $roles,
        ]);
    }

    /**
     * Store a newly created document
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'file' => 'required|file|max:10240', // 10MB max
            'name' => 'nullable|string|max:255',
            'is_public' => 'boolean',
            'assigned_role' => 'nullable|string',
            'assigned_user_ids' => 'nullable|array',
            'assigned_user_ids.*' => 'exists:users,id',
        ]);

        $file = $request->file('file');
        $path = $file->store('documents', 'public');
        $url = asset('storage/' . $path);

        $document = Document::create([
            'name' => $validated['name'] ?? $file->getClientOriginalName(),
            'path' => $path,
            'size' => $file->getSize(),
            'url' => $url,
            'is_public' => $validated['is_public'] ?? false,
            'assigned_role' => $validated['assigned_role'] ?? null,
            'created_by' => Auth::id(),
        ]);

        // Assign users if provided
        if (isset($validated['assigned_user_ids']) && !empty($validated['assigned_user_ids'])) {
            $document->assignedUsers()->sync($validated['assigned_user_ids']);
        } elseif (!empty($validated['assigned_role'])) {
            // Assign to all users with the role
            $users = User::role($validated['assigned_role'])->get();
            $document->assignedUsers()->sync($users->pluck('id'));
        }

        // Don't redirect immediately - let frontend handle it with toast notification
        return redirect()->back()->with('success', 'Documento criado com sucesso.');
    }

    /**
     * Show the form for editing the specified document
     */
    public function edit($id)
    {
        $document = Document::with('assignedUsers')->findOrFail($id);
        $users = User::orderBy('name')->get(['id', 'name']);
        
        // Get available roles for assignment (excluding some system roles)
        $excludedRoles = ['SuperAdmin'];
        $roles = Role::whereNotIn('name', $excludedRoles)
            ->orderBy('display_name')
            ->get(['id', 'name', 'display_name']);

        return Inertia::render('Documents/Edit', [
            'document' => [
                'id' => $document->id,
                'name' => $document->name,
                'is_public' => $document->is_public,
                'assigned_role' => $document->assigned_role,
                'assigned_user_ids' => $document->assignedUsers->pluck('id')->toArray(),
                'url' => $document->url,
                'path' => $document->path,
            ],
            'users' => $users,
            'roles' => $roles,
        ]);
    }

    /**
     * Update the specified document
     */
    public function update(Request $request, $id)
    {
        $document = Document::findOrFail($id);

        $validated = $request->validate([
            'name' => 'nullable|string|max:255',
            'is_public' => 'boolean',
            'assigned_role' => 'nullable|string',
            'assigned_user_ids' => 'nullable|array',
            'assigned_user_ids.*' => 'exists:users,id',
            'file' => 'nullable|file|max:10240',
        ]);

        // Update file if provided
        if ($request->hasFile('file')) {
            // Delete old file
            if ($document->path && Storage::disk('public')->exists($document->path)) {
                Storage::disk('public')->delete($document->path);
            }

            $file = $request->file('file');
            $path = $file->store('documents', 'public');
            $url = asset('storage/' . $path);

            $document->path = $path;
            $document->url = $url;
            $document->size = $file->getSize();
        }

        // Update other fields
        if (isset($validated['name'])) {
            $document->name = $validated['name'];
        }
        $document->is_public = $validated['is_public'] ?? false;
        $document->assigned_role = $validated['assigned_role'] ?? null;

        $document->save();

        // Update user assignments
        if (isset($validated['assigned_user_ids']) && !empty($validated['assigned_user_ids'])) {
            $document->assignedUsers()->sync($validated['assigned_user_ids']);
        } elseif (!empty($validated['assigned_role'])) {
            // Assign to all users with the role
            $users = User::role($validated['assigned_role'])->get();
            $document->assignedUsers()->sync($users->pluck('id'));
        } else {
            $document->assignedUsers()->detach();
        }

        return redirect()->route('documents.manage')->with('success', 'Documento atualizado com sucesso.');
    }

    /**
     * Remove the specified document
     */
    public function destroy($id)
    {
        $document = Document::findOrFail($id);

        // Delete file
        if ($document->path && Storage::disk('public')->exists($document->path)) {
            Storage::disk('public')->delete($document->path);
        }

        // Detach all user assignments
        $document->assignedUsers()->detach();

        $document->delete();

        return redirect()->route('documents.manage')->with('success', 'Documento eliminado com sucesso.');
    }

    /**
     * Assign users to a document
     */
    public function assignUsers(Request $request, $id)
    {
        $document = Document::findOrFail($id);

        $validated = $request->validate([
            'user_ids' => 'required|array',
            'user_ids.*' => 'exists:users,id',
        ]);

        $document->assignedUsers()->sync($validated['user_ids']);

        return redirect()->back()->with('success', 'Utilizadores atribuídos com sucesso.');
    }
}
