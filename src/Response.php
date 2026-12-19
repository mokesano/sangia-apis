<?php
declare(strict_types=1);

namespace Sangia\Api;

class Response
{
    public static function json(mixed $data, int $status = 200): never
    {
        // Modul mengembalikan array ['status' => 'error', 'code' => 4xx/5xx] lalu controller
        // memanggil json($result) tanpa kode. Pakai kode dari payload agar error tidak
        // terkirim sebagai "200 OK".
        if ($status === 200 && is_array($data) && ($data['status'] ?? null) === 'error') {
            $code = (int) ($data['code'] ?? 0);
            $status = ($code >= 400 && $code <= 599) ? $code : 400;
        }

        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        exit;
    }

    public static function success(mixed $data, array $meta = [], int $status = 200): never
    {
        $response = ['success' => true, 'data' => $data];
        if (!empty($meta)) $response['meta'] = $meta;
        self::json($response, $status);
    }

    public static function error(string $message, int $status = 400): never
    {
        // 'status'/'code' disertakan agar bentuknya sama dengan error dari middleware & modul;
        // 'success' tetap ada demi kompatibilitas.
        self::json(['success' => false, 'status' => 'error', 'code' => $status, 'message' => $message], $status);
    }

    public static function notFound(string $message = 'Resource not found'): never
    {
        self::error($message, 404);
    }

    public static function unauthorized(string $message = 'Unauthorized'): never
    {
        self::error($message, 401);
    }

    public static function serverError(string $message = 'Internal server error'): never
    {
        self::error($message, 500);
    }
}
