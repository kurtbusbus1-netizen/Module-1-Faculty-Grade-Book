<?php
declare(strict_types=1);

final class AdminController
{
    public static function terms(PDO $pdo): void
    {
        $user = Auth::requireRole($pdo, ['admin']);
        $e = [Helpers::class, 'e'];

        $terms = $pdo->query('SELECT * FROM terms ORDER BY is_active DESC, id DESC')->fetchAll();
        $periodsByTerm = [];
        foreach ($terms as $t) {
            $periodsByTerm[(int)$t['id']] = GradebookRepo::periodsForTerm($pdo, (int)$t['id']);
        }

        Layout::renderHeader('Terms & Periods', $user, 'terms');
        ?>
        <div class="page-head">
            <div>
                <h1>Terms & Grading Periods</h1>
                <p class="subtitle">Manage school terms, set the one active term, and configure period weights summing to 100%.</p>
            </div>
        </div>

        <section class="card">
            <h2>Create New Term</h2>
            <form method="post" action="/admin/terms/create" class="form-grid">
                <?= Csrf::input() ?>
                <label class="field">
                    Term name
                    <input type="text" name="name" required maxlength="120" placeholder="e.g. AY 2026-2027 2nd Semester">
                </label>
                <label class="field">
                    <span style="display:flex; align-items:center; gap:8px; min-height:38px;">
                        <input type="checkbox" name="activate" value="1" style="width:auto; min-height:auto;">
                        Set as active term
                    </span>
                </label>
                <div>
                    <button type="submit" class="btn btn-primary">Create term</button>
                </div>
            </form>
        </section>

        <?php foreach ($terms as $t):
            $tid = (int)$t['id'];
            $periods = $periodsByTerm[$tid] ?? [];
            ?>
            <section class="card">
                <div class="actions-row" style="justify-content: space-between; margin-bottom: 12px;">
                    <div class="actions-row">
                        <h2 style="margin: 0;"><?= $e($t['name']) ?></h2>
                        <?php if ((int)$t['is_active'] === 1): ?>
                            <span class="chip chip-ok">Active Term</span>
                        <?php endif; ?>
                    </div>
                    <?php if ((int)$t['is_active'] !== 1): ?>
                        <form method="post" action="/admin/terms/activate" class="inline-form">
                            <?= Csrf::input() ?>
                            <input type="hidden" name="term_id" value="<?= $tid ?>">
                            <button type="submit" class="btn btn-secondary btn-sm">Set Active</button>
                        </form>
                    <?php endif; ?>
                </div>

                <form method="post" action="/admin/terms/periods" data-term-weights-form>
                    <?= Csrf::input() ?>
                    <input type="hidden" name="term_id" value="<?= $tid ?>">
                    <div class="actions-row" style="justify-content: space-between; margin-bottom: 10px;">
                        <span class="muted" style="font-size:13px;">Grading period weights must sum to 100%.</span>
                        <span class="chip chip-ok" data-term-weight-total>Total: 100 / 100</span>
                    </div>
                    <div class="table-wrap">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Period Name</th>
                                    <th style="width: 170px;">Weight (%)</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($periods as $p): ?>
                                    <tr>
                                        <td>
                                            <input type="hidden" name="period_id[]" value="<?= (int)$p['id'] ?>">
                                            <input type="text" name="period_name[]" value="<?= $e($p['name']) ?>" required maxlength="60">
                                        </td>
                                        <td>
                                            <input type="number" name="period_weight[]" data-term-weight-input value="<?= $e(Grades::formatNumber((float)$p['weight_percent'])) ?>" required min="0.01" max="100" step="0.01">
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="actions-row" style="margin-top: 12px;">
                        <button type="submit" class="btn btn-primary btn-sm" data-term-save-btn>Save period weights</button>
                    </div>
                </form>
            </section>
        <?php endforeach; ?>
        <?php
        Layout::renderFooter();
    }

