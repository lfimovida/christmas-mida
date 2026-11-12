<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\GeneralSetting;
use App\Support\MidaAccess;
use App\Support\MidaHistory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * LF-1737 item 3 — Admin → «História da Mida» (CEO e SuperAdmin) e a rota
 * que serve a fotografia a quem usa a Mida. Ver App\Support\MidaHistory.
 */
class MidaHistoryController extends Controller
{
    /** Defesa em profundidade: a rota já tem role:CEO|SuperAdmin. */
    private function checkAccess(): void
    {
        if (! Auth::user()?->hasAnyRole(['CEO', 'SuperAdmin'])) {
            abort(403);
        }
    }

    public function edit(): Response
    {
        $this->checkAccess();

        return Inertia::render('Admin/Mida/Historia', [
            'text' => MidaHistory::text(),
            'hasPhoto' => MidaHistory::hasPhoto(),
            'photoUrl' => MidaHistory::hasPhoto() ? route('mida.history.photo') : null,
            'maxLength' => MidaHistory::TEXT_MAX,
            'photoMaxKb' => MidaHistory::PHOTO_MAX_KB,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $this->checkAccess();

        $validated = $request->validate([
            'text' => 'nullable|string|max:'.MidaHistory::TEXT_MAX,
            // Raster só (sem SVG, que leva script), verificado pelo conteúdo.
            'photo' => 'nullable|file|image|mimes:jpg,jpeg,png,webp|mimetypes:image/jpeg,image/png,image/webp|max:'.MidaHistory::PHOTO_MAX_KB,
            'remove_photo' => 'sometimes|boolean',
        ], [
            'text.max' => 'O texto tem no máximo :max caracteres.',
            'photo.image' => 'A fotografia tem de ser uma imagem JPG, PNG ou WebP.',
            'photo.mimes' => 'A fotografia tem de ser uma imagem JPG, PNG ou WebP.',
            'photo.mimetypes' => 'A fotografia tem de ser uma imagem JPG, PNG ou WebP.',
            'photo.max' => 'A fotografia tem no máximo 5 MB.',
        ]);

        GeneralSetting::updateOrCreate(
            ['key' => MidaHistory::TEXT_KEY],
            ['value' => trim((string) ($validated['text'] ?? '')), 'type' => 'string',
                'description' => 'LF-1737 — «História da Mida»: texto da empresa, contado pela Mida só quando lhe perguntam.'],
        );

        $old = MidaHistory::photoPath();
        $disk = Storage::disk(MidaHistory::DISK);
        if ($request->hasFile('photo')) {
            $file = $request->file('photo');
            $extension = match ($file->getMimeType()) {
                'image/png' => 'png',
                'image/webp' => 'webp',
                default => 'jpg',
            };
            $path = $disk->putFileAs(MidaHistory::DIRECTORY, $file, Str::random(40).'.'.$extension);
            if ($path === false) {
                return back()->withErrors(['photo' => 'Não foi possível guardar a fotografia. Tente novamente.']);
            }
            $this->setPhoto($path);
            $this->deleteOld($old);
        } elseif ($request->boolean('remove_photo') && $old !== null) {
            $this->setPhoto('');
            $this->deleteOld($old);
        }

        return back()->with('success', 'História da Mida guardada.');
    }

    /** A fotografia, a quem usa a Mida; a mais ninguém (404, como as outras rotas da Mida). */
    public function photo(): BinaryFileResponse
    {
        if (! MidaAccess::chatForUser(Auth::user(), request()) || ! MidaHistory::hasPhoto()) {
            abort(404);
        }
        $path = MidaHistory::photoPath();
        $response = response()->file(Storage::disk(MidaHistory::DISK)->path($path), [
            'Content-Type' => match (pathinfo($path, PATHINFO_EXTENSION)) {
                'png' => 'image/png',
                'webp' => 'image/webp',
                default => 'image/jpeg',
            },
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->headers->set('Cache-Control', 'private, max-age=300');

        return $response;
    }

    private function setPhoto(string $path): void
    {
        GeneralSetting::updateOrCreate(
            ['key' => MidaHistory::PHOTO_KEY],
            ['value' => $path, 'type' => 'string', 'description' => 'LF-1737 — fotografia da «História da Mida» (disco privado).'],
        );
    }

    /** Os discos não lançam exceção quando o apagar falha: lê-se o retorno. */
    private function deleteOld(?string $old): void
    {
        if ($old !== null && ! Storage::disk(MidaHistory::DISK)->delete($old)) {
            Log::warning('LF-1737: a fotografia anterior da História da Mida não foi apagada.', ['path' => $old]);
        }
    }
}
