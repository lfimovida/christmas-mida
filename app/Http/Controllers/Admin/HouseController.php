<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\House;
use App\Models\HouseImage;
use App\Models\User;
use App\Models\Document;
use App\Services\DocumentStorageService;
use App\Services\PdfCompressionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;

class HouseController extends Controller
{
    /**
     * Display a listing of houses
     */
    public function index()
    {
        $user = Auth::user();
        $userRole = $user->getRoleNames()->first();
        $isRealEstateAgent = $userRole === 'RealEstateAgent';

        $query = House::with(['images', 'agent']);

        // RealEstateAgent can only see their own houses
        if ($isRealEstateAgent) {
            $query->where('agent_id', $user->id);
        }

        $houses = $query->orderBy('created_at', 'desc')->get();
        // LF-1502 — o certificado de todas as casas no ar de uma vez (sem N+1).
        $certified = array_flip(House::idsWithEnergyCertificate(
            $houses->filter(fn ($h) => $h->is_active && ! $h->energyCertificateOverridden())->pluck('id')->map(fn ($id) => (int) $id)->all()
        ));
        $houses = $houses
            ->map(function ($house) use ($certified) {
                return [
                    'id' => $house->id,
                    'title' => $house->title,
                    'listing_type' => $house->listing_type,
                    'location' => $house->location,
                    'city' => $house->city,
                    'property_type' => $house->property_type,
                    'price' => $house->price,
                    'formatted_price' => $house->formatted_price,
                    'bedrooms' => $house->bedrooms,
                    'bathrooms' => $house->bathrooms,
                    'is_active' => $house->is_active,
                    // LF-100650 — fora do site porque um processo suspendeu o
                    // anúncio: a gestão pode «Manter desligada» (keepOff).
                    'suspended_by_process' => ! $house->is_active && $house->deactivated_by === House::DEACTIVATED_BY_PROCESS,
                    'is_highlighted' => $house->is_highlighted,
                    'highlight_message' => $house->highlight_message,
                    'main_image' => $house->images->first()?->url,
                    'agent_id' => $house->agent_id,
                    'agent_name' => $house->agent_name,
                    'status' => $house->status ?? 'approved', // Default to approved for existing houses
                    'has_pending_changes' => $house->hasPendingChanges(),
                    // LF-1502 — no ar sem certificado nem exceção (casas de antes da regra).
                    'energy_certificate_missing' => $house->is_active && ! $house->energyCertificateOverridden() && ! isset($certified[(int) $house->id]),
                    'created_at' => $house->created_at->format('Y-m-d H:i:s'),
                ];
            });

        $agents = User::role('RealEstateAgent')->get()->map(function ($user) {
            return [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ];
        });

        return Inertia::render('Admin/Houses/Index', [
            'houses' => $houses,
            'agents' => $agents,
            // LF-100576: the page shows «Aprovar»/«Rejeitar» and «Pendentes»
            // to whoever the HousePolicy lets manage, instead of its own lists.
            'canManageHouses' => \App\Policies\HousePolicy::isManager(Auth::user()),
        ]);
    }

    /**
     * Show the form for creating a new house
     */
    public function create()
    {
        $agents = User::role('RealEstateAgent')->get()->map(function ($user) {
            return [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ];
        });

        return Inertia::render('Admin/Houses/Create', [
            'agents' => $agents,
            // LF-1502 — a exceção ao Certificado Energético é da gestão.
            'canManageHouses' => \App\Policies\HousePolicy::isManager(Auth::user()),
        ]);
    }

