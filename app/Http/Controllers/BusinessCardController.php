<?php

namespace App\Http\Controllers;

use App\Http\Middleware\StaffManagementAccess;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * LF-1493 — «cartão de visita» do agente (imagem ou PDF) no perfil.
 *
 * Disco privado, nome aleatório, servido só por esta rota autenticada. Vê-o o
 * próprio e quem abre a ficha dele (mesma regra do StaffController::edit:
 * papéis de gestão, e o DE/DDJ só na sua equipa). Carrega/remove o próprio e o
 * CEO/SuperAdmin pelo outro.
 */
class BusinessCardController extends Controller
{
    public const MAX_KB = 5120;

    /** Tipo detetado pelos bytes => extensão guardada. */
    private const TYPES = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
        'application/pdf' => 'pdf',
    ];

    private const MIME_BY_EXT = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp', 'pdf' => 'application/pdf'];

    public static function canView(User $viewer, User $target): bool
    {
        if ($viewer->is($target)) {
            return true;
        }
        // SuperAdmin gere (canManage), logo também vê.
        if ($viewer->hasRole('SuperAdmin')) {
            return true;
        }
        // Mesma porta da ficha (staff.access): o Gestor de Crédito só abre a
        // listagem, nunca uma ficha — StaffManagementAccess redireciona-o.
        $ficha = array_diff(StaffManagementAccess::ROLES, ['CreditTeamManager']);
        if (! $viewer->hasAnyRole($ficha)) {
            return false;
        }

        return ! app(StaffController::class)->isTeamRestricted($viewer)
            || $viewer->getTeamMembers()->contains('id', $target->id);
    }

    public static function canManage(User $actor, User $target): bool
    {
        return $actor->is($target) || $actor->hasAnyRole(['CEO', 'SuperAdmin']);
    }

    public function show(Request $request, User $user): Response
    {
        abort_unless(self::canView($request->user(), $user), 403, 'Não tem permissão para ver este cartão de visita.');

        $path = $user->business_card_path;
        $disk = Storage::disk('private');
        try {
            $present = $path && $disk->exists($path);
        } catch (\Throwable $e) {
            return $this->unreadable($user, $e->getMessage());
        }
        abort_unless($present, 404, 'Cartão de visita não encontrado.');

        try {
            $stream = $disk->readStream($path);
        } catch (\Throwable $e) {
            return $this->unreadable($user, $e->getMessage());
        }
        if (! is_resource($stream)) {
            return $this->unreadable($user, 'readStream devolveu falso');
        }

        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return response()->stream(function () use ($stream) {
            fpassthru($stream);
            fclose($stream);
        }, 200, [
            'Content-Type' => self::MIME_BY_EXT[$ext] ?? 'application/octet-stream',
            'Content-Disposition' => 'inline; filename="cartao-visita.'.$ext.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function store(Request $request, User $user): RedirectResponse
    {
        abort_unless(self::canManage($request->user(), $user), 403, 'Não tem permissão para alterar este cartão de visita.');

        $request->validate([
            'business_card' => ['required', 'file', 'max:'.self::MAX_KB],
        ], [
            'business_card.required' => 'Escolha um ficheiro.',
            'business_card.file' => 'O ficheiro não é válido.',
            'business_card.max' => 'O ficheiro não pode exceder 5 MB.',
        ]);

        $file = $request->file('business_card');
        $ext = self::TYPES[$this->sniffMime($file->getRealPath())] ?? null;
        if (! $ext) {
            return back()->withErrors(['business_card' => 'Formato não suportado. Envie uma imagem PNG, JPG ou WebP, ou um PDF.']);
        }

        $stored = Storage::disk('private')->putFileAs('business-cards', $file, Str::random(40).'.'.$ext);
        if ($stored === false) {
            Log::error('LF-1493: falha a gravar o cartão de visita.', ['user_id' => $user->id]);

            return back()->withErrors(['business_card' => 'Não foi possível guardar o ficheiro. Tente novamente.']);
        }

        $old = $user->business_card_path;
        $user->forceFill(['business_card_path' => $stored])->save();
        if ($old && $old !== $stored) {
            $user->purgeBusinessCardFile($old);
        }

        return back()->with('success', 'Cartão de visita guardado.');
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        abort_unless(self::canManage($request->user(), $user), 403, 'Não tem permissão para alterar este cartão de visita.');

        $old = $user->business_card_path;
        if ($old && ! $user->purgeBusinessCardFile($old)) {
            return back()->withErrors(['business_card' => 'Não foi possível remover o ficheiro. Tente novamente.']);
        }
        $user->forceFill(['business_card_path' => null])->save();

        return back()->with('success', 'Cartão de visita removido.');
    }

    private function sniffMime(?string $realPath): ?string
    {
        if (! $realPath || ! is_readable($realPath)) {
            return null;
        }
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($realPath);

        return $mime === false ? null : $mime;
    }

    private function unreadable(User $user, string $why): Response
    {
        Log::error('LF-1493: cartão de visita ilegível.', ['user_id' => $user->id, 'why' => $why]);
        abort(500, 'Não foi possível abrir o cartão de visita.');
    }
}
