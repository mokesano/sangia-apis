<?php
declare(strict_types=1);

namespace Sangia\Api\Harvest;

/**
 * Jeda Semantic Scholar — pola yang sama dengan jeda OpenAlex (CitationTask::pausedUntil/pause):
 * penanda di writable/semanticscholar_pause.json.
 *
 *   429 (batas laju)  → jeda sampai Retry-After, bawaan PAUSE_RATE detik.
 *   403 (kunci ditolak) → jeda PAUSE_KEY detik dan satu baris log yang jelas, supaya log tidak
 *                         dibanjiri ribuan baris "HTTP 403" selama SEMANTIC_SCHOLAR_API_KEY salah.
 */
final class SemanticScholarPause
{
    private const PAUSE_RATE = 600;
    private const PAUSE_KEY  = 3600;
    private const PAUSE_MAX  = 86400;

    public static function until(): ?int
    {
        $j = json_decode((string) @file_get_contents(self::file()), true);
        $until = is_array($j) ? (int) ($j['until'] ?? 0) : 0;
        return $until > time() ? $until : null;
    }

    public static function pause(int $code, int $retryAfter = 0): int
    {
        if ($code === 403) {
            $secs = self::PAUSE_KEY;
            $why = 'SEMANTIC_SCHOLAR_API_KEY ditolak (HTTP 403) — periksa nilainya di .env';
        } else {
            $secs = $retryAfter > 0 ? min(self::PAUSE_MAX, $retryAfter) : self::PAUSE_RATE;
            $why = 'batas laju (HTTP 429)';
        }
        $until = time() + $secs;
        @file_put_contents(self::file(), json_encode(['until' => $until, 'code' => $code, 'at' => date('c'), 'message' => $why]), LOCK_EX);
        error_log('[SemanticScholar] ' . $why . ' — dijeda sampai ' . date('Y-m-d H:i', $until));
        return $until;
    }

    private static function file(): string
    {
        return dirname(__DIR__, 2) . '/writable/semanticscholar_pause.json';
    }
}