    /**
     * Store a newly created house
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'title' => 'nullable|string|max:255',
            'listing_type' => 'required|in:buy,rent',
            'location' => 'required|string|max:255',
            'city' => 'required|string|max:255',
            'district' => 'nullable|string|max:255',
            'property_type' => 'required|string|max:255',
            // LF-1579: tectos à medida das colunas (price decimal(12,2), area e
            // lot_size decimal(8,2)), como em RealEstateProcessController — sem
            // eles um valor grande chegava ao MySQL e dava 500 em vez de erro no campo.
            'price' => 'required|numeric|min:0|max:999999999.99',
            'bedrooms' => 'required|integer|min:0|max:50',
            'bathrooms' => 'required|integer|min:0|max:50',
            'area' => 'required|numeric|min:0|max:999999.99',
            'lot_size' => 'nullable|numeric|min:0|max:999999.99',
            'year_built' => 'nullable|integer|min:1800|max:' . date('Y'),
            'energy_rating' => 'nullable|string|max:2',
            'description' => 'nullable|string',
            'location_description' => 'nullable|string',
            'is_highlighted' => 'boolean',
            'highlight_message' => 'nullable|string|max:255',
            'agent_id' => 'nullable|exists:users,id',
            'agent_photo' => 'nullable|image|mimes:' . \App\Http\Controllers\RealEstateProcessController::HOUSE_IMAGE_MIMES . '|max:16384',
            'agent_name' => 'nullable|string|max:255',
            'agent_rating' => 'nullable|numeric|min:0|max:10',
            'agent_max_rating' => 'nullable|integer|min:1|max:10',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'images' => 'nullable|array',
            // LF-1422: `image` alone lets an SVG through, and these go to the
            // public disk — an SVG is XML that can carry a <script>.
            'images.*' => 'image|mimes:' . \App\Http\Controllers\RealEstateProcessController::HOUSE_IMAGE_MIMES . '|max:16384', // 16MB max
            'documents' => 'nullable|array',
            'documents.*' => 'file|max:16384', // 16MB max
            'document_names' => 'nullable|array',
            'document_names.*' => 'nullable|string|max:255',
            'document_public' => 'nullable|array',
            'document_public.*' => 'boolean',
            'private_notes' => 'nullable|string',
            // LF-1502 — publicar pede o Certificado Energético (ou a exceção).
            'is_active' => 'boolean',
            'energy_certificate_index' => 'nullable|integer|min:0',
            'energy_certificate_override' => 'boolean',
        ]);

        $user = Auth::user();
        $userRole = $user->getRoleNames()->first();
        $isRealEstateAgent = $userRole === 'RealEstateAgent';

        $houseData = $validated;
        // LF-1502 — a casa nasce fora do ar e só passa a publicada depois de os
        // documentos estarem gravados e o certificado (ou a exceção) visto.
        // `is_active` ausente = publicar, como o default da coluna fazia.
        $wantsActive = ! $isRealEstateAgent && $request->boolean('is_active', true);
        unset($houseData['energy_certificate_index'], $houseData['energy_certificate_override']);
        $houseData['is_active'] = false;
        unset($houseData['images']);
        unset($houseData['agent_photo']); // Handle separately
        unset($houseData['documents']);
        unset($houseData['document_names']);
        unset($houseData['document_public']);

        // For RealEstateAgent: set agent_id, status to pending, and is_active to false
        if ($isRealEstateAgent) {
            $houseData['agent_id'] = $user->id;
            $houseData['status'] = 'pending';
            $houseData['is_active'] = false;
        }

        $house = House::create($houseData);

        // Handle agent photo upload
        if ($request->hasFile('agent_photo')) {
            $path = $request->file('agent_photo')->store('agents', 'public');
            $house->update([
                'agent_photo' => Storage::url($path),
            ]);
        }

        // Handle image uploads. LF-1421: HouseImage::storeFor e o UNICO sitio
        // que escreve fotografias de imoveis — disco privado, servidas pela
        // rota que so as mostra enquanto o imovel estiver anunciado.
        if ($request->hasFile('images')) {
            foreach ($request->file('images') as $index => $image) {
                HouseImage::storeFor($house, $image, $index);
            }
        }

        // Handle document uploads
        $createdDocuments = [];
        if ($request->hasFile('documents')) {
            $documentNames = $request->input('document_names', []);
            $documentPublic = $request->input('document_public', []);

            foreach ($request->file('documents') as $index => $file) {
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

                // PRIVATE disk (LF-100089): an imóvel's documents include
                // caderneta predial and certidões that name the owner. Public
                // ones are still served — by documents.public.view/download,
                // which check the is_public flag — but the file itself is no
                // longer reachable by URL.
                $path = DocumentStorageService::storePersonalFile($file, 'houses/' . $house->id . '/documents');

                $createdDocuments[$index] = Document::create([
                    'name' => $documentNames[$index] ?? $file->getClientOriginalName(),
                    'path' => $path,
                    'size' => $fileSize,
                    // Not web-served any more; payloads emit the route.
                    'url' => null,
                    'is_public' => isset($documentPublic[$index]) ? (bool)$documentPublic[$index] : false,
                    'house_id' => $house->id,
                    'created_by' => Auth::id(),
                ]);
            }
        }

        $this->applyEnergyCertificateInput($request, $house, $createdDocuments);

        if ($wantsActive) {
            if (! $house->mayBePublished()) {
                return redirect()->route('admin.houses.index')
                    ->with('warning', 'Casa criada, mas fora do site público: falta o Certificado Energético (ou a exceção autorizada pela gestão).');
            }
            $house->update(['is_active' => true]);
        }

        return redirect()->route('admin.houses.index')->with('success', 'Casa criada com sucesso.');
    }

    /**
     * Show the form for editing a house
     */
    public function edit($id)
    {
        $house = House::with(['images', 'agent', 'documents'])->findOrFail($id);
        Gate::authorize('update', $house); // LF-100348: só o agente dono ou a gestão

        $agents = User::role('RealEstateAgent')->get()->map(function ($user) {
            return [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ];
        });

        return Inertia::render('Admin/Houses/Edit', [
            'house' => [
                'id' => $house->id,
                'title' => $house->title,
                'listing_type' => $house->listing_type,
                'location' => $house->location,
                'city' => $house->city,
                'district' => $house->district,
                'property_type' => $house->property_type,
                'price' => $house->price,
                'bedrooms' => $house->bedrooms,
                'bathrooms' => $house->bathrooms,
                'area' => $house->area,
                'lot_size' => $house->lot_size,
                'year_built' => $house->year_built,
                'energy_rating' => $house->energy_rating,
                'description' => $house->description,
                'location_description' => $house->location_description,
                'is_highlighted' => $house->is_highlighted,
                'highlight_message' => $house->highlight_message,
                'is_active' => $house->is_active,
                'agent_id' => $house->agent_id,
                'agent_photo' => $house->agent_photo,
                'agent_photo_url' => $house->agent_photo, // For Edit.jsx to display current photo
                'agent_name' => $house->agent_name,
                'agent_rating' => $house->agent_rating,
                'agent_max_rating' => $house->agent_max_rating,
                'latitude' => $house->latitude,
                'longitude' => $house->longitude,
                'images' => $house->images->map(function ($image) {
                    return [
                        'id' => $image->id,
                        'image_path' => $image->url,
                        'order' => $image->order,
                    ];
                })->sortBy('order')->values(),
                'documents' => $house->documents->map(function ($document) {
                    return [
                        'id' => $document->id,
                        'name' => $document->name,
                        'url' => $document->viewUrl(),
                        'is_public' => $document->is_public,
                        'size' => $document->size,
                    ];
                })->values(),
                'status' => $house->status ?? 'approved',
                'pending_changes' => $house->pending_changes ?? null,
                // LF-1502 — o certificado e a exceção da gestão.
                'energy_certificate_document_id' => $house->energy_certificate_document_id,
                'has_energy_certificate' => $house->hasEnergyCertificate(),
                'energy_certificate_override' => $house->energyCertificateOverridden() ? [
                    'by' => $house->energyCertificateOverrideBy?->name,
                    'at' => $house->energy_certificate_override_at?->toIso8601String(),
                ] : null,
                'private_notes' => $house->private_notes ?? '',
                'rejection_reason' => $house->rejection_reason ?? null,
            ],
            'agents' => $agents,
            'canManageHouses' => \App\Policies\HousePolicy::isManager(Auth::user()), // LF-100576
        ]);
    }

