<?php
declare(strict_types=1);

namespace Sangia\Core\Shared\ApiClients;

use RuntimeException;

class OrcidClient
{
    private const BASE_URL = 'https://pub.orcid.org/v3.0/';
    private int $timeout;

    public function __construct(int $timeout = 10)
    {
        $this->timeout = $timeout; // Set default timeout 10 detik agar tidak hang
    }

    /**
     * Mengambil profil peneliti (Nama, Institusi, dll)
     */
    public function getPersonData(string $orcid): array
    {
        $endpoint = self::BASE_URL . $this->safeOrcid($orcid) . '/person';
        return $this->executeRequest($endpoint);
    }

    /**
     * Mengambil daftar karya publikasi dari ORCID
     */
    /** @param int $pageSize 0 = semua karya (tanpa parameter pageSize) */
    public function getWorksData(string $orcid, int $pageSize = 0): array
    {
        $endpoint = self::BASE_URL . $this->safeOrcid($orcid) . '/works' . ($pageSize > 0 ? '?pageSize=' . $pageSize : '');
        return $this->executeRequest($endpoint);
    }

    private function safeOrcid(string $orcid): string
    {
        $orcid = strtoupper(trim($orcid));
        if (!preg_match('/^\d{4}-\d{4}-\d{4}-\d{3}[\dX]$/', $orcid)) {
            throw new \InvalidArgumentException("Invalid ORCID: $orcid");
        }
        return $orcid;
    }

    /**
     * Eksekusi cURL terpusat dengan penanganan error.
     *
     * - 404           → [] (ORCID iD / data memang tidak ada)
     * - gagal lainnya → RuntimeException, agar pemanggil bisa melaporkan error
     *                   alih-alih menganggap hasil kosong sebagai "success".
     */
    private function executeRequest(string $url): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_USERAGENT => 'Sangia-API-Engine/1.0'
        ]);

        $response = curl_exec($ch);
        $error = curl_error($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode === 404) {
            return [];
        }

        if ($response === false || $httpCode !== 200) {
            error_log("OrcidClient Error: Failed fetching $url. HTTP $httpCode. Error: $error");
            throw new RuntimeException("ORCID API unavailable (HTTP $httpCode" . ($error ? ", $error" : '') . ')');
        }

        $decoded = json_decode($response, true);
        if (!is_array($decoded)) {
            error_log("OrcidClient JSON Error: " . json_last_error_msg());
            throw new RuntimeException('ORCID API returned invalid JSON');
        }

        return $decoded;
    }
}