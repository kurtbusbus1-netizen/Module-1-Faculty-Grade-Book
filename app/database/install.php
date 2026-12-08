<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config.php';

function runSqlFile(PDO $pdo, string $filePath): void
{
    if (!is_file($filePath)) {
        throw new RuntimeException("SQL file not found: $filePath");
    }
    $sql = file_get_contents($filePath);
    if ($sql === false) {
        throw new RuntimeException("Failed to read SQL file: $filePath");
    }

    // Split on semicolon at line ends while stripping full-line comments.
    $lines = preg_split('/\R/', $sql) ?: [];
    $buffer = '';
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '--')) {
            continue;
        }
        $buffer .= $line . "\n";
        if (str_ends_with($trimmed, ';')) {
            $statement = trim($buffer);
            $buffer = '';
            if ($statement !== '') {
                $pdo->exec($statement);
            }
        }
    }
    if (trim($buffer) !== '') {
        $pdo->exec(trim($buffer));
    }
}

try {
    $serverPdo = new PDO(
        sprintf('mysql:host=%s;port=%s;charset=utf8mb4', DB_HOST, DB_PORT),
        DB_USER,
        DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    $dbName = str_replace('`', '``', DB_NAME);
    $serverPdo->exec("CREATE DATABASE IF NOT EXISTS `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', DB_HOST, DB_PORT, DB_NAME),
        DB_USER,
        DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    runSqlFile($pdo, __DIR__ . '/schema.sql');
    runSqlFile($pdo, __DIR__ . '/seed.sql');

    $logDir = dirname(LOG_FILE);
    if (!is_dir($logDir)) {
        mkdir($logDir, 0775, true);
    }

    echo "Installed database `" . DB_NAME . "` successfully.\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Install failed: " . $e->getMessage() . "\n");
    exit(1);
}
