<?php
declare(strict_types=1);

final class FacultyController
{
    public static function myClasses(PDO $pdo): void
    {
        $user = Auth::requireRole($pdo, ['faculty']);
        $term = GradebookRepo::activeTerm($pdo);
        $e = [Helpers::class, 'e'];

        $classes = [];
        $periods = [];
        if ($term !== null) {
            $periods = GradebookRepo::periodsForTerm($pdo, (int)$term['id']);
            $stmt = $pdo->prepare(
                'SELECT cs.*,
                        (SELECT COUNT(*) FROM class_enrollments ce WHERE ce.class_section_id = cs.id) AS student_count
                 FROM class_sections cs
                 WHERE cs.term_id = ? AND cs.faculty_id = ?
                 ORDER BY cs.subject_code, cs.section'
            );
            $stmt->execute([(int)$term['id'], (int)$user['id']]);
            $classes = $stmt->fetchAll();
        }

        // Compute per-period status chips & missing score counts for each owned class
        $cards = [];
        foreach ($classes as $cls) {
            $cid = (int)$cls['id'];
            $periodBadges = [];
            $totalMissing = 0;

            foreach ($periods as $p) {
                $pid = (int)$p['id'];
                $sub = GradebookRepo::periodSubmission($pdo, $cid, $pid);
                $stmtA = $pdo->prepare('SELECT COUNT(*) FROM assessments WHERE class_section_id = ? AND period_id = ?');
                $stmtA->execute([$cid, $pid]);
                $assessCount = (int)$stmtA->fetchColumn();

                if ($sub['is_submitted']) {
                    $statusLabel = 'Submitted';
                    $statusTone = 'ok';
                } elseif ($assessCount > 0) {
                    $statusLabel = 'In progress';
                    $statusTone = 'warn';
                } else {
                    $statusLabel = 'Not started';
                    $statusTone = 'muted';
                }

                // Missing = (students * assessments) - existing rows in student_scores for that period
                $studentCount = (int)$cls['student_count'];
                if ($assessCount > 0 && $studentCount > 0) {
                    $stmtS = $pdo->prepare(
                        'SELECT COUNT(*)
                         FROM student_scores ss
                         INNER JOIN assessments a ON a.id = ss.assessment_id
                         INNER JOIN class_enrollments ce ON ce.class_section_id = a.class_section_id AND ce.student_id = ss.student_id
                         WHERE a.class_section_id = ? AND a.period_id = ?'
                    );
                    $stmtS->execute([$cid, $pid]);
                    $presentRows = (int)$stmtS->fetchColumn();
                    $missing = max(0, ($studentCount * $assessCount) - $presentRows);
                    $totalMissing += $missing;
                }

                $periodBadges[] = [
                    'id' => $pid,
                    'name' => $p['name'],
                    'label' => $statusLabel,
                    'tone' => $statusTone,
                ];
            }

            $cards[] = [
                'class' => $cls,
                'periods' => $periodBadges,
                'missing' => $totalMissing,
            ];
        }

        Layout::renderHeader('My Classes', $user, 'classes');
        ?>
        <div class="page-head">
            <div>
                <h1>My Classes</h1>
                <p class="subtitle">
                    <?= $term ? 'Active term: ' . $e($term['name']) : 'No active school term configured yet.' ?>
                </p>
            </div>
        </div>

        <?php if ($term === null): ?>
            <div class="card">
                <p class="muted">The registrar has not activated a school term yet.</p>
            </div>
        <?php elseif ($cards === []): ?>
            <div class="card">
                <p class="muted">You do not have any class sections assigned for <?= $e($term['name']) ?>.</p>
            </div>
        <?php else: ?>
            <div class="grid-cards">
                <?php foreach ($cards as $card): $c = $card['class']; ?>
                    <article class="card">
                        <div class="actions-row" style="justify-content: space-between; align-items: flex-start;">
                            <div>
                                <div class="muted" style="font-size: 12px; font-weight: 700;">
                                    <?= $e($c['subject_code']) ?> · <?= $e($c['section']) ?> · <?= $e((string)$c['units']) ?> units
                                </div>
                                <h2 style="margin: 4px 0 6px;"><?= $e($c['subject_name']) ?></h2>
                            </div>
                            <?php if ($card['missing'] > 0): ?>
                                <span class="chip chip-warn"><?= (int)$card['missing'] ?> missing</span>
                            <?php else: ?>
                                <span class="chip chip-ok">0 missing</span>
                            <?php endif; ?>
                        </div>

                        <p class="muted" style="margin: 0 0 12px; font-size: 13px;">
                            <?= (int)$c['student_count'] ?> enrolled student<?= (int)$c['student_count'] === 1 ? '' : 's' ?>
                        </p>

                        <div class="actions-row" style="margin-bottom: 14px;">
                            <?php foreach ($card['periods'] as $pb): ?>
                                <a class="chip chip-<?= $e($pb['tone']) ?>"
                                   href="/faculty/class-record?class_id=<?= (int)$c['id'] ?>&period_id=<?= (int)$pb['id'] ?>">
                                    <?= $e($pb['name']) ?>: <?= $e($pb['label']) ?>
                                </a>
                            <?php endforeach; ?>
                        </div>

                        <div class="actions-row card-actions-single">
                            <a class="btn btn-primary btn-sm" href="/faculty/class-record?class_id=<?= (int)$c['id'] ?>">Open class record</a>
                            <div class="card-text-links">
                                <a href="/faculty/class-record?class_id=<?= (int)$c['id'] ?>&tab=summary">Summary</a>
                                <a href="/faculty/setup?class_id=<?= (int)$c['id'] ?>">Setup</a>
                                <a href="/faculty/history?class_id=<?= (int)$c['id'] ?>">History</a>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php
        Layout::renderFooter();
    }

    public static function classRecord(PDO $pdo): void
    {
        $user = Auth::requireRole($pdo, ['faculty', 'admin']);
        $classId = (int)($_GET['class_id'] ?? 0);
        $class = GradebookRepo::requireClassAccess($pdo, $classId, $user, false);
        $isReadOnly = ($user['role'] === 'admin');
        $periods = GradebookRepo::periodsForTerm($pdo, (int)$class['term_id']);
        $tab = (string)($_GET['tab'] ?? '');
        $e = [Helpers::class, 'e'];

        if ($periods === []) {
            Layout::renderError('No grading periods', 'No grading periods are configured for this term.', $user);
            return;
        }

        $selectedPeriod = null;
        $requestedPeriodId = (int)($_GET['period_id'] ?? 0);
        if ($tab !== 'summary') {
            foreach ($periods as $p) {
                if ((int)$p['id'] === $requestedPeriodId) {
                    $selectedPeriod = $p;
                    break;
                }
            }
            if ($selectedPeriod === null) {
                // Default to the first open period, or the first period if all are submitted.
                foreach ($periods as $p) {
                    $sub = GradebookRepo::periodSubmission($pdo, $classId, (int)$p['id']);
                    if (!$sub['is_submitted']) {
                        $selectedPeriod = $p;
                        break;
                    }
                }
                if ($selectedPeriod === null) {
                    $selectedPeriod = $periods[0];
                }
            }
        }

        Layout::renderHeader(
            $class['subject_code'] . ' · Faculty Class Record',
            $user,
            'class_record',
            true,
            ['id' => $classId, 'label' => $class['subject_code'] . ' · ' . $class['section']]
        );
        ?>
        <div class="glass-bar class-record-bar no-print">
            <div class="glass-bar-top">
                <div class="glass-bar-left">
                    <nav class="tabs period-tabs" aria-label="Grading periods and summary">
                        <?php foreach ($periods as $p):
                            $pid = (int)$p['id'];
                            $pSub = GradebookRepo::periodSubmission($pdo, $classId, $pid);
                            $isActiveTab = ($tab !== 'summary' && $selectedPeriod !== null && (int)$selectedPeriod['id'] === $pid);
                            ?>
                            <a href="/faculty/class-record?class_id=<?= $classId ?>&period_id=<?= $pid ?>"
                               class="tab-link<?= $isActiveTab ? ' is-active' : '' ?>"
                               <?= $isActiveTab ? 'aria-current="page"' : '' ?>>
                                <?= $e($p['name']) ?> (<?= $e(Grades::formatNumber((float)$p['weight_percent'])) ?>%)
                                <?php if ($pSub['is_submitted']): ?>
                                    <span class="tab-lock-dot" title="Submitted">Locked</span>
                                <?php endif; ?>
                            </a>
                        <?php endforeach; ?>
                        <a href="/faculty/class-record?class_id=<?= $classId ?>&tab=summary"
                           class="tab-link<?= $tab === 'summary' ? ' is-active' : '' ?>"
                           <?= $tab === 'summary' ? 'aria-current="page"' : '' ?>>
                            Summary
                        </a>
                    </nav>
                </div>

                <div class="glass-bar-actions">
                    <div class="more-wrap">
                        <button type="button"
                                id="more-actions-btn"
                                class="btn btn-secondary btn-sm"
                                aria-haspopup="menu"
                                aria-expanded="false"
                                aria-controls="more-actions-menu">
                            More &#9662;
                        </button>
                        <div id="more-actions-menu" class="more-menu" role="menu" hidden>
                            <?php if ($tab === 'summary'): ?>
                                <a class="more-item" role="menuitem" href="/faculty/export-csv?class_id=<?= $classId ?>&tab=summary">Export Summary CSV</a>
                                <a class="more-item" role="menuitem" target="_blank" href="/faculty/print?class_id=<?= $classId ?>&tab=summary">Print Summary</a>
                            <?php elseif ($selectedPeriod !== null): ?>
                                <button type="button"
                                        id="toggle-comp-pct"
                                        class="more-item more-item-btn"
                                        role="menuitem"
                                        aria-pressed="false">Show component %</button>
                                <a class="more-item" role="menuitem" href="/faculty/export-csv?class_id=<?= $classId ?>&period_id=<?= (int)$selectedPeriod['id'] ?>">Export CSV</a>
                                <a class="more-item" role="menuitem" target="_blank" href="/faculty/print?class_id=<?= $classId ?>&period_id=<?= (int)$selectedPeriod['id'] ?>">Print class record</a>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <?php

        if ($tab === 'summary') {
            self::renderSummaryTab($pdo, $class, $isReadOnly);
        } else {
            self::renderPeriodGridTab($pdo, $class, $selectedPeriod, $isReadOnly);
        }

        Layout::renderFooter();
    }

