<?php
declare(strict_types=1);

namespace Sangia\Api\Controllers;

use Sangia\Api\Response;

class BaseController
{
    protected function paginationParams(): array
    {
        return [
            'page'     => max(1, (int) ($_GET['page'] ?? 1)),
            'per_page' => min(100, max(1, (int) ($_GET['per_page'] ?? 20))),
        ];
    }

    protected function jsonBody(): array
    {
        $raw = file_get_contents('php://input');
        if (empty($raw)) return [];
        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }

    /**
     * Ambil field teks dari body/query. Nilai bukan teks (angka, array, objek) ditolak
     * dengan 400 alih-alih memicu TypeError (500).
     */
    protected function stringParam(array $source, string $key, string $default = ''): string
    {
        if (!array_key_exists($key, $source) || $source[$key] === null) return $default;
        $value = $source[$key];
        if (is_string($value)) return trim($value);
        if (is_int($value) || is_float($value)) return trim((string) $value);
        Response::json(['status' => 'error', 'code' => 400, 'message' => "$key must be a string"], 400);
    }

    /** Ambil field berbentuk object/array; selain itu ditolak dengan 400. */
    protected function arrayParam(array $source, string $key): array
    {
        if (!array_key_exists($key, $source) || $source[$key] === null) return [];
        if (is_array($source[$key])) return $source[$key];
        Response::json(['status' => 'error', 'code' => 400, 'message' => "$key must be an object or array"], 400);
    }

    /** Seperti arrayParam(), tetapi null bila field tidak dikirim. */
    protected function optionalArrayParam(array $source, string $key): ?array
    {
        if (!array_key_exists($key, $source) || $source[$key] === null) return null;
        return $this->arrayParam($source, $key);
    }

    protected function paginationMeta(int $total, int $page, int $perPage): array
    {
        return [
            'page'     => $page,
            'per_page' => $perPage,
            'total'    => $total,
            'pages'    => (int) ceil($total / max(1, $perPage)),
        ];
    }
}
