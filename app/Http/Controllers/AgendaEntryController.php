<?php

namespace App\Http\Controllers;

use App\Models\AgendaEntry;
use App\Support\Features;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * LF-1712 (Plataforma 2.0, AG3) — S1: ler a própria agenda.
 *
 * Só as entradas de quem pede (nunca um owner vindo do pedido: ver a agenda de
 * outra pessoa é a vista de equipa, LF-1706). Uma entrada cujo registo a
 * pessoa deixou de conseguir abrir (lead reatribuída, processo fora da equipa)
 * mantém hora e tipo mas perde título, local e ligação.
 */
class AgendaEntryController extends Controller
{
    /** Janela máxima de um pedido (dois meses e pouco: a vista «Mês» com margens). */
    public const MAX_RANGE_DAYS = 62;

    public function index(Request $request): JsonResponse
    {
        abort_unless(Features::agenda(), 404);

        $validated = $request->validate([
            'de' => ['required', 'date_format:Y-m-d'],
            'ate' => ['required', 'date_format:Y-m-d', 'after_or_equal:de'],
        ]);

        // Os dias são de Lisboa (o fuso da app) e as horas estão guardadas em
        // hora de parede desse fuso (AgendaEntry::toAppWallClock), por isso os
        // limites comparam-se nesse fuso, já formatados: nunca em UTC, que no
        // verão recuava 1 h e tirava as entradas das 23:xx / 00:xx do dia certo.
        $tz = AgendaEntry::appTimezone();
        $from = Carbon::createFromFormat('Y-m-d', $validated['de'], $tz)->startOfDay();
        $to = Carbon::createFromFormat('Y-m-d', $validated['ate'], $tz)->endOfDay();
        $fromWall = $from->format('Y-m-d H:i:s');
        $toWall = $to->format('Y-m-d H:i:s');
        // Dias de calendário, os dois incluídos: de=01/01 e ate=03/03 são 62.
        if ((int) round($from->diffInDays($to->copy()->startOfDay())) + 1 > self::MAX_RANGE_DAYS) {
            throw ValidationException::withMessages([
                'ate' => 'O intervalo não pode passar de '.self::MAX_RANGE_DAYS.' dias.',
            ]);
        }

        $user = $request->user();
        $entries = AgendaEntry::ownedBy($user)
            ->where('starts_at', '<=', $toWall)
            ->where(fn ($q) => $q->where('starts_at', '>=', $fromWall)
                ->orWhere(fn ($q) => $q->whereNotNull('ends_at')->where('ends_at', '>=', $fromWall)))
            ->orderBy('starts_at')
            ->orderBy('id')
            ->limit(500)
            ->get();

        $visible = AgendaEntry::visibleSubjectIds($entries, $user);

        return response()->json([
            'entries' => $entries->map(function (AgendaEntry $e) use ($visible) {
                // §8: a reunião sem registo é só de quem a marcou (S1 lê só a própria agenda).
                $open = $e->isRecordlessMeeting() || isset($visible[$e->subject_type][(int) $e->subject_id]);

                return [
                    'id' => $e->id,
                    'type' => $e->type,
                    'status' => $e->status,
                    'source' => $e->source,
                    'starts_at' => $e->starts_at?->toIso8601String(),
                    'ends_at' => $e->ends_at?->toIso8601String(),
                    'all_day' => $e->all_day,
                    'done_at' => $e->done_at?->toIso8601String(),
                    'hidden' => ! $open,
                    'title' => $open ? $e->title : null,
                    'location' => $open ? $e->location : null,
                    'subject' => $open && $e->subject_type !== null ? ['type' => $e->subject_type, 'id' => (int) $e->subject_id] : null,
                ];
            })->values(),
        ]);
    }
}
