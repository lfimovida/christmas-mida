<?php

namespace App\Http\Controllers;

use App\Models\ConsultantContract;
use App\Models\User;
use App\Services\DocumentStorageService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * "Consulta de Contratos" — the CONTRATOS dashboard cards open here.
 *
 * Lists every (active) person whose job title keeps a contract here
 * (ConsultantContract::HOLDER_ROLES — Consultor, DE, DDJ since LF-100291) with
 * the state of their single contract and an upload area for the file. Reserved to the roles
 * that own the CONTRATOS tab (CEO and Coordenadora Administrativa); the route
 * middleware enforces it, and every action re-derives the consultant set the
 * same way so nothing outside those job titles is ever exposed.
 */
class ConsultantContractController extends Controller
{
    /** Content types we are willing to render inline; everything else downloads. */
    private const INLINE_TYPES = [
        'pdf'  => 'application/pdf',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'webp' => 'image/webp',
        'gif'  => 'image/gif',
    ];

    /**
     * The page: all consultants, filterable by name and by contract state.
     *
     * The state of a consultant with no row at all is PENDENTE — no contract on
     * file yet — so the counts and the filter are computed AFTER folding the
     * (absent) rows in, never by querying only the rows that exist.
     */
    public function index(Request $request)
    {
        $search = trim((string) $request->query('nome', ''));
        $estado = $this->normaliseStatus($request->query('estado'));
        $cargo = $this->normaliseRole($request->query('cargo'));

        // LF-100291 — a mesma biblioteca que alimenta o dashboard.
        $rows = ConsultantContract::library($search)
            ->map(fn (array $row) => $row + ['role_label' => ConsultantContract::HOLDER_ROLES[$row['role']] ?? $row['role']]);

        if ($cargo) {
            $rows = $rows->where('role', $cargo)->values();
        }

        // Contagens por estado DENTRO do cargo escolhido, antes do filtro de estado.
        $counts = [
            'total' => $rows->count(),
            ConsultantContract::STATUS_FINALIZADO => $rows->where('status', ConsultantContract::STATUS_FINALIZADO)->count(),
            ConsultantContract::STATUS_PENDENTE => $rows->where('status', ConsultantContract::STATUS_PENDENTE)->count(),
            ConsultantContract::STATUS_REJEITADO => $rows->where('status', ConsultantContract::STATUS_REJEITADO)->count(),
        ];

        if ($estado) {
            $rows = $rows->where('status', $estado)->values();
        }

        return Inertia::render('ConsultantContracts/Index', [
            'consultants' => $rows->values(),
            'counts' => $counts,
            'filters' => [
                'nome' => $search,
                'estado' => $estado,
                'cargo' => $cargo,
            ],
            'statuses' => ConsultantContract::STATUSES,
            'roles' => collect(ConsultantContract::HOLDER_ROLES)
                ->map(fn ($label, $role) => ['value' => $role, 'label' => $label])
                ->values(),
        ]);
    }

    /** One consultant: name, contract state, and the upload / view area. */
    public function show(int $userId)
    {
        $consultant = $this->findConsultant($userId);
        $contract = ConsultantContract::firstWhere('user_id', $consultant->id);

        return Inertia::render('ConsultantContracts/Show', [
            'consultant' => [
                'id' => $consultant->id,
                'name' => $consultant->name,
                'email' => $consultant->email,
            ],
            'contract' => $contract ? [
                'status' => $contract->status,
                'has_file' => $contract->hasFile(),
                'original_name' => $contract->original_name,
                'size' => $contract->size,
                'uploaded_at' => optional($contract->uploaded_at)->toIso8601String(),
                'view_url' => $contract->hasFile() ? route('consultant-contracts.view', $consultant->id) : null,
            ] : [
                'status' => ConsultantContract::STATUS_PENDENTE,
                'has_file' => false,
                'original_name' => null,
                'size' => null,
                'uploaded_at' => null,
                'view_url' => null,
            ],
            'statuses' => ConsultantContract::STATUSES,
        ]);
    }

