<?php

namespace App\Services\MidaMeet;

use App\Models\MidaMeeting;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/** Copies immutable artifacts; existence or elapsed time is never a receipt. */
class MeetingArtifacts
{
    public const DISK = 'local';

    public function __construct(private WorkerClient $worker) {}

    public function copyFromWorker(MidaMeeting $meeting): bool
    {
        return MeetingLock::run($meeting->id, function () use ($meeting): bool {
            $meeting->refresh();
            if (! $meeting->generation || $meeting->data_purged_at || ! $meeting->isFinished()) {
                return false;
            }
            $manifest = $this->worker->manifest($meeting);
            if (($manifest['uuid'] ?? null) !== $meeting->uuid
                || ($manifest['generation'] ?? null) !== $meeting->generation
                || ! in_array($manifest['status'] ?? null, ['ended', 'failed'], true)) {
                throw new RuntimeException('Artifact manifest identity or terminal state mismatch');
            }
            $complete = true;
            foreach (MidaMeeting::ARTIFACTS as $kind) {
                $entry = $manifest['artifacts'][$kind] ?? [];
                if (($entry['status'] ?? null) === 'not_produced') {
                    $this->receipt($meeting, $kind, ['status' => 'not_produced', 'generation' => $meeting->generation]);

                    continue;
                }
                if (($entry['status'] ?? null) !== 'ready') {
                    $complete = false;

                    continue;
                }
                $this->validateEntry($kind, $entry);
                if ($this->expired($meeting, $kind)) {
                    $complete = false;

                    continue;
                }
                $receipt = $meeting->artifact_receipts[$kind] ?? null;
                if (! $this->verifiedReceipt($meeting, $entry, $receipt)) {
                    $response = $this->worker->artifact($meeting, $kind);
                    if ($response === null) {
                        $complete = false;

                        continue;
                    }
                    $path = $meeting->storageDir().'/'.$meeting->generation.'/'.$kind.'-'.$entry['sha256'].$this->extension($kind, $entry['content_type']);
                    $this->transfer($response->toPsrResponse()->getBody(), $path, $kind, $entry);
                    $receipt = ['status' => 'ready', 'generation' => $meeting->generation, 'size' => $entry['size'],
                        'sha256' => $entry['sha256'], 'content_type' => $entry['content_type'], 'path' => $path,
                        'verified_at' => now()->toIso8601String()];
                    $this->receipt($meeting, $kind, $receipt);
                }
                if ($kind === 'minutes') {
                    $text = file_get_contents(Storage::disk(self::DISK)->path($receipt['path']));
                    MeetingMinutes::store($meeting, $text, $meeting->generation, $manifest['usage'] ?? null);
                    $meeting->refresh();
                    if (! $meeting->minutes_received_at) {
                        $complete = false;
                    }
                } else {
                    $meeting->forceFill([$kind.'_path' => $receipt['path']])->save();
                }
            }
            $meeting->refresh();

            return $complete && $this->receiptsIntact($meeting);
        });
    }

    public function receiptsIntact(MidaMeeting $meeting): bool
    {
        foreach (MidaMeeting::ARTIFACTS as $kind) {
            $receipt = $meeting->artifact_receipts[$kind] ?? null;
            if (! is_array($receipt) || ($receipt['generation'] ?? null) !== $meeting->generation) {
                return false;
            }
            if (($receipt['status'] ?? null) === 'not_produced') {
                continue;
            }
            if (! $this->verifiedReceipt($meeting, $receipt, $receipt)) {
                return false;
            }
        }

        return true;
    }

    private function verifiedReceipt(MidaMeeting $meeting, array $entry, ?array $receipt): bool
    {
        if (! $receipt || ($receipt['status'] ?? null) !== 'ready' || ($receipt['generation'] ?? null) !== $meeting->generation
            || ($receipt['size'] ?? null) !== ($entry['size'] ?? null) || ($receipt['sha256'] ?? null) !== ($entry['sha256'] ?? null)
            || ! is_string($receipt['path'] ?? null)
            || ! str_starts_with($receipt['path'], $meeting->storageDir().'/'.$meeting->generation.'/')) {
            return false;
        }
        $path = Storage::disk(self::DISK)->path($receipt['path']);

        return is_file($path) && filesize($path) === $entry['size'] && hash_equals($entry['sha256'], hash_file('sha256', $path));
    }

