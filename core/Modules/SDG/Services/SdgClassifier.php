<?php
declare(strict_types=1);

namespace Sangia\Core\Modules\SDG\Services;

use Sangia\Core\Modules\SDG\Config\SdgDictionary;
use Sangia\Core\Modules\SDG\Config\SdgConfig;
use Sangia\Core\Shared\Helpers\TextHelper;
use Sangia\Core\Shared\Helpers\MathHelper;

class SdgClassifier
{
    private SdgDictionary $dictionary;

    /** @var array<string, list<array{kw:string, rx:string}>> kata kunci yang sudah dinormalisasi per SDG */
    private array $patterns = [];

    public function __construct(SdgDictionary $dictionary)
    {
        $this->dictionary = $dictionary;
    }

    /**
     * Kata kunci diproses dengan cara yang sama seperti teks (huruf kecil, tanda baca → spasi),
     * sehingga kata kunci berstrip seperti "low-income" tetap cocok dengan teks "low income".
     * Pencocokan berbasis batas kata (bukan potongan kata), dengan bentuk jamak sederhana
     * bahasa Inggris (-s, -es, -y→-ies), sehingga "slum" tidak lagi cocok dengan "slumber".
     *
     * @return list<array{kw:string, rx:string}>
     */
    private function patternsFor(string $sdgCode): array
    {
        if (isset($this->patterns[$sdgCode])) {
            return $this->patterns[$sdgCode];
        }

        $list = [];
        $seen = [];
        foreach ($this->dictionary->getKeywordsFor($sdgCode) as $keyword) {
            $kw = TextHelper::preprocess((string) $keyword);
            if ($kw === '' || isset($seen[$kw])) continue;
            $seen[$kw] = true;

            $quoted = preg_quote($kw, '/');
            $plural = '(?:s|es)?';
            if (preg_match('/[^aeiou]y$/', $kw)) {
                $quoted = preg_quote(substr($kw, 0, -1), '/') . '(?:y|ies)';
                $plural = '';
            }
            $list[] = [
                'kw' => $kw,
                'rx' => '/(?<![\p{L}\p{N}])' . $quoted . $plural . '(?![\p{L}\p{N}])/u',
            ];
        }

        return $this->patterns[$sdgCode] = $list;
    }

    /**
     * Tahap 1: Deteksi awal SDG berdasarkan kemunculan keyword (Ringan)
     */
    public function detectPotentialSdgs(string $preprocessedText): array
    {
        $matchedSdgs = [];
        foreach (array_keys($this->dictionary->getAllKeywords()) as $sdgCode) {
            foreach ($this->patternsFor($sdgCode) as $p) {
                if (preg_match($p['rx'], $preprocessedText) === 1) {
                    $matchedSdgs[] = $sdgCode;
                    break; // Jika sudah ketemu satu, lanjut ke SDG berikutnya
                }
            }
        }
        return $matchedSdgs;
    }

    /**
     * Tahap 2: Scoring berbasis Frekuensi & Similarity.
     *
     * 'keyword_freq'  = jumlah kemunculan mentah (informasi)
     * 'keyword_score' = skor 0–1 yang sudah dinormalisasi; INI yang dipakai untuk perhitungan
     *                   skor gabungan, agar skor SDG tetap di rentang 0–1.
     */
    public function calculateBaseScores(string $text): array
    {
        $preprocessed  = TextHelper::preprocess($text);
        $potentialSdgs = $this->detectPotentialSdgs($preprocessed);
        $scores        = [];

        $textVector = MathHelper::createVector($preprocessed);

        foreach ($potentialSdgs as $sdgCode) {
            // 1. Keyword Score (Frekuensi, dinormalisasi ke 0–1)
            $count    = 0;
            $keywords = [];
            foreach ($this->patternsFor($sdgCode) as $p) {
                $keywords[] = $p['kw'];
                $count     += (int) preg_match_all($p['rx'], $preprocessed);
            }
            $keywordScore = min(1.0, $count / SdgConfig::KEYWORD_SATURATION);

            // 2. Similarity Score (Vektor)
            $sdgVector  = MathHelper::createVector(implode(' ', $keywords));
            $similarity = MathHelper::calculateCosineSimilarity($textVector, $sdgVector);

            $scores[$sdgCode] = [
                'keyword_freq'  => $count,
                'keyword_score' => round($keywordScore, 3),
                'similarity'    => $similarity,
            ];
        }

        return $scores;
    }
}
