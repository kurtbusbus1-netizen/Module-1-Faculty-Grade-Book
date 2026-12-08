<?php
declare(strict_types=1);

final class Layout
{
    public static function renderHeader(string $title, ?array $user = null, string $activeNav = '', bool $wide = false, ?array $classContext = null): void
    {
        $e = [Helpers::class, 'e'];
        $flash = Helpers::consumeFlash();
        $csrf = Csrf::token();
        $role = $user['role'] ?? '';
        $navItems = self::navItemsForRole($role, $classContext);
        $hasRail = ($user !== null);

        $bodyClasses = [];
        if ($wide) {
            $bodyClasses[] = 'layout-wide';
        }
        $bodyClasses[] = $hasRail ? 'has-rail' : 'no-rail';
        ?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= $e($csrf) ?>">
    <title><?= $e($title) ?> · <?= $e(APP_NAME) ?></title>
    <link rel="icon" type="image/png" href="/assets/favicon-32.png">
    <script>
        (function () {
            try {
                var t = localStorage.getItem('gbv2-theme');
                document.documentElement.dataset.theme = (t === 'dark') ? 'dark' : 'light';
                if (localStorage.getItem('gbv2-rail-pin') === '1') {
                    document.documentElement.dataset.railPinned = '1';
                }
                if (localStorage.getItem('gbv2-show-comp-pct') === '1') {
                    document.documentElement.dataset.showCompPct = '1';
                }
            } catch (err) {
                document.documentElement.dataset.theme = 'light';
            }
        })();
    </script>
    <link rel="stylesheet" href="/assets/app.css">
</head>
<body class="<?= $e(implode(' ', $bodyClasses)) ?>">
<?php if ($hasRail):
    $initials = strtoupper(
        substr((string)($user['first_name'] ?? 'U'), 0, 1)
        . substr((string)($user['last_name'] ?? ''), 0, 1)
    );
    $compactBadge = !empty($user['user_code']) ? (string)$user['user_code'] : ucfirst($role);
    ?>
    <aside class="rail no-print" id="app-rail" aria-label="Workspace sidebar">
        <div class="rail-top">
            <div class="rail-head">
                <a class="rail-brand" href="<?= $e(Auth::homePath($role)) ?>">
                    <img class="brand-squircle" src="/assets/logo-64.png" alt="Student Information System crest" width="40" height="40">
                    <span class="rail-brand-text">
                        <span class="rail-school"><?= $e(SCHOOL_NAME) ?></span>
                        <strong class="rail-title"><?= $e(APP_NAME) ?></strong>
                    </span>
                </a>
                <button type="button"
                        id="rail-pin"
                        class="rail-pin-btn"
                        aria-pressed="false"
                        aria-label="Pin navigation"
                        title="Pin navigation">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M12 17v5"/>
                        <path class="pin-body" d="M9 10.76a2 2 0 0 1-1.11 1.79l-1.78.9A2 2 0 0 0 5 15.24V16a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1v-.76a2 2 0 0 0-1.11-1.79l-1.78-.9A2 2 0 0 1 15 10.76V7a1 1 0 0 1 1-1 2 2 0 0 0 0-4H8a2 2 0 0 0 0 4 1 1 0 0 1 1 1z"/>
                    </svg>
                </button>
            </div>

            <nav class="rail-nav" aria-label="Primary navigation">
                <?php foreach ($navItems as $item):
                    $isActive = ($activeNav === $item['key']);
                    if (!empty($item['group'])): ?>
                        <div class="rail-group-sep" aria-hidden="true"></div>
                        <div class="rail-group-label"><?= $e($item['group']) ?></div>
                    <?php endif; ?>
                    <a href="<?= $e($item['href']) ?>"
                       class="rail-link<?= !empty($item['indent']) ? ' rail-link-sub' : '' ?><?= $isActive ? ' is-active' : '' ?>"
                       aria-label="<?= $e($item['label']) ?>"
                       <?= $isActive ? 'aria-current="page"' : '' ?>>
                        <span class="rail-ico" aria-hidden="true"><?= self::navIcon($item['key']) ?></span>
                        <span class="rail-label"><?= $e($item['label']) ?></span>
                    </a>
                <?php endforeach; ?>
            </nav>
        </div>

        <div class="rail-foot">
            <div class="rail-user" title="<?= $e(Auth::fullName($user)) ?> (<?= $e(ucfirst($role)) ?>)">
                <span class="rail-avatar" aria-hidden="true"><?= $e($initials) ?></span>
                <span class="rail-user-meta">
                    <strong class="rail-user-name"><?= $e(Auth::fullName($user)) ?></strong>
                    <span class="rail-user-role"><?= $e(ucfirst($role)) ?><?= !empty($user['user_code']) ? ' · ' . $e($user['user_code']) : '' ?></span>
                </span>
            </div>

            <a href="<?= $e(Sso::backUrl()) ?>" class="rail-action-btn" aria-label="Back to SIS">
                <span class="rail-ico" aria-hidden="true">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="15 18 9 12 15 6"/></svg>
                </span>
                <span class="rail-label">Back to SIS</span>
            </a>

            <button type="button"
                    id="theme-toggle"
                    class="rail-action-btn"
                    aria-pressed="false"
                    aria-label="Toggle color theme">
                <span class="rail-ico" aria-hidden="true">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 12.79A9 9 0 1 1 11.21 3a7 7 0 0 0 9.79 9.79z"/></svg>
                </span>
                <span class="rail-label" data-theme-label>Dark mode</span>
            </button>

            <form method="post" action="/logout" class="rail-logout-form">
                <?= Csrf::input() ?>
                <button type="submit" class="rail-action-btn" aria-label="Sign out">
                    <span class="rail-ico" aria-hidden="true">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
                    </span>
                    <span class="rail-label">Sign out</span>
                </button>
            </form>
        </div>
    </aside>

    <div class="scrim no-print" id="rail-scrim" aria-hidden="true"></div>

    <header class="glass-top mobile-only no-print">
        <a class="glass-top-brand" href="<?= $e(Auth::homePath($role)) ?>">
            <img class="brand-squircle brand-squircle-sm" src="/assets/logo-64.png" alt="Student Information System crest" width="32" height="32">
            <span class="glass-top-text">
                <span class="glass-top-school"><?= $e(SCHOOL_NAME) ?></span>
                <strong class="glass-top-title"><?= $e(APP_NAME) ?></strong>
            </span>
        </a>

        <div class="glass-top-right">
            <span class="user-id-pill"><?= $e($compactBadge) ?></span>
            <div class="mobile-menu-wrap">
                <button type="button"
                        id="mobile-menu-btn"
                        class="glass-menu-btn"
                        aria-expanded="false"
                        aria-controls="mobile-menu-panel"
                        aria-label="Open navigation menu">
                    <svg width="18" height="18" viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><path d="M2 3.5h12v1.5H2V3.5zm0 3.75h12v1.5H2v-1.5zm0 3.75h12v1.5H2V11z"/></svg>
                </button>
                <div id="mobile-menu-panel" class="mobile-menu-panel" hidden>
                    <div class="mobile-menu-user">
                        <strong><?= $e(Auth::fullName($user)) ?></strong>
                        <span class="role-badge"><?= $e(ucfirst($role)) ?></span>
                    </div>
                    <?php foreach ($navItems as $item):
                        $isActive = ($activeNav === $item['key']);
                        if (!empty($item['group'])): ?>
                            <div class="mobile-menu-group"><?= $e($item['group']) ?></div>
                        <?php endif; ?>
                        <a href="<?= $e($item['href']) ?>"
                           class="mobile-menu-link<?= !empty($item['indent']) ? ' is-sub' : '' ?><?= $isActive ? ' is-active' : '' ?>"
                           <?= $isActive ? 'aria-current="page"' : '' ?>>
                            <?= $e($item['label']) ?>
                        </a>
                    <?php endforeach; ?>
                    <a href="<?= $e(Sso::backUrl()) ?>" class="mobile-menu-link">Back to SIS</a>
                    <button type="button" class="mobile-menu-link" data-theme-toggle-proxy>Dark mode</button>
                    <form method="post" action="/logout">
                        <?= Csrf::input() ?>
                        <button type="submit" class="mobile-menu-link mobile-menu-signout">Sign out</button>
                    </form>
                </div>
            </div>
        </div>
    </header>
<?php else: ?>
    <header class="guest-top no-print">
        <div class="guest-top-inner">
            <a class="guest-brand" href="/login">
                <img class="brand-squircle brand-squircle-sm" src="/assets/logo-64.png" alt="Student Information System crest" width="32" height="32">
                <span class="glass-top-text">
                    <span class="glass-top-school"><?= $e(SCHOOL_NAME) ?></span>
                    <strong class="glass-top-title"><?= $e(APP_NAME) ?></strong>
                </span>
            </a>
            <button type="button" id="theme-toggle" class="btn btn-secondary btn-sm" aria-pressed="false">Dark mode</button>
        </div>
    </header>
<?php endif; ?>

<main class="shell page-main<?= $wide ? ' page-main-wide' : '' ?>">
    <?php if ($flash !== null): ?>
        <div class="alert alert-<?= $e($flash['type']) ?> no-print" role="status">
            <?= $e($flash['message']) ?>
        </div>
    <?php endif; ?>
        <?php
    }