    /** Upload (or replace) a consultant's contract file — marks it FINALIZADO. */
    public function store(int $userId, Request $request)
    {
        $consultant = $this->findConsultant($userId);

        $request->validate([
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:20480'],
        ], [], ['file' => 'contrato']);

        $file = $request->file('file');
        $path = DocumentStorageService::storePersonalFile($file, "consultant-contracts/{$consultant->id}");

        $existing = ConsultantContract::firstWhere('user_id', $consultant->id);
        // Replacing the file: drop the previous one so we never orphan bytes.
        if ($existing && $existing->file_path && $existing->file_path !== $path) {
            DocumentStorageService::deleteFile($existing->file_path);
        }

        ConsultantContract::updateOrCreate(
            ['user_id' => $consultant->id],
            [
                'status' => ConsultantContract::STATUS_FINALIZADO,
                'file_path' => $path,
                'original_name' => $file->getClientOriginalName(),
                'size' => $file->getSize(),
                'uploaded_by' => Auth::id(),
                'uploaded_at' => now(),
            ]
        );

        return redirect()
            ->route('consultant-contracts.show', $consultant->id)
            ->with('success', 'Contrato guardado.');
    }

    /** Change a consultant's contract state (Finalizado / Pendente / Rejeitado). */
    public function updateStatus(int $userId, Request $request)
    {
        $consultant = $this->findConsultant($userId);

        $validated = $request->validate([
            'status' => ['required', 'in:' . implode(',', ConsultantContract::STATUSES)],
        ]);

        ConsultantContract::updateOrCreate(
            ['user_id' => $consultant->id],
            ['status' => $validated['status']]
        );

        return redirect()
            ->route('consultant-contracts.show', $consultant->id)
            ->with('success', 'Estado do contrato atualizado.');
    }

    /** Remove the uploaded file and return the contract to PENDENTE. */
    public function destroy(int $userId)
    {
        $consultant = $this->findConsultant($userId);
        $contract = ConsultantContract::firstWhere('user_id', $consultant->id);

        if ($contract && $contract->file_path) {
            DocumentStorageService::deleteFile($contract->file_path);
            $contract->update([
                'status' => ConsultantContract::STATUS_PENDENTE,
                'file_path' => null,
                'original_name' => null,
                'size' => null,
                'uploaded_by' => null,
                'uploaded_at' => null,
            ]);
        }

        return redirect()
            ->route('consultant-contracts.show', $consultant->id)
            ->with('success', 'Contrato removido.');
    }

    /** Stream the stored contract — inline for safe types, download otherwise. */
    public function view(int $userId)
    {
        $consultant = $this->findConsultant($userId);
        $contract = ConsultantContract::firstWhere('user_id', $consultant->id);

        if (!$contract || !$contract->file_path) {
            abort(404, 'Contrato não encontrado.');
        }

        $disk = Storage::disk(DocumentStorageService::DISK);
        if (!$disk->exists($contract->file_path)) {
            abort(404, 'Ficheiro não encontrado.');
        }

        $extension = strtolower(pathinfo($contract->file_path, PATHINFO_EXTENSION));
        $mime = self::INLINE_TYPES[$extension] ?? 'application/octet-stream';
        $disposition = isset(self::INLINE_TYPES[$extension])
            ? HeaderUtils::DISPOSITION_INLINE
            : HeaderUtils::DISPOSITION_ATTACHMENT;

        return response()->file($disk->path($contract->file_path), [
            'Content-Type' => $mime,
            'Content-Disposition' => HeaderUtils::makeDisposition(
                $disposition,
                $contract->original_name ?: ('contrato.' . $extension),
                'contrato.' . $extension
            ),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-cache, no-store, must-revalidate',
        ]);
    }

    /** Uma pessoa da biblioteca por id, ou 404 se não tiver um cargo da biblioteca. */
    private function findConsultant(int $userId): User
    {
        return ConsultantContract::holdersQuery()->findOrFail($userId);
    }

    /** Só um cargo da biblioteca; qualquer outra coisa é «sem filtro». */
    private function normaliseRole($value): ?string
    {
        return is_string($value) && array_key_exists($value, ConsultantContract::HOLDER_ROLES) ? $value : null;
    }

    /** Accept only a known contract state; anything else means "no filter". */
    private function normaliseStatus($value): ?string
    {
        $value = is_string($value) ? strtolower(trim($value)) : null;

        return in_array($value, ConsultantContract::STATUSES, true) ? $value : null;
    }
}