    private static function renderPeriodGridTab(PDO $pdo, array $class, array $period, bool $isReadOnly): void
    {
        $classId = (int)$class['id'];
        $periodId = (int)$period['id'];
        $sheet = GradebookRepo::computeClassPeriodData($pdo, $class, $periodId);
        $sub = $sheet['submission'];
        $locked = $sub['is_submitted'] || $isReadOnly;
        $e = [Helpers::class, 'e'];

        // Group assessments by component
        $assessmentsByComp = [];
        foreach ($sheet['assessments'] as $a) {
            $assessmentsByComp[(int)$a['component_id']][] = $a;
        }
        ?>
        <?php if ($isReadOnly): ?>
            <div class="alert alert-info">
                Viewing in <strong>Registrar read-only mode</strong>. Score edits are disabled.
            </div>
        <?php endif; ?>

        <?php if ($sub['is_submitted']): ?>
            <div class="alert alert-info" role="status">
                <strong>Locked:</strong> <?= $e($period['name']) ?> grades were submitted by
                <?= $e($sub['submitted_by_name'] ?? 'Faculty') ?> on <?= $e(Helpers::formatDateTime($sub['submitted_at'])) ?>.
                Score, assessment, and component edits are locked for this period.
            </div>
        <?php elseif (!empty($sub['unlock_reason'])): ?>
            <div class="alert alert-warn" role="status">
                <strong>Unlocked by Registrar<?= $sub['unlocked_by_name'] ? ' (' . $e($sub['unlocked_by_name']) . ')' : '' ?>:</strong>
                <?= $e($sub['unlock_reason']) ?>
            </div>
        <?php endif;
        $isPartialPeriod = $sheet['weights_used'] < $sheet['total_weights'];
        $allPeriods = GradebookRepo::periodsForTerm($pdo, (int)$class['term_id']);
        $blockingPeriodName = null;
        foreach ($allPeriods as $ap) {
            if ((int)$ap['id'] === $periodId) {
                break;
            }
            $apSub = GradebookRepo::periodSubmission($pdo, $classId, (int)$ap['id']);
            if (!$apSub['is_submitted']) {
                $blockingPeriodName = $ap['name'];
                break;
            }
        }
        ?>
        <div class="glass-bar record-toolbar no-print">
            <div class="actions-row">
                <span class="chip <?= $isPartialPeriod ? 'chip-warn' : 'chip-ok' ?>">
                    <?= $isPartialPeriod ? 'Partial · ' : '' ?>Weights: <?= $e(Grades::formatNumber($sheet['weights_used'])) ?> / <?= $e(Grades::formatNumber($sheet['total_weights'])) ?>
                </span>
                <span id="missing-total-badge" class="chip <?= $sheet['total_missing'] > 0 ? 'chip-warn' : 'chip-ok' ?>">
                    <?= (int)$sheet['total_missing'] ?> missing
                </span>
                <?php if (!$locked): ?>
                    <span id="save-status" class="save-status" aria-live="polite">Ready (Enter = down, Tab = right, EX = excused)</span>
                <?php endif; ?>
            </div>

            <div class="actions-row">
                <?php if (!$locked): ?>
                    <button type="button"
                            class="btn <?= $sheet['assessments'] === [] ? 'btn-primary' : 'btn-secondary' ?> btn-sm"
                            data-open-modal="modal-add-assessment">Add assessment</button>
                    <?php if ($blockingPeriodName !== null): ?>
                        <button type="button" class="btn btn-secondary btn-sm" disabled title="Submit <?= $e($blockingPeriodName) ?> first">
                            Submit <?= $e($period['name']) ?> (Submit <?= $e($blockingPeriodName) ?> first)
                        </button>
                    <?php elseif ($sheet['assessments'] === []): ?>
                        <button type="button" class="btn btn-secondary btn-sm" disabled title="Add at least one assessment before submitting">
                            Submit <?= $e($period['name']) ?> (Add assessment first)
                        </button>
                    <?php else: ?>
                        <button type="button" class="btn btn-primary btn-sm" data-open-modal="modal-submit-period">
                            Submit <?= $e($period['name']) ?> grades
                        </button>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>

        <section class="paper-sheet">
            <div class="form-head">
                <div>
                    <div class="form-eyebrow"><?= $e(SCHOOL_NAME) ?> · Official Faculty Class Record</div>
                    <h1><?= $e($class['subject_code']) ?> — <?= $e($class['subject_name']) ?></h1>
                    <div class="form-meta">
                        Period: <strong><?= $e($period['name']) ?> (<?= $e(Grades::formatNumber((float)$period['weight_percent'])) ?>%)</strong> ·
                        Section: <strong><?= $e($class['section']) ?></strong> ·
                        <?= $e((string)$class['units']) ?> units ·
                        Term: <?= $e($class['term_name']) ?> ·
                        Instructor: <?= $e($class['faculty_first_name'] . ' ' . $class['faculty_last_name']) ?>
                    </div>
                </div>
                <div class="form-right-meta">
                    <div><?= count($sheet['rows']) ?> student<?= count($sheet['rows']) === 1 ? '' : 's' ?></div>
                    <div><?= $locked ? 'Period locked' : 'Open for entry' ?></div>
                </div>
            </div>

        <?php if ($sheet['rows'] === []): ?>
            <div class="paper-body">
                <p class="muted">No students are enrolled in this class section yet. Ask the registrar to add students to the class list.</p>
            </div>
        <?php elseif ($sheet['assessments'] === []): ?>
            <div class="paper-body">
                <h2>No assessments yet</h2>
                <p class="muted">No assessments yet for <?= $e($period['name']) ?>. Add the first one to begin recording scores.</p>
                <?php if (!$locked): ?>
                    <button type="button" class="btn btn-primary" data-open-modal="modal-add-assessment">Add assessment</button>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="grid-scroll">
                <table id="grade-grid"
                       class="grade-grid"
                       data-class-id="<?= $classId ?>"
                       data-period-id="<?= $periodId ?>"
                       data-locked="<?= $locked ? '1' : '0' ?>">
                    <thead>
                        <tr>
                            <th class="sticky-col" rowspan="2">Student</th>
                            <?php foreach ($sheet['components'] as $comp):
                                $compAssess = $assessmentsByComp[(int)$comp['id']] ?? [];
                                if ($compAssess === []) continue;
                                ?>
                                <th class="comp-group-head" colspan="<?= count($compAssess) ?>">
                                    <?= $e($comp['name']) ?> (<?= $e(Grades::formatNumber((float)$comp['weight_percent'])) ?>%)
                                </th>
                            <?php endforeach; ?>
                            <?php foreach ($sheet['components'] as $comp): ?>
                                <th rowspan="2" class="comp-pct-head comp-pct-col">
                                    <?= $e($comp['name']) ?> %
                                    <div class="assess-meta">Wt <?= $e(Grades::formatNumber((float)$comp['weight_percent'])) ?>%</div>
                                </th>
                            <?php endforeach; ?>
                            <th colspan="4" class="comp-group-head sticky-right-group">Period Standing</th>
                        </tr>
                        <tr class="row-assessments">
                            <?php foreach ($sheet['components'] as $comp):
                                $compAssess = $assessmentsByComp[(int)$comp['id']] ?? [];
                                foreach ($compAssess as $a):
                                    $aid = (int)$a['id'];
                                    $hasScores = false;
                                    foreach ($sheet['rows'] as $r) {
                                        if (isset($r['scores'][$aid])) {
                                            $hasScores = true;
                                            break;
                                        }
                                    }
                                    ?>
                                    <th>
                                        <div class="assess-head">
                                            <div class="assess-title-row">
                                                <span><?= $e($a['title']) ?></span>
                                                <?php if (!$locked): ?>
                                                    <div class="assess-menu-wrap">
                                                        <button type="button"
                                                                class="icon-btn assess-menu-btn"
                                                                aria-haspopup="menu"
                                                                aria-expanded="false"
                                                                aria-label="Actions for <?= $e($a['title']) ?>"
                                                                title="Assessment actions">
                                                            <svg width="14" height="14" viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><circle cx="8" cy="3" r="1.4"/><circle cx="8" cy="8" r="1.4"/><circle cx="8" cy="13" r="1.4"/></svg>
                                                        </button>
                                                        <div class="assess-menu" role="menu" hidden>
                                                            <button type="button"
                                                                    role="menuitem"
                                                                    class="assess-menu-item"
                                                                    data-edit-assessment
                                                                    data-id="<?= $aid ?>"
                                                                    data-title="<?= $e($a['title']) ?>"
                                                                    data-component-id="<?= (int)$a['component_id'] ?>"
                                                                    data-max-score="<?= $e(Grades::formatNumber((float)$a['max_score'])) ?>"
                                                                    data-date="<?= $e($a['assessment_date'] ?? '') ?>">Edit</button>
                                                            <button type="button"
                                                                    role="menuitem"
                                                                    class="assess-menu-item is-danger"
                                                                    data-delete-assessment
                                                                    data-id="<?= $aid ?>"
                                                                    data-title="<?= $e($a['title']) ?>"
                                                                    data-has-scores="<?= $hasScores ? '1' : '0' ?>">Delete</button>
                                                        </div>
                                                    </div>
                                                <?php endif; ?>
                                            </div>
                                            <span class="assess-meta">
                                                Max <?= $e(Grades::formatNumber((float)$a['max_score'])) ?>
                                                <?= $a['assessment_date'] ? ' · ' . $e(Helpers::formatDate($a['assessment_date'])) : '' ?>
                                            </span>
                                        </div>
                                    </th>
                                <?php endforeach;
                            endforeach; ?>

                            <th class="sticky-right sticky-right-4">
                                <?= $isPartialPeriod ? 'Partial %' : 'Period %' ?><span class="mobile-inline"> / Equiv.</span>
                                <?php if ($isPartialPeriod):
                                    $partialRatio = Grades::formatNumber($sheet['weights_used']) . '/' . Grades::formatNumber($sheet['total_weights']);
                                    $partialLabel = 'Partial · ' . $partialRatio;
                                ?>
                                    <div class="assess-meta"><span class="chip chip-warn partial-weight-chip" title="<?= $e($partialLabel . ' weights active') ?>" aria-label="<?= $e($partialLabel . ' weights active') ?>"><?= $e($partialLabel) ?></span></div>
                                <?php endif; ?>
                            </th>
                            <th class="sticky-right sticky-right-3">Equiv.</th>
                            <th class="sticky-right sticky-right-2">Remarks</th>
                            <th class="sticky-right sticky-right-1">Missing</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($sheet['rows'] as $r):
                            $st = $r['student'];
                            $sid = (int)$st['id'];
                            $comp = $r['computed'];
                            $trans = $r['transmuted'];
                            $spec = $r['special_status'];
                            $noEntryYet = (!$locked && empty($r['has_any_entry']));
                            $isFailedRow = (!$noEntryYet && $trans['is_passed'] === false && $spec === 'NONE');
                            $fullName = $st['last_name'] . ', ' . $st['first_name'];
                            ?>
                            <tr data-student-id="<?= $sid ?>" class="<?= $isFailedRow ? 'student-failed' : '' ?>">
                                <td class="sticky-col">
                                    <div class="student-cell-inner">
                                        <div class="student-cell-info">
                                            <span class="student-name"><?= $e($fullName) ?></span>
                                            <span class="student-no"><?= $e($st['user_code'] ?? $st['email']) ?></span>
                                        </div>
                                        <?php if (!$locked): ?>
                                            <button type="button"
                                                    class="btn btn-secondary btn-sm student-status-btn"
                                                    data-set-status
                                                    data-student-id="<?= $sid ?>"
                                                    data-student-name="<?= $e($fullName) ?>"
                                                    data-current-status="<?= $e($spec) ?>"
                                                    data-current-note="<?= $e($r['status_note']) ?>"
                                                    title="Set INC or DRP status">
                                                <?= $spec !== 'NONE' ? $e($spec) : 'INC/DRP' ?>
                                            </button>
                                        <?php elseif ($spec !== 'NONE'): ?>
                                            <span class="chip chip-warn student-status-chip" title="<?= $e($r['status_note']) ?>"><?= $e($spec) ?></span>
                                        <?php endif; ?>
                                    </div>
                                </td>

                                <?php foreach ($sheet['components'] as $component):
                                    $compAssess = $assessmentsByComp[(int)$component['id']] ?? [];
                                    foreach ($compAssess as $a):
                                        $aid = (int)$a['id'];
                                        $entry = $r['scores'][$aid] ?? null;
                                        $cellClass = 'is-missing';
                                        $displayVal = '';
                                        if ($entry !== null) {
                                            if ($entry['status'] === 'excused') {
                                                $cellClass = 'is-excused';
                                                $displayVal = 'EX';
                                            } elseif ($entry['score'] !== null) {
                                                $cellClass = '';
                                                $displayVal = Grades::formatNumber((float)$entry['score']);
                                            }
                                        }
                                        ?>
                                        <td>
                                            <div class="cell-wrap <?= $cellClass ?>">
                                                <?php if ($locked): ?>
                                                    <span class="cell-static">
                                                        <?= $displayVal !== '' ? $e($displayVal) : '<span class="missing-mark" title="Missing score" aria-label="Missing">—</span>' ?>
                                                    </span>
                                                <?php else: ?>
                                                    <input type="text"
                                                           class="score-input"
                                                           inputmode="decimal"
                                                           placeholder="—"
                                                           title="<?= $displayVal === '' ? 'Missing score (counts as 0)' : '' ?>"
                                                           aria-label="<?= $e($fullName . ' - ' . $a['title']) ?>"
                                                           value="<?= $e($displayVal) ?>"
                                                           data-saved-value="<?= $e($displayVal) ?>"
                                                           data-assessment-id="<?= $aid ?>"
                                                           data-student-id="<?= $sid ?>"
                                                           data-max-score="<?= $e(Grades::formatNumber((float)$a['max_score'])) ?>">
                                                <?php endif; ?>
                                                <button type="button"
                                                        class="icon-btn cell-hist-btn"
                                                        tabindex="-1"
                                                        title="Score change history (Alt+H)"
                                                        aria-label="History for <?= $e($fullName . ' ' . $a['title']) ?>"
                                                        data-cell-history
                                                        data-assessment-id="<?= $aid ?>"
                                                        data-student-id="<?= $sid ?>"
                                                        data-label="<?= $e($fullName . ' · ' . $a['title']) ?>">
                                                    <svg width="13" height="13" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><circle cx="8" cy="8" r="6"/><path d="M8 4.5V8l2.5 1.5"/></svg>
                                                </button>
                                            </div>
                                        </td>
                                    <?php endforeach;
                                endforeach; ?>

                                <?php foreach ($sheet['components'] as $component):
                                    $cidKey = (string)$component['id'];
                                    $cRes = $comp['components'][$cidKey] ?? null;
                                    ?>
                                    <td class="computed-cell comp-pct-col" data-comp-cell="<?= (int)$component['id'] ?>">
                                        <?= ($cRes && $cRes['display'] !== null) ? $e(number_format($cRes['display'], 2) . '%') : '—' ?>
                                    </td>
                                <?php endforeach; ?>

                                <td class="computed-cell sticky-right sticky-right-4" data-period-grade>
                                    <?php $pNumStr = (!$noEntryYet && $comp['period_display'] !== null) ? number_format($comp['period_display'], 2) . '%' : '—'; ?>
                                    <?php $eqStr = ($noEntryYet && $spec === 'NONE') ? '—' : $trans['equivalent']; ?>
                                    <?php if ($spec !== 'NONE'): ?>
                                        <span class="muted"><?= $e($pNumStr) ?></span>
                                        <span class="chip chip-warn" title="<?= $e($r['status_note']) ?>"><?= $e($spec) ?></span>
                                    <?php else: ?>
                                        <strong><?= $e($pNumStr) ?></strong>
                                    <?php endif; ?>
                                    <div class="mobile-equiv-sub mobile-inline" data-equivalent-mobile><?= $e($eqStr) ?></div>
                                </td>

                                <td class="computed-cell center sticky-right sticky-right-3" data-equivalent>
                                    <strong><?= ($noEntryYet && $spec === 'NONE') ? '—' : $e($trans['equivalent']) ?></strong>
                                </td>

                                <td class="computed-cell center sticky-right sticky-right-2" data-remarks>
                                    <?php if ($spec === 'INC' || $spec === 'DRP'): ?>
                                        <span class="chip chip-warn" title="<?= $e($r['status_note']) ?>"><?= $e($spec) ?></span>
                                    <?php elseif ($noEntryYet): ?>
                                        —
                                    <?php elseif ($trans['remarks'] === 'Passed'): ?>
                                        <span class="chip chip-ok">Passed</span>
                                    <?php elseif ($trans['remarks'] === 'Failed'): ?>
                                        <span class="chip chip-bad">Failed</span>
                                    <?php else: ?>
                                        —
                                    <?php endif; ?>
                                </td>

                                <td class="computed-cell center sticky-right sticky-right-1" data-missing-count>
                                    <?php if ($comp['missing_count'] > 0): ?>
                                        <span class="chip chip-warn"><?= (int)$comp['missing_count'] ?></span>
                                    <?php else: ?>
                                        <span class="muted">0</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr>
                            <td class="sticky-col">Class Average</td>
                            <?php foreach ($sheet['components'] as $component):
                                $compAssess = $assessmentsByComp[(int)$component['id']] ?? [];
                                foreach ($compAssess as $a):
                                    $aid = (int)$a['id'];
                                    $avg = $sheet['averages']['assessments'][$aid] ?? null;
                                    ?>
                                    <td class="num" data-avg-assess="<?= $aid ?>">
                                        <?= $avg !== null ? $e(number_format($avg, 2)) : '—' ?>
                                    </td>
                                <?php endforeach;
                            endforeach; ?>

                            <?php foreach ($sheet['components'] as $component):
                                $cidKey = (string)$component['id'];
                                $cAvg = $sheet['averages']['components'][$cidKey] ?? null;
                                ?>
                                <td class="num comp-pct-col" data-avg-comp="<?= (int)$component['id'] ?>">
                                    <?= $cAvg !== null ? $e(number_format($cAvg, 2) . '%') : '—' ?>
                                </td>
                            <?php endforeach; ?>

                            <td class="num sticky-right sticky-right-4" data-avg-period>
                                <?= $sheet['averages']['period'] !== null ? $e(number_format($sheet['averages']['period'], 2) . '%') : '—' ?>
                            </td>
                            <td class="sticky-right sticky-right-3"></td>
                            <td colspan="2" class="sticky-right sticky-right-group"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        <?php endif; ?>

            <div class="sig-row">
                <div class="sig-block">
                    <div class="sig-rule"></div>
                    <div class="sig-caption">Prepared by: <strong><?= $e($class['faculty_first_name'] . ' ' . $class['faculty_last_name']) ?></strong> (Instructor)</div>
                </div>
                <div class="sig-block">
                    <div class="sig-rule"></div>
                    <div class="sig-caption">Verified by: Office of the Registrar</div>
                </div>
            </div>
        </section>

        <!-- Modals -->
        <?php if (!$locked): ?>
            <div id="modal-add-assessment" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="add-assess-heading">
                <div class="modal-box">
                    <div class="modal-head">
                        <h2 id="add-assess-heading">Add Assessment (<?= $e($period['name']) ?>)</h2>
                        <button type="button" class="btn btn-secondary btn-sm" data-close-modal>Close</button>
                    </div>
                    <form method="post" action="/faculty/assessment/create" class="form-grid" style="grid-template-columns: 1fr;">
                        <?= Csrf::input() ?>
                        <input type="hidden" name="class_id" value="<?= $classId ?>">
                        <input type="hidden" name="period_id" value="<?= $periodId ?>">
                        <label class="field">
                            Component
                            <select name="component_id" required>
                                <?php foreach ($sheet['components'] as $comp): ?>
                                    <option value="<?= (int)$comp['id'] ?>">
                                        <?= $e($comp['name']) ?> (<?= $e(Grades::formatNumber((float)$comp['weight_percent'])) ?>%)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label class="field">
                            Title (unique per period & component)
                            <input type="text" name="title" required maxlength="150" placeholder="e.g. Quiz 3: Trees">
                        </label>
                        <label class="field">
                            Max score (> 0)
                            <input type="number" name="max_score" required min="1" step="0.01" value="25">
                        </label>
                        <label class="field">
                            Date (optional)
                            <input type="date" name="assessment_date" value="<?= $e(date('Y-m-d')) ?>">
                        </label>
                        <div class="modal-actions">
                            <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                            <button type="submit" class="btn btn-primary">Add assessment</button>
                        </div>
                    </form>
                </div>
            </div>

            <div id="modal-edit-assessment" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="edit-assess-heading">
                <div class="modal-box">
                    <div class="modal-head">
                        <h2 id="edit-assess-heading">Edit Assessment</h2>
                        <button type="button" class="btn btn-secondary btn-sm" data-close-modal>Close</button>
                    </div>
                    <form method="post" action="/faculty/assessment/update" class="form-grid" style="grid-template-columns: 1fr;">
                        <?= Csrf::input() ?>
                        <input type="hidden" name="class_id" value="<?= $classId ?>">
                        <input type="hidden" name="period_id" value="<?= $periodId ?>">
                        <input type="hidden" id="edit-assess-id" name="assessment_id" value="">
                        <label class="field">
                            Component
                            <select id="edit-assess-comp" name="component_id" required>
                                <?php foreach ($sheet['components'] as $comp): ?>
                                    <option value="<?= (int)$comp['id'] ?>">
                                        <?= $e($comp['name']) ?> (<?= $e(Grades::formatNumber((float)$comp['weight_percent'])) ?>%)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label class="field">
                            Title
                            <input type="text" id="edit-assess-title" name="title" required maxlength="150">
                        </label>
                        <label class="field">
                            Max score (> 0)
                            <input type="number" id="edit-assess-max" name="max_score" required min="0.01" step="0.01">
                        </label>
                        <label class="field">
                            Date
                            <input type="date" id="edit-assess-date" name="assessment_date">
                        </label>
                        <div class="modal-actions">
                            <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                            <button type="submit" class="btn btn-primary">Save changes</button>
                        </div>
                    </form>
                </div>
            </div>

            <div id="modal-delete-assessment" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="del-assess-heading">
                <div class="modal-box">
                    <div class="modal-head">
                        <h2 id="del-assess-heading">Delete Assessment</h2>
                        <button type="button" class="btn btn-secondary btn-sm" data-close-modal>Close</button>
                    </div>
                    <p>Are you sure you want to delete <strong id="del-assess-name"></strong>?</p>
                    <form method="post" action="/faculty/assessment/delete">
                        <?= Csrf::input() ?>
                        <input type="hidden" name="class_id" value="<?= $classId ?>">
                        <input type="hidden" name="period_id" value="<?= $periodId ?>">
                        <input type="hidden" id="del-assess-id" name="assessment_id" value="">
                        <div id="del-confirm-wrap" style="display:none; margin-top: 10px;">
                            <div class="alert alert-warn">This assessment already has recorded scores. Type the exact title below to confirm deletion.</div>
                            <label class="field">
                                Type assessment title to confirm
                                <input type="text" id="del-assess-confirm" name="confirm_title" autocomplete="off">
                            </label>
                        </div>
                        <div class="modal-actions">
                            <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                            <button type="submit" id="del-assess-submit" class="btn btn-danger">Delete assessment</button>
                        </div>
                    </form>
                </div>
            </div>

            <div id="modal-student-status" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="status-modal-heading">
                <div class="modal-box">
                    <div class="modal-head">
                        <h2 id="status-modal-heading">Set INC / DRP Status</h2>
                        <button type="button" class="btn btn-secondary btn-sm" data-close-modal>Close</button>
                    </div>
                    <p class="muted">Student: <strong id="status-student-name"></strong></p>
                    <form method="post" action="/faculty/student-status" class="form-grid" style="grid-template-columns: 1fr;">
                        <?= Csrf::input() ?>
                        <input type="hidden" name="class_id" value="<?= $classId ?>">
                        <input type="hidden" name="period_id" value="<?= $periodId ?>">
                        <input type="hidden" id="status-student-id" name="student_id" value="">
                        <label class="field">
                            Special status
                            <select id="status-select" name="special_status" required>
                                <option value="NONE">Normal (use computed grade)</option>
                                <option value="INC">INC (Incomplete)</option>
                                <option value="DRP">DRP (Dropped)</option>
                            </select>
                        </label>
                        <label class="field">
                            Required note / reason
                            <textarea id="status-note" name="note" required maxlength="500" placeholder="Explain why INC/DRP is applied or cleared"></textarea>
                        </label>
                        <div class="modal-actions">
                            <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                            <button type="submit" class="btn btn-primary">Save status</button>
                        </div>
                    </form>
                </div>
            </div>

            <div id="modal-submit-period" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="submit-period-heading">
                <div class="modal-box">
                    <div class="modal-head">
                        <h2 id="submit-period-heading">Submit <?= $e($period['name']) ?> Grades</h2>
                        <button type="button" class="btn btn-secondary btn-sm" data-close-modal>Close</button>
                    </div>
                    <p>Submitting locks all scores, assessments, and component edits for <strong><?= $e($period['name']) ?></strong>. Only the registrar can unlock it afterward.</p>
                    <div class="stats-row" style="grid-template-columns: repeat(3, minmax(0, 1fr)); margin: 12px 0;">
                        <div class="stat-box">
                            <div class="stat-label">Missing scores</div>
                            <div class="stat-value" id="submit-missing-count"><?= (int)$sheet['total_missing'] ?></div>
                        </div>
                        <div class="stat-box">
                            <div class="stat-label">INC students</div>
                            <div class="stat-value" id="submit-inc-count"><?= (int)$sheet['inc_count'] ?></div>
                        </div>
                        <div class="stat-box">
                            <div class="stat-label">DRP students</div>
                            <div class="stat-value" id="submit-drp-count"><?= (int)$sheet['drp_count'] ?></div>
                        </div>
                    </div>
                    <form method="post" action="/faculty/period/submit">
                        <?= Csrf::input() ?>
                        <input type="hidden" name="class_id" value="<?= $classId ?>">
                        <input type="hidden" name="period_id" value="<?= $periodId ?>">
                        <div class="modal-actions">
                            <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                            <button type="submit" class="btn btn-primary">Confirm & Submit <?= $e($period['name']) ?></button>
                        </div>
                    </form>
                </div>
            </div>
        <?php endif; ?>

        <div id="modal-cell-history" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="cell-history-title">
            <div class="modal-box" style="max-width: 620px;">
                <div class="modal-head">
                    <h2 id="cell-history-title">Score change history</h2>
                    <button type="button" class="btn btn-secondary btn-sm" data-close-modal>Close</button>
                </div>
                <div id="cell-history-body"></div>
            </div>
        </div>
        <?php
    }