    private function validateEntry(string $kind, array $entry): void
    {
        $limit = $kind === 'recording' ? 2 * 1024 * 1024 * 1024 : 16 * 1024 * 1024;
        if (! is_int($entry['size'] ?? null) || $entry['size'] <= 0 || $entry['size'] > $limit
            || ! is_string($entry['sha256'] ?? null) || ! preg_match('/^[a-f0-9]{64}$/D', $entry['sha256'])
            || ! is_string($entry['content_type'] ?? null)) {
            throw new RuntimeException('Invalid artifact manifest');
        }
        $type = strtolower(trim(explode(';', $entry['content_type'])[0]));
        $allowed = $kind === 'recording' ? ['video/mp4', 'video/webm', 'audio/mpeg']
            : ($kind === 'minutes' ? ['text/markdown', 'text/plain'] : ['text/plain', 'application/json']);
        if (! in_array($type, $allowed, true)) {
            throw new RuntimeException('Invalid artifact content type');
        }
    }

    /** Temporary and final files share a filesystem; failures never publish a receipt. */
    protected function transfer(\Psr\Http\Message\StreamInterface $source, string $path, string $kind, array $entry): void
    {
        $disk = Storage::disk(self::DISK);
        if (! $disk->makeDirectory(dirname($path))) {
            throw new RuntimeException('Artifact directory unavailable');
        }
        $temp = $disk->path($path.'.'.Str::uuid().'.part');
        $output = @fopen($temp, 'xb');
        if ($output === false) {
            throw new RuntimeException('Artifact temporary file unavailable');
        }
        @chmod($temp, 0600);
        $hash = hash_init('sha256');
        $size = 0;
        try {
            while (! $source->eof()) {
                $chunk = $source->read(65536);
                if ($chunk === '' && ! $source->eof()) {
                    throw new RuntimeException('Artifact stream interrupted');
                }
                $size += strlen($chunk);
                if ($size > $entry['size']) {
                    throw new RuntimeException('Artifact stream exceeds manifest size');
                }
                hash_update($hash, $chunk);
                $offset = 0;
                while ($offset < strlen($chunk)) {
                    $written = $this->writeChunk($output, substr($chunk, $offset));
                    if ($written === false || $written === 0) {
                        throw new RuntimeException('Artifact disk write failed');
                    }
                    $offset += $written;
                }
            }
            if ($size !== $entry['size'] || ! hash_equals($entry['sha256'], hash_final($hash))) {
                throw new RuntimeException('Artifact checksum or size mismatch');
            }
            if (! fflush($output) || ! fsync($output)) {
                throw new RuntimeException('Artifact disk sync failed');
            }
            fclose($output);
            $output = null;
            $this->validateFormat($temp, $kind, $entry['content_type']);
            if (! $this->publish($temp, $disk->path($path))) {
                throw new RuntimeException('Artifact atomic publication failed');
            }
        } finally {
            $source->close();
            if (is_resource($output)) {
                fclose($output);
            }
            if (is_file($temp)) {
                @unlink($temp);
            }
        }
    }

    protected function writeChunk($output, string $chunk): int|false
    {
        return fwrite($output, $chunk);
    }

    protected function publish(string $temp, string $target): bool
    {
        return @rename($temp, $target);
    }

