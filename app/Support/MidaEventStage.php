<?php

namespace App\Support;

use App\Models\MidaConversation;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * LF-1737 (André 27/11, «if we refresh we lose the team»): what the stage needs to survive a
 * reload (laptop asleep, Chrome crash, the link opened again): the conversation (so Mida keeps
 * everything she said, teams included), the open game, the countdown, the names on screen and
 * the teams line. Like the scoreboard (MidaEventGames::board), it lives in the cache for the
 * event's two days, per event account, never in the database. Every field is checked: the
 * conversation must be this account's, the game one of the list.
 */
final class MidaEventStage
{
    public const TTL_SECONDS = MidaEventGames::BOARD_TTL_SECONDS;

    /**
     * t34 27/11: a new build starts clean (tests before an update never carry into the dinner):
     * the key carries this build's id, the hash of the Vite manifest, which changes on every build.
     */
    public static function build(): string
    {
        $manifest = public_path('build/manifest.json');

        return is_file($manifest) ? substr((string) md5_file($manifest), 0, 12) : 'nobuild';
    }

    private static function key(User $user): string
    {
        return 'mida-event-stage:'.self::build().':'.$user->id;
    }

    /** «Recomeçar do zero» (t73/t75/t34): the next load starts a new conversation. */
    public static function forget(User $user): void
    {
        Cache::forget(self::key($user));
    }

    /** @param  array<string, mixed>  $input */
    public static function save(User $user, array $input): ?array
    {
        if (($input['reset'] ?? false) === true) {
            self::forget($user);

            return null;
        }
        $conversationId = (int) ($input['conversation_id'] ?? 0);
        if ($conversationId <= 0 || ! MidaConversation::query()->whereKey($conversationId)->where('user_id', $user->id)->exists()) {
            $conversationId = 0;
        }
        $keys = array_column(MidaEventGames::all(), 'key');
        $game = is_string($input['game'] ?? null) && in_array($input['game'], $keys, true) ? $input['game'] : null;
        $now = (int) floor(microtime(true) * 1000);
        $timerEnd = is_numeric($input['timer_end'] ?? null) ? (int) $input['timer_end'] : 0;
        $timerEnd = $game !== null && $timerEnd > $now && $timerEnd <= $now + 900_000 ? $timerEnd : null;
        $guests = [];
        foreach (array_slice(is_array($input['guests'] ?? null) ? array_values($input['guests']) : [], 0, 60) as $g) {
            $name = is_array($g) && is_string($g['name'] ?? null) ? mb_substr(trim($g['name']), 0, 60) : '';
            if ($name !== '') {
                $guests[] = ['name' => $name, 'area' => is_string($g['area'] ?? null) ? mb_substr(trim($g['area']), 0, 60) : ''];
            }
        }
        $teams = is_string($input['teams'] ?? null) ? mb_substr(trim($input['teams']), 0, 1500) : '';

        $state = ['conversation_id' => $conversationId ?: null, 'game' => $game, 'timer_end' => $timerEnd, 'guests' => $guests, 'teams' => $teams, 'saved_at' => $now];
        Cache::put(self::key($user), $state, self::TTL_SECONDS);

        return $state;
    }

    /** The saved stage plus the scoreboard of its conversation, or null. */
    public static function restore(User $user): ?array
    {
        $state = Cache::get(self::key($user));
        if (! is_array($state) || empty($state['conversation_id'])) {
            return null;
        }
        // The conversation may have been deleted since: start fresh then.
        if (! MidaConversation::query()->whereKey($state['conversation_id'])->where('user_id', $user->id)->exists()) {
            return null;
        }
        $state['board'] = MidaEventGames::board((int) $state['conversation_id']);

        return $state;
    }
}
