<?php
declare(strict_types=1);

final class Auth
{
    public static function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        $isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_name('GBV2_SID');
        session_start();
    }

    public static function user(PDO $pdo): ?array
    {
        if (empty($_SESSION['user_id'])) {
            return null;
        }
        static $cachedId = null;
        static $cachedUser = null;

        $uid = (int)$_SESSION['user_id'];
        if ($cachedId === $uid && $cachedUser !== null) {
            return $cachedUser;
        }

        $stmt = $pdo->prepare(
            'SELECT id, user_code, email, first_name, last_name, role, must_change_password, is_active
             FROM users WHERE id = ? LIMIT 1'
        );
        $stmt->execute([$uid]);
        $user = $stmt->fetch();

        if (!$user || (int)$user['is_active'] !== 1) {
            self::logout();
            return null;
        }

        $cachedId = $uid;
        $cachedUser = $user;
        return $user;
    }

    public static function fullName(array $user): string
    {
        return trim($user['first_name'] . ' ' . $user['last_name']);
    }

    public static function homePath(string $role): string
    {
        return match ($role) {
            'admin' => '/admin/submissions',
            'faculty' => '/faculty/classes',
            'student' => '/student/grades',
            default => '/login',
        };
    }

    public static function requireUser(PDO $pdo, bool $allowPasswordChangePage = false): array
    {
        $user = self::user($pdo);
        if ($user === null) {
            if (Helpers::isJsonRequest()) {
                Helpers::jsonResponse(['error' => 'Authentication required.'], 401);
            }
            Helpers::redirect('/login');
        }

        if ((int)$user['must_change_password'] === 1 && !$allowPasswordChangePage) {
            if (Helpers::isJsonRequest()) {
                Helpers::jsonResponse(['error' => 'Password change required before continuing.'], 403);
            }
            Helpers::redirect('/change-password');
        }

        return $user;
    }

    /**
     * @param string[] $roles
     */
    public static function requireRole(PDO $pdo, array $roles): array
    {
        $user = self::requireUser($pdo);
        if (!in_array($user['role'], $roles, true)) {
            if (Helpers::isJsonRequest()) {
                Helpers::jsonResponse(['error' => 'You do not have permission to access this resource.'], 403);
            }
            http_response_code(403);
            Layout::renderError('Access denied', 'Your account role does not have permission to view this page.', $user);
            exit;
        }
        return $user;
    }

    public static function clientIp(): string
    {
        return substr((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
    }

    /**
     * @return array{ok: bool, error: ?string, user: ?array}
     */
    public static function attemptLogin(PDO $pdo, string $identifier, string $password): array
    {
        $ident = trim($identifier);
        if ($ident === '' || $password === '') {
            return ['ok' => false, 'error' => 'Enter your student number or email and password.', 'user' => null];
        }

        $ip = self::clientIp();
        $stmt = $pdo->prepare(
            'SELECT id, user_code, email, first_name, last_name, role, password_hash, must_change_password, is_active
             FROM users
             WHERE LOWER(email) = LOWER(?) OR LOWER(user_code) = LOWER(?)
             LIMIT 1'
        );
        $stmt->execute([$ident, $ident]);
        $user = $stmt->fetch() ?: null;

        $accountKey = $user !== null ? 'user:' . $user['id'] : 'ident:' . strtolower($ident);

        // Check both account and IP lockouts before verifying password.
        $lockError = self::checkLockout($pdo, $accountKey, $ip);
        if ($lockError !== null) {
            return ['ok' => false, 'error' => $lockError, 'user' => null];
        }

        if ($user === null || (int)$user['is_active'] !== 1 || !password_verify($password, $user['password_hash'])) {
            $minutesLocked = self::recordFailure($pdo, $accountKey, $ip);
            if ($minutesLocked !== null) {
                return [
                    'ok' => false,
                    'error' => sprintf('Too many failed login attempts. Account/IP locked for %d minutes.', $minutesLocked),
                    'user' => null,
                ];
            }
            if ($user !== null && (int)$user['is_active'] !== 1) {
                return ['ok' => false, 'error' => 'This account has been deactivated. Contact the registrar.', 'user' => null];
            }
            return ['ok' => false, 'error' => 'Invalid student number/email or password.', 'user' => null];
        }

        self::clearLockout($pdo, $accountKey, $ip);
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int)$user['id'];
        Csrf::rotate();

        unset($user['password_hash']);
        return ['ok' => true, 'error' => null, 'user' => $user];
    }

    public static function logout(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'],
                'domain' => $params['domain'],
                'secure' => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => $params['samesite'] ?? 'Lax',
            ]);
        }
        session_destroy();
    }

    private static function checkLockout(PDO $pdo, string $accountKey, string $ip): ?string
    {
        $now = date('Y-m-d H:i:s');
        $stmt = $pdo->prepare(
            'SELECT scope_type, locked_until FROM login_lockouts
             WHERE ((scope_type = "account" AND scope_key = ?) OR (scope_type = "ip" AND scope_key = ?))
               AND locked_until IS NOT NULL AND locked_until > ?'
        );
        $stmt->execute([$accountKey, $ip, $now]);
        $rows = $stmt->fetchAll();
        if ($rows === []) {
            return null;
        }

        $maxUntil = 0;
        foreach ($rows as $row) {
            $ts = strtotime((string)$row['locked_until']);
            if ($ts !== false && $ts > $maxUntil) {
                $maxUntil = $ts;
            }
        }
        $mins = max(1, (int)ceil(($maxUntil - time()) / 60));
        return sprintf('Too many failed login attempts. Try again in %d minute%s.', $mins, $mins === 1 ? '' : 's');
    }

    private static function recordFailure(PDO $pdo, string $accountKey, string $ip): ?int
    {
        $lockedMinutes = null;
        foreach ([['account', $accountKey], ['ip', $ip]] as [$type, $key]) {
            $stmt = $pdo->prepare('SELECT id, failed_attempts, locked_until, last_attempt_at FROM login_lockouts WHERE scope_type = ? AND scope_key = ?');
            $stmt->execute([$type, $key]);
            $row = $stmt->fetch();
            $now = time();
            $nowStr = date('Y-m-d H:i:s', $now);

            if (!$row) {
                $ins = $pdo->prepare(
                    'INSERT INTO login_lockouts (scope_type, scope_key, failed_attempts, locked_until, last_attempt_at)
                     VALUES (?, ?, 1, NULL, ?)'
                );
                $ins->execute([$type, $key, $nowStr]);
                continue;
            }

            // Reset counter if a previous lockout has expired or last attempt was > 15 minutes ago.
            $lastTs = strtotime((string)$row['last_attempt_at']) ?: 0;
            $expiredLock = !empty($row['locked_until']) && strtotime((string)$row['locked_until']) <= $now;
            $attempts = ($expiredLock || ($now - $lastTs) > (LOGIN_LOCKOUT_MINUTES * 60))
                ? 1
                : ((int)$row['failed_attempts'] + 1);

            $lockedUntil = null;
            if ($attempts >= LOGIN_MAX_ATTEMPTS) {
                $lockedUntil = date('Y-m-d H:i:s', $now + (LOGIN_LOCKOUT_MINUTES * 60));
                $lockedMinutes = LOGIN_LOCKOUT_MINUTES;
            }

            $upd = $pdo->prepare(
                'UPDATE login_lockouts SET failed_attempts = ?, locked_until = ?, last_attempt_at = ? WHERE id = ?'
            );
            $upd->execute([$attempts, $lockedUntil, $nowStr, $row['id']]);
        }
        return $lockedMinutes;
    }

    private static function clearLockout(PDO $pdo, string $accountKey, string $ip): void
    {
        $stmt = $pdo->prepare(
            'DELETE FROM login_lockouts
             WHERE (scope_type = "account" AND scope_key = ?) OR (scope_type = "ip" AND scope_key = ?)'
        );
        $stmt->execute([$accountKey, $ip]);
    }
}