    private function validateFormat(string $path, string $kind, string $type): void
    {
        if ($kind === 'recording') {
            $input = fopen($path, 'rb');
            $head = fread($input, 16);
            fclose($input);
            $valid = str_contains($type, 'mpeg')
                ? $this->isMp3($path)
                : (str_contains($type, 'webm') ? str_starts_with($head, "\x1a\x45\xdf\xa3") : substr($head, 4, 4) === 'ftyp');
            if (! $valid) {
                throw new RuntimeException('Artifact media container invalid');
            }

            return;
        }
        $text = file_get_contents($path);
        if (! mb_check_encoding($text, 'UTF-8') || trim($text) === '') {
            throw new RuntimeException('Artifact text invalid');
        }
        if (str_contains($type, 'json')) {
            json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        }
    }

    private function isMp3(string $path): bool
    {
        $input = fopen($path, 'rb');
        try {
            $head = fread($input, 10);
            $offset = 0;
            if (str_starts_with($head, 'ID3')) {
                if (strlen($head) < 10 || ! in_array(ord($head[3]), [2, 3, 4], true)) {
                    return false;
                }
                $size = 0;
                for ($i = 6; $i < 10; $i++) {
                    if (ord($head[$i]) >= 128) {
                        return false;
                    }
                    $size = ($size << 7) | ord($head[$i]);
                }
                $offset = 10 + $size + (ord($head[3]) === 4 && (ord($head[5]) & 0x10) ? 10 : 0);
            }
            if ($offset + 4 >= filesize($path) || fseek($input, $offset) !== 0) {
                return false;
            }
            $frame = fread($input, 4);

            return strlen($frame) === 4 && ord($frame[0]) === 0xFF && (ord($frame[1]) & 0xE0) === 0xE0
                && (ord($frame[1]) & 0x18) !== 0x08 && (ord($frame[1]) & 0x06) === 0x02
                && ! in_array(ord($frame[2]) >> 4, [0, 15], true) && (ord($frame[2]) & 0x0C) !== 0x0C;
        } finally {
            fclose($input);
        }
    }

    private function receipt(MidaMeeting $meeting, string $kind, array $receipt): void
    {
        $receipts = $meeting->artifact_receipts ?? [];
        $receipts[$kind] = $receipt;
        unset($receipts['_ack']);
        $meeting->forceFill(['artifact_receipts' => $receipts])->save();
    }

    private function expired(MidaMeeting $meeting, string $kind): bool
    {
        if ($kind === 'minutes') {
            return false;
        }
        $days = (int) config('services.mida_meet.retention.'.($kind === 'recording' ? 'recording_days' : 'transcript_days'), $kind === 'recording' ? 30 : 90);

        return ($meeting->ended_at ?? $meeting->created_at)->lt(now()->subDays($days));
    }

    public function deleteFile(?string $path): bool
    {
        if (! $path || ! Storage::disk(self::DISK)->exists($path)) {
            return true;
        }
        if (! Storage::disk(self::DISK)->delete($path)) {
            Log::warning('Mida meeting artifact purge failed');

            return false;
        }

        return true;
    }

    /** Include superseded hashes, generations and interrupted transfers, but keep minutes. */
    public function deleteCopies(MidaMeeting $meeting, string $kind): bool
    {
        $deleted = true;
        foreach (Storage::disk(self::DISK)->allFiles($meeting->storageDir()) as $path) {
            $name = basename($path);
            $pattern = $kind === 'recording'
                ? '/^recording(?:-[a-f0-9]{64})?\.(?:mp4|webm|mp3)(?:\.[a-f0-9-]{36}\.part|\.part)?$/D'
                : '/^transcript(?:-[a-f0-9]{64})?\.(?:txt|json)(?:\.[a-f0-9-]{36}\.part|\.part)?$/D';
            if (preg_match($pattern, $name) && ! $this->deleteFile($path)) {
                $deleted = false;
            }
        }

        return $deleted;
    }

    private function extension(string $kind, string $type): string
    {
        return $kind === 'recording' ? (str_contains($type, 'mpeg') ? '.mp3' : (str_contains($type, 'webm') ? '.webm' : '.mp4'))
            : ($kind === 'minutes' ? '.md' : (str_contains($type, 'json') ? '.json' : '.txt'));
    }
}
