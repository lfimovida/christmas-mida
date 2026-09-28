<?php

namespace App\Support;

/**
 * Leitura da duração de um vídeo A PARTIR DO PRÓPRIO FICHEIRO (LF-271).
 *
 * PORQUÊ: a mecânica no-skip decide "visto até ao fim" comparando o ponto máximo
 * visto com a duração do vídeo. Essa duração TEM de ser do servidor — se vier do
 * pedido, um formando forja `duration` e conclui qualquer vídeo num só POST.
 *
 * A duração preferencial é a que o staff confirma no editor do módulo (campo
 * obrigatório no upload). Esta classe é a rede de segurança para os vídeos
 * antigos, carregados antes de a coluna `duration` existir (a migração
 * 2026_08_23_000040 é aditiva e não tem backfill): em vez de os deixar sem
 * duração — e portanto impossíveis de concluir (fail-closed) — lê-se a duração
 * do container, no servidor, sem confiar no cliente.
 *
 * Suporta ISO BMFF (MP4/MOV/M4V/3GP), que cobre os uploads reais da Academia.
 * Qualquer outro container (MKV/WEBM/AVI) devolve null e o vídeo fica a precisar
 * da duração do staff — falha FECHADA, nunca aberta. Não há ffprobe na imagem
 * (ver Dockerfile), daí o parser em PHP puro.
 */
class VideoDuration
{
    /** Nunca percorrer mais do que isto — ficheiro corrompido não pode pendurar o pedido. */
    private const MAX_BOXES = 512;

    /**
     * Duração em segundos, ou null se não for possível determinar com confiança.
     */
    public static function fromFile(string $path): ?float
    {
        if ($path === '' || !is_file($path) || !is_readable($path)) {
            return null;
        }

        $size = @filesize($path);
        if ($size === false || $size < 16) {
            return null;
        }

        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return null;
        }

        try {
            $moov = self::findBox($fh, 0, $size, 'moov');
            if ($moov === null) {
                return null;
            }

            $mvhd = self::findBox($fh, $moov[0], $moov[1], 'mvhd');
            if ($mvhd === null) {
                return null;
            }

            return self::readMvhd($fh, $mvhd[0], $mvhd[1]);
        } catch (\Throwable $e) {
            return null;
        } finally {
            fclose($fh);
        }
    }

    /**
     * Procura uma box ISO BMFF pelo tipo, entre $start e $end.
     *
     * @return array{0:int,1:int}|null [offset do payload, fim do payload]
     */
    private static function findBox($fh, int $start, int $end, string $type): ?array
    {
        $offset = $start;
        $boxes = 0;

        while ($offset + 8 <= $end && $boxes++ < self::MAX_BOXES) {
            if (fseek($fh, $offset) !== 0) {
                return null;
            }
            $header = fread($fh, 8);
            if ($header === false || strlen($header) < 8) {
                return null;
            }

            $boxSize = self::uint32(substr($header, 0, 4));
            $boxType = substr($header, 4, 4);
            $payload = $offset + 8;

            if ($boxSize === 1) {
                // largesize de 64 bits a seguir ao header.
                $large = fread($fh, 8);
                if ($large === false || strlen($large) < 8) {
                    return null;
                }
                $hi = self::uint32(substr($large, 0, 4));
                $lo = self::uint32(substr($large, 4, 4));
                // > 2^53 não é representável com segurança — desiste.
                if ($hi > 0x1FFFFF) {
                    return null;
                }
                $boxSize = $hi * 4294967296 + $lo;
                $payload = $offset + 16;
            } elseif ($boxSize === 0) {
                // Box até ao fim do ficheiro.
                $boxSize = $end - $offset;
            }

            if ($boxSize < 8) {
                return null;
            }

            $boxEnd = min($offset + $boxSize, $end);

            if ($boxType === $type) {
                return [$payload, $boxEnd];
            }

            $offset = $boxEnd;
        }

        return null;
    }

    /**
     * Lê timescale/duration da box `mvhd` (versão 0 ou 1).
     */
    private static function readMvhd($fh, int $payload, int $end): ?float
    {
        if (fseek($fh, $payload) !== 0) {
            return null;
        }

        $head = fread($fh, 4); // version(1) + flags(3)
        if ($head === false || strlen($head) < 4) {
            return null;
        }
        $version = ord($head[0]);

        if ($version === 1) {
            // creation(8) + modification(8) + timescale(4) + duration(8)
            $body = fread($fh, 28);
            if ($body === false || strlen($body) < 28) {
                return null;
            }
            $timescale = self::uint32(substr($body, 16, 4));
            $hi = self::uint32(substr($body, 20, 4));
            $lo = self::uint32(substr($body, 24, 4));
            if ($hi > 0x1FFFFF) {
                return null;
            }
            $duration = $hi * 4294967296 + $lo;
        } else {
            // creation(4) + modification(4) + timescale(4) + duration(4)
            $body = fread($fh, 16);
            if ($body === false || strlen($body) < 16) {
                return null;
            }
            $timescale = self::uint32(substr($body, 8, 4));
            $duration = self::uint32(substr($body, 12, 4));
        }

        if ($timescale <= 0 || $duration <= 0) {
            return null;
        }

        // 0xFFFFFFFF em duration = "desconhecida" nalguns encoders.
        if ($duration === 4294967295) {
            return null;
        }

        $seconds = $duration / $timescale;

        // Sanidade: nada abaixo de 1s nem acima de 24h é aceite como autoritativo.
        if ($seconds < 1.0 || $seconds > 86400.0) {
            return null;
        }

        return round($seconds, 3);
    }

    private static function uint32(string $bytes): int
    {
        $unpacked = unpack('N', $bytes);

        return $unpacked === false ? 0 : (int) $unpacked[1];
    }
}
