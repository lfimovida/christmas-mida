<?php

namespace App\Services\MidaMeet;

use App\Models\MidaMeeting;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Str;

final class MeetingPdf
{
    public function render(MidaMeeting $meeting, string $kind, string $source): string
    {
        $markdown = $kind === 'minutes' ? self::withMeetingTitle($source, (string) $meeting->title) : null;
        $transcript = $kind === 'transcript' ? $this->transcriptRows($meeting, $source) : [];

        $html = $markdown === null ? null : Str::markdown($markdown, [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]);
        $html = $html === null ? null : preg_replace('/<img\b[^>]*>/i', '', $html);
        $pdf = Pdf::setOption('isRemoteEnabled', false)->loadView('pdf.mida-meeting', [
            'meeting' => $meeting,
            'kind' => $kind,
            'markdown' => $html,
            'warnings' => $kind === 'minutes' ? $this->warnings($source, $meeting->participants ?? []) : [],
            'transcript' => $transcript,
        ])->setPaper('a4');
        $pdf->render();
        $pdf->getDomPDF()->getCanvas()->page_text(56, 806, 'Documento gerado pela LF Seguros · Página {PAGE_NUM} de {PAGE_COUNT}', $pdf->getDomPDF()->getFontMetrics()->getFont('DejaVu Sans'), 8.5, [0.38, 0.38, 0.38]);

        return $pdf->output();
    }

    /** Igual a minutesWithMeetingTitle (resources/js/lib/midaMeetings.js): o título genérico do worker dá lugar ao da reunião. */
    public static function withMeetingTitle(string $text, string $title): string
    {
        $title = trim((string) preg_replace('/[\r\n]+/', ' ', $title));
        if ($title === '') {
            return $text;
        }

        return (string) preg_replace_callback('/^#\h+Ata\h+—\h+Reunião\h+—\h+ata para revisão\h*$/mu', fn () => '# Ata — '.$title, $text, 1);
    }

    private function warnings(string $text, array $participants): array
    {
        $section = function (string $title) use ($text): string {
            preg_match('/(?:^|\n)#{1,6}\h+'.preg_quote($title, '/').'[^\n]*\n(.*?)(?=\n#{1,6}\h|\z)/isu', $text, $match);

            return $match[1] ?? '';
        };
        $warnings = [];
        if (preg_match_all('/\[\d+:\d{2}\]/', $section('Resumo')) >= 2) {
            $warnings[] = 'O resumo cita falas da transcrição em vez de as resumir. Reveja-o antes de partilhar a ata.';
        }
        if (preg_match('/\[\d+:\d{2}\].*Mida:/u', $section('Decisões'))) {
            $warnings[] = 'As decisões recebidas incluem falas transcritas da Mida. Confirme possíveis repetições no conteúdo gerado.';
        }
        if ($participants !== [] && str_contains($section('Participantes'), '(nenhuma)')) {
            $warnings[] = 'A ata recebida não incluiu os participantes identificados pela fonte da reunião.';
        }

        return $warnings;
    }

    /** Sem as duas datas, uma hora relativa pode ir até um dia (o teto do worker durante a reunião). */
    private const DEFAULT_MAX_SECONDS = 86400.0;

    /** As horas do Recall contam do início da gravação, que vem depois do started_at. */
    private const DURATION_SLACK_SECONDS = 300;

    /**
     * LF-100703 — duração observada da reunião + folga, ou um dia sem started_at/ended_at.
     * Igual a maxRelSeconds em tools/mida-meet/lib/report.js.
     */
    public static function maxSeconds(MidaMeeting $meeting): float
    {
        $start = $meeting->started_at;
        $end = $meeting->ended_at;
        if ($start === null || $end === null || $end->lessThan($start)) {
            return self::DEFAULT_MAX_SECONDS;
        }

        return (float) ($end->getTimestamp() - $start->getTimestamp()) + self::DURATION_SLACK_SECONDS;
    }

    /** As linhas do PDF da transcrição, com o teto DESTA reunião (o que render() usa). */
    public function transcriptRows(MidaMeeting $meeting, string $source): array
    {
        return $this->transcript($source, self::maxSeconds($meeting));
    }

    private function transcript(string $source, float $maxSeconds = self::DEFAULT_MAX_SECONDS): array
    {
        $decoded = json_decode($source, true);
        if (is_array($decoded) && array_is_list($decoded)) {
            $rows = [];
            foreach ($decoded as $segment) {
                if (! is_array($segment)) {
                    continue;
                }
                $words = is_array($segment['words'] ?? null) ? array_values(array_filter($segment['words'], 'is_array')) : [];
                $text = trim(implode(' ', array_map(fn ($word) => is_scalar($word['text'] ?? null) ? (string) $word['text'] : '', $words)));
                if ($text === '') {
                    continue;
                }
                $seconds = $words[0]['start_timestamp']['relative'] ?? null;
                $time = $this->time($seconds, $maxSeconds);
                $name = $segment['participant']['name'] ?? null;
                $rows[] = [
                    'time' => $time,
                    '_seconds' => $time === '--:--' ? INF : (float) $seconds,
                    'speaker' => is_string($name) && trim($name) !== '' ? $name : 'Participante não associado',
                    'text' => $text,
                ];
            }
            usort($rows, fn ($a, $b) => $a['_seconds'] <=> $b['_seconds']);

            return array_map(fn ($row) => array_diff_key($row, ['_seconds' => true]), $rows);
        }

        $rows = [];
        foreach (preg_split('/\R/u', $source, -1, PREG_SPLIT_NO_EMPTY) as $line) {
            if (preg_match('/^\[([^\]]+)\]\s*(.*?):\s*(.*)$/u', $line, $m)) {
                $rows[] = ['time' => $m[1], 'speaker' => $m[2] ?: 'Participante não associado', 'text' => $m[3], '_sort' => $this->parseTime($m[1])];
            } else {
                $rows[] = ['time' => '--:--', 'speaker' => 'Participante não associado', 'text' => $line, '_sort' => INF];
            }
        }
        usort($rows, fn ($a, $b) => $a['_sort'] <=> $b['_sort']);

        return array_map(fn ($row) => array_diff_key($row, ['_sort' => true]), $rows);
    }

    /**
     * LF-100703 — a regra ÚNICA (igual a relTime em tools/mida-meet/lib/report.js): um número JSON (a
     * string "5" é dado anómalo), finito, >= 0 e <= a duração observada da reunião; senão, hora
     * desconhecida («--:--», no fim). Como o teto é no máximo a duração real, nunca chega ao limite do int.
     */
    private function time(mixed $seconds, float $maxSeconds = self::DEFAULT_MAX_SECONDS): string
    {
        if ((! is_int($seconds) && ! is_float($seconds)) || ! is_finite((float) $seconds) || $seconds < 0 || $seconds > $maxSeconds) {
            return '--:--';
        }
        $seconds = max(0, (int) round((float) $seconds));

        return sprintf('%02d:%02d', intdiv($seconds, 60), $seconds % 60);
    }

    private function parseTime(string $time): float
    {
        return preg_match('/^(\d+):(\d{2})$/', trim($time), $m) ? ((int) $m[1] * 60) + (int) $m[2] : INF;
    }
}