    private static function renderSummaryTab(PDO $pdo, array $class, bool $isReadOnly): void
    {
        $classId = (int)$class['id'];
        $summary = GradebookRepo::computeClassSummaryData($pdo, $class);
        $stats = $summary['stats'];
        $allSubmitted = $summary['all_periods_submitted'];
        $e = [Helpers::class, 'e'];
        $maxDist = max(1, max($summary['distribution'] ?: [1]));
        ?>
        <div class="glass-bar record-toolbar no-print">
            <div class="actions-row">
                <?php if ($allSubmitted): ?>
                    <span class="chip chip-ok">Official Final Grades (all periods submitted)</span>
                <?php else: ?>
                    <span class="chip chip-warn">
                        Partial Summary (<?= $e(Grades::formatNumber($summary['submitted_weight'])) ?>/<?= $e(Grades::formatNumber($summary['total_weight'])) ?> weights submitted)
                    </span>
                    <span class="muted">Official Final Equivalent &amp; Passed/Failed release only after every period is submitted.</span>
                <?php endif; ?>
            </div>
            <div class="actions-row">
                <a class="btn btn-secondary btn-sm" href="/faculty/export-csv?class_id=<?= $classId ?>&tab=summary">Export Summary CSV</a>
                <a class="btn btn-primary btn-sm" target="_blank" href="/faculty/print?class_id=<?= $classId ?>&tab=summary">Print Summary</a>
            </div>
        </div>

        <section class="paper-sheet">
            <div class="form-head">
                <div>
                    <div class="form-eyebrow"><?= $e(SCHOOL_NAME) ?> · Official Summary Class Record</div>
                    <h1><?= $e($class['subject_code']) ?> — <?= $e($class['subject_name']) ?></h1>
                    <div class="form-meta">
                        Section: <strong><?= $e($class['section']) ?></strong> ·
                        <?= $e((string)$class['units']) ?> units ·
                        Term: <?= $e($class['term_name']) ?> ·
                        Instructor: <?= $e($class['faculty_first_name'] . ' ' . $class['faculty_last_name']) ?>
                    </div>
                </div>
                <div class="form-right-meta">
                    <div><?= (int)$stats['total_students'] ?> student<?= (int)$stats['total_students'] === 1 ? '' : 's' ?></div>
                    <div><?= $allSubmitted ? 'Official release' : 'In progress' ?></div>
                </div>
            </div>

            <div class="summary-strip" aria-label="Class standing summary">
                <div class="summary-item">
                    <span class="summary-k"><?= $allSubmitted ? 'Class Average' : 'Partial Class Average' ?></span>
                    <strong class="summary-v"><?= $stats['average_final'] !== null ? $e(number_format($stats['average_final'], 2) . '%') : '—' ?></strong>
                </div>
                <div class="summary-item">
                    <span class="summary-k"><?= $allSubmitted ? 'Passed' : 'Passed (Partial)' ?></span>
                    <strong class="summary-v"><?= (int)$stats['passed'] ?></strong>
                </div>
                <div class="summary-item">
                    <span class="summary-k"><?= $allSubmitted ? 'Failed' : 'Failed (Partial)' ?></span>
                    <strong class="summary-v"><?= (int)$stats['failed'] ?></strong>
                </div>
                <div class="summary-item">
                    <span class="summary-k">INC</span>
                    <strong class="summary-v"><?= (int)$stats['inc'] ?></strong>
                </div>
                <div class="summary-item">
                    <span class="summary-k">DRP</span>
                    <strong class="summary-v"><?= (int)$stats['drp'] ?></strong>
                </div>
            </div>

            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Student No.</th>
                            <th>Student Name</th>
                            <?php foreach ($summary['periods'] as $p): ?>
                                <th class="num">
                                    <?= $e($p['name']) ?> (<?= $e(Grades::formatNumber((float)$p['weight_percent'])) ?>%)
                                    <?php if (!$p['is_submitted']): ?>
                                        <span class="chip chip-muted" style="font-size: 10px;">Open</span>
                                    <?php endif; ?>
                                </th>
                            <?php endforeach; ?>
                            <th class="num"><?= $allSubmitted ? 'Final %' : 'Partial Final %' ?></th>
                            <th style="text-align:center;">Equivalent</th>
                            <th style="text-align:center;">Remarks</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($summary['rows'] as $row):
                            $st = $row['student'];
                            $trans = $row['transmuted'];
                            $spec = $row['special_status'];
                            $failed = ($allSubmitted && $trans['is_passed'] === false && $spec === 'NONE');
                            $finalNum = $row['final']['final_display'] !== null
                                ? number_format($row['final']['final_display'], 2) . '%'
                                : '—';
                            $partialTag = (!$allSubmitted && $row['final']['final_display'] !== null)
                                ? 'Partial (' . Grades::formatNumber($row['final']['submitted_weight']) . '/' . Grades::formatNumber($row['final']['total_weight']) . ')'
                                : '';
                            ?>
                            <tr class="<?= $failed ? 'row-failed' : '' ?>">
                                <td><?= $e($st['user_code'] ?? '—') ?></td>
                                <td><strong><?= $e($st['last_name'] . ', ' . $st['first_name']) ?></strong></td>
                                <?php foreach ($summary['periods'] as $p):
                                    $val = $row['periods'][$p['id']] ?? null;
                                    ?>
                                    <td class="num"><?= $val !== null ? $e(number_format($val, 2) . '%') : '—' ?></td>
                                <?php endforeach; ?>
                                <td class="num">
                                    <?php if ($spec !== 'NONE'): ?>
                                        <span class="muted"><?= $e($finalNum) ?></span>
                                        <span class="chip chip-warn" title="<?= $e($row['status_note']) ?>"><?= $e($spec) ?></span>
                                        <?php if ($partialTag !== ''): ?>
                                            <span class="muted" style="font-size:11px;"><?= $e($partialTag) ?></span>
                                        <?php endif; ?>
                                    <?php elseif ($row['final']['final_display'] !== null): ?>
                                        <?php if ($allSubmitted): ?>
                                            <strong><?= $e($finalNum) ?></strong>
                                        <?php else: ?>
                                            <span class="muted"><?= $e($partialTag) ?>:</span>
                                            <strong><?= $e($finalNum) ?></strong>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        —
                                    <?php endif; ?>
                                </td>
                                <td style="text-align:center;">
                                    <?php if ($spec !== 'NONE'): ?>
                                        <strong><?= $e($spec) ?></strong>
                                    <?php elseif ($allSubmitted): ?>
                                        <strong><?= $e($trans['equivalent']) ?></strong>
                                    <?php else: ?>
                                        <span class="muted">—</span>
                                    <?php endif; ?>
                                </td>
                                <td style="text-align:center;">
                                    <?php if ($spec === 'INC' || $spec === 'DRP'): ?>
                                        <span class="chip chip-warn" title="<?= $e($row['status_note']) ?>"><?= $e($spec) ?></span>
                                    <?php elseif (!$allSubmitted): ?>
                                        <span class="chip chip-muted">In progress</span>
                                    <?php elseif ($trans['remarks'] === 'Passed'): ?>
                                        <span class="chip chip-ok">Passed</span>
                                    <?php elseif ($trans['remarks'] === 'Failed'): ?>
                                        <span class="chip chip-bad">Failed</span>
                                    <?php else: ?>
                                        —
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="paper-sheet" style="margin-top: 14px;">
            <div class="paper-body">
            <h2><?= $allSubmitted ? 'Grade Distribution' : 'Grade Distribution (based on partial submitted grades)' ?></h2>
            <?php foreach ($summary['distribution'] as $eq => $count):
                $pct = (int)round(($count / $maxDist) * 100);
                ?>
                <div class="dist-row">
                    <strong><?= $e((string)$eq) ?></strong>
                    <div class="dist-track">
                        <div class="dist-fill" style="width: <?= $pct ?>%;"></div>
                    </div>
                    <span class="num"><?= (int)$count ?></span>
                </div>
            <?php endforeach; ?>
            </div>
        </section>
        <?php
    }