    public static function renderFooter(): void
    {
        ?>
</main>
<script src="/assets/app.js"></script>
</body>
</html>
        <?php
    }

    public static function renderAuthHeader(string $title, ?string $purpose = null, bool $showSignOut = false, bool $plainLogin = false): void
    {
        $e = [Helpers::class, 'e'];
        $flash = Helpers::consumeFlash();
        $csrf = Csrf::token();
        $purposeText = $purpose ?? 'Official academic grade recording, period submission, and student grade release portal.';
        ?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= $e($csrf) ?>">
    <title><?= $e($title) ?> · <?= $e(APP_NAME) ?></title>
    <link rel="icon" type="image/png" href="/assets/favicon-32.png">
    <script>
        (function () {
            try {
                var t = localStorage.getItem('gbv2-theme');
                document.documentElement.dataset.theme = (t === 'dark') ? 'dark' : 'light';
            } catch (err) {
                document.documentElement.dataset.theme = 'light';
            }
        })();
    </script>
    <link rel="stylesheet" href="/assets/app.css">
</head>
<body class="auth-page no-rail<?= $showSignOut ? ' auth-has-signout' : '' ?><?= $plainLogin ? ' auth-login-plain' : '' ?>">
<div class="auth-split">
    <div class="auth-stage-bar no-print">
        <a href="<?= $e(Sso::backUrl()) ?>" class="auth-pill-btn">Back to SIS</a>
        <?php if ($showSignOut): ?>
            <form method="post" action="/logout" class="auth-signout-form">
                <?= Csrf::input() ?>
                <button type="submit" class="auth-pill-btn">Sign out</button>
            </form>
        <?php endif; ?>
        <button type="button" id="theme-toggle" class="auth-pill-btn" aria-pressed="false" aria-label="Toggle color theme">
            <span data-theme-label>Dark mode</span>
        </button>
    </div>

    <section class="auth-brand-panel" aria-label="System identity">
        <div class="auth-brand-inner">
            <div class="auth-brand-top">
                <img class="brand-squircle auth-brand-logo" src="/assets/logo-192.png" alt="Student Information System crest" width="84" height="84">
                <div class="auth-brand-copy">
                    <div class="auth-brand-eyebrow"><?= $e(SCHOOL_NAME) ?></div>
                    <h1 class="auth-brand-title"><?= $e(APP_NAME) ?></h1>
                </div>
            </div>
            <p class="auth-brand-purpose"><?= $e($purposeText) ?></p>
        </div>
    </section>

    <main class="auth-stage">
        <div class="auth-glow-layer" aria-hidden="true">
            <span class="auth-glow auth-glow-maroon"></span>
            <span class="auth-glow auth-glow-gold"></span>
            <span class="auth-glow auth-glow-rose"></span>
        </div>

        <div class="auth-stage-center">
            <?php if ($flash !== null): ?>
                <div class="alert alert-<?= $e($flash['type']) ?> no-print auth-flash" role="status">
                    <?= $e($flash['message']) ?>
                </div>
            <?php endif; ?>
        <?php
    }