    public static function createTerm(PDO $pdo): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Csrf::verify()) {
            Helpers::redirect('/admin/terms');
        }
        $user = Auth::requireRole($pdo, ['admin']);
        $name = trim((string)($_POST['name'] ?? ''));
        $activate = !empty($_POST['activate']);

        if ($name === '' || mb_strlen($name) > 120) {
            Helpers::flash('error', 'Enter a valid term name.');
            Helpers::redirect('/admin/terms');
        }

        try {
            $pdo->beginTransaction();
            if ($activate) {
                $pdo->exec('UPDATE terms SET is_active = 0');
            }
            $ins = $pdo->prepare('INSERT INTO terms (name, is_active) VALUES (?, ?)');
            $ins->execute([$name, $activate ? 1 : 0]);
            $tid = (int)$pdo->lastInsertId();

            $pIns = $pdo->prepare('INSERT INTO grading_periods (term_id, name, weight_percent, sort_order) VALUES (?, ?, ?, ?)');
            $pIns->execute([$tid, 'Prelim', 30.00, 1]);
            $pIns->execute([$tid, 'Midterm', 30.00, 2]);
            $pIns->execute([$tid, 'Finals', 40.00, 3]);

            Audit::log($pdo, $user, 'term_create', ['new_value' => $name . ($activate ? ' (Active)' : '')]);
            $pdo->commit();
            Helpers::flash('success', "Term \"$name\" created.");
        } catch (PDOException $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            Logger::error('Create term failed', ['error' => $ex->getMessage()]);
            Helpers::flash('error', 'A term with that name already exists.');
        }
        Helpers::redirect('/admin/terms');
    }

    public static function activateTerm(PDO $pdo): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Csrf::verify()) {
            Helpers::redirect('/admin/terms');
        }
        $user = Auth::requireRole($pdo, ['admin']);
        $termId = (int)($_POST['term_id'] ?? 0);
        $stmt = $pdo->prepare('SELECT id, name FROM terms WHERE id = ?');
        $stmt->execute([$termId]);
        $term = $stmt->fetch();
        if (!$term) {
            Helpers::flash('error', 'Term not found.');
            Helpers::redirect('/admin/terms');
        }

        $pdo->beginTransaction();
        $pdo->exec('UPDATE terms SET is_active = 0');
        $pdo->prepare('UPDATE terms SET is_active = 1 WHERE id = ?')->execute([$termId]);
        Audit::log($pdo, $user, 'term_activate', ['new_value' => $term['name']]);
        $pdo->commit();

        Helpers::flash('success', "Activated term \"{$term['name']}\".");
        Helpers::redirect('/admin/terms');
    }

    public static function savePeriods(PDO $pdo): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Csrf::verify()) {
            Helpers::redirect('/admin/terms');
        }
        $user = Auth::requireRole($pdo, ['admin']);
        $termId = (int)($_POST['term_id'] ?? 0);
        $ids = $_POST['period_id'] ?? [];
        $names = $_POST['period_name'] ?? [];
        $weights = $_POST['period_weight'] ?? [];

        $sum = 0.0;
        $rows = [];
        for ($i = 0; $i < count($ids); $i++) {
            $pid = (int)$ids[$i];
            $pName = trim((string)($names[$i] ?? ''));
            $wt = round((float)($weights[$i] ?? 0), 2);
            if ($pName === '' || $wt <= 0) {
                Helpers::flash('error', 'Every grading period needs a name and positive weight.');
                Helpers::redirect('/admin/terms');
            }
            $sum += $wt;
            $rows[] = ['id' => $pid, 'name' => $pName, 'weight' => $wt];
        }

        if (abs($sum - 100.0) >= 0.001) {
            Helpers::flash('error', 'Period weights must sum to exactly 100%.');
            Helpers::redirect('/admin/terms');
        }

        try {
            $pdo->beginTransaction();
            $upd = $pdo->prepare('UPDATE grading_periods SET name = ?, weight_percent = ? WHERE id = ? AND term_id = ?');
            foreach ($rows as $r) {
                $upd->execute([$r['name'], $r['weight'], $r['id'], $termId]);
            }
            Audit::log($pdo, $user, 'term_periods_update', [
                'new_value' => implode(', ', array_map(fn($r) => $r['name'] . ' ' . $r['weight'] . '%', $rows)),
            ]);
            $pdo->commit();
            Helpers::flash('success', 'Grading period weights updated.');
        } catch (PDOException $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            Logger::error('Update periods failed', ['error' => $ex->getMessage()]);
            Helpers::flash('error', 'Could not update periods (check for duplicate period names).');
        }
        Helpers::redirect('/admin/terms');
    }

    public static function scale(PDO $pdo): void
    {
        $user = Auth::requireRole($pdo, ['admin']);
        $cfg = GradebookRepo::scaleAndPassingMark($pdo);
        $e = [Helpers::class, 'e'];

        Layout::renderHeader('Grading Scale', $user, 'scale');
        ?>
        <div class="page-head">
            <div>
                <h1>Transmutation & Grading Scale</h1>
                <p class="subtitle">Must cover 0.00 to 100.00 continuously with no gaps or overlaps.</p>
            </div>
        </div>

        <section class="card">
            <form method="post" action="/admin/scale/save" id="scale-form">
                <?= Csrf::input() ?>
                <div class="form-grid" style="margin-bottom: 16px;">
                    <label class="field" style="max-width: 240px;">
                        Passing Mark (%)
                        <input type="number" name="passing_mark" value="<?= $e(number_format($cfg['passing_mark'], 2, '.', '')) ?>" required min="0" max="100" step="0.01">
                    </label>
                </div>

                <div class="table-wrap">
                    <table class="data-table" id="scale-table">
                        <thead>
                            <tr>
                                <th>Min %</th>
                                <th>Max %</th>
                                <th>Equivalent</th>
                                <th style="width: 90px;">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($cfg['scale'] as $row): ?>
                                <tr>
                                    <td><input type="number" name="min_score[]" value="<?= $e(number_format((float)$row['min_score'], 2, '.', '')) ?>" required min="0" max="100" step="0.01"></td>
                                    <td><input type="number" name="max_score[]" value="<?= $e(number_format((float)$row['max_score'], 2, '.', '')) ?>" required min="0" max="100" step="0.01"></td>
                                    <td><input type="text" name="equivalent[]" value="<?= $e((string)$row['equivalent']) ?>" required maxlength="10"></td>
                                    <td><button type="button" class="btn btn-secondary btn-sm" onclick="this.closest('tr').remove()">Remove</button></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <div class="actions-row" style="margin-top: 14px;">
                    <button type="button" class="btn btn-secondary btn-sm" id="add-scale-row">Add row</button>
                    <button type="submit" class="btn btn-primary">Save grading scale</button>
                </div>
            </form>
        </section>

        <script>
            document.getElementById('add-scale-row')?.addEventListener('click', () => {
                const tbody = document.querySelector('#scale-table tbody');
                const tr = document.createElement('tr');
                tr.innerHTML = '<td><input type="number" name="min_score[]" required min="0" max="100" step="0.01" value="0.00"></td>'
                    + '<td><input type="number" name="max_score[]" required min="0" max="100" step="0.01" value="0.00"></td>'
                    + '<td><input type="text" name="equivalent[]" required maxlength="10" value=""></td>'
                    + '<td><button type="button" class="btn btn-secondary btn-sm" onclick="this.closest(\'tr\').remove()">Remove</button></td>';
                tbody.appendChild(tr);
            });
        </script>
        <?php
        Layout::renderFooter();
    }

    public static function saveScale(PDO $pdo): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Csrf::verify()) {
            Helpers::redirect('/admin/scale');
        }
        $user = Auth::requireRole($pdo, ['admin']);

        $passingMark = round((float)($_POST['passing_mark'] ?? 75.00), 2);
        if ($passingMark < 0 || $passingMark > 100) {
            Helpers::flash('error', 'Passing mark must be between 0 and 100.');
            Helpers::redirect('/admin/scale');
        }

        $mins = $_POST['min_score'] ?? [];
        $maxs = $_POST['max_score'] ?? [];
        $eqs = $_POST['equivalent'] ?? [];
        $rows = [];
        for ($i = 0; $i < count($mins); $i++) {
            $rows[] = [
                'min_score' => $mins[$i] ?? 0,
                'max_score' => $maxs[$i] ?? 0,
                'equivalent' => $eqs[$i] ?? '',
            ];
        }

        $check = Grades::validateScale($rows);
        if (!$check['valid']) {
            Helpers::flash('error', $check['error']);
            Helpers::redirect('/admin/scale');
        }

        $pdo->beginTransaction();
        $pdo->exec('DELETE FROM grading_scale');
        $ins = $pdo->prepare('INSERT INTO grading_scale (min_score, max_score, equivalent) VALUES (?, ?, ?)');
        foreach ($check['normalized'] as $r) {
            $ins->execute([$r['min_score'], $r['max_score'], $r['equivalent']]);
        }
        $setStmt = $pdo->prepare(
            'INSERT INTO grading_settings (setting_key, setting_value) VALUES ("passing_mark", ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
        );
        $setStmt->execute([number_format($passingMark, 2, '.', '')]);
        Audit::log($pdo, $user, 'scale_update', [
            'new_value' => sprintf('Passing %.2f%% (%d scale bands)', $passingMark, count($check['normalized'])),
        ]);
        $pdo->commit();

        Helpers::flash('success', 'Grading scale and passing mark saved.');
        Helpers::redirect('/admin/scale');
    }

    public static function users(PDO $pdo): void
    {
        $user = Auth::requireRole($pdo, ['admin']);
        $e = [Helpers::class, 'e'];

        $onceInfo = $_SESSION['_once_password'] ?? null;
        unset($_SESSION['_once_password']);

        $search = trim((string)($_GET['q'] ?? ''));
        $roleFilter = (string)($_GET['role'] ?? '');

        $sql = 'SELECT id, user_code, email, first_name, last_name, role, must_change_password, is_active, created_at
                FROM users WHERE 1=1';
        $params = [];
        if (in_array($roleFilter, ['admin', 'faculty', 'student'], true)) {
            $sql .= ' AND role = ?';
            $params[] = $roleFilter;
        }
        if ($search !== '') {
            $sql .= ' AND (user_code LIKE ? OR email LIKE ? OR first_name LIKE ? OR last_name LIKE ?)';
            $like = '%' . $search . '%';
            array_push($params, $like, $like, $like, $like);
        }
        $sql .= ' ORDER BY role, last_name, first_name';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $usersList = $stmt->fetchAll();

        Layout::renderHeader('Users', $user, 'users');
        ?>
        <div class="page-head">
            <div>
                <h1>Users</h1>
                <p class="subtitle">Manage faculty, student, and registrar accounts. Temporary passwords are shown once upon creation or reset.</p>
            </div>
        </div>

        <?php if (is_array($onceInfo)): ?>
            <div class="alert alert-warn" role="status">
                <strong>One-time temporary password</strong> for <strong><?= $e($onceInfo['label']) ?></strong>:
                <code style="font-size: 15px; padding: 2px 6px;"><?= $e($onceInfo['password']) ?></code>
                — Copy this now; it will not be shown again. The user will be required to change it on first login.
            </div>
        <?php endif; ?>

        <section class="card">
            <h2>Create Account</h2>
            <form method="post" action="/admin/users/create" class="form-grid">
                <?= Csrf::input() ?>
                <label class="field">
                    Role
                    <select name="role" required>
                        <option value="student">Student</option>
                        <option value="faculty">Faculty</option>
                        <option value="admin">Admin (Registrar)</option>
                    </select>
                </label>
                <label class="field">
                    Student No. / ID Code
                    <input type="text" name="user_code" maxlength="40" placeholder="e.g. 2026-00025 or FAC-003">
                </label>
                <label class="field">
                    Email
                    <input type="email" name="email" required maxlength="190">
                </label>
                <label class="field">
                    First Name
                    <input type="text" name="first_name" required maxlength="100">
                </label>
                <label class="field">
                    Last Name
                    <input type="text" name="last_name" required maxlength="100">
                </label>
                <div>
                    <button type="submit" class="btn btn-primary">Create user</button>
                </div>
            </form>
        </section>

        <section class="card">
            <form method="get" action="/admin/users" class="form-grid" style="margin-bottom: 14px;">
                <label class="field">
                    Search name, email, or ID
                    <input type="search" name="q" value="<?= $e($search) ?>" placeholder="Search...">
                </label>
                <label class="field">
                    Role
                    <select name="role">
                        <option value="">All roles</option>
                        <option value="faculty" <?= $roleFilter === 'faculty' ? 'selected' : '' ?>>Faculty</option>
                        <option value="student" <?= $roleFilter === 'student' ? 'selected' : '' ?>>Student</option>
                        <option value="admin" <?= $roleFilter === 'admin' ? 'selected' : '' ?>>Admin</option>
                    </select>
                </label>
                <div class="actions-row">
                    <button type="submit" class="btn btn-secondary">Filter</button>
                    <a class="btn btn-secondary" href="/admin/users">Reset</a>
                </div>
            </form>

            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Code</th>
                            <th>Name</th>
                            <th>Email</th>
                            <th>Role</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($usersList as $u): $uid = (int)$u['id']; ?>
                            <tr>
                                <td><?= $e($u['user_code'] ?? '—') ?></td>
                                <td><strong><?= $e($u['last_name'] . ', ' . $u['first_name']) ?></strong></td>
                                <td><?= $e($u['email']) ?></td>
                                <td><span class="chip chip-muted"><?= $e(ucfirst($u['role'])) ?></span></td>
                                <td>
                                    <?php if ((int)$u['is_active'] === 1): ?>
                                        <span class="chip chip-ok">Active</span>
                                    <?php else: ?>
                                        <span class="chip chip-bad">Inactive</span>
                                    <?php endif; ?>
                                    <?php if ((int)$u['must_change_password'] === 1): ?>
                                        <span class="chip chip-warn">Temp PW</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="actions-row">
                                        <form method="post" action="/admin/users/reset-password" class="inline-form">
                                            <?= Csrf::input() ?>
                                            <input type="hidden" name="user_id" value="<?= $uid ?>">
                                            <button type="submit" class="btn btn-secondary btn-sm">Reset PW</button>
                                        </form>
                                        <?php if ($uid !== (int)$user['id']): ?>
                                            <form method="post" action="/admin/users/toggle" class="inline-form">
                                                <?= Csrf::input() ?>
                                                <input type="hidden" name="user_id" value="<?= $uid ?>">
                                                <button type="submit" class="btn btn-secondary btn-sm">
                                                    <?= (int)$u['is_active'] === 1 ? 'Deactivate' : 'Activate' ?>
                                                </button>
                                            </form>
                                            <form method="post" action="/admin/users/delete" class="inline-form">
                                                <?= Csrf::input() ?>
                                                <input type="hidden" name="user_id" value="<?= $uid ?>">
                                                <button type="submit" class="btn btn-danger btn-sm">Delete</button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
        <?php
        Layout::renderFooter();
    }

    public static function createUser(PDO $pdo): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Csrf::verify()) {
            Helpers::redirect('/admin/users');
        }
        $actor = Auth::requireRole($pdo, ['admin']);
        $role = (string)($_POST['role'] ?? 'student');
        $code = trim((string)($_POST['user_code'] ?? ''));
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $first = trim((string)($_POST['first_name'] ?? ''));
        $last = trim((string)($_POST['last_name'] ?? ''));

        if (!in_array($role, ['admin', 'faculty', 'student'], true) || !filter_var($email, FILTER_VALIDATE_EMAIL) || $first === '' || $last === '') {
            Helpers::flash('error', 'Provide valid role, email, first name, and last name.');
            Helpers::redirect('/admin/users');
        }
        if ($role === 'student' && $code === '') {
            Helpers::flash('error', 'Student accounts require a student number.');
            Helpers::redirect('/admin/users');
        }

        $tempPw = Helpers::randomTempPassword(10);
        $hash = password_hash($tempPw, PASSWORD_BCRYPT);

        try {
            $ins = $pdo->prepare(
                'INSERT INTO users (user_code, email, first_name, last_name, role, password_hash, must_change_password, is_active)
                 VALUES (?, ?, ?, ?, ?, ?, 1, 1)'
            );
            $ins->execute([$code !== '' ? $code : null, $email, $first, $last, $role, $hash]);
            $newId = (int)$pdo->lastInsertId();
            Audit::log($pdo, $actor, 'user_create', [
                'student_id' => $role === 'student' ? $newId : null,
                'student_label' => ($code ? $code . ' · ' : '') . "$last, $first ($role)",
                'new_value' => $email,
            ]);
            $_SESSION['_once_password'] = ['label' => "$last, $first ($email)", 'password' => $tempPw];
            Helpers::flash('success', 'User account created.');
        } catch (PDOException $ex) {
            Logger::error('Create user failed', ['error' => $ex->getMessage()]);
            Helpers::flash('error', 'Could not create user (email or student number already exists).');
        }
        Helpers::redirect('/admin/users');
    }

    public static function toggleUser(PDO $pdo): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Csrf::verify()) {
            Helpers::redirect('/admin/users');
        }
        $actor = Auth::requireRole($pdo, ['admin']);
        $uid = (int)($_POST['user_id'] ?? 0);
        if ($uid === (int)$actor['id']) {
            Helpers::flash('error', 'You cannot deactivate your own account.');
            Helpers::redirect('/admin/users');
        }

        $stmt = $pdo->prepare('SELECT id, email, first_name, last_name, is_active FROM users WHERE id = ?');
        $stmt->execute([$uid]);
        $target = $stmt->fetch();
        if (!$target) {
            Helpers::flash('error', 'User not found.');
            Helpers::redirect('/admin/users');
        }

        $next = (int)$target['is_active'] === 1 ? 0 : 1;
        $pdo->prepare('UPDATE users SET is_active = ? WHERE id = ?')->execute([$next, $uid]);
        Audit::log($pdo, $actor, 'user_status', [
            'student_label' => $target['last_name'] . ', ' . $target['first_name'] . ' (' . $target['email'] . ')',
            'old_value' => $next === 0 ? 'active' : 'inactive',
            'new_value' => $next === 1 ? 'active' : 'inactive',
        ]);
        Helpers::flash('success', 'User status updated.');
        Helpers::redirect('/admin/users');
    }

    public static function resetPassword(PDO $pdo): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Csrf::verify()) {
            Helpers::redirect('/admin/users');
        }
        $actor = Auth::requireRole($pdo, ['admin']);
        $uid = (int)($_POST['user_id'] ?? 0);

        $stmt = $pdo->prepare('SELECT id, email, first_name, last_name FROM users WHERE id = ?');
        $stmt->execute([$uid]);
        $target = $stmt->fetch();
        if (!$target) {
            Helpers::flash('error', 'User not found.');
            Helpers::redirect('/admin/users');
        }

        $tempPw = Helpers::randomTempPassword(10);
        $hash = password_hash($tempPw, PASSWORD_BCRYPT);
        $pdo->prepare('UPDATE users SET password_hash = ?, must_change_password = 1 WHERE id = ?')->execute([$hash, $uid]);
        Audit::log($pdo, $actor, 'user_reset_password', [
            'student_label' => $target['last_name'] . ', ' . $target['first_name'] . ' (' . $target['email'] . ')',
            'new_value' => 'temporary password issued',
        ]);
        $_SESSION['_once_password'] = ['label' => "{$target['last_name']}, {$target['first_name']} ({$target['email']})", 'password' => $tempPw];
        Helpers::flash('success', 'Password reset. Temporary password generated.');
        Helpers::redirect('/admin/users');
    }

    public static function deleteUser(PDO $pdo): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Csrf::verify()) {
            Helpers::redirect('/admin/users');
        }
        $actor = Auth::requireRole($pdo, ['admin']);
        $uid = (int)($_POST['user_id'] ?? 0);
        if ($uid === (int)$actor['id']) {
            Helpers::flash('error', 'You cannot delete your own account.');
            Helpers::redirect('/admin/users');
        }

        // Check if user has any grades, enrollments, or assigned classes
        $scoreChk = $pdo->prepare('SELECT 1 FROM student_scores WHERE student_id = ? LIMIT 1');
        $scoreChk->execute([$uid]);
        $enrollChk = $pdo->prepare('SELECT 1 FROM class_enrollments WHERE student_id = ? LIMIT 1');
        $enrollChk->execute([$uid]);
        $facChk = $pdo->prepare('SELECT 1 FROM class_sections WHERE faculty_id = ? LIMIT 1');
        $facChk->execute([$uid]);

        if ($scoreChk->fetch() || $enrollChk->fetch() || $facChk->fetch()) {
            Helpers::flash('error', 'Cannot delete a user who has grades, enrollments, or assigned classes. Deactivate the account instead.');
            Helpers::redirect('/admin/users');
        }

        $stmt = $pdo->prepare('SELECT email, first_name, last_name FROM users WHERE id = ?');
        $stmt->execute([$uid]);
        $target = $stmt->fetch();
        if ($target) {
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$uid]);
            Audit::log($pdo, $actor, 'user_delete', [
                'old_value' => $target['last_name'] . ', ' . $target['first_name'] . ' (' . $target['email'] . ')',
            ]);
            Helpers::flash('success', 'User deleted.');
        }
        Helpers::redirect('/admin/users');
    }

    public static function sections(PDO $pdo): void
    {
        $user = Auth::requireRole($pdo, ['admin']);
        $e = [Helpers::class, 'e'];

        $terms = $pdo->query('SELECT * FROM terms ORDER BY is_active DESC, id DESC')->fetchAll();
        $faculty = $pdo->query('SELECT id, first_name, last_name, email FROM users WHERE role = "faculty" AND is_active = 1 ORDER BY last_name, first_name')->fetchAll();
        $sections = $pdo->query(
            'SELECT cs.*, t.name AS term_name, u.first_name AS fac_first, u.last_name AS fac_last,
                    (SELECT COUNT(*) FROM class_enrollments ce WHERE ce.class_section_id = cs.id) AS student_count,
                    (SELECT COUNT(*) FROM student_scores ss INNER JOIN assessments a ON a.id = ss.assessment_id WHERE a.class_section_id = cs.id) AS score_count
             FROM class_sections cs
             INNER JOIN terms t ON t.id = cs.term_id
             INNER JOIN users u ON u.id = cs.faculty_id
             ORDER BY t.is_active DESC, cs.subject_code, cs.section'
        )->fetchAll();

        $editId = (int)($_GET['edit'] ?? 0);
        $editing = null;
        if ($editId > 0) {
            foreach ($sections as $s) {
                if ((int)$s['id'] === $editId) {
                    $editing = $s;
                    break;
                }
            }
        }

        Layout::renderHeader('Class Sections', $user, 'sections');
        ?>
        <div class="page-head">
            <div>
                <h1>Class Sections</h1>
                <p class="subtitle">Create or edit class sections, assign faculty, manage class lists, or unlock component setup.</p>
            </div>
        </div>

        <section class="card">
            <h2><?= $editing ? 'Edit Class Section' : 'Create Class Section' ?></h2>
            <form method="post" action="/admin/sections/save" class="form-grid">
                <?= Csrf::input() ?>
                <input type="hidden" name="section_id" value="<?= $editing ? (int)$editing['id'] : 0 ?>">
                <label class="field">
                    Term
                    <select name="term_id" required>
                        <?php foreach ($terms as $t): ?>
                            <option value="<?= (int)$t['id'] ?>" <?= ($editing && (int)$editing['term_id'] === (int)$t['id']) || (!$editing && (int)$t['is_active'] === 1) ? 'selected' : '' ?>>
                                <?= $e($t['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="field">
                    Subject Code
                    <input type="text" name="subject_code" value="<?= $e($editing['subject_code'] ?? '') ?>" required maxlength="40" placeholder="IT204">
                </label>
                <label class="field">
                    Subject Name
                    <input type="text" name="subject_name" value="<?= $e($editing['subject_name'] ?? '') ?>" required maxlength="150" placeholder="Web Systems">
                </label>
                <label class="field">
                    Units
                    <input type="number" name="units" value="<?= $e((string)($editing['units'] ?? '3.0')) ?>" required min="1" max="10" step="0.5">
                </label>
                <label class="field">
                    Section
                    <input type="text" name="section" value="<?= $e($editing['section'] ?? '') ?>" required maxlength="80" placeholder="BSIT-2A">
                </label>
                <label class="field">
                    Assigned Faculty
                    <select name="faculty_id" required>
                        <?php foreach ($faculty as $f): ?>
                            <option value="<?= (int)$f['id'] ?>" <?= ($editing && (int)$editing['faculty_id'] === (int)$f['id']) ? 'selected' : '' ?>>
                                <?= $e($f['last_name'] . ', ' . $f['first_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <div class="actions-row">
                    <button type="submit" class="btn btn-primary"><?= $editing ? 'Save changes' : 'Create class section' ?></button>
                    <?php if ($editing): ?>
                        <a class="btn btn-secondary" href="/admin/sections">Cancel</a>
                    <?php endif; ?>
                </div>
            </form>
        </section>

        <section class="card">
            <h2>All Class Sections</h2>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Term</th>
                            <th>Subject</th>
                            <th>Units</th>
                            <th>Section</th>
                            <th>Faculty</th>
                            <th class="num">Students</th>
                            <th>Setup</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($sections as $s): $cid = (int)$s['id']; ?>
                            <tr>
                                <td><?= $e($s['term_name']) ?></td>
                                <td><strong><?= $e($s['subject_code']) ?></strong> · <?= $e($s['subject_name']) ?></td>
                                <td><?= $e((string)$s['units']) ?></td>
                                <td><?= $e($s['section']) ?></td>
                                <td><?= $e($s['fac_last'] . ', ' . $s['fac_first']) ?></td>
                                <td class="num"><?= (int)$s['student_count'] ?></td>
                                <td>
                                    <?php if ((int)$s['setup_unlocked'] === 1): ?>
                                        <span class="chip chip-warn">Unlocked</span>
                                    <?php elseif ((int)$s['score_count'] > 0): ?>
                                        <span class="chip chip-muted">Locked</span>
                                    <?php else: ?>
                                        <span class="chip chip-ok">Open</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="actions-row">
                                        <a class="btn btn-primary btn-sm" href="/admin/class-list?class_id=<?= $cid ?>">Class List</a>
                                        <a class="btn btn-secondary btn-sm" href="/admin/sections?edit=<?= $cid ?>">Edit</a>
                                        <?php if ((int)$s['score_count'] > 0 && (int)$s['setup_unlocked'] === 0): ?>
                                            <button type="button" class="btn btn-secondary btn-sm" data-open-modal="modal-unlock-setup-<?= $cid ?>">Unlock Setup</button>
                                        <?php endif; ?>
                                    </div>

                                    <?php if ((int)$s['score_count'] > 0 && (int)$s['setup_unlocked'] === 0): ?>
                                        <div id="modal-unlock-setup-<?= $cid ?>" class="modal-backdrop" role="dialog" aria-modal="true">
                                            <div class="modal-box">
                                                <div class="modal-head">
                                                    <h2>Unlock Grading Setup</h2>
                                                    <button type="button" class="btn btn-secondary btn-sm" data-close-modal>Close</button>
                                                </div>
                                                <p class="muted">Allow faculty to adjust components/weights for <strong><?= $e($s['subject_code'] . ' ' . $s['section']) ?></strong>.</p>
                                                <form method="post" action="/admin/sections/unlock-setup" class="form-grid" style="grid-template-columns:1fr;">
                                                    <?= Csrf::input() ?>
                                                    <input type="hidden" name="class_id" value="<?= $cid ?>">
                                                    <label class="field">
                                                        Reason (required)
                                                        <textarea name="reason" required maxlength="500"></textarea>
                                                    </label>
                                                    <div class="modal-actions">
                                                        <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                                                        <button type="submit" class="btn btn-primary">Unlock Setup</button>
                                                    </div>
                                                </form>
                                            </div>
                                        </div>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
        <?php
        Layout::renderFooter();
    }

    public static function saveSection(PDO $pdo): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Csrf::verify()) {
            Helpers::redirect('/admin/sections');
        }
        $actor = Auth::requireRole($pdo, ['admin']);
        $id = (int)($_POST['section_id'] ?? 0);
        $termId = (int)($_POST['term_id'] ?? 0);
        $code = strtoupper(trim((string)($_POST['subject_code'] ?? '')));
        $name = trim((string)($_POST['subject_name'] ?? ''));
        $units = round((float)($_POST['units'] ?? 3.0), 1);
        $section = trim((string)($_POST['section'] ?? ''));
        $facultyId = (int)($_POST['faculty_id'] ?? 0);

        if ($termId <= 0 || $code === '' || $name === '' || $units <= 0 || $section === '' || $facultyId <= 0) {
            Helpers::flash('error', 'All class section fields are required.');
            Helpers::redirect('/admin/sections');
        }

        try {
            $pdo->beginTransaction();
            if ($id > 0) {
                $upd = $pdo->prepare(
                    'UPDATE class_sections SET term_id = ?, subject_code = ?, subject_name = ?, units = ?, section = ?, faculty_id = ? WHERE id = ?'
                );
                $upd->execute([$termId, $code, $name, $units, $section, $facultyId, $id]);
                Audit::log($pdo, $actor, 'class_update', [
                    'class_section_id' => $id,
                    'new_value' => "$code · $section",
                ]);
                $msg = 'Class section updated.';
            } else {
                $ins = $pdo->prepare(
                    'INSERT INTO class_sections (term_id, subject_code, subject_name, units, section, faculty_id)
                     VALUES (?, ?, ?, ?, ?, ?)'
                );
                $ins->execute([$termId, $code, $name, $units, $section, $facultyId]);
                $newId = (int)$pdo->lastInsertId();

                $defaults = [
                    ['Quizzes', 20.00, 1],
                    ['Activities/Lab', 25.00, 2],
                    ['Major Exam', 40.00, 3],
                    ['Attendance', 10.00, 4],
                    ['Recitation', 5.00, 5],
                ];
                $cIns = $pdo->prepare('INSERT INTO grading_components (class_section_id, name, weight_percent, sort_order) VALUES (?, ?, ?, ?)');
                foreach ($defaults as $d) {
                    $cIns->execute([$newId, $d[0], $d[1], $d[2]]);
                }
                Audit::log($pdo, $actor, 'class_create', [
                    'class_section_id' => $newId,
                    'new_value' => "$code · $section",
                ]);
                $msg = 'Class section created with default grading components.';
            }
            $pdo->commit();
            Helpers::flash('success', $msg);
        } catch (PDOException $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            Logger::error('Save section failed', ['error' => $ex->getMessage()]);
            Helpers::flash('error', 'Could not save class section (duplicate subject code and section in this term).');
        }
        Helpers::redirect('/admin/sections');
    }

    public static function unlockSetup(PDO $pdo): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Csrf::verify()) {
            Helpers::redirect('/admin/sections');
        }
        $actor = Auth::requireRole($pdo, ['admin']);
        $classId = (int)($_POST['class_id'] ?? 0);
        $reason = trim((string)($_POST['reason'] ?? ''));

        if ($reason === '') {
            Helpers::flash('error', 'A reason is required to unlock class setup.');
            Helpers::redirect('/admin/sections');
        }

        $pdo->prepare('UPDATE class_sections SET setup_unlocked = 1, setup_unlock_reason = ? WHERE id = ?')->execute([$reason, $classId]);
        Audit::log($pdo, $actor, 'setup_unlock', [
            'class_section_id' => $classId,
            'old_value' => 'locked',
            'new_value' => 'unlocked',
            'reason' => $reason,
        ]);
        Helpers::flash('success', 'Class grading setup unlocked for faculty editing.');
        Helpers::redirect('/admin/sections');
    }

    public static function classList(PDO $pdo): void
    {
        $user = Auth::requireRole($pdo, ['admin']);
        $classId = (int)($_GET['class_id'] ?? 0);
        $class = GradebookRepo::findClassSection($pdo, $classId);
        if (!$class) {
            Helpers::flash('error', 'Class section not found.');
            Helpers::redirect('/admin/sections');
        }
        $e = [Helpers::class, 'e'];

        $enrolled = GradebookRepo::classStudents($pdo, $classId);
        $enrolledIds = array_map(fn($s) => (int)$s['id'], $enrolled);

        // Count scores per enrolled student in this class
        $scoreCounts = [];
        $scStmt = $pdo->prepare(
            'SELECT ss.student_id, COUNT(*) AS cnt
             FROM student_scores ss INNER JOIN assessments a ON a.id = ss.assessment_id
             WHERE a.class_section_id = ? GROUP BY ss.student_id'
        );
        $scStmt->execute([$classId]);
        foreach ($scStmt->fetchAll() as $row) {
            $scoreCounts[(int)$row['student_id']] = (int)$row['cnt'];
        }

        $allStudents = $pdo->query(
            'SELECT id, user_code, first_name, last_name, email FROM users WHERE role = "student" AND is_active = 1 ORDER BY last_name, first_name'
        )->fetchAll();
        $available = array_filter($allStudents, fn($s) => !in_array((int)$s['id'], $enrolledIds, true));

        $csvPreview = $_SESSION['_csv_preview'][$classId] ?? null;
        $onceBulk = $_SESSION['_once_csv_passwords'] ?? null;
        unset($_SESSION['_once_csv_passwords']);

        Layout::renderHeader('Class List', $user, 'sections');
        ?>
        <div class="page-head">
            <div>
                <h1>Class List — <?= $e($class['subject_code']) ?> (<?= $e($class['section']) ?>)</h1>
                <p class="subtitle"><?= $e($class['subject_name']) ?> · <?= $e($class['term_name']) ?> · <?= count($enrolled) ?> students</p>
            </div>
            <a class="btn btn-secondary btn-sm" href="/admin/sections">Back to Class Sections</a>
        </div>

        <?php if (is_array($onceBulk) && $onceBulk !== []): ?>
            <div class="alert alert-warn">
                <strong>One-time temporary passwords for newly created student accounts:</strong>
                <ul style="margin: 6px 0 0; padding-left: 18px;">
                    <?php foreach ($onceBulk as $item): ?>
                        <li><?= $e($item['label']) ?>: <code><?= $e($item['password']) ?></code></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <div class="grid-2">
            <section class="card">
                <h2>Add Enrolled Student</h2>
                <form method="post" action="/admin/class-list/add" class="form-grid" style="grid-template-columns:1fr;">
                    <?= Csrf::input() ?>
                    <input type="hidden" name="class_id" value="<?= $classId ?>">
                    <label class="field">
                        Select existing student
                        <select name="student_id" required>
                            <option value="">Choose a student...</option>
                            <?php foreach ($available as $st): ?>
                                <option value="<?= (int)$st['id'] ?>">
                                    <?= $e($st['user_code'] ?? '') ?> · <?= $e($st['last_name'] . ', ' . $st['first_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <button type="submit" class="btn btn-primary">Add to class list</button>
                </form>
            </section>

            <section class="card">
                <h2>Import Class List CSV</h2>
                <p class="muted" style="font-size: 13px;">Columns: <code>student_no, last_name, first_name, email</code>. Preview rows before saving.</p>
                <form method="post" action="/admin/class-list/csv-preview" enctype="multipart/form-data" class="form-grid" style="grid-template-columns:1fr;">
                    <?= Csrf::input() ?>
                    <input type="hidden" name="class_id" value="<?= $classId ?>">
                    <label class="field">
                        CSV file
                        <input type="file" name="csv_file" accept=".csv,text/csv" required>
                    </label>
                    <button type="submit" class="btn btn-secondary">Preview CSV</button>
                </form>
            </section>
        </div>

        <?php if (is_array($csvPreview)): ?>
            <section class="card" style="margin-top: 16px;">
                <h2>CSV Import Preview</h2>
                <p class="muted">
                    New accounts + enroll: <strong><?= (int)$csvPreview['counts']['new'] ?></strong> ·
                    Existing students to enroll: <strong><?= (int)$csvPreview['counts']['existing'] ?></strong> ·
                    Already enrolled: <strong><?= (int)$csvPreview['counts']['enrolled'] ?></strong> ·
                    Invalid rows: <strong><?= (int)$csvPreview['counts']['invalid'] ?></strong>
                </p>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Row</th>
                                <th>Student No.</th>
                                <th>Name</th>
                                <th>Email</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($csvPreview['rows'] as $pr): ?>
                                <tr>
                                    <td><?= (int)$pr['line'] ?></td>
                                    <td><?= $e($pr['student_no']) ?></td>
                                    <td><?= $e($pr['last_name'] . ', ' . $pr['first_name']) ?></td>
                                    <td><?= $e($pr['email']) ?></td>
                                    <td>
                                        <?php if ($pr['state'] === 'new'): ?>
                                            <span class="chip chip-info">New student + enroll</span>
                                        <?php elseif ($pr['state'] === 'existing'): ?>
                                            <span class="chip chip-ok">Existing student -> enroll</span>
                                        <?php elseif ($pr['state'] === 'enrolled'): ?>
                                            <span class="chip chip-muted">Already enrolled (skip)</span>
                                        <?php else: ?>
                                            <span class="chip chip-bad">Invalid: <?= $e($pr['error']) ?></span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="actions-row" style="margin-top: 14px;">
                    <?php if ($csvPreview['counts']['new'] + $csvPreview['counts']['existing'] > 0): ?>
                        <form method="post" action="/admin/class-list/csv-commit" class="inline-form">
                            <?= Csrf::input() ?>
                            <input type="hidden" name="class_id" value="<?= $classId ?>">
                            <button type="submit" class="btn btn-primary">Confirm & Import Valid Rows</button>
                        </form>
                    <?php endif; ?>
                    <form method="post" action="/admin/class-list/csv-discard" class="inline-form">
                        <?= Csrf::input() ?>
                        <input type="hidden" name="class_id" value="<?= $classId ?>">
                        <button type="submit" class="btn btn-secondary">Discard preview</button>
                    </form>
                </div>
            </section>
        <?php endif; ?>

        <section class="card" style="margin-top: 16px;">
            <h2>Enrolled Students (<?= count($enrolled) ?>)</h2>
            <?php if ($enrolled === []): ?>
                <p class="muted">No students enrolled yet.</p>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Student No.</th>
                                <th>Name</th>
                                <th>Email</th>
                                <th class="num">Recorded Scores</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($enrolled as $st):
                                $sid = (int)$st['id'];
                                $sc = $scoreCounts[$sid] ?? 0;
                                ?>
                                <tr>
                                    <td><?= $e($st['user_code'] ?? '') ?></td>
                                    <td><strong><?= $e($st['last_name'] . ', ' . $st['first_name']) ?></strong></td>
                                    <td><?= $e($st['email']) ?></td>
                                    <td class="num"><?= $sc ?></td>
                                    <td>
                                        <?php if ($sc > 0): ?>
                                            <button type="button" class="btn btn-danger btn-sm" data-open-modal="modal-remove-<?= $sid ?>">Remove</button>
                                            <div id="modal-remove-<?= $sid ?>" class="modal-backdrop" role="dialog" aria-modal="true">
                                                <div class="modal-box">
                                                    <div class="modal-head">
                                                        <h2>Confirm Student Removal</h2>
                                                        <button type="button" class="btn btn-secondary btn-sm" data-close-modal>Close</button>
                                                    </div>
                                                    <div class="alert alert-warn">
                                                        <strong><?= $e($st['last_name'] . ', ' . $st['first_name']) ?></strong> has <strong><?= $sc ?></strong> recorded score(s) in this class. Removing them un-enrolls them from the roster while keeping their score record in the audit log.
                                                    </div>
                                                    <form method="post" action="/admin/class-list/remove" class="form-grid" style="grid-template-columns:1fr;">
                                                        <?= Csrf::input() ?>
                                                        <input type="hidden" name="class_id" value="<?= $classId ?>">
                                                        <input type="hidden" name="student_id" value="<?= $sid ?>">
                                                        <label class="field">
                                                            Reason (required)
                                                            <input type="text" name="reason" required maxlength="300" placeholder="e.g. Transferred section">
                                                        </label>
                                                        <div class="modal-actions">
                                                            <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                                                            <button type="submit" class="btn btn-danger">Confirm remove</button>
                                                        </div>
                                                    </form>
                                                </div>
                                            </div>
                                        <?php else: ?>
                                            <form method="post" action="/admin/class-list/remove" class="inline-form">
                                                <?= Csrf::input() ?>
                                                <input type="hidden" name="class_id" value="<?= $classId ?>">
                                                <input type="hidden" name="student_id" value="<?= $sid ?>">
                                                <input type="hidden" name="reason" value="Removed before scores recorded">
                                                <button type="submit" class="btn btn-secondary btn-sm">Remove</button>
                                            </form>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
        <?php
        Layout::renderFooter();
    }

    public static function addStudentToClass(PDO $pdo): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Csrf::verify()) {
            Helpers::redirect('/admin/sections');
        }
        $actor = Auth::requireRole($pdo, ['admin']);
        $classId = (int)($_POST['class_id'] ?? 0);
        $studentId = (int)($_POST['student_id'] ?? 0);

        $stStmt = $pdo->prepare('SELECT id, user_code, first_name, last_name FROM users WHERE id = ? AND role = "student"');
        $stStmt->execute([$studentId]);
        $student = $stStmt->fetch();
        if (!$student) {
            Helpers::flash('error', 'Select a valid student.');
            Helpers::redirect("/admin/class-list?class_id=$classId");
        }

        try {
            $pdo->prepare('INSERT INTO class_enrollments (class_section_id, student_id) VALUES (?, ?)')->execute([$classId, $studentId]);
            Audit::log($pdo, $actor, 'enrollment_add', [
                'class_section_id' => $classId,
                'student_id' => $studentId,
                'student_label' => ($student['user_code'] ?? '') . ' · ' . $student['last_name'] . ', ' . $student['first_name'],
                'new_value' => 'enrolled',
            ]);
            Helpers::flash('success', 'Student enrolled in class.');
        } catch (PDOException $ex) {
            Helpers::flash('info', 'Student is already enrolled in this class.');
        }
        Helpers::redirect("/admin/class-list?class_id=$classId");
    }

    public static function removeStudentFromClass(PDO $pdo): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Csrf::verify()) {
            Helpers::redirect('/admin/sections');
        }
        $actor = Auth::requireRole($pdo, ['admin']);
        $classId = (int)($_POST['class_id'] ?? 0);
        $studentId = (int)($_POST['student_id'] ?? 0);
        $reason = trim((string)($_POST['reason'] ?? ''));

        $stStmt = $pdo->prepare('SELECT id, user_code, first_name, last_name FROM users WHERE id = ?');
        $stStmt->execute([$studentId]);
        $student = $stStmt->fetch();

        // Snapshot any existing scores into the audit log before un-enrolling
        $scStmt = $pdo->prepare(
            'SELECT a.title, ss.status, ss.score
             FROM student_scores ss INNER JOIN assessments a ON a.id = ss.assessment_id
             WHERE a.class_section_id = ? AND ss.student_id = ?'
        );
        $scStmt->execute([$classId, $studentId]);
        $scores = $scStmt->fetchAll();

        if ($scores !== [] && $reason === '') {
            Helpers::flash('error', 'Provide a reason when removing a student who already has scores.');
            Helpers::redirect("/admin/class-list?class_id=$classId");
        }

        $scoreSnapshot = $scores === []
            ? 'no recorded scores'
            : implode('; ', array_map(fn($s) => $s['title'] . '=' . ($s['status'] === 'excused' ? 'EX' : $s['score']), $scores));

        $pdo->prepare('DELETE FROM class_enrollments WHERE class_section_id = ? AND student_id = ?')->execute([$classId, $studentId]);

        if ($student) {
            Audit::log($pdo, $actor, 'enrollment_remove', [
                'class_section_id' => $classId,
                'student_id' => $studentId,
                'student_label' => ($student['user_code'] ?? '') . ' · ' . $student['last_name'] . ', ' . $student['first_name'],
                'old_value' => substr($scoreSnapshot, 0, 250),
                'new_value' => 'removed from class list',
                'reason' => $reason !== '' ? $reason : 'Removed from class list',
            ]);
        }
        Helpers::flash('success', 'Student removed from class list.');
        Helpers::redirect("/admin/class-list?class_id=$classId");
    }

    public static function previewCsv(PDO $pdo): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Csrf::verify()) {
            Helpers::redirect('/admin/sections');
        }
        Auth::requireRole($pdo, ['admin']);
        $classId = (int)($_POST['class_id'] ?? 0);

        if (empty($_FILES['csv_file']['tmp_name']) || !is_uploaded_file($_FILES['csv_file']['tmp_name'])) {
            Helpers::flash('error', 'Choose a CSV file to upload.');
            Helpers::redirect("/admin/class-list?class_id=$classId");
        }

        $handle = fopen($_FILES['csv_file']['tmp_name'], 'r');
        if ($handle === false) {
            Helpers::flash('error', 'Could not read uploaded CSV file.');
            Helpers::redirect("/admin/class-list?class_id=$classId");
        }

        $enrolledStmt = $pdo->prepare('SELECT student_id FROM class_enrollments WHERE class_section_id = ?');
        $enrolledStmt->execute([$classId]);
        $enrolledSet = array_flip(array_map('intval', $enrolledStmt->fetchAll(PDO::FETCH_COLUMN)));

        $rows = [];
        $counts = ['new' => 0, 'existing' => 0, 'enrolled' => 0, 'invalid' => 0];
        $seenNos = [];
        $lineNum = 0;

        while (($cols = fgetcsv($handle)) !== false) {
            $lineNum++;
            if ($lineNum === 1 && isset($cols[0]) && stripos(trim((string)$cols[0]), 'student') !== false) {
                continue; // header row
            }
            if (count($cols) === 1 && trim((string)$cols[0]) === '') {
                continue;
            }
            $studentNo = trim((string)($cols[0] ?? ''));
            $lastName = trim((string)($cols[1] ?? ''));
            $firstName = trim((string)($cols[2] ?? ''));
            $email = strtolower(trim((string)($cols[3] ?? '')));

            if ($studentNo === '' || $lastName === '' || $firstName === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $rows[] = [
                    'line' => $lineNum,
                    'student_no' => $studentNo,
                    'last_name' => $lastName,
                    'first_name' => $firstName,
                    'email' => $email,
                    'state' => 'invalid',
                    'error' => 'Missing field or invalid email',
                ];
                $counts['invalid']++;
                continue;
            }

            if (isset($seenNos[strtolower($studentNo)])) {
                $rows[] = [
                    'line' => $lineNum,
                    'student_no' => $studentNo,
                    'last_name' => $lastName,
                    'first_name' => $firstName,
                    'email' => $email,
                    'state' => 'invalid',
                    'error' => 'Duplicate student_no in CSV',
                ];
                $counts['invalid']++;
                continue;
            }
            $seenNos[strtolower($studentNo)] = true;

            $uStmt = $pdo->prepare('SELECT id, role FROM users WHERE LOWER(user_code) = LOWER(?) OR LOWER(email) = LOWER(?) LIMIT 1');
            $uStmt->execute([$studentNo, $email]);
            $existingUser = $uStmt->fetch();

            if ($existingUser) {
                if ($existingUser['role'] !== 'student') {
                    $rows[] = [
                        'line' => $lineNum,
                        'student_no' => $studentNo,
                        'last_name' => $lastName,
                        'first_name' => $firstName,
                        'email' => $email,
                        'state' => 'invalid',
                        'error' => 'Matches non-student account',
                    ];
                    $counts['invalid']++;
                    continue;
                }
                $uid = (int)$existingUser['id'];
                if (isset($enrolledSet[$uid])) {
                    $rows[] = [
                        'line' => $lineNum,
                        'student_no' => $studentNo,
                        'last_name' => $lastName,
                        'first_name' => $firstName,
                        'email' => $email,
                        'state' => 'enrolled',
                        'user_id' => $uid,
                    ];
                    $counts['enrolled']++;
                } else {
                    $rows[] = [
                        'line' => $lineNum,
                        'student_no' => $studentNo,
                        'last_name' => $lastName,
                        'first_name' => $firstName,
                        'email' => $email,
                        'state' => 'existing',
                        'user_id' => $uid,
                    ];
                    $counts['existing']++;
                }
            } else {
                $rows[] = [
                    'line' => $lineNum,
                    'student_no' => $studentNo,
                    'last_name' => $lastName,
                    'first_name' => $firstName,
                    'email' => $email,
                    'state' => 'new',
                ];
                $counts['new']++;
            }
        }
        fclose($handle);

        $_SESSION['_csv_preview'][$classId] = ['rows' => $rows, 'counts' => $counts];
        Helpers::redirect("/admin/class-list?class_id=$classId");
    }

    public static function commitCsv(PDO $pdo): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Csrf::verify()) {
            Helpers::redirect('/admin/sections');
        }
        $actor = Auth::requireRole($pdo, ['admin']);
        $classId = (int)($_POST['class_id'] ?? 0);
        $preview = $_SESSION['_csv_preview'][$classId] ?? null;
        unset($_SESSION['_csv_preview'][$classId]);

        if (!is_array($preview)) {
            Helpers::flash('error', 'No CSV preview to import.');
            Helpers::redirect("/admin/class-list?class_id=$classId");
        }

        $pdo->beginTransaction();
        $createdPasswords = [];
        $added = 0;

        $insUser = $pdo->prepare(
            'INSERT INTO users (user_code, email, first_name, last_name, role, password_hash, must_change_password, is_active)
             VALUES (?, ?, ?, ?, "student", ?, 1, 1)'
        );
        $insEnroll = $pdo->prepare('INSERT IGNORE INTO class_enrollments (class_section_id, student_id) VALUES (?, ?)');

        foreach ($preview['rows'] as $row) {
            if ($row['state'] === 'new') {
                $pw = Helpers::randomTempPassword(10);
                $insUser->execute([
                    $row['student_no'],
                    $row['email'],
                    $row['first_name'],
                    $row['last_name'],
                    password_hash($pw, PASSWORD_BCRYPT),
                ]);
                $uid = (int)$pdo->lastInsertId();
                $insEnroll->execute([$classId, $uid]);
                $createdPasswords[] = [
                    'label' => "{$row['student_no']} · {$row['last_name']}, {$row['first_name']} ({$row['email']})",
                    'password' => $pw,
                ];
                $added++;
            } elseif ($row['state'] === 'existing' && !empty($row['user_id'])) {
                $insEnroll->execute([$classId, (int)$row['user_id']]);
                $added++;
            }
        }

        Audit::log($pdo, $actor, 'enrollment_csv_import', [
            'class_section_id' => $classId,
            'new_value' => sprintf('Imported %d student(s) (%d new account(s))', $added, count($createdPasswords)),
        ]);
        $pdo->commit();

        if ($createdPasswords !== []) {
            $_SESSION['_once_csv_passwords'] = $createdPasswords;
        }
        Helpers::flash('success', "Imported $added student(s) into class list.");
        Helpers::redirect("/admin/class-list?class_id=$classId");
    }

    public static function discardCsv(PDO $pdo): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Csrf::verify()) {
            Helpers::redirect('/admin/sections');
        }
        Auth::requireRole($pdo, ['admin']);
        $classId = (int)($_POST['class_id'] ?? 0);
        unset($_SESSION['_csv_preview'][$classId]);
        Helpers::redirect("/admin/class-list?class_id=$classId");
    }

    public static function submissions(PDO $pdo): void
    {
        $user = Auth::requireRole($pdo, ['admin']);
        $e = [Helpers::class, 'e'];

        $terms = $pdo->query('SELECT * FROM terms ORDER BY is_active DESC, id DESC')->fetchAll();
        $selectedTermId = (int)($_GET['term_id'] ?? 0);
        if ($selectedTermId === 0 && $terms !== []) {
            $selectedTermId = (int)$terms[0]['id'];
        }

        $periods = $selectedTermId > 0 ? GradebookRepo::periodsForTerm($pdo, $selectedTermId) : [];
        $stmt = $pdo->prepare(
            'SELECT cs.*, u.first_name AS fac_first, u.last_name AS fac_last,
                    (SELECT COUNT(*) FROM class_enrollments ce WHERE ce.class_section_id = cs.id) AS student_count
             FROM class_sections cs
             INNER JOIN users u ON u.id = cs.faculty_id
             WHERE cs.term_id = ?
             ORDER BY cs.subject_code, cs.section'
        );
        $stmt->execute([$selectedTermId]);
        $sections = $stmt->fetchAll();

        Layout::renderHeader('Grade Submissions', $user, 'submissions');
        ?>
        <div class="page-head">
            <div>
                <h1>Grade Submissions</h1>
                <p class="subtitle">Monitor every class section and grading period. View read-only sheets or unlock submitted periods with a reason.</p>
            </div>
            <form method="get" action="/admin/submissions" class="inline-form" style="gap:8px; align-items:center;">
                <select name="term_id" onchange="this.form.submit()" aria-label="Filter by term">
                    <?php foreach ($terms as $t): ?>
                        <option value="<?= (int)$t['id'] ?>" <?= (int)$t['id'] === $selectedTermId ? 'selected' : '' ?>>
                            <?= $e($t['name']) ?><?= (int)$t['is_active'] === 1 ? ' (Active)' : '' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </form>
        </div>

        <section class="card">
            <?php if ($sections === [] || $periods === []): ?>
                <p class="muted">No class sections or grading periods found for this term.</p>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Subject & Section</th>
                                <th>Faculty</th>
                                <th>Period</th>
                                <th>Status</th>
                                <th>Submitted By / At</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($sections as $s):
                                $cid = (int)$s['id'];
                                foreach ($periods as $p):
                                    $pid = (int)$p['id'];
                                    $sub = GradebookRepo::periodSubmission($pdo, $cid, $pid);
                                    $aStmt = $pdo->prepare('SELECT COUNT(*) FROM assessments WHERE class_section_id = ? AND period_id = ?');
                                    $aStmt->execute([$cid, $pid]);
                                    $hasAssess = (int)$aStmt->fetchColumn() > 0;
                                    ?>
                                    <tr>
                                        <td><strong><?= $e($s['subject_code']) ?></strong> · <?= $e($s['section']) ?></td>
                                        <td><?= $e($s['fac_last'] . ', ' . $s['fac_first']) ?></td>
                                        <td><?= $e($p['name']) ?></td>
                                        <td>
                                            <?php if ($sub['is_submitted']): ?>
                                                <span class="chip chip-ok">Submitted (Locked)</span>
                                            <?php elseif ($hasAssess): ?>
                                                <span class="chip chip-warn">In progress</span>
                                            <?php else: ?>
                                                <span class="chip chip-muted">Not started</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($sub['is_submitted']): ?>
                                                <?= $e($sub['submitted_by_name'] ?? 'Faculty') ?> · <?= $e(Helpers::formatDateTime($sub['submitted_at'])) ?>
                                            <?php elseif (!empty($sub['unlock_reason'])): ?>
                                                <span class="muted">Unlocked: <?= $e($sub['unlock_reason']) ?></span>
                                            <?php else: ?>
                                                <span class="muted">—</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <div class="actions-row">
                                                <a class="btn btn-secondary btn-sm" href="/faculty/class-record?class_id=<?= $cid ?>&period_id=<?= $pid ?>">View</a>
                                                <?php if ($sub['is_submitted']): ?>
                                                    <button type="button" class="btn btn-danger btn-sm" data-open-modal="modal-unlock-<?= $cid ?>-<?= $pid ?>">Unlock</button>
                                                    <div id="modal-unlock-<?= $cid ?>-<?= $pid ?>" class="modal-backdrop" role="dialog" aria-modal="true">
                                                        <div class="modal-box">
                                                            <div class="modal-head">
                                                                <h2>Unlock <?= $e($p['name']) ?> Grades</h2>
                                                                <button type="button" class="btn btn-secondary btn-sm" data-close-modal>Close</button>
                                                            </div>
                                                            <p class="muted">
                                                                <?= $e($s['subject_code']) ?> (<?= $e($s['section']) ?>) — <?= $e($s['fac_first'] . ' ' . $s['fac_last']) ?>
                                                            </p>
                                                            <form method="post" action="/admin/submissions/unlock" class="form-grid" style="grid-template-columns:1fr;">
                                                                <?= Csrf::input() ?>
                                                                <input type="hidden" name="class_id" value="<?= $cid ?>">
                                                                <input type="hidden" name="period_id" value="<?= $pid ?>">
                                                                <input type="hidden" name="term_id" value="<?= $selectedTermId ?>">
                                                                <label class="field">
                                                                    Unlock reason (required; visible to faculty)
                                                                    <textarea name="reason" required maxlength="500" placeholder="e.g. Approved grade correction request"></textarea>
                                                                </label>
                                                                <div class="modal-actions">
                                                                    <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                                                                    <button type="submit" class="btn btn-danger">Unlock period</button>
                                                                </div>
                                                            </form>
                                                        </div>
                                                    </div>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach;
                            endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
        <?php
        Layout::renderFooter();
    }

    public static function unlockPeriod(PDO $pdo): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Csrf::verify()) {
            Helpers::redirect('/admin/submissions');
        }
        $actor = Auth::requireRole($pdo, ['admin']);
        $classId = (int)($_POST['class_id'] ?? 0);
        $periodId = (int)($_POST['period_id'] ?? 0);
        $termId = (int)($_POST['term_id'] ?? 0);
        $reason = trim((string)($_POST['reason'] ?? ''));

        $redirect = '/admin/submissions' . ($termId > 0 ? "?term_id=$termId" : '');
        if ($reason === '') {
            Helpers::flash('error', 'An unlock reason is required.');
            Helpers::redirect($redirect);
        }

        $now = date('Y-m-d H:i:s');
        $upd = $pdo->prepare(
            'UPDATE period_submissions
             SET status = "open", unlocked_by = ?, unlocked_at = ?, unlock_reason = ?
             WHERE class_section_id = ? AND period_id = ?'
        );
        $upd->execute([(int)$actor['id'], $now, $reason, $classId, $periodId]);

        Audit::log($pdo, $actor, 'period_unlock', [
            'class_section_id' => $classId,
            'period_id' => $periodId,
            'old_value' => 'submitted',
            'new_value' => 'open',
            'reason' => $reason,
        ]);

        Helpers::flash('success', 'Grading period unlocked.');
        Helpers::redirect($redirect);
    }

    public static function auditLog(PDO $pdo): void
    {
        $user = Auth::requireRole($pdo, ['admin']);
        $e = [Helpers::class, 'e'];

        $classId = (int)($_GET['class_id'] ?? 0);
        $facultyId = (int)($_GET['faculty_id'] ?? 0);
        $dateFrom = trim((string)($_GET['from'] ?? ''));
        $dateTo = trim((string)($_GET['to'] ?? ''));

        $classes = $pdo->query('SELECT id, subject_code, section FROM class_sections ORDER BY subject_code, section')->fetchAll();
        $faculty = $pdo->query('SELECT id, first_name, last_name FROM users WHERE role IN ("faculty","admin") ORDER BY last_name, first_name')->fetchAll();

        $sql = 'SELECT al.*, cs.subject_code, cs.section, gp.name AS period_name
                FROM audit_log al
                LEFT JOIN class_sections cs ON cs.id = al.class_section_id
                LEFT JOIN grading_periods gp ON gp.id = al.period_id
                WHERE 1=1';
        $params = [];

        if ($classId > 0) {
            $sql .= ' AND al.class_section_id = ?';
            $params[] = $classId;
        }
        if ($facultyId > 0) {
            $sql .= ' AND (al.actor_id = ? OR cs.faculty_id = ?)';
            $params[] = $facultyId;
            $params[] = $facultyId;
        }
        if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $sql .= ' AND al.created_at >= ?';
            $params[] = $dateFrom . ' 00:00:00';
        }
        if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $sql .= ' AND al.created_at <= ?';
            $params[] = $dateTo . ' 23:59:59';
        }

        $sql .= ' ORDER BY al.created_at DESC, al.id DESC LIMIT 400';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $logs = $stmt->fetchAll();

        Layout::renderHeader('Audit Log', $user, 'audit');
        ?>
        <div class="page-head">
            <div>
                <h1>Audit Log</h1>
                <p class="subtitle">Complete grade dispute trail across scores, statuses, assessments, submissions, and administrative actions.</p>
            </div>
        </div>

        <section class="card">
            <form method="get" action="/admin/audit" class="form-grid" style="margin-bottom: 14px;">
                <label class="field">
                    Class Section
                    <select name="class_id">
                        <option value="0">All classes</option>
                        <?php foreach ($classes as $c): ?>
                            <option value="<?= (int)$c['id'] ?>" <?= (int)$c['id'] === $classId ? 'selected' : '' ?>>
                                <?= $e($c['subject_code'] . ' · ' . $c['section']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="field">
                    Faculty / Actor
                    <select name="faculty_id">
                        <option value="0">All actors</option>
                        <?php foreach ($faculty as $f): ?>
                            <option value="<?= (int)$f['id'] ?>" <?= (int)$f['id'] === $facultyId ? 'selected' : '' ?>>
                                <?= $e($f['last_name'] . ', ' . $f['first_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="field">
                    From date
                    <input type="date" name="from" value="<?= $e($dateFrom) ?>">
                </label>
                <label class="field">
                    To date
                    <input type="date" name="to" value="<?= $e($dateTo) ?>">
                </label>
                <div class="actions-row">
                    <button type="submit" class="btn btn-primary">Filter</button>
                    <a class="btn btn-secondary" href="/admin/audit">Reset</a>
                </div>
            </form>

            <?php if ($logs === []): ?>
                <p class="muted">No audit entries match your filters.</p>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Date & Time</th>
                                <th>Actor</th>
                                <th>Action</th>
                                <th>Class</th>
                                <th>Period</th>
                                <th>Student</th>
                                <th>Assessment</th>
                                <th>Old -> New</th>
                                <th>Reason</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($logs as $log): ?>
                                <tr>
                                    <td><?= $e(Helpers::formatDateTime($log['created_at'])) ?></td>
                                    <td><?= $e($log['actor_name']) ?> <span class="muted">(<?= $e($log['actor_role']) ?>)</span></td>
                                    <td><code><?= $e($log['action_type']) ?></code></td>
                                    <td><?= $log['subject_code'] ? $e($log['subject_code'] . ' ' . $log['section']) : '—' ?></td>
                                    <td><?= $e($log['period_name'] ?? '—') ?></td>
                                    <td><?= $e($log['student_label'] ?? '—') ?></td>
                                    <td><?= $e($log['assessment_label'] ?? '—') ?></td>
                                    <td><?= $e(($log['old_value'] ?? '—') . ' -> ' . ($log['new_value'] ?? '—')) ?></td>
                                    <td><?= $e($log['reason'] ?? '—') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
        <?php
        Layout::renderFooter();
    }
}
