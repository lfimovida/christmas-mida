<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class NotificationsController extends Controller
{
    /**
     * Display user's notifications
     */
    public function index(Request $request): Response
    {
        $user = Auth::user();

        $notifications = $user->notifications()
            ->orderBy('created_at', 'desc')
            ->paginate(20);

        // LF-1468 — o link do push (/notificacoes?id=<uuid>): só uma notificação
        // do próprio utilizador conta; entra na página mesmo que seja mais
        // antiga que as 20 primeiras, fica lida e a página destaca-a. Um id
        // alheio ou inexistente é ignorado, sem pista nenhuma.
        $highlightId = null;
        $requested = $request->query('id');
        if (is_string($requested) && Str::isUuid($requested)) {
            $target = $user->notifications()->whereKey($requested)->first();
            if ($target) {
                if (! $target->read_at) {
                    $target->markAsRead();
                }
                if (! $notifications->getCollection()->contains('id', $target->id)) {
                    $notifications->setCollection($notifications->getCollection()->prepend($target));
                }
                $highlightId = $target->id;
            }
        }

        return Inertia::render('Notifications/Index', [
            'notifications' => $notifications,
            'highlightId' => $highlightId,
        ]);
    }

    /**
     * Get unread notifications count (for badge)
     */
    public function unreadCount()
    {
        $user = Auth::user();
        return response()->json([
            'count' => $user->unreadNotifications->count(),
        ]);
    }

    /**
     * Mark notification as read
     */
    public function markAsRead($id)
    {
        $user = Auth::user();
        $notification = $user->notifications()->findOrFail($id);
        $notification->markAsRead();

        return redirect()->back();
    }

    /**
     * Mark all notifications as read
     */
    public function markAllAsRead()
    {
        $user = Auth::user();
        $user->unreadNotifications->markAsRead();

        return redirect()->back();
    }
}
