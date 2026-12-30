<?php
declare(strict_types=1);

namespace Sangia\Api\Harvest;

/**
 * Jeda & antrean Semantic Scholar — satu tempat untuk semua pemanggil (harvester OrcidSource,
 * CitationModule), lintas proses.
 *
 * Antrean (slot): kunci SEMANTIC_SCHOLAR_API_KEY dibatasi 1 permintaan per detik, kumulatif di semua
 * endpoint. Setiap pemanggil memesan waktu kirim berikutnya di writable/semanticscholar_slot
 * (flock): minimal SPACING detik setelah pesanan terakhir dari proses mana pun — margin 0,1 detik
 * untuk variasi jaringan. Kunci hanya dipegang saat memesan, tidak selama menunggu.
 * Mode polite (harvester latar belakang): hanya memesan bila antrean kosong; bila ada pemanggil
 * lain di depan (mis. halaman artikel lewat CitationModule), mengalah dan mencoba lagi — jadi
 * permintaan pengunjung tidak tertahan di belakang panen.
 *
 * Jeda — pola yang sama dengan jeda OpenAlex (CitationTask::pausedUntil/pause):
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
    /** Jarak minimal antarpermintaan (detik): batas 1/detik + margin jaringan. */
    public const SPACING     = 1.1;

    /** Cadangan bila file antrean tidak bisa dibuka: jarak hanya dijaga di dalam proses ini. */
    private static float $localLast = 0.0;

    /**
     * Ambil giliran mengirim satu permintaan ke Semantic Scholar. Menunggu (usleep) sampai giliran
     * tiba. false bila sedang dijeda, atau giliran baru tiba setelah $deadline (microtime) — pemanggil
     * lalu melewati Semantic Scholar untuk putaran itu.
     * $polite: jangan antre di belakang pemanggil lain; tunggu antrean kosong lalu pesan.
     */
    public static function slot(float $deadline, bool $polite = false): bool
    {
        while ($polite) {
            if (self::until() !== null) {
                return false;
            }
            $next = self::nextFree();
            // antrean kosong = giliran berikutnya paling lambat SPACING dari sekarang
            if ($next === null || $next - microtime(true) <= self::SPACING) {
                break;
            }
            if ($next > $deadline) {
                return false;
            }
            usleep((int) (min(0.5, $next - microtime(true)) * 1_000_000));
        }
        if (self::until() !== null) {
            return false;
        }
        $at = null;
        $fh = @fopen(self::slotFile(), 'c+');
        if ($fh !== false) {
            if (@flock($fh, LOCK_EX)) {
                $last = (float) trim((string) stream_get_contents($fh));
                $at = max(microtime(true), $last + self::SPACING);
                if ($at <= $deadline) {
                    ftruncate($fh, 0);
                    rewind($fh);
                    fwrite($fh, sprintf('%.6F', $at));
                    fflush($fh);
                }
                flock($fh, LOCK_UN);
            }
            fclose($fh);
        }
        if ($at === null) {
            $at = max(microtime(true), self::$localLast + self::SPACING);
        }
        if ($at > $deadline) {
            return false;
        }
        self::$localLast = $at;
        $wait = $at - microtime(true);
        if ($wait > 0) {
            usleep((int) ($wait * 1_000_000));
        }
        // proses lain bisa saja memasang jeda selama kita menunggu
        return self::until() === null;
    }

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

    /** Waktu giliran bebas berikutnya menurut antrean (tanpa memesan), null bila tidak terbaca. */
    private static function nextFree(): ?float
    {
        $v = @file_get_contents(self::slotFile());
        return $v === false || trim($v) === '' ? null : (float) trim($v) + self::SPACING;
    }

    private static function slotFile(): string
    {
        return dirname(__DIR__, 2) . '/writable/semanticscholar_slot';
    }
}
