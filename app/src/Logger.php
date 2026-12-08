<?php
declare(strict_types=1);

final class Logger
{
    public static function write(string $level, string $message, array $context = []): void
    {
        $logFile = defined('LOG_FILE') ? LOG_FILE : dirname(__DIR__) . '/logs/app.log';
        $dir = dirname($logFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $line = sprintf(
            "[%s] %s: %s%s\n",
            date('Y-m-d H:i:s'),
            strtoupper($level),
            $message,
            $context !== [] ? ' ' . json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : ''
        );
        @file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
    }

    public static function error(string $message, array $context = []): void
    {
        self::write('ERROR', $message, $context);
    }

    public static function info(string $message, array $context = []): void
    {
        self::write('INFO', $message, $context);
    }

    public static function registerHandlers(): void
    {
        ini_set('display_errors', '0');
        ini_set('log_errors', '1');
        if (defined('LOG_FILE')) {
            ini_set('error_log', LOG_FILE);
        }

        set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
            if (!(error_reporting() & $severity)) {
                return false;
            }
            self::error('PHP Error', [
                'severity' => $severity,
                'message' => $message,
                'file' => basename($file),
                'line' => $line,
            ]);
            return true;
        });
    }
}
