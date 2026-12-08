<?php
declare(strict_types=1);

final class Helpers
{
    public static function e(?string $value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }

    public static function redirect(string $path): never
    {
        header('Location: ' . $path);
        exit;
    }

    public static function flash(string $type, string $message): void
    {
        $_SESSION['_flash'] = ['type' => $type, 'message' => $message];
    }

    /**
     * @return ?array{type: string, message: string}
     */
    public static function consumeFlash(): ?array
    {
        $flash = $_SESSION['_flash'] ?? null;
        unset($_SESSION['_flash']);
        return is_array($flash) ? $flash : null;
    }

    public static function jsonResponse(array $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    public static function isJsonRequest(): bool
    {
        $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
        $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
        $uri = $_SERVER['REQUEST_URI'] ?? '';
        return str_contains($uri, '/api/') || str_contains($contentType, 'application/json') || str_contains($accept, 'application/json');
    }

    public static function readJsonBody(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === false || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            self::jsonResponse(['error' => 'Invalid JSON request body.'], 400);
        }
        return $decoded;
    }

    public static function randomTempPassword(int $length = 10): string
    {
        $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#$';
        $max = strlen($chars) - 1;
        $pwd = '';
        for ($i = 0; $i < $length; $i++) {
            $pwd .= $chars[random_int(0, $max)];
        }
        return $pwd;
    }

    public static function formatDateTime(?string $dt): string
    {
        if ($dt === null || trim($dt) === '') {
            return '—';
        }
        $ts = strtotime($dt);
        if ($ts === false) {
            return $dt;
        }
        return date('M j, Y g:i A', $ts);
    }

    public static function formatDate(?string $d): string
    {
        if ($d === null || trim($d) === '') {
            return '—';
        }
        $ts = strtotime($d);
        if ($ts === false) {
            return $d;
        }
        return date('M j, Y', $ts);
    }

    public static function csvSafe(string $value): string
    {
        if ($value !== '' && preg_match('/^[=+\-@\t\r]/', $value)) {
            return "'" . $value;
        }
        return $value;
    }
}
