<?php
declare(strict_types=1);

$uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$publicDir = realpath(__DIR__);
$target = realpath(__DIR__ . $uriPath);

if ($uriPath !== '/' && $target !== false && $publicDir !== false && str_starts_with($target, $publicDir) && is_file($target)) {
    if (strtolower(pathinfo($target, PATHINFO_EXTENSION)) !== 'php') {
        return false;
    }
}

require __DIR__ . '/index.php';