    public static function saveScoreApi(PDO $pdo): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            Helpers::jsonResponse(['error' => 'Method not allowed.'], 405);
        }
        $user = Auth::requireRole($pdo, ['faculty']);
        if (!Csrf::verify()) {
            Helpers::jsonResponse(['error' => 'Invalid CSRF token. Reload the page and retry.'], 403);
        }

        $body = Helpers::readJsonBody();
        $classId = (int)($body['class_id'] ?? 0);
        $periodId = (int)($body['period_id'] ?? 0);
        $assessmentId = (int)($body['assessment_id'] ?? 0);
        $studentId = (int)($body['student_id'] ?? 0);
        $rawVal = $body['value'] ?? '';

        $class = GradebookRepo::requireClassAccess($pdo, $classId, $user, true);

        // Reject if period is submitted/locked
        $sub = GradebookRepo::periodSubmission($pdo, $classId, $periodId);
        if ($sub['is_submitted']) {
            Helpers::jsonResponse(['error' => 'This period is submitted and locked.'], 403);
        }

        // Verify assessment belongs to this class & period
        $aStmt = $pdo->prepare(
            'SELECT id, title, max_score FROM assessments WHERE id = ? AND class_section_id = ? AND period_id = ? LIMIT 1'
        );
        $aStmt->execute([$assessmentId, $classId, $periodId]);
        $assessment = $aStmt->fetch();
        if (!$assessment) {
            Helpers::jsonResponse(['error' => 'Assessment not found for this class and period.'], 404);
        }

        // Verify student is enrolled in this class
        $sStmt = $pdo->prepare(
            'SELECT u.id, u.user_code, u.first_name, u.last_name
             FROM class_enrollments ce
             INNER JOIN users u ON u.id = ce.student_id
             WHERE ce.class_section_id = ? AND ce.student_id = ? LIMIT 1'
        );
        $sStmt->execute([$classId, $studentId]);
        $student = $sStmt->fetch();
        if (!$student) {
            Helpers::jsonResponse(['error' => 'Student is not enrolled in this class section.'], 404);
        }

        $parsed = Grades::parseScoreInput($rawVal, (float)$assessment['max_score']);
        if (!$parsed['valid']) {
            Helpers::jsonResponse(['error' => $parsed['error']], 400);
        }

        // Load existing score to detect no-op and record old value in audit log
        $oldStmt = $pdo->prepare('SELECT id, status, score FROM student_scores WHERE assessment_id = ? AND student_id = ? LIMIT 1');
        $oldStmt->execute([$assessmentId, $studentId]);
        $oldRow = $oldStmt->fetch();

        $oldDisplay = 'blank';
        if ($oldRow) {
            $oldDisplay = $oldRow['status'] === 'excused'
                ? 'EX'
                : ($oldRow['score'] !== null ? number_format((float)$oldRow['score'], 2, '.', '') : 'blank');
        }

        $newDisplay = match ($parsed['type']) {
            'excused' => 'EX',
            'blank' => 'blank',
            default => number_format((float)$parsed['score'], 2, '.', ''),
        };

        $displayValue = match ($parsed['type']) {
            'excused' => 'EX',
            'blank' => '',
            default => Grades::formatNumber((float)$parsed['score']),
        };

        $pdo->beginTransaction();
        if ($parsed['type'] === 'blank') {
            if ($oldRow) {
                $del = $pdo->prepare('DELETE FROM student_scores WHERE id = ?');
                $del->execute([(int)$oldRow['id']]);
            }
        } else {
            $upsert = $pdo->prepare(
                'INSERT INTO student_scores (assessment_id, student_id, status, score, updated_by)
                 VALUES (?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE status = VALUES(status), score = VALUES(score), updated_by = VALUES(updated_by)'
            );
            $upsert->execute([
                $assessmentId,
                $studentId,
                $parsed['type'] === 'excused' ? 'excused' : 'scored',
                $parsed['score'],
                (int)$user['id'],
            ]);
        }

        if ($oldDisplay !== $newDisplay) {
            $actionType = match (true) {
                $parsed['type'] === 'blank' => 'score_clear',
                $parsed['type'] === 'excused' => 'score_excuse',
                $oldRow === false => 'score_create',
                default => 'score_update',
            };
            Audit::log($pdo, $user, $actionType, [
                'class_section_id' => $classId,
                'period_id' => $periodId,
                'student_id' => $studentId,
                'assessment_id' => $assessmentId,
                'student_label' => ($student['user_code'] ?? '') . ' · ' . $student['last_name'] . ', ' . $student['first_name'],
                'assessment_label' => $assessment['title'],
                'old_value' => $oldDisplay,
                'new_value' => $newDisplay,
            ]);
        }
        $pdo->commit();

        $sheet = GradebookRepo::computeClassPeriodData($pdo, $class, $periodId);
        $updatedRow = null;
        foreach ($sheet['rows'] as $r) {
            if ((int)$r['student']['id'] === $studentId) {
                $hasEntry = !empty($r['has_any_entry']);
                $hasSpec = ($r['special_status'] !== 'NONE');
                $updatedRow = [
                    'components' => $r['computed']['components'],
                    'has_any_entry' => $hasEntry,
                    'period_display' => $hasEntry ? $r['computed']['period_display'] : null,
                    'missing_count' => $r['computed']['missing_count'],
                    'equivalent' => ($hasEntry || $hasSpec) ? $r['transmuted']['equivalent'] : '—',
                    'remarks' => ($hasEntry || $hasSpec) ? $r['transmuted']['remarks'] : '—',
                    'is_passed' => $hasEntry ? $r['transmuted']['is_passed'] : null,
                    'special_status' => $r['special_status'],
                ];
                break;
            }
        }

        Helpers::jsonResponse([
            'ok' => true,
            'status' => $parsed['type'],
            'display_value' => $displayValue,
            'row' => $updatedRow,
            'averages' => $sheet['averages'],
            'totals' => [
                'total_missing' => $sheet['total_missing'],
                'inc_count' => $sheet['inc_count'],
                'drp_count' => $sheet['drp_count'],
            ],
        ]);
    }

    public static function cellHistoryApi(PDO $pdo): void
    {
        $user = Auth::requireRole($pdo, ['faculty', 'admin']);
        $classId = (int)($_GET['class_id'] ?? 0);
        $assessmentId = (int)($_GET['assessment_id'] ?? 0);
        $studentId = (int)($_GET['student_id'] ?? 0);

        GradebookRepo::requireClassAccess($pdo, $classId, $user, false);

        $stmt = $pdo->prepare(
            'SELECT actor_name, actor_role, action_type, old_value, new_value, reason, created_at
             FROM audit_log
             WHERE class_section_id = ? AND assessment_id = ? AND student_id = ?
             ORDER BY created_at DESC, id DESC'
        );
        $stmt->execute([$classId, $assessmentId, $studentId]);
        $items = array_map(fn($row) => [
            'actor_name' => $row['actor_name'],
            'actor_role' => $row['actor_role'],
            'action_type' => $row['action_type'],
            'old_value' => $row['old_value'],
            'new_value' => $row['new_value'],
            'reason' => $row['reason'],
            'created_at' => Helpers::formatDateTime($row['created_at']),
        ], $stmt->fetchAll());

        Helpers::jsonResponse(['ok' => true, 'items' => $items]);
    }

    public static function createAssessment(PDO $pdo): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Csrf::verify()) {
            Helpers::redirect('/faculty/classes');
        }
        $user = Auth::requireRole($pdo, ['faculty']);
        $classId = (int)($_POST['class_id'] ?? 0);
        $periodId = (int)($_POST['period_id'] ?? 0);
        $componentId = (int)($_POST['component_id'] ?? 0);
        $title = trim((string)($_POST['title'] ?? ''));
        $maxScore = (float)($_POST['max_score'] ?? 0);
        $date = trim((string)($_POST['assessment_date'] ?? ''));

        $class = GradebookRepo::requireClassAccess($pdo, $classId, $user, true);
        $redirect = "/faculty/class-record?class_id=$classId&period_id=$periodId";

        if (GradebookRepo::periodSubmission($pdo, $classId, $periodId)['is_submitted']) {
            Helpers::flash('error', 'Cannot add assessments to a submitted/locked period.');
            Helpers::redirect($redirect);
        }

        if ($title === '' || mb_strlen($title) > 150 || $maxScore <= 0) {
            Helpers::flash('error', 'Provide a valid title and positive max score.');
            Helpers::redirect($redirect);
        }

        if ($date !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            Helpers::flash('error', 'Date must use YYYY-MM-DD format.');
            Helpers::redirect($redirect);
        }

        // Ensure component belongs to this class & period belongs to this class's term
        $cStmt = $pdo->prepare('SELECT id FROM grading_components WHERE id = ? AND class_section_id = ?');
        $cStmt->execute([$componentId, $classId]);
        $pStmt = $pdo->prepare('SELECT id FROM grading_periods WHERE id = ? AND term_id = ?');
        $pStmt->execute([$periodId, (int)$class['term_id']]);
        if (!$cStmt->fetch() || !$pStmt->fetch()) {
            Helpers::flash('error', 'Invalid component or grading period.');
            Helpers::redirect($redirect);
        }

        try {
            $ins = $pdo->prepare(
                'INSERT INTO assessments (class_section_id, period_id, component_id, title, max_score, assessment_date)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $ins->execute([$classId, $periodId, $componentId, $title, round($maxScore, 2), $date !== '' ? $date : null]);
            $aid = (int)$pdo->lastInsertId();

            Audit::log($pdo, $user, 'assessment_create', [
                'class_section_id' => $classId,
                'period_id' => $periodId,
                'assessment_id' => $aid,
                'assessment_label' => $title,
                'new_value' => 'Max ' . Grades::formatNumber($maxScore),
            ]);
            Helpers::flash('success', "Assessment \"$title\" added.");
        } catch (PDOException $ex) {
            Logger::error('Create assessment failed', ['error' => $ex->getMessage()]);
            Helpers::flash('error', 'An assessment with that title already exists in the selected component and period.');
        }

        Helpers::redirect($redirect);
    }

    public static function updateAssessment(PDO $pdo): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Csrf::verify()) {
            Helpers::redirect('/faculty/classes');
        }
        $user = Auth::requireRole($pdo, ['faculty']);
        $classId = (int)($_POST['class_id'] ?? 0);
        $periodId = (int)($_POST['period_id'] ?? 0);
        $assessmentId = (int)($_POST['assessment_id'] ?? 0);
        $componentId = (int)($_POST['component_id'] ?? 0);
        $title = trim((string)($_POST['title'] ?? ''));
        $maxScore = (float)($_POST['max_score'] ?? 0);
        $date = trim((string)($_POST['assessment_date'] ?? ''));

        GradebookRepo::requireClassAccess($pdo, $classId, $user, true);
        $redirect = "/faculty/class-record?class_id=$classId&period_id=$periodId";

        if (GradebookRepo::periodSubmission($pdo, $classId, $periodId)['is_submitted']) {
            Helpers::flash('error', 'Cannot edit assessments in a submitted/locked period.');
            Helpers::redirect($redirect);
        }

        $aStmt = $pdo->prepare('SELECT * FROM assessments WHERE id = ? AND class_section_id = ? AND period_id = ?');
        $aStmt->execute([$assessmentId, $classId, $periodId]);
        $existing = $aStmt->fetch();
        if (!$existing) {
            Helpers::flash('error', 'Assessment not found.');
            Helpers::redirect($redirect);
        }

        $cStmt = $pdo->prepare('SELECT id FROM grading_components WHERE id = ? AND class_section_id = ?');
        $cStmt->execute([$componentId, $classId]);
        if (!$cStmt->fetch()) {
            Helpers::flash('error', 'Invalid grading component.');
            Helpers::redirect($redirect);
        }

        if ($title === '' || mb_strlen($title) > 150 || $maxScore <= 0) {
            Helpers::flash('error', 'Provide a valid title and positive max score.');
            Helpers::redirect($redirect);
        }

        // Prevent lowering max_score below highest existing score
        $maxExistingStmt = $pdo->prepare('SELECT MAX(score) FROM student_scores WHERE assessment_id = ? AND status = "scored"');
        $maxExistingStmt->execute([$assessmentId]);
        $highest = $maxExistingStmt->fetchColumn();
        if ($highest !== null && (float)$highest > round($maxScore, 2)) {
            Helpers::flash('error', sprintf('Max score cannot be lower than an already recorded score (%.2f).', (float)$highest));
            Helpers::redirect($redirect);
        }

        try {
            $upd = $pdo->prepare(
                'UPDATE assessments SET component_id = ?, title = ?, max_score = ?, assessment_date = ? WHERE id = ?'
            );
            $upd->execute([$componentId, $title, round($maxScore, 2), $date !== '' ? $date : null, $assessmentId]);
            Audit::log($pdo, $user, 'assessment_update', [
                'class_section_id' => $classId,
                'period_id' => $periodId,
                'assessment_id' => $assessmentId,
                'assessment_label' => $title,
                'old_value' => $existing['title'] . ' (Max ' . Grades::formatNumber((float)$existing['max_score']) . ')',
                'new_value' => $title . ' (Max ' . Grades::formatNumber($maxScore) . ')',
            ]);
            Helpers::flash('success', 'Assessment updated.');
        } catch (PDOException $ex) {
            Logger::error('Update assessment failed', ['error' => $ex->getMessage()]);
            Helpers::flash('error', 'Could not update assessment (duplicate title in component/period).');
        }

        Helpers::redirect($redirect);
    }

    public static function deleteAssessment(PDO $pdo): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Csrf::verify()) {
            Helpers::redirect('/faculty/classes');
        }
        $user = Auth::requireRole($pdo, ['faculty']);
        $classId = (int)($_POST['class_id'] ?? 0);
        $periodId = (int)($_POST['period_id'] ?? 0);
        $assessmentId = (int)($_POST['assessment_id'] ?? 0);

        GradebookRepo::requireClassAccess($pdo, $classId, $user, true);
        $redirect = "/faculty/class-record?class_id=$classId&period_id=$periodId";

        if (GradebookRepo::periodSubmission($pdo, $classId, $periodId)['is_submitted']) {
            Helpers::flash('error', 'Cannot delete assessments from a submitted/locked period.');
            Helpers::redirect($redirect);
        }

        $aStmt = $pdo->prepare('SELECT * FROM assessments WHERE id = ? AND class_section_id = ? AND period_id = ?');
        $aStmt->execute([$assessmentId, $classId, $periodId]);
        $existing = $aStmt->fetch();
        if (!$existing) {
            Helpers::flash('error', 'Assessment not found.');
            Helpers::redirect($redirect);
        }

        $scoreCountStmt = $pdo->prepare('SELECT COUNT(*) FROM student_scores WHERE assessment_id = ?');
        $scoreCountStmt->execute([$assessmentId]);
        if ((int)$scoreCountStmt->fetchColumn() > 0) {
            $confirmTitle = trim((string)($_POST['confirm_title'] ?? ''));
            if ($confirmTitle !== $existing['title']) {
                Helpers::flash('error', 'Type the exact assessment title to confirm deleting an assessment with recorded scores.');
                Helpers::redirect($redirect);
            }
        }

        $del = $pdo->prepare('DELETE FROM assessments WHERE id = ?');
        $del->execute([$assessmentId]);
        Audit::log($pdo, $user, 'assessment_delete', [
            'class_section_id' => $classId,
            'period_id' => $periodId,
            'assessment_label' => $existing['title'],
            'old_value' => 'Max ' . Grades::formatNumber((float)$existing['max_score']),
            'new_value' => 'deleted',
        ]);
        Helpers::flash('success', "Assessment \"{$existing['title']}\" deleted.");
        Helpers::redirect($redirect);
    }

    public static function saveStudentStatus(PDO $pdo): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Csrf::verify()) {
            Helpers::redirect('/faculty/classes');
        }
        $user = Auth::requireRole($pdo, ['faculty']);
        $classId = (int)($_POST['class_id'] ?? 0);
        $periodId = (int)($_POST['period_id'] ?? 0);
        $studentId = (int)($_POST['student_id'] ?? 0);
        $status = strtoupper(trim((string)($_POST['special_status'] ?? 'NONE')));
        $note = trim((string)($_POST['note'] ?? ''));

        GradebookRepo::requireClassAccess($pdo, $classId, $user, true);
        $redirect = "/faculty/class-record?class_id=$classId&period_id=$periodId";

        if (GradebookRepo::periodSubmission($pdo, $classId, $periodId)['is_submitted']) {
            Helpers::flash('error', 'Cannot modify student INC/DRP status on a locked period.');
            Helpers::redirect($redirect);
        }
        if (!in_array($status, ['NONE', 'INC', 'DRP'], true)) {
            Helpers::flash('error', 'Invalid special status.');
            Helpers::redirect($redirect);
        }
        if ($note === '') {
            Helpers::flash('error', 'A note/reason is required when changing INC/DRP status.');
            Helpers::redirect($redirect);
        }

        $sStmt = $pdo->prepare(
            'SELECT u.id, u.user_code, u.first_name, u.last_name
             FROM class_enrollments ce INNER JOIN users u ON u.id = ce.student_id
             WHERE ce.class_section_id = ? AND ce.student_id = ?'
        );
        $sStmt->execute([$classId, $studentId]);
        $student = $sStmt->fetch();
        if (!$student) {
            Helpers::flash('error', 'Student not enrolled in this class.');
            Helpers::redirect($redirect);
        }

        $oldStmt = $pdo->prepare('SELECT special_status FROM student_class_statuses WHERE class_section_id = ? AND student_id = ?');
        $oldStmt->execute([$classId, $studentId]);
        $oldStatus = $oldStmt->fetchColumn() ?: 'NONE';

        $upsert = $pdo->prepare(
            'INSERT INTO student_class_statuses (class_section_id, student_id, special_status, note, updated_by)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE special_status = VALUES(special_status), note = VALUES(note), updated_by = VALUES(updated_by)'
        );
        $upsert->execute([$classId, $studentId, $status, $note, (int)$user['id']]);

        Audit::log($pdo, $user, 'status_change', [
            'class_section_id' => $classId,
            'period_id' => $periodId,
            'student_id' => $studentId,
            'student_label' => ($student['user_code'] ?? '') . ' · ' . $student['last_name'] . ', ' . $student['first_name'],
            'old_value' => (string)$oldStatus,
            'new_value' => $status,
            'reason' => $note,
        ]);

        Helpers::flash('success', 'Student status updated.');
        Helpers::redirect($redirect);
    }

    public static function submitPeriod(PDO $pdo): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Csrf::verify()) {
            Helpers::redirect('/faculty/classes');
        }
        $user = Auth::requireRole($pdo, ['faculty']);
        $classId = (int)($_POST['class_id'] ?? 0);
        $periodId = (int)($_POST['period_id'] ?? 0);

        $class = GradebookRepo::requireClassAccess($pdo, $classId, $user, true);
        $redirect = "/faculty/class-record?class_id=$classId&period_id=$periodId";

        $allPeriods = GradebookRepo::periodsForTerm($pdo, (int)$class['term_id']);
        $targetPeriod = null;
        foreach ($allPeriods as $ap) {
            if ((int)$ap['id'] === $periodId) {
                $targetPeriod = $ap;
                break;
            }
            $apSub = GradebookRepo::periodSubmission($pdo, $classId, (int)$ap['id']);
            if (!$apSub['is_submitted']) {
                Helpers::flash('error', "Cannot submit this period yet. Submit {$ap['name']} grades first.");
                Helpers::redirect($redirect);
            }
        }
        if ($targetPeriod === null) {
            Helpers::flash('error', 'Grading period not found for this class.');
            Helpers::redirect($redirect);
        }

        $sheet = GradebookRepo::computeClassPeriodData($pdo, $class, $periodId);
        if ($sheet['submission']['is_submitted']) {
            Helpers::flash('info', 'This period is already submitted and locked.');
            Helpers::redirect($redirect);
        }
        if ($sheet['assessments'] === []) {
            Helpers::flash('error', "Cannot submit {$targetPeriod['name']} with 0 assessments. Add at least one assessment first.");
            Helpers::redirect($redirect);
        }

        $now = date('Y-m-d H:i:s');
        $upsert = $pdo->prepare(
            'INSERT INTO period_submissions (class_section_id, period_id, status, submitted_by, submitted_at, unlock_reason)
             VALUES (?, ?, "submitted", ?, ?, NULL)
             ON DUPLICATE KEY UPDATE status = "submitted", submitted_by = VALUES(submitted_by), submitted_at = VALUES(submitted_at), unlock_reason = NULL'
        );
        $upsert->execute([$classId, $periodId, (int)$user['id'], $now]);

        Audit::log($pdo, $user, 'period_submit', [
            'class_section_id' => $classId,
            'period_id' => $periodId,
            'old_value' => 'open',
            'new_value' => 'submitted',
            'reason' => sprintf('Submitted with %d missing score(s), %d INC', $sheet['total_missing'], $sheet['inc_count']),
        ]);

        Helpers::flash('success', 'Grades submitted and period locked.');
        Helpers::redirect($redirect);
    }

    public static function exportCsv(PDO $pdo): void
    {
        $user = Auth::requireRole($pdo, ['faculty', 'admin']);
        $classId = (int)($_GET['class_id'] ?? 0);
        $class = GradebookRepo::requireClassAccess($pdo, $classId, $user, false);
        $tab = (string)($_GET['tab'] ?? '');
        $periodId = (int)($_GET['period_id'] ?? 0);

        $safeCode = preg_replace('/[^A-Za-z0-9_-]+/', '_', $class['subject_code'] . '_' . $class['section']);
        header('Content-Type: text/csv; charset=utf-8');

        $out = fopen('php://output', 'w');
        $writeCsvRow = function (array $row) use ($out): void {
            fputcsv($out, array_map(fn($v) => Helpers::csvSafe((string)$v), $row));
        };

        if ($tab === 'summary') {
            header("Content-Disposition: attachment; filename=\"{$safeCode}_summary.csv\"");
            $summary = GradebookRepo::computeClassSummaryData($pdo, $class);
            $allSubmitted = $summary['all_periods_submitted'];
            $header = ['Student No.', 'Last Name', 'First Name'];
            foreach ($summary['periods'] as $p) {
                $header[] = $p['name'] . ' %';
            }
            $header[] = $allSubmitted ? 'Final %' : 'Partial Final %';
            $header[] = 'Equivalent';
            $header[] = 'Remarks';
            $writeCsvRow($header);

            foreach ($summary['rows'] as $row) {
                $st = $row['student'];
                $spec = $row['special_status'];
                $line = [$st['user_code'] ?? '', $st['last_name'], $st['first_name']];
                foreach ($summary['periods'] as $p) {
                    $v = $row['periods'][$p['id']] ?? null;
                    $line[] = $v !== null ? number_format($v, 2, '.', '') : '';
                }
                $finalStr = '';
                if ($row['final']['final_display'] !== null) {
                    $num = number_format($row['final']['final_display'], 2, '.', '');
                    $finalStr = $allSubmitted
                        ? $num
                        : sprintf('Partial (%s/%s): %s', Grades::formatNumber($row['final']['submitted_weight']), Grades::formatNumber($row['final']['total_weight']), $num);
                }
                if ($spec !== 'NONE') {
                    $finalStr = $finalStr !== '' ? "$finalStr ($spec)" : $spec;
                }
                $line[] = $finalStr;
                $line[] = $spec !== 'NONE' ? $spec : ($allSubmitted ? $row['transmuted']['equivalent'] : '—');
                $line[] = $spec !== 'NONE' ? $spec : ($allSubmitted ? $row['transmuted']['remarks'] : 'In progress');
                $writeCsvRow($line);
            }
        } else {
            $periods = GradebookRepo::periodsForTerm($pdo, (int)$class['term_id']);
            $period = null;
            foreach ($periods as $p) {
                if ((int)$p['id'] === $periodId) {
                    $period = $p;
                    break;
                }
            }
            if ($period === null && $periods !== []) {
                $period = $periods[0];
            }
            $periodId = (int)$period['id'];
            header("Content-Disposition: attachment; filename=\"{$safeCode}_{$period['name']}.csv\"");

            $sheet = GradebookRepo::computeClassPeriodData($pdo, $class, $periodId);
            $header = ['Student No.', 'Last Name', 'First Name'];
            foreach ($sheet['assessments'] as $a) {
                $header[] = $a['title'] . ' (' . Grades::formatNumber((float)$a['max_score']) . ')';
            }
            foreach ($sheet['components'] as $c) {
                $header[] = $c['name'] . ' %';
            }
            $header[] = $period['name'] . ' %';
            $header[] = 'Equivalent';
            $header[] = 'Remarks';
            $header[] = 'Missing';
            $writeCsvRow($header);

            foreach ($sheet['rows'] as $row) {
                $st = $row['student'];
                $spec = $row['special_status'];
                $line = [$st['user_code'] ?? '', $st['last_name'], $st['first_name']];
                foreach ($sheet['assessments'] as $a) {
                    $entry = $row['scores'][(int)$a['id']] ?? null;
                    if ($entry === null) {
                        $line[] = '';
                    } elseif ($entry['status'] === 'excused') {
                        $line[] = 'EX';
                    } else {
                        $line[] = $entry['score'] !== null ? Grades::formatNumber((float)$entry['score']) : '';
                    }
                }
                foreach ($sheet['components'] as $c) {
                    $cRes = $row['computed']['components'][(string)$c['id']] ?? null;
                    $line[] = ($cRes && $cRes['display'] !== null) ? number_format($cRes['display'], 2, '.', '') : '';
                }
                $pNum = $row['computed']['period_display'] !== null ? number_format($row['computed']['period_display'], 2, '.', '') : '';
                $line[] = $spec !== 'NONE' ? ($pNum !== '' ? "$pNum ($spec)" : $spec) : $pNum;
                $line[] = $row['transmuted']['equivalent'];
                $line[] = $row['transmuted']['remarks'];
                $line[] = (string)$row['computed']['missing_count'];
                $writeCsvRow($line);
            }
        }
        fclose($out);
        exit;
    }

    public static function printView(PDO $pdo): void
    {
        $user = Auth::requireRole($pdo, ['faculty', 'admin']);
        $classId = (int)($_GET['class_id'] ?? 0);
        $class = GradebookRepo::requireClassAccess($pdo, $classId, $user, false);
        $tab = (string)($_GET['tab'] ?? '');
        $periodId = (int)($_GET['period_id'] ?? 0);
        $e = [Helpers::class, 'e'];

        $periods = GradebookRepo::periodsForTerm($pdo, (int)$class['term_id']);
        $period = null;
        foreach ($periods as $p) {
            if ((int)$p['id'] === $periodId) {
                $period = $p;
                break;
            }
        }
        if ($period === null && $periods !== []) {
            $period = $periods[0];
        }

        Layout::renderHeader('Print Class Record', $user, '', true);
        ?>
        <div class="actions-row no-print" style="justify-content: space-between; margin-bottom: 14px;">
            <a class="btn btn-secondary btn-sm" href="/faculty/class-record?class_id=<?= $classId ?><?= $tab === 'summary' ? '&tab=summary' : '&period_id=' . (int)$period['id'] ?>">Back to Class Record</a>
            <button type="button" class="btn btn-primary btn-sm" onclick="window.print()">Print this sheet</button>
        </div>

        <section class="paper-sheet print-sheet">
            <div class="print-header print-header-flex">
                <img class="print-crest" src="/assets/logo-64.png" alt="Student Information System crest" width="48" height="48">
                <div>
                    <div style="font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.06em;"><?= $e(SCHOOL_NAME) ?> · <?= $e(APP_NAME) ?></div>
                    <h1 style="margin: 3px 0; font-size: 20px;">Official Faculty Class Record — <?= $tab === 'summary' ? 'Term Summary' : $e($period['name']) ?></h1>
                    <div style="font-size: 13px;">
                        Subject: <strong><?= $e($class['subject_code']) ?> · <?= $e($class['subject_name']) ?></strong> (<?= $e((string)$class['units']) ?> units) |
                        Section: <strong><?= $e($class['section']) ?></strong> |
                        Term: <strong><?= $e($class['term_name']) ?></strong> |
                        Faculty: <strong><?= $e($class['faculty_first_name'] . ' ' . $class['faculty_last_name']) ?></strong>
                    </div>
                </div>
            </div>

            <?php if ($tab === 'summary'):
                $summary = GradebookRepo::computeClassSummaryData($pdo, $class);
                $stats = $summary['stats'];
                $allSubmitted = $summary['all_periods_submitted'];
                ?>
                <div class="summary-strip" style="margin-bottom: 12px;">
                    <div class="summary-item">
                        <span class="summary-k"><?= $allSubmitted ? 'Class Average' : 'Partial Class Average' ?></span>
                        <strong class="summary-v"><?= $stats['average_final'] !== null ? $e(number_format($stats['average_final'], 2) . '%') : '—' ?></strong>
                    </div>
                    <div class="summary-item">
                        <span class="summary-k"><?= $allSubmitted ? 'Passed' : 'Passed (Partial)' ?></span>
                        <strong class="summary-v"><?= (int)$stats['passed'] ?></strong>
                    </div>
                    <div class="summary-item">
                        <span class="summary-k"><?= $allSubmitted ? 'Failed' : 'Failed (Partial)' ?></span>
                        <strong class="summary-v"><?= (int)$stats['failed'] ?></strong>
                    </div>
                    <div class="summary-item">
                        <span class="summary-k">INC</span>
                        <strong class="summary-v"><?= (int)$stats['inc'] ?></strong>
                    </div>
                    <div class="summary-item">
                        <span class="summary-k">DRP</span>
                        <strong class="summary-v"><?= (int)$stats['drp'] ?></strong>
                    </div>
                </div>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Student No.</th>
                                <th>Name</th>
                                <?php foreach ($summary['periods'] as $p): ?>
                                    <th class="num"><?= $e($p['name']) ?> %</th>
                                <?php endforeach; ?>
                                <th class="num"><?= $allSubmitted ? 'Final %' : 'Partial Final %' ?></th>
                                <th>Equivalent</th>
                                <th>Remarks</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($summary['rows'] as $row):
                                $st = $row['student'];
                                $spec = $row['special_status'];
                                $finalNum = $row['final']['final_display'] !== null ? number_format($row['final']['final_display'], 2) . '%' : '—';
                                $partialTag = (!$allSubmitted && $row['final']['final_display'] !== null)
                                    ? 'Partial (' . Grades::formatNumber($row['final']['submitted_weight']) . '/' . Grades::formatNumber($row['final']['total_weight']) . ') '
                                    : '';
                                ?>
                                <tr>
                                    <td><?= $e($st['user_code'] ?? '') ?></td>
                                    <td><?= $e($st['last_name'] . ', ' . $st['first_name']) ?></td>
                                    <?php foreach ($summary['periods'] as $p): $v = $row['periods'][$p['id']] ?? null; ?>
                                        <td class="num"><?= $v !== null ? $e(number_format($v, 2) . '%') : '—' ?></td>
                                    <?php endforeach; ?>
                                    <td class="num">
                                        <?php if ($spec !== 'NONE'): ?>
                                            <span class="muted"><?= $e($partialTag . $finalNum) ?></span>
                                            <span class="chip chip-warn"><?= $e($spec) ?></span>
                                        <?php elseif ($row['final']['final_display'] !== null): ?>
                                            <?= $e($partialTag . $finalNum) ?>
                                        <?php else: ?>
                                            —
                                        <?php endif; ?>
                                    </td>
                                    <td><?= $spec !== 'NONE' ? $e($spec) : ($allSubmitted ? $e($row['transmuted']['equivalent']) : '—') ?></td>
                                    <td><?= $spec !== 'NONE' ? $e($spec) : ($allSubmitted ? $e($row['transmuted']['remarks']) : 'In progress') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else:
                $sheet = GradebookRepo::computeClassPeriodData($pdo, $class, (int)$period['id']);
                ?>
                <div class="table-wrap">
                    <table class="data-table print-period-table">
                        <thead>
                            <tr>
                                <th>Student No.</th>
                                <th>Name</th>
                                <?php foreach ($sheet['assessments'] as $a): ?>
                                    <th class="num"><?= $e($a['title']) ?> (<?= $e(Grades::formatNumber((float)$a['max_score'])) ?>)</th>
                                <?php endforeach; ?>
                                <th class="num"><?= $e($period['name']) ?> %</th>
                                <th>Equivalent</th>
                                <th>Remarks</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            $periodLockedPrint = !empty($sheet['submission']['is_submitted']);
                            foreach ($sheet['rows'] as $row):
                                $st = $row['student'];
                                $spec = $row['special_status'];
                                $noEntryPrint = (!$periodLockedPrint && empty($row['has_any_entry']));
                                $pNum = (!$noEntryPrint && $row['computed']['period_display'] !== null) ? number_format($row['computed']['period_display'], 2) . '%' : '—';
                                ?>
                                <tr>
                                    <td><?= $e($st['user_code'] ?? '') ?></td>
                                    <td><?= $e($st['last_name'] . ', ' . $st['first_name']) ?></td>
                                    <?php foreach ($sheet['assessments'] as $a):
                                        $entry = $row['scores'][(int)$a['id']] ?? null;
                                        $txt = '—';
                                        if ($entry !== null) {
                                            $txt = $entry['status'] === 'excused'
                                                ? 'EX'
                                                : ($entry['score'] !== null ? Grades::formatNumber((float)$entry['score']) : '—');
                                        }
                                        ?>
                                        <td class="num"><?= $e($txt) ?></td>
                                    <?php endforeach; ?>
                                    <td class="num">
                                        <?php if ($spec !== 'NONE'): ?>
                                            <span class="muted"><?= $e($pNum) ?></span>
                                            <span class="chip chip-warn"><?= $e($spec) ?></span>
                                        <?php else: ?>
                                            <?= $e($pNum) ?>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= ($noEntryPrint && $spec === 'NONE') ? '—' : $e($row['transmuted']['equivalent']) ?></td>
                                    <td><?= ($noEntryPrint && $spec === 'NONE') ? '—' : $e($row['transmuted']['remarks']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <div class="print-signatures">
                <div>
                    <div class="sig-line">
                        Prepared by: <strong><?= $e($class['faculty_first_name'] . ' ' . $class['faculty_last_name']) ?></strong> (Faculty)
                    </div>
                </div>
                <div>
                    <div class="sig-line">
                        Received by: ______________________________________ (Registrar)
                    </div>
                </div>
            </div>
        </section>
        <?php
        Layout::renderFooter();
    }

    public static function setup(PDO $pdo): void
    {
        $user = Auth::requireRole($pdo, ['faculty']);
        $classId = (int)($_GET['class_id'] ?? $_POST['class_id'] ?? 0);
        $class = GradebookRepo::requireClassAccess($pdo, $classId, $user, true);
        $e = [Helpers::class, 'e'];

        $hasScores = GradebookRepo::classHasAnyScores($pdo, $classId);
        $isLocked = $hasScores && (int)$class['setup_unlocked'] !== 1;
        $components = GradebookRepo::classComponents($pdo, $classId);

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!Csrf::verify()) {
                Helpers::flash('error', 'Invalid security token.');
                Helpers::redirect("/faculty/setup?class_id=$classId");
            }
            if ($isLocked) {
                Helpers::flash('error', 'Grading setup is locked because scores already exist. Ask the registrar to unlock setup.');
                Helpers::redirect("/faculty/setup?class_id=$classId");
            }

            $names = $_POST['name'] ?? [];
            $weights = $_POST['weight'] ?? [];
            $ids = $_POST['comp_id'] ?? [];
            $parsed = [];
            $sum = 0.0;
            $seenNames = [];

            for ($i = 0; $i < count($names); $i++) {
                $name = trim((string)$names[$i]);
                $wt = round((float)($weights[$i] ?? 0), 2);
                $cid = (int)($ids[$i] ?? 0);
                if ($name === '' && $wt == 0.0) {
                    continue;
                }
                if ($name === '' || $wt <= 0) {
                    Helpers::flash('error', 'Every component must have a name and positive weight.');
                    Helpers::redirect("/faculty/setup?class_id=$classId");
                }
                $key = strtolower($name);
                if (isset($seenNames[$key])) {
                    Helpers::flash('error', "Duplicate component name: $name.");
                    Helpers::redirect("/faculty/setup?class_id=$classId");
                }
                $seenNames[$key] = true;
                $sum += $wt;
                $parsed[] = ['id' => $cid, 'name' => $name, 'weight' => $wt, 'order' => count($parsed) + 1];
            }

            if ($parsed === [] || abs($sum - 100.0) >= 0.001) {
                Helpers::flash('error', 'Component weights must sum to exactly 100.');
                Helpers::redirect("/faculty/setup?class_id=$classId");
            }

            $pdo->beginTransaction();
            $existingIds = array_map(fn($c) => (int)$c['id'], $components);
            $keptIds = [];
            foreach ($parsed as $row) {
                if ($row['id'] > 0 && in_array($row['id'], $existingIds, true)) {
                    $upd = $pdo->prepare('UPDATE grading_components SET name = ?, weight_percent = ?, sort_order = ? WHERE id = ? AND class_section_id = ?');
                    $upd->execute([$row['name'], $row['weight'], $row['order'], $row['id'], $classId]);
                    $keptIds[] = $row['id'];
                } else {
                    $ins = $pdo->prepare('INSERT INTO grading_components (class_section_id, name, weight_percent, sort_order) VALUES (?, ?, ?, ?)');
                    $ins->execute([$classId, $row['name'], $row['weight'], $row['order']]);
                    $keptIds[] = (int)$pdo->lastInsertId();
                }
            }
            // Only delete removed components that have no assessments referencing them
            foreach ($existingIds as $eid) {
                if (!in_array($eid, $keptIds, true)) {
                    $chk = $pdo->prepare('SELECT COUNT(*) FROM assessments WHERE component_id = ?');
                    $chk->execute([$eid]);
                    if ((int)$chk->fetchColumn() > 0) {
                        $pdo->rollBack();
                        Helpers::flash('error', 'Cannot remove a component that already has assessments.');
                        Helpers::redirect("/faculty/setup?class_id=$classId");
                    }
                    $del = $pdo->prepare('DELETE FROM grading_components WHERE id = ? AND class_section_id = ?');
                    $del->execute([$eid, $classId]);
                }
            }
            // Reset setup_unlocked flag once saved
            $pdo->prepare('UPDATE class_sections SET setup_unlocked = 0, setup_unlock_reason = NULL WHERE id = ?')->execute([$classId]);
            Audit::log($pdo, $user, 'setup_update', [
                'class_section_id' => $classId,
                'new_value' => implode(', ', array_map(fn($r) => $r['name'] . ' ' . $r['weight'] . '%', $parsed)),
            ]);
            $pdo->commit();

            Helpers::flash('success', 'Grading components saved.');
            Helpers::redirect("/faculty/setup?class_id=$classId");
        }

        Layout::renderHeader(
            'Grading Setup',
            $user,
            'setup',
            false,
            ['id' => $classId, 'label' => $class['subject_code'] . ' · ' . $class['section']]
        );
        ?>
        <div class="page-head">
            <div>
                <h1>Grading Setup — <?= $e($class['subject_code']) ?> (<?= $e($class['section']) ?>)</h1>
                <p class="subtitle">Components apply equally across all grading periods and must total 100%.</p>
            </div>
        </div>

        <?php if ($isLocked): ?>
            <div class="alert alert-info">
                <strong>Locked:</strong> Scores have already been recorded in this class. Ask the registrar to unlock class setup before editing components or weights.
            </div>
        <?php elseif (!empty($class['setup_unlock_reason'])): ?>
            <div class="alert alert-warn">
                <strong>Setup unlocked by Registrar:</strong> <?= $e($class['setup_unlock_reason']) ?>
            </div>
        <?php endif; ?>

        <section class="card">
            <form method="post" action="/faculty/setup">
                <?= Csrf::input() ?>
                <input type="hidden" name="class_id" value="<?= $classId ?>">
                <div class="actions-row" style="justify-content: space-between; margin-bottom: 12px;">
                    <strong>Grading Components</strong>
                    <span id="weight-total" class="chip chip-ok">Total: 100 / 100</span>
                </div>

                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Component Name</th>
                                <th style="width: 160px;">Weight (%)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($components as $comp): ?>
                                <tr>
                                    <td>
                                        <input type="hidden" name="comp_id[]" value="<?= (int)$comp['id'] ?>">
                                        <input type="text" name="name[]" value="<?= $e($comp['name']) ?>" <?= $isLocked ? 'readonly' : 'required' ?> maxlength="80">
                                    </td>
                                    <td>
                                        <input type="number" name="weight[]" data-weight-input value="<?= $e(Grades::formatNumber((float)$comp['weight_percent'])) ?>" <?= $isLocked ? 'readonly' : 'required' ?> min="0.01" max="100" step="0.01">
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (!$isLocked): ?>
                                <tr>
                                    <td>
                                        <input type="hidden" name="comp_id[]" value="0">
                                        <input type="text" name="name[]" value="" placeholder="Optional extra component" maxlength="80">
                                    </td>
                                    <td>
                                        <input type="number" name="weight[]" data-weight-input value="0" min="0" max="100" step="0.01">
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <?php if (!$isLocked): ?>
                    <div class="actions-row" style="margin-top: 14px;">
                        <button type="submit" id="save-weights-btn" class="btn btn-primary">Save grading setup</button>
                    </div>
                <?php endif; ?>
            </form>
        </section>
        <?php
        Layout::renderFooter();
    }

    public static function history(PDO $pdo): void
    {
        $user = Auth::requireRole($pdo, ['faculty', 'admin']);
        $classId = (int)($_GET['class_id'] ?? 0);
        $class = GradebookRepo::requireClassAccess($pdo, $classId, $user, false);
        $e = [Helpers::class, 'e'];

        $stmt = $pdo->prepare(
            'SELECT al.*, gp.name AS period_name
             FROM audit_log al
             LEFT JOIN grading_periods gp ON gp.id = al.period_id
             WHERE al.class_section_id = ?
             ORDER BY al.created_at DESC, al.id DESC
             LIMIT 300'
        );
        $stmt->execute([$classId]);
        $logs = $stmt->fetchAll();

        Layout::renderHeader(
            'Change History',
            $user,
            'history',
            false,
            ['id' => $classId, 'label' => $class['subject_code'] . ' · ' . $class['section']]
        );
        ?>
        <div class="page-head">
            <div>
                <h1>Change History — <?= $e($class['subject_code']) ?> (<?= $e($class['section']) ?>)</h1>
                <p class="subtitle">Audit trail of scores, statuses, assessments, and period submissions.</p>
            </div>
        </div>

        <section class="card">
            <?php if ($logs === []): ?>
                <p class="muted">No changes have been recorded for this class yet.</p>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Date & Time</th>
                                <th>Actor</th>
                                <th>Action</th>
                                <th>Period</th>
                                <th>Student</th>
                                <th>Assessment</th>
                                <th>Old -> New</th>
                                <th>Reason / Note</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($logs as $log): ?>
                                <tr>
                                    <td><?= $e(Helpers::formatDateTime($log['created_at'])) ?></td>
                                    <td><?= $e($log['actor_name']) ?> <span class="muted">(<?= $e($log['actor_role']) ?>)</span></td>
                                    <td><code><?= $e($log['action_type']) ?></code></td>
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
