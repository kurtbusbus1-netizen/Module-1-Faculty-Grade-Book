<?php
declare(strict_types=1);

final class Sso
{
    public static function cfg(): array
    {
        static $cfg = null;
        if ($cfg !== null) {
            return $cfg;
        }
        $path = dirname(__DIR__) . '/sso.local.php';
        $cfg = is_file($path) ? (array)(require $path) : [];
        return $cfg;
    }

    public static function verifyWithSis(string $token): ?array
    {
        $cfg = self::cfg();
        $key = trim((string)($cfg['shared_key'] ?? ''));
        $sisBase = rtrim(trim((string)($cfg['sis_local_url'] ?? 'http://localhost:8086')), '/');
        if ($key === '' || $sisBase === '' || $token === '') {
            return null;
        }

        $body = json_encode(['token' => $token, 'module' => 'gradebook']);
        $ctx = stream_context_create([
            'http' => [
                'method'        => 'POST',
                'header'        => "Content-Type: application/json\r\nX-SIS-Key: $key\r\n",
                'content'       => $body,
                'timeout'       => 4,
                'ignore_errors' => true,
            ],
        ]);
        $resp = @file_get_contents($sisBase . '/api/sso_verify.php', false, $ctx);
        if (!is_string($resp) || $resp === '') {
            return null;
        }
        $json = json_decode($resp, true);
        if (!is_array($json) || empty($json['ok']) || empty($json['user'])) {
            return null;
        }
        return $json;
    }

    public static function backUrl(): string
    {
        $cfg = self::cfg();
        $local = rtrim(trim((string)($cfg['sis_local_url'] ?? 'http://localhost:8086')), '/');
        $host = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
        if (preg_match('/^(localhost|127\.0\.0\.1|\[::1\])(:\d+)?$/', $host)) {
            return $local;
        }
        if (!empty($_SESSION['sis_return_url']) && preg_match('#^https?://#i', (string)$_SESSION['sis_return_url'])) {
            return rtrim((string)$_SESSION['sis_return_url'], '/');
        }
        $ctx = stream_context_create(['http' => ['method' => 'GET', 'timeout' => 1.5, 'ignore_errors' => true]]);
        $raw = @file_get_contents($local . '/api/modules.php?check=0', false, $ctx);
        if (is_string($raw)) {
            $j = json_decode($raw, true);
            if (is_array($j) && !empty($j['sis_url'])) {
                return rtrim((string)$j['sis_url'], '/');
            }
        }
        return $local;
    }

    public static function loginFromVerified(PDO $pdo, array $verified): ?array
    {
        $sisUser = $verified['user'];
        $email = strtolower(trim((string)($sisUser['email'] ?? '')));
        $studentNo = trim((string)($sisUser['student_no'] ?? ''));
        $fullName = trim((string)($sisUser['name'] ?? 'SIS User'));
        $sisRole = trim((string)($sisUser['role'] ?? 'student'));

        $mappedRole = match ($sisRole) {
            'super_admin', 'admin' => 'admin',
            'instructor', 'chair'  => 'faculty',
            default                => 'student',
        };

        $user = null;
        if ($email !== '') {
            $st = $pdo->prepare('SELECT id, user_code, email, first_name, last_name, role, must_change_password, is_active FROM users WHERE LOWER(email) = ? LIMIT 1');
            $st->execute([$email]);
            $user = $st->fetch() ?: null;
        }

        // Demo account mapping across .sis.demo / .student.demo -> @demo.edu or student_no
        if (!$user && $email !== '' && (str_ends_with($email, '.demo') || str_ends_with($email, '.local'))) {
            $localPart = explode('@', $email, 2)[0];
            if ($localPart !== '') {
                $altEmail = $localPart . '@demo.edu';
                $st = $pdo->prepare('SELECT id, user_code, email, first_name, last_name, role, must_change_password, is_active FROM users WHERE LOWER(email) = ? LIMIT 1');
                $st->execute([$altEmail]);
                $user = $st->fetch() ?: null;
            }
            if (!$user && $studentNo !== '') {
                $st = $pdo->prepare('SELECT id, user_code, email, first_name, last_name, role, must_change_password, is_active FROM users WHERE LOWER(user_code) = LOWER(?) LIMIT 1');
                $st->execute([$studentNo]);
                $user = $st->fetch() ?: null;
            }
        }

        if (!$user) {
            $parts = preg_split('/\s+/', $fullName, 2) ?: ['SIS', 'User'];
            $first = $parts[0] ?: 'SIS';
            $last = $parts[1] ?? 'User';
            $code = $studentNo !== '' ? $studentNo : ('SIS-' . (int)($sisUser['uid'] ?? 0));
            // Avoid colliding with an existing user_code belonging to a different person
            $chk = $pdo->prepare('SELECT 1 FROM users WHERE user_code = ?');
            $chk->execute([$code]);
            if ($chk->fetch()) {
                $code = 'SIS-' . (int)($sisUser['uid'] ?? 0) . '-' . substr(bin2hex(random_bytes(2)), 0, 4);
            }
            $pwHash = password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT);
            $ins = $pdo->prepare(
                'INSERT INTO users (user_code, email, first_name, last_name, role, password_hash, must_change_password, is_active)
                 VALUES (?, ?, ?, ?, ?, ?, 0, 1)'
            );
            $ins->execute([$code, $email, $first, $last, $mappedRole, $pwHash]);
            $id = (int)$pdo->lastInsertId();
            $st = $pdo->prepare('SELECT id, user_code, email, first_name, last_name, role, must_change_password, is_active FROM users WHERE id = ? LIMIT 1');
            $st->execute([$id]);
            $user = $st->fetch() ?: null;
        }

        if (!$user || (int)$user['is_active'] !== 1) {
            return null;
        }

        session_regenerate_id(true);
        $_SESSION['user_id'] = (int)$user['id'];
        if (!empty($verified['sis_url'])) {
            $_SESSION['sis_return_url'] = (string)$verified['sis_url'];
        }
        Csrf::rotate();
        Audit::log($pdo, $user, 'sso_login', ['sis_uid' => (int)($sisUser['uid'] ?? 0), 'role' => $user['role']]);
        return $user;
    }
}