    /**
     * Update a house
     */
    public function update(Request $request, $id)
    {
        $house = House::findOrFail($id);
        Gate::authorize('update', $house); // LF-100348

        // Ensure listing_type is present, default to existing value if not provided
        if (!$request->has('listing_type') || $request->listing_type === '') {
            $request->merge(['listing_type' => $house->listing_type]);
        }

        $validated = $request->validate([
            'title' => 'nullable|string|max:255',
            'listing_type' => 'required|in:buy,rent',
            'location' => 'required|string|max:255',
            'city' => 'required|string|max:255',
            'district' => 'nullable|string|max:255',
            'property_type' => 'required|string|max:255',
            // LF-1579: tectos à medida das colunas (price decimal(12,2), area e
            // lot_size decimal(8,2)), como em RealEstateProcessController — sem
            // eles um valor grande chegava ao MySQL e dava 500 em vez de erro no campo.
            'price' => 'required|numeric|min:0|max:999999999.99',
            'bedrooms' => 'required|integer|min:0|max:50',
            'bathrooms' => 'required|integer|min:0|max:50',
            'area' => 'required|numeric|min:0|max:999999.99',
            'lot_size' => 'nullable|numeric|min:0|max:999999.99',
            'year_built' => 'nullable|integer|min:1800|max:' . date('Y'),
            'energy_rating' => 'nullable|string|max:2',
            'description' => 'nullable|string',
            'location_description' => 'nullable|string',
            'is_highlighted' => 'boolean',
            'highlight_message' => 'nullable|string|max:255',
            'is_active' => 'boolean',
            'agent_id' => 'nullable|exists:users,id',
            'agent_photo' => 'nullable|image|mimes:' . \App\Http\Controllers\RealEstateProcessController::HOUSE_IMAGE_MIMES . '|max:16384',
            'agent_name' => 'nullable|string|max:255',
            'agent_rating' => 'nullable|numeric|min:0|max:10',
            'agent_max_rating' => 'nullable|integer|min:1|max:10',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'images' => 'nullable|array',
            // LF-1422: `image` alone lets an SVG through, and these go to the
            // public disk — an SVG is XML that can carry a <script>.
            'images.*' => 'image|mimes:' . \App\Http\Controllers\RealEstateProcessController::HOUSE_IMAGE_MIMES . '|max:16384', // 16MB max
            'deleted_images' => 'nullable|array',
            'deleted_images.*' => 'integer|exists:house_images,id',
            'image_orders' => 'nullable|array',
            'image_orders.*.id' => 'required|integer|exists:house_images,id',
            'image_orders.*.order' => 'required|integer|min:0',
            'documents' => 'nullable|array',
            'documents.*' => 'file|max:16384', // 16MB max
            'document_names' => 'nullable|array',
            'document_names.*' => 'nullable|string|max:255',
            'document_public' => 'nullable|array',
            'document_public.*' => 'nullable|in:0,1,true,false',
            'deleted_documents' => 'nullable|array',
            'deleted_documents.*' => 'integer|exists:documents,id',
            'document_updates' => 'nullable|array',
            'document_updates.*.id' => 'required|integer|exists:documents,id',
            'document_updates.*.is_public' => 'boolean',
            'private_notes' => 'nullable|string',
            // LF-1502 — o certificado (um documento novo pelo índice, ou um que
            // a casa já tem) e a exceção da gestão.
            'energy_certificate_index' => 'nullable|integer|min:0',
            'energy_certificate_document_id' => 'nullable|integer',
            'energy_certificate_override' => 'boolean',
        ]);

        $user = Auth::user();
        $userRole = $user->getRoleNames()->first();
        $isRealEstateAgent = $userRole === 'RealEstateAgent';
        $isManager = \App\Policies\HousePolicy::isManager($user);

        $houseData = $validated;

        // LF-100348: o agente não reatribui a casa (nem directamente, nem por
        // uma alteração pendente que a gestão aprovaria sem ver) e não a põe
        // no ar — numa casa ainda não aprovada o update abaixo gravava o
        // `is_active` do pedido directamente, sem aprovação. Numa casa
        // aprovada, desactivar continua a ser uma alteração para aprovação.
        if (! $isManager) {
            unset($houseData['agent_id']);
            if ($house->status !== 'approved') {
                unset($houseData['is_active']);
            }
        }
        // Only managers and the agent who owns the house can update private_notes
        if (!($isManager || ($isRealEstateAgent && $house->agent_id === $user->id))) {
            unset($houseData['private_notes']);
        }
        unset($houseData['images'], $houseData['deleted_images'], $houseData['agent_photo'], $houseData['image_orders'],
              $houseData['documents'], $houseData['document_names'], $houseData['document_public'],
              $houseData['deleted_documents'], $houseData['document_updates'],
              $houseData['energy_certificate_index'], $houseData['energy_certificate_document_id'],
              $houseData['energy_certificate_override']); // Handle separately

        // Handle documents FIRST (they should always be processed regardless of approval status)
        // Handle deleted documents
        if ($request->has('deleted_documents')) {
            foreach ($request->deleted_documents as $documentId) {
                $document = Document::find($documentId);
                if ($document && $document->house_id === $house->id) {
                    // Delete file from storage
                    DocumentStorageService::deleteFile($document->path);
                    $document->delete();
                }
            }
        }

        // Handle document updates (public/private toggle and name changes)
        if ($request->has('document_updates')) {
            foreach ($request->document_updates as $update) {
                $document = Document::find($update['id']);
                if ($document && $document->house_id === $house->id) {
                    $updateData = [];
                    if (isset($update['is_public'])) {
                        $updateData['is_public'] = $update['is_public'] ?? false;
                    }
                    if (isset($update['name']) && !empty($update['name'])) {
                        $updateData['name'] = $update['name'];
                    }
                    if (!empty($updateData)) {
                        $document->update($updateData);
                    }
                }
            }
        }

        // Handle new document uploads
        // Laravel expects array files as documents[0], documents[1], etc.
        // Check all files in the request to find document files
        $allFiles = $request->allFiles();
        $documentFiles = [];

        // Look for files with keys like "documents[0]", "documents[1]", etc.
        foreach ($allFiles as $key => $file) {
            if (preg_match('/^documents\[\d+\]$/', $key)) {
                if ($file && $file->isValid()) {
                    // Extract index from key like "documents[0]" -> 0
                    preg_match('/\[(\d+)\]$/', $key, $matches);
                    $index = isset($matches[1]) ? (int)$matches[1] : count($documentFiles);
                    $documentFiles[$index] = $file;
                }
            }
        }

        // Also try the direct approach (in case Laravel normalizes it)
        if (empty($documentFiles) && $request->hasFile('documents')) {
            $files = $request->file('documents');
            if (is_array($files)) {
                $documentFiles = $files;
            } elseif ($files) {
                $documentFiles = [0 => $files];
            }
        }

        // Sort by index to maintain order
        ksort($documentFiles);

        $createdDocuments = [];
        if (!empty($documentFiles)) {
            $documentNames = $request->input('document_names', []);
            $documentPublic = $request->input('document_public', []);

            foreach ($documentFiles as $index => $file) {
                if ($file && $file->isValid()) {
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

                    // PRIVATE disk (LF-100089) — see the store() counterpart.
                    $path = DocumentStorageService::storePersonalFile($file, 'houses/' . $house->id . '/documents');

                    $docName = isset($documentNames[$index]) && !empty($documentNames[$index])
                        ? $documentNames[$index]
                        : $file->getClientOriginalName();

                    $isPublic = false;
                    if (isset($documentPublic[$index])) {
                        $publicValue = $documentPublic[$index];
                        $isPublic = ($publicValue === '1' || $publicValue === 1 || $publicValue === true || $publicValue === 'true');
                    }

                    $createdDocuments[$index] = Document::create([
                        'name' => $docName,
                        'path' => $path,
                        'size' => $fileSize,
                        'url' => null,
                        'is_public' => $isPublic,
                        'house_id' => $house->id,
                        'created_by' => Auth::id(),
                    ]);
                }
            }
        }

        // LF-100348 (revisão do PR #419): as alterações do agente vão para
        // aprovação sempre que a casa já foi revista OU está no ar. O site
        // público só olha para `is_active` (House::publicationState), não para
        // `status`: depois da primeira edição a casa fica `pending` e continua
        // no ar, e uma segunda edição caía no «não aprovada → grava
        // directamente». O mesmo com as casas anteriores à aprovação
        // (30/12/2025), que ficaram `pending` + activas. Directo só numa casa
        // que nunca foi revista e está fora do site (rascunho ou rejeitada).
        // LF-1502 — depois dos documentos: o certificado pode ter chegado agora.
        $this->applyEnergyCertificateInput($request, $house, $createdDocuments);
        $energyCertificateBlocked = false;
        if (! empty($houseData['is_active']) && ! $house->is_active && ! $house->mayBePublished()) {
            // Grava o resto e deixa a casa fora do ar; o agente nunca chega
            // aqui com is_active numa casa por aprovar (removido acima), e o
            // pedido dele numa casa aprovada é verificado em approve().
            if ($isManager) {
                unset($houseData['is_active']);
                $energyCertificateBlocked = true;
            }
        }

        $sentForApproval = false;
        // LF-100650: a regra e a junção vivem no modelo (House::editsNeedApproval
        // e House::mergePendingChanges), as mesmas que o processo usa.
        $needsApproval = ! $isManager && $house->editsNeedApproval();

        if ($needsApproval) {
            $pendingChanges = $house->mergePendingChanges($houseData);

            if (!empty($pendingChanges)) {
                $house->update([
                    'pending_changes' => $pendingChanges,
                    'status' => 'pending'
                ]);
                // LF-100365: não sair já — as fotografias do pedido aplicam-se
                // abaixo (como hoje, sem aprovação) em vez de se perderem.
                $sentForApproval = true;
            }
        } else {
            // LF-100650: o formulário envia sempre `is_active` (o «0» de uma
            // casa desligada não quer dizer «desliga-a outra vez»), por isso
            // gravar não muda quem a desligou; só o hook do modelo, quando ela
            // passa mesmo de ligada a desligada. Manter desligada uma casa que
            // um processo suspendeu é uma acção explícita (keepOff).
            $house->update($houseData);
        }

        // Handle agent photo removal
        if ($request->has('remove_agent_photo') && $request->remove_agent_photo) {
            if ($house->agent_photo) {
                $oldPath = str_replace('/storage/', '', $house->agent_photo);
                Storage::disk('public')->delete($oldPath);
            }
            $house->update([
                'agent_photo' => null,
            ]);
        }

        // Handle agent photo upload
        if ($request->hasFile('agent_photo')) {
            // Delete old photo if exists
            if ($house->agent_photo) {
                $oldPath = str_replace('/storage/', '', $house->agent_photo);
                Storage::disk('public')->delete($oldPath);
            }
            $path = $request->file('agent_photo')->store('agents', 'public');
            $house->update([
                'agent_photo' => Storage::url($path),
            ]);
        }

        // Handle deleted images
        if ($request->has('deleted_images')) {
            foreach ($request->deleted_images as $imageId) {
                // Scoped to this house, like image_orders below: an id from
                // another house must not delete that house's photo.
                $image = HouseImage::where('house_id', $house->id)->find($imageId);
                if ($image) {
                    $image->deleteWithFile();
                }
            }
        }

        // Handle image order updates
        if ($request->has('image_orders')) {
            foreach ($request->image_orders as $orderData) {
                $image = HouseImage::find($orderData['id']);
                if ($image && $image->house_id === $house->id) {
                    $image->update(['order' => $orderData['order']]);
                }
            }
        }

        // Handle new image uploads (LF-1421 — ver acima).
        if ($request->hasFile('images')) {
            $maxOrder = $house->images()->max('order') ?? -1;
            foreach ($request->file('images') as $index => $image) {
                HouseImage::storeFor($house, $image, $maxOrder + $index + 1);
            }
        }

        if ($sentForApproval) {
            return redirect()->route('admin.houses.index')->with('success', 'Alterações enviadas para aprovação.');
        }

        if ($energyCertificateBlocked) {
            return redirect()->route('admin.houses.index')
                ->with('warning', 'Casa atualizada, mas não publicada: falta o Certificado Energético (ou a exceção autorizada pela gestão).');
        }

        return redirect()->route('admin.houses.index')->with('success', 'Casa atualizada com sucesso.');
    }

