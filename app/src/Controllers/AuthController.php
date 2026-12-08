<?php
declare(strict_types=1);

final class AuthController
{
    public static function showLogin(PDO $pdo): void
    {
        $user = Auth::user($pdo);
        if ($user !== null) {
            if ((int)$user['must_change_password'] === 1) {
                Helpers::redirect('/change-password');
            }
            Helpers::redirect(Auth::homePath($user['role']));
        }

        $error = null;
        $identifier = '';

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!Csrf::verify()) {
                $error = 'Your session form token expired. Please try signing in again.';
            } else {
                $identifier = trim((string)($_POST['identifier'] ?? ''));
                $password = (string)($_POST['password'] ?? '');
                $result = Auth::attemptLogin($pdo, $identifier, $password);
                if ($result['ok'] && $result['user'] !== null) {
                    if ((int)$result['user']['must_change_password'] === 1) {
                        Helpers::redirect('/change-password');
                    }
                    Helpers::redirect(Auth::homePath($result['user']['role']));
                }
                $error = $result['error'];
            }
        }

        Layout::renderAuthHeader('Sign in', null, false, true);
        $e = [Helpers::class, 'e'];
        ?>
        <section class="card login-card auth-glass-card" aria-labelledby="login-heading">
            <h2 id="login-heading" class="auth-card-title">Sign in to <?= $e(APP_NAME) ?></h2>
            <p class="auth-card-sub">Use your student number or school email address.</p>

            <?php if ($error !== null): ?>
                <div class="alert alert-error" role="alert"><?= $e($error) ?></div>
            <?php endif; ?>

            <form method="post" action="/login" class="form-grid" style="grid-template-columns: 1fr;">
                <?= Csrf::input() ?>
                <label class="field">
                    Student number or email
                    <input type="text" name="identifier" value="<?= $e($identifier) ?>" required autofocus autocomplete="username" placeholder="e.g. 2026-00001 or prof.cruz@demo.edu">
                </label>
                <label class="field">
                    Password
                    <input type="password" name="password" required autocomplete="current-password">
                </label>
                <button type="submit" class="btn btn-primary auth-submit-btn">Sign in</button>
            </form>

            <?php if (DEMO_MODE): ?>
                <div class="demo-disclosure">
                    <button type="button"
                            id="demo-toggle-btn"
                            class="demo-toggle"
                            aria-expanded="false"
                            aria-controls="demo-accounts-panel">
                        <span>Demo accounts</span>
                        <span class="demo-toggle-icon" aria-hidden="true">+</span>
                    </button>
                    <div id="demo-accounts-panel" class="demo-panel" hidden>
                        <div class="demo-list">
                            <div class="demo-item">
                                <span><strong>Admin (Registrar):</strong> <code>registrar@demo.edu</code></span>
                                <span><code>Admin@12345</code></span>
                            </div>
                            <div class="demo-item">
                                <span><strong>Faculty (IT201, IT202):</strong> <code>prof.cruz@demo.edu</code></span>
                                <span><code>Faculty@12345</code></span>
                            </div>
                            <div class="demo-item">
                                <span><strong>Faculty (IT203):</strong> <code>prof.santos@demo.edu</code></span>
                                <span><code>Faculty@12345</code></span>
                            </div>
                            <div class="demo-item">
                                <span><strong>Students (2A / 2B):</strong> <code>2026-00001</code> .. <code>2026-00024</code></span>
                                <span><code>Student@12345</code></span>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </section>
        <?php
        Layout::renderAuthFooter();
    }

    public static function logout(): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Csrf::verify()) {
            Helpers::redirect('/login');
        }
        Auth::logout();
        Helpers::redirect('/login');
    }

    public static function changePassword(PDO $pdo): void
    {
        $user = Auth::requireUser($pdo, true);
        $error = null;

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!Csrf::verify()) {
                $error = 'Invalid security token. Please reload and try again.';
            } else {
                $newPassword = (string)($_POST['new_password'] ?? '');
                $confirm = (string)($_POST['confirm_password'] ?? '');
                if (strlen($newPassword) < 8) {
                    $error = 'New password must be at least 8 characters long.';
                } elseif ($newPassword !== $confirm) {
                    $error = 'Password confirmation does not match.';
                } else {
                    $hash = password_hash($newPassword, PASSWORD_BCRYPT);
                    $stmt = $pdo->prepare('UPDATE users SET password_hash = ?, must_change_password = 0 WHERE id = ?');
                    $stmt->execute([$hash, (int)$user['id']]);
                    Audit::log($pdo, $user, 'password_change', [
                        'reason' => 'User completed required initial password change',
                    ]);
                    Helpers::flash('success', 'Your password has been updated.');
                    Helpers::redirect(Auth::homePath($user['role']));
                }
            }
        }

        Layout::renderAuthHeader('Change Password', 'Password update required before accessing your Grade Book workspace.', true);
        $e = [Helpers::class, 'e'];
        ?>
        <section class="card login-card auth-glass-card" aria-labelledby="pw-heading">
            <h2 id="pw-heading" class="auth-card-title">Set a new password</h2>
            <p class="auth-card-sub">You signed in with a temporary password. Choose a personal password before continuing.</p>
            <?php if ($error !== null): ?>
                <div class="alert alert-error" role="alert"><?= $e($error) ?></div>
            <?php endif; ?>
            <form method="post" action="/change-password" class="form-grid" style="grid-template-columns: 1fr;">
                <?= Csrf::input() ?>
                <label class="field">
                    New password (minimum 8 characters)
                    <input type="password" name="new_password" required minlength="8" autocomplete="new-password">
                </label>
                <label class="field">
                    Confirm new password
                    <input type="password" name="confirm_password" required minlength="8" autocomplete="new-password">
                </label>
                <button type="submit" class="btn btn-primary auth-submit-btn">Save new password</button>
            </form>
        </section>
        <?php
        Layout::renderAuthFooter();
    }
}
