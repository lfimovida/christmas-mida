<?php

namespace Tests\Unit;

use App\Support\VideoDuration;
use PHPUnit\Framework\TestCase;

/**
 * LF-271 — leitura da duração a partir do PRÓPRIO ficheiro (ISO BMFF).
 *
 * É a rede de segurança que evita que os vídeos antigos (carregados antes de a
 * coluna `duration` existir) fiquem impossíveis de concluir agora que o servidor
 * deixou de aceitar a duração enviada pelo cliente.
 */
class VideoDurationTest extends TestCase
{
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    private function tempFile(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'vid');
        file_put_contents($path, $contents);
        $this->tempFiles[] = $path;

        return $path;
    }

    private function box(string $type, string $payload): string
    {
        return pack('N', strlen($payload) + 8) . $type . $payload;
    }

    /**
     * mvhd versão 0: timescale e duration em 32 bits.
     */
    private function mvhdV0(int $timescale, int $duration): string
    {
        $payload = pack('N', 0)            // version 0 + flags
            . pack('N', 0)                  // creation time
            . pack('N', 0)                  // modification time
            . pack('N', $timescale)
            . pack('N', $duration)
            . str_repeat("\0", 80);         // rate/volume/matrix/... (ignorados)

        return $this->box('mvhd', $payload);
    }

    /**
     * mvhd versão 1: timestamps em 64 bits e duration em 64 bits.
     */
    private function mvhdV1(int $timescale, int $duration): string
    {
        $payload = pack('N', 0x01000000)   // version 1 + flags
            . str_repeat("\0", 16)          // creation + modification (64 bits cada)
            . pack('N', $timescale)
            . pack('N', 0) . pack('N', $duration)
            . str_repeat("\0", 80);

        return $this->box('mvhd', $payload);
    }

    private function mp4(string $mvhd): string
    {
        return $this->box('ftyp', 'isom' . pack('N', 512) . 'isomavc1')
            . $this->box('moov', $mvhd);
    }

    public function test_reads_duration_from_mvhd_version_0(): void
    {
        // 90000 / 1000 = 90s
        $path = $this->tempFile($this->mp4($this->mvhdV0(1000, 90000)));

        $this->assertEqualsWithDelta(90.0, VideoDuration::fromFile($path), 0.001);
    }

    public function test_reads_duration_from_mvhd_version_1(): void
    {
        // 180000 / 600 = 300s
        $path = $this->tempFile($this->mp4($this->mvhdV1(600, 180000)));

        $this->assertEqualsWithDelta(300.0, VideoDuration::fromFile($path), 0.001);
    }

    public function test_returns_null_for_non_iso_bmff_content(): void
    {
        $path = $this->tempFile(random_bytes(4096));

        $this->assertNull(VideoDuration::fromFile($path));
    }

    public function test_returns_null_when_duration_is_absurd_or_unknown(): void
    {
        // 0xFFFFFFFF = "duração desconhecida" nalguns encoders.
        $unknown = $this->tempFile($this->mp4($this->mvhdV0(1000, 4294967295)));
        $this->assertNull(VideoDuration::fromFile($unknown));

        // Acima de 24h → não é aceite como autoritativa.
        $absurd = $this->tempFile($this->mp4($this->mvhdV0(1, 90000)));
        $this->assertNull(VideoDuration::fromFile($absurd));

        // Abaixo de 1s → também não (não pode servir para "concluir" nada).
        $tiny = $this->tempFile($this->mp4($this->mvhdV0(1000, 500)));
        $this->assertNull(VideoDuration::fromFile($tiny));
    }

    public function test_returns_null_for_missing_or_empty_file(): void
    {
        $this->assertNull(VideoDuration::fromFile('/nao/existe/video.mp4'));
        $this->assertNull(VideoDuration::fromFile($this->tempFile('')));
    }

    public function test_does_not_hang_on_truncated_or_looping_boxes(): void
    {
        // Header a anunciar uma box gigante que o ficheiro não tem.
        $truncated = $this->tempFile(pack('N', 999999) . 'moov' . 'lixo');
        $this->assertNull(VideoDuration::fromFile($truncated));
    }
}