    public static function renderAuthFooter(): void
    {
        ?>
        </div>
    </main>
</div>
<script src="/assets/app.js"></script>
</body>
</html>
        <?php
    }

    public static function renderError(string $heading, string $message, ?array $user = null): void
    {
        if ($user === null) {
            self::renderAuthHeader($heading);
            ?>
            <section class="card login-card auth-glass-card error-card">
                <h2 class="auth-card-title"><?= Helpers::e($heading) ?></h2>
                <p class="auth-card-sub"><?= Helpers::e($message) ?></p>
                <div class="actions-row" style="margin-top: 16px;">
                    <a class="btn btn-primary" href="/login">Return to sign in</a>
                </div>
            </section>
            <?php
            self::renderAuthFooter();
            return;
        }

        self::renderHeader($heading, $user);
        ?>
        <section class="paper-sheet error-card">
            <div class="paper-body">
                <h1><?= Helpers::e($heading) ?></h1>
                <p class="muted"><?= Helpers::e($message) ?></p>
                <div class="actions-row" style="margin-top: 14px;">
                    <a class="btn btn-primary" href="<?= Helpers::e(Auth::homePath($user['role'])) ?>">Return home</a>
                </div>
            </div>
        </section>
        <?php
        self::renderFooter();
    }

    private static function navItemsForRole(string $role, ?array $classContext = null): array
    {
        $items = match ($role) {
            'faculty' => [
                ['key' => 'classes', 'label' => 'My Classes', 'href' => '/faculty/classes'],
            ],
            'student' => [
                ['key' => 'grades', 'label' => 'My Grades', 'href' => '/student/grades'],
            ],
            'admin' => [
                ['key' => 'submissions', 'label' => 'Submissions', 'href' => '/admin/submissions'],
                ['key' => 'terms', 'label' => 'Terms & Periods', 'href' => '/admin/terms'],
                ['key' => 'scale', 'label' => 'Grading Scale', 'href' => '/admin/scale'],
                ['key' => 'sections', 'label' => 'Class Sections', 'href' => '/admin/sections'],
                ['key' => 'users', 'label' => 'Users', 'href' => '/admin/users'],
                ['key' => 'audit', 'label' => 'Audit Log', 'href' => '/admin/audit'],
            ],
            default => [],
        };

        if ($classContext !== null && !empty($classContext['id'])) {
            $cid = (int)$classContext['id'];
            $groupTitle = (string)($classContext['label'] ?? 'Current Class');
            if ($role === 'faculty') {
                $items[] = ['key' => 'class_record', 'label' => 'Class Record', 'href' => "/faculty/class-record?class_id=$cid", 'group' => $groupTitle, 'indent' => true];
                $items[] = ['key' => 'setup', 'label' => 'Grading Setup', 'href' => "/faculty/setup?class_id=$cid", 'indent' => true];
                $items[] = ['key' => 'history', 'label' => 'Change History', 'href' => "/faculty/history?class_id=$cid", 'indent' => true];
            } elseif ($role === 'admin') {
                $items[] = ['key' => 'class_record', 'label' => 'Class Record', 'href' => "/faculty/class-record?class_id=$cid", 'group' => $groupTitle, 'indent' => true];
                $items[] = ['key' => 'history', 'label' => 'Change History', 'href' => "/faculty/history?class_id=$cid", 'indent' => true];
            }
        }

        return $items;
    }