    /**
     * Delete a house
     */
    public function destroy($id)
    {
        $house = House::findOrFail($id);
        Gate::authorize('delete', $house); // LF-100348: só a gestão apaga

        // Delete images
        foreach ($house->images as $image) {
            $image->deleteWithFile();
        }

        // Delete documents
        foreach ($house->documents as $document) {
            DocumentStorageService::deleteFile($document->path);
        }

        // Delete the directory on BOTH disks: nothing should be left behind on
        // the public one either (the images moved to the private disk in
        // LF-1421, the documents in LF-100089).
        Storage::disk('public')->deleteDirectory('houses/' . $house->id);
        Storage::disk(DocumentStorageService::DISK)->deleteDirectory('houses/' . $house->id);

        $house->delete();

        return redirect()->route('admin.houses.index')->with('success', 'Casa eliminada com sucesso.');
    }

    /**
     * LF-100650 — «Manter desligada»: a casa está fora do site porque um
     * processo suspendeu o anúncio, e a gestão quer que fique assim. Passa a
     * desligada pela gestão, e o «Voltar a publicar» do processo deixa de a
     * poder pôr no ar. O formulário de edição não diz isto (envia sempre o
     * `is_active`), por isso é uma acção própria.
     */
    public function keepOff($id)
    {
        $house = House::findOrFail($id);
        Gate::authorize('keepOff', $house);

        if ($house->is_active || $house->deactivated_by !== House::DEACTIVATED_BY_PROCESS) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'house' => 'Só se mantém desligada uma casa que um processo suspendeu e que está fora do site.',
            ]);
        }

        $house->deactivate(House::DEACTIVATED_BY_MANAGEMENT);

        return redirect()->back()->with('success', 'A casa fica desligada. O processo já não a pode voltar a publicar.');
    }

    /**
     * Toggle active status
     */
    public function toggleActive($id)
    {
        $house = House::findOrFail($id);
        // LF-100348: o agente dono pode tirar do ar; pôr no ar é da gestão.
        Gate::authorize('toggleActive', $house);
        // LF-1502 — pôr no ar pede o certificado ou a exceção; tirar do ar não.
        if (! $house->is_active && ! $house->mayBePublished()) {
            return redirect()->back()->with('error', House::ENERGY_CERTIFICATE_REFUSAL);
        }
        $house->is_active = !$house->is_active;
        $house->save();

        return redirect()->back()->with('success', 'Estado atualizado com sucesso.');
    }

    /**
     * Upload a document for a house
     */
    public function uploadDocument(Request $request, $id)
    {
        $house = House::findOrFail($id);
        Gate::authorize('update', $house); // LF-100348

        $validated = $request->validate([
            'file' => 'required|file|max:16384', // 16MB max
            'name' => 'nullable|string|max:255',
            'is_public' => 'boolean',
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

        // PRIVATE disk (LF-100089) — see the store() counterpart.
        $path = DocumentStorageService::storePersonalFile($file, 'houses/' . $house->id . '/documents');

        $document = Document::create([
            'name' => $validated['name'] ?? $file->getClientOriginalName(),
            'path' => $path,
            'size' => $fileSize,
            'url' => null,
            'is_public' => $validated['is_public'] ?? false,
            'house_id' => $house->id,
            'created_by' => Auth::id(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Documento carregado com sucesso.',
            'document' => [
                'id' => $document->id,
                'name' => $document->name,
                'url' => $document->viewUrl(),
                'is_public' => $document->is_public,
                'size' => $document->size,
            ],
        ]);
    }

    /**
     * Delete a document
     */
    public function deleteDocument(Request $request, $id, $documentId)
    {
        $house = House::findOrFail($id);
        Gate::authorize('update', $house); // LF-100348
        $document = Document::findOrFail($documentId);

        if ($document->house_id !== $house->id) {
            return response()->json([
                'success' => false,
                'message' => 'Documento não pertence a esta casa.',
            ], 403);
        }

        // Delete file from storage (either disk — legacy rows are public)
        DocumentStorageService::deleteFile($document->path);

        $document->delete();

        return response()->json([
            'success' => true,
            'message' => 'Documento eliminado com sucesso.',
        ]);
    }

    /**
     * Approve a pending house or pending changes
     */
    public function approve(Request $request, $id)
    {
        $house = House::findOrFail($id);
        Gate::authorize('approve', $house); // só a gestão (LF-100348: regra na HousePolicy)

        // LF-1502 — aprovar uma casa nova põe-na no ar; aprovar alterações
        // pendentes põe-na no ar se o agente pediu para a ativar.
        // Uma casa de antes da regra que já está no ar (pendente + ativa) não
        // «passa» a publicada: aprovar só limpa o pendente (revisão do #830).
        $publishes = ! $house->is_active && ($house->hasPendingChanges()
            ? ! empty($house->pending_changes['is_active']['new'] ?? null)
            : true);
        if ($publishes && ! $house->mayBePublished()) {
            return redirect()->back()->with('error', House::ENERGY_CERTIFICATE_REFUSAL);
        }

        // If there are pending changes, apply them
        if ($house->hasPendingChanges()) {
            $pendingChanges = $house->pending_changes;
            $updates = [];
            foreach ($pendingChanges as $key => $change) {
                $updates[$key] = $change['new'];
            }
            $house->update($updates);
            // LF-100650: aprovar uma desativação pedida é a gestão a desligar,
            // mesmo que um processo a tenha suspendido entretanto (sem isto a
            // casa ficava «suspensa pelo processo» e o consultor retomava-a).
            if (array_key_exists('is_active', $updates) && ! $updates['is_active']) {
                $house->deactivate(House::DEACTIVATED_BY_MANAGEMENT);
            }
            // LF-100365: o `is_active` das pendentes (ex.: o agente pediu para
            // desactivar) já foi aplicado acima; não se força a casa de volta
            // para o ar. Só a aprovação de uma casa nova a activa.
            $house->update([
                'pending_changes' => null,
                'status' => 'approved',
            ]);
        } else {
            // Approve new house
            $house->update([
                'status' => 'approved',
                'is_active' => true
            ]);
        }

        return redirect()->back()->with('success', 'Casa aprovada com sucesso.');
    }

    /**
     * Reject a pending house or pending changes
     */
    public function reject(Request $request, $id)
    {
        $house = House::findOrFail($id);
        Gate::authorize('approve', $house); // só a gestão (LF-100348: regra na HousePolicy)

        $validated = $request->validate([
            'rejection_reason' => 'nullable|string|max:500',
        ]);

        // LF-100576: the blank-line separator only goes between existing notes
        // and the rejection; on empty notes it made the text start with "\n\n".
        $notes = trim((string) $house->private_notes);
        $rejectionNote = ($notes === '' ? '' : $notes . "\n\n")
            . 'Rejeitado: ' . ($validated['rejection_reason'] ?? 'Sem razão especificada');

        // If there are pending changes, clear them and keep house approved
        // LF-1819 — rejeitar uma alteração não rejeita a casa: o aviso diz o que
        // aconteceu de facto (antes «Casa rejeitada.» nos dois casos).
        $rejectedChangesOnly = $house->hasPendingChanges();
        if ($rejectedChangesOnly) {
            $house->update([
                'pending_changes' => null,
                'status' => 'approved',
                'private_notes' => $rejectionNote,
            ]);
        } else {
            // Reject new house. LF-100650: recorded as a rejection, which the
            // process's «Voltar a publicar» can never undo.
            $house->deactivate(House::DEACTIVATED_BY_REJECTION, null, [
                'status' => 'rejected',
                'private_notes' => $rejectionNote,
            ]);
        }

        return redirect()->back()->with('success', $rejectedChangesOnly
            ? 'Alterações rejeitadas. A casa fica como estava.'
            : 'Casa rejeitada.');
    }

    /**
     * LF-1502 — o certificado e a exceção que vêm do formulário (store/update).
     *
     * O certificado é um documento DESTA casa: um dos novos (pelo índice do
     * upload) ou um que já existe. Qualquer pessoa que edita a casa o pode
     * marcar (é só dizer qual dos documentos é); a exceção é só da gestão
     * (HousePolicy::isManager — os que já aprovam e ativam casas) e fica com
     * quem e quando.
     *
     * @param  array<int, Document>  $createdDocuments  índice do upload => documento criado
     */
    private function applyEnergyCertificateInput(Request $request, House $house, array $createdDocuments): void
    {
        $index = $request->input('energy_certificate_index');
        if ($index !== null && $index !== '' && isset($createdDocuments[(int) $index])) {
            $house->markEnergyCertificate($createdDocuments[(int) $index]->id);
        } elseif ($request->filled('energy_certificate_document_id')) {
            $house->markEnergyCertificate((int) $request->input('energy_certificate_document_id'));
        }

        $user = Auth::user();
        if ($request->boolean('energy_certificate_override')
            && \App\Policies\HousePolicy::isManager($user)
            && ! $house->energyCertificateOverridden()) {
            $house->recordEnergyCertificateOverride($user);
            Log::info('House energy certificate override', ['house_id' => $house->id, 'by' => $user->id]);
        }
    }
}
