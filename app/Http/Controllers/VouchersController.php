<?php

namespace App\Http\Controllers;

use App\Models\Voucher;
use App\Models\User;
use App\Services\PdfCompressionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class VouchersController extends Controller
{
    /**
     * Display a listing of vouchers accessible by the current user
     */
    public function index(Request $request)
    {
        $user = Auth::user();
        
        // Check if user is admin (can manage vouchers)
        $isAdmin = $user->hasAnyRole(['CEO', 'SuperAdmin', 'OperationsDirector', 'AdministrativeCoordinator', 'FinancialDirector']);
        
        if ($isAdmin) {
            // Admins see all vouchers
            $query = Voucher::with(['user', 'creator']);
            
            // Filter by user if requested
            if ($request->has('user_id') && $request->user_id) {
                $query->where('user_id', $request->user_id);
            }
            
            $vouchers = $query->orderBy('created_at', 'desc')->get();
        } else {
            // Regular users see only their own vouchers
            $vouchers = Voucher::forUser($user->id)
                ->with(['user', 'creator'])
                ->orderBy('created_at', 'desc')
                ->get();
        }

        // Format vouchers for frontend
        $formattedVouchers = $vouchers->map(function ($voucher) {
            return [
                'id' => $voucher->id,
                'name' => $voucher->name,
                'path' => $voucher->path,
                'size' => $voucher->size,
                'url' => $voucher->url,
                'user_id' => $voucher->user_id,
                'user' => $voucher->user ? $voucher->user->name : null,
                'created_at' => $voucher->created_at->format('Y-m-d H:i:s'),
                'updated_at' => $voucher->updated_at->format('Y-m-d H:i:s'),
                'creator' => $voucher->creator ? $voucher->creator->name : null,
            ];
        });

        return Inertia::render('Vouchers/VouchersDisplay', [
            'vouchers' => $formattedVouchers,
        ]);
    }

    /**
     * Download a voucher
     */
    public function download($id)
    {
        $user = Auth::user();
        $voucher = Voucher::findOrFail($id);
        
        // Check access: user owns voucher or is admin
        $isAdmin = $user->hasAnyRole(['CEO', 'SuperAdmin', 'OperationsDirector', 'AdministrativeCoordinator', 'FinancialDirector']);
        $hasAccess = $voucher->user_id === $user->id || $isAdmin;

        if (!$hasAccess) {
            abort(403, 'Não tem permissão para descarregar este voucher.');
        }

        // Check if file exists
        if (!Storage::disk('public')->exists($voucher->path)) {
            abort(404, 'Ficheiro não encontrado.');
        }

        // Get extension from the stored file path
        $extension = pathinfo($voucher->path, PATHINFO_EXTENSION);
        $downloadName = $voucher->name;
        
        // Append extension if it's not already in the name
        if ($extension && !str_ends_with(strtolower($downloadName), '.' . strtolower($extension))) {
            $downloadName .= '.' . $extension;
        }

        return Storage::disk('public')->download($voucher->path, $downloadName);
    }

    /**
     * Display a listing of all vouchers for management (admin only)
     */
    public function manage(Request $request)
    {
        $query = Voucher::with(['user', 'creator']);
        
        // Filter by user if requested
        if ($request->has('user_id') && $request->user_id) {
            $query->where('user_id', $request->user_id);
        }
        
        $vouchers = $query->orderBy('created_at', 'desc')->get();
        
        // Get all users for filter dropdown
        $users = User::orderBy('name')->get(['id', 'name']);

        $formattedVouchers = $vouchers->map(function ($voucher) {
            return [
                'id' => $voucher->id,
                'name' => $voucher->name,
                'path' => $voucher->path,
                'size' => $voucher->size,
                'url' => $voucher->url,
                'user_id' => $voucher->user_id,
                'user' => $voucher->user ? $voucher->user->name : null,
                'created_at' => $voucher->created_at->format('Y-m-d H:i:s'),
                'updated_at' => $voucher->updated_at->format('Y-m-d H:i:s'),
                'creator' => $voucher->creator ? $voucher->creator->name : null,
            ];
        });

        return Inertia::render('Vouchers/Index', [
            'vouchers' => $formattedVouchers,
            'users' => $users,
        ]);
    }

    /**
     * Show the form for creating a new voucher
     */
    public function create()
    {
        $users = User::orderBy('name')->get(['id', 'name']);

        return Inertia::render('Vouchers/Create', [
            'users' => $users,
        ]);
    }

    /**
     * Store a newly created voucher
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'file' => 'required|file|max:16384', // 16MB max
            'name' => 'nullable|string|max:255',
            'user_id' => 'required|exists:users,id',
        ], [
            'file.required' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
            'file.file' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
            'file.max' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
        ]);

        $file = $request->file('file');
        $fileSize = $file->getSize();

        // Compress PDF server-side if applicable
        if (strtolower($file->getClientOriginalExtension()) === 'pdf') {
            $pdfService = app(PdfCompressionService::class);
            if ($pdfService->isAvailable()) {
                $result = $pdfService->compress($file->getRealPath());
                if ($result['compressed']) {
                    $fileSize = $result['compressedSize'];
                }
            }
        }

        $path = $file->store('vouchers', 'public');
        $url = asset('storage/' . $path);

        Voucher::create([
            'name' => $validated['name'] ?? $file->getClientOriginalName(),
            'path' => $path,
            'size' => $fileSize,
            'url' => $url,
            'user_id' => $validated['user_id'],
            'created_by' => Auth::id(),
        ]);

        // Don't redirect immediately - let frontend handle it with toast notification
        return redirect()->back()->with('success', 'Voucher criado com sucesso.');
    }

    /**
     * Show the form for editing the specified voucher
     */
    public function edit($id)
    {
        $voucher = Voucher::findOrFail($id);
        $users = User::orderBy('name')->get(['id', 'name']);

        return Inertia::render('Vouchers/Edit', [
            'voucher' => [
                'id' => $voucher->id,
                'name' => $voucher->name,
                'user_id' => $voucher->user_id,
                'url' => $voucher->url,
            ],
            'users' => $users,
        ]);
    }

    /**
     * Update the specified voucher
     */
    public function update(Request $request, $id)
    {
        $voucher = Voucher::findOrFail($id);

        $validated = $request->validate([
            'name' => 'nullable|string|max:255',
            'user_id' => 'required|exists:users,id',
            'file' => 'nullable|file|max:16384', // 16MB max
        ], [
            'file.file' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
            'file.max' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
        ]);

        // Update file if provided
        if ($request->hasFile('file')) {
            // Delete old file
            if ($voucher->path && Storage::disk('public')->exists($voucher->path)) {
                Storage::disk('public')->delete($voucher->path);
            }

            $file = $request->file('file');
            $fileSize = $file->getSize();

            // Compress PDF server-side if applicable
            if (strtolower($file->getClientOriginalExtension()) === 'pdf') {
                $pdfService = app(PdfCompressionService::class);
                if ($pdfService->isAvailable()) {
                    $result = $pdfService->compress($file->getRealPath());
                    if ($result['compressed']) {
                        $fileSize = $result['compressedSize'];
                    }
                }
            }

            $path = $file->store('vouchers', 'public');
            $url = asset('storage/' . $path);

            $voucher->path = $path;
            $voucher->url = $url;
            $voucher->size = $fileSize;
        }

        // Update other fields
        if (isset($validated['name'])) {
            $voucher->name = $validated['name'];
        }
        $voucher->user_id = $validated['user_id'];

        $voucher->save();

        return redirect()->route('vouchers.manage')->with('success', 'Voucher atualizado com sucesso.');
    }

    /**
     * Remove the specified voucher
     */
    public function destroy($id)
    {
        $voucher = Voucher::findOrFail($id);

        // Delete file
        if ($voucher->path && Storage::disk('public')->exists($voucher->path)) {
            Storage::disk('public')->delete($voucher->path);
        }

        $voucher->delete();

        return redirect()->route('vouchers.manage')->with('success', 'Voucher eliminado com sucesso.');
    }
}