    private static function navIcon(string $key): string
    {
        return match ($key) {
            'classes' => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 10h18M9 4v16"/></svg>',
            'class_record' => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 3h18v18H3z"/><path d="M3 9h18M3 15h18M9 3v18"/></svg>',
            'setup' => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="4" y1="21" x2="4" y2="14"/><line x1="4" y1="10" x2="4" y2="3"/><line x1="12" y1="21" x2="12" y2="12"/><line x1="12" y1="8" x2="12" y2="3"/><line x1="20" y1="21" x2="20" y2="16"/><line x1="20" y1="12" x2="20" y2="3"/><line x1="1" y1="14" x2="7" y2="14"/><line x1="9" y1="8" x2="15" y2="8"/><line x1="17" y1="16" x2="23" y2="16"/></svg>',
            'history' => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><polyline points="3 3 3 8 8 8"/><polyline points="12 7 12 12 15 15"/></svg>',
            'grades' => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="8" y1="13" x2="16" y2="13"/><line x1="8" y1="17" x2="13" y2="17"/></svg>',
            'submissions' => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>',
            'terms' => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>',
            'scale' => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="3" x2="12" y2="21"/><path d="M5 7h14"/><path d="M5 7l-2 6h4z"/><path d="M19 7l-2 6h4z"/><path d="M8 21h8"/></svg>',
            'sections' => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/></svg>',
            'users' => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>',
            'audit' => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="9"/><polyline points="12 7 12 12 15 15"/></svg>',
            default => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="8"/></svg>',
        };
    }
}
