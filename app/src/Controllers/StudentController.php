<?php
declare(strict_types=1);

final class StudentController
{
    public static function myGrades(PDO $pdo): void
    {
        $user = Auth::requireRole($pdo, ['student']);
        $term = GradebookRepo::activeTerm($pdo);
        $e = [Helpers::class, 'e'];

        $cards = [];
        if ($term !== null) {
            $cards = GradebookRepo::studentGradesOverview($pdo, (int)$user['id'], (int)$term['id']);
        }

        Layout::renderHeader('My Grades', $user, 'grades');
        ?>
        <div class="page-head">
            <div>
                <h1>My Grades</h1>
                <p class="subtitle">
                    <?= $e($user['user_code'] ?? '') ?> · <?= $e(Auth::fullName($user)) ?>
                    <?= $term ? ' · ' . $e($term['name']) : '' ?>
                </p>
            </div>
        </div>

        <?php if ($term === null): ?>
            <div class="card"><p class="muted">No active school term is currently set.</p></div>
        <?php elseif ($cards === []): ?>
            <div class="card"><p class="muted">You are not enrolled in any class sections for <?= $e($term['name']) ?>.</p></div>
        <?php else: ?>
            <div class="grid-cards">
                <?php foreach ($cards as $card):
                    $c = $card['class'];
                    $finalTrans = $card['final_transmuted'];
                    $spec = $card['special_status'];
                    $hasSpecial = ($spec !== 'NONE');
                    ?>
                    <article class="card">
                        <div class="muted" style="font-size: 12px; font-weight: 700;">
                            <?= $e($c['subject_code']) ?> · <?= $e($c['section']) ?> · <?= $e((string)$c['units']) ?> units
                        </div>
                        <h2 style="margin: 4px 0 2px;"><?= $e($c['subject_name']) ?></h2>
                        <div class="muted" style="font-size: 13px;">
                            Faculty: <?= $e($c['faculty_first'] . ' ' . $c['faculty_last']) ?>
                        </div>

                        <div class="period-list">
                            <?php foreach ($card['periods'] as $p): ?>
                                <div class="period-row">
                                    <div class="period-row-label">
                                        <strong><?= $e($p['name']) ?></strong>
                                        <span class="muted">(<?= $e(Grades::formatNumber($p['weight_percent'])) ?>%)</span>
                                    </div>
                                    <div class="period-row-value">
                                        <?php if ($p['is_submitted']):
                                            $pctStr = $p['percent'] !== null ? number_format($p['percent'], 2) . '%' : '—';
                                            ?>
                                            <?php if ($hasSpecial): ?>
                                                <span class="muted num"><?= $e($pctStr) ?></span>
                                                <span class="chip chip-warn"><?= $e($spec) ?></span>
                                            <?php else: ?>
                                                <strong class="num"><?= $e($pctStr) ?></strong>
                                                <span class="chip chip-muted"><?= $e($p['equivalent'] ?? '—') ?></span>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="muted" style="font-size: 13px;">Not yet released</span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>

                        <div class="period-tile" style="margin-top: 10px;">
                            <div class="period-tile-name">Official Final Grade</div>
                            <?php if ($hasSpecial): ?>
                                <div style="display:flex; align-items:center; justify-content:space-between; gap:8px; margin-top:6px;">
                                    <?php if ($card['all_periods_submitted'] && $card['final_info']['final_display'] !== null): ?>
                                        <span class="muted num" style="font-size: 16px; font-weight: 600;">
                                            <?= $e(number_format($card['final_info']['final_display'], 2) . '%') ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="muted" style="font-size: 13px;">Status applied</span>
                                    <?php endif; ?>
                                    <span class="chip chip-warn"><?= $e($spec) ?></span>
                                </div>
                                <?php if ($card['status_note'] !== ''): ?>
                                    <div class="muted" style="font-size: 12.5px; margin-top: 4px;"><?= $e($card['status_note']) ?></div>
                                <?php endif; ?>
                            <?php elseif ($card['all_periods_submitted'] && $finalTrans !== null): ?>
                                <div style="display:flex; align-items:center; justify-content:space-between; gap:8px; margin-top:4px;">
                                    <div class="period-tile-grade" style="margin:0;">
                                        <?= $card['final_info']['final_display'] !== null ? $e(number_format($card['final_info']['final_display'], 2) . '%') : '—' ?>
                                        <span style="font-size:14px;">(<?= $e($finalTrans['equivalent']) ?>)</span>
                                    </div>
                                    <span class="chip <?= $finalTrans['is_passed'] ? 'chip-ok' : 'chip-bad' ?>">
                                        <?= $e($finalTrans['remarks']) ?>
                                    </span>
                                </div>
                            <?php else: ?>
                                <div class="muted" style="font-size: 13px; margin-top: 6px;">
                                    Final grade available after all periods are submitted.
                                </div>
                            <?php endif; ?>
                        </div>

                        <div class="actions-row slip-actions" style="margin-top: 12px;">
                            <a class="btn btn-primary btn-sm" href="/student/subject?class_id=<?= (int)$c['id'] ?>">View released scores</a>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php
        Layout::renderFooter();
    }

    public static function subjectDetail(PDO $pdo): void
    {
        $user = Auth::requireRole($pdo, ['student']);
        $classId = (int)($_GET['class_id'] ?? 0);
        $class = GradebookRepo::requireStudentEnrolled($pdo, $classId, (int)$user['id'], $user);
        $detail = GradebookRepo::studentSubjectDetail($pdo, (int)$user['id'], $class);
        $spec = $detail['special_status'];
        $hasSpecial = ($spec !== 'NONE');
        $e = [Helpers::class, 'e'];

        Layout::renderHeader($class['subject_code'] . ' Grades', $user, 'grades');
        ?>
        <div class="page-head">
            <div>
                <h1><?= $e($class['subject_code']) ?> — <?= $e($class['subject_name']) ?></h1>
                <p class="subtitle">
                    Section <?= $e($class['section']) ?> ·
                    <?= $e($class['term_name']) ?> ·
                    Faculty: <?= $e($class['faculty_first_name'] . ' ' . $class['faculty_last_name']) ?>
                </p>
            </div>
            <a class="btn btn-secondary btn-sm" href="/student/grades">Back to My Grades</a>
        </div>

        <section class="card">
            <h2>Official Final Standing</h2>
            <?php if ($hasSpecial): ?>
                <div class="actions-row">
                    <?php if ($detail['all_periods_submitted'] && $detail['final_info']['final_display'] !== null): ?>
                        <span class="muted num" style="font-size: 18px; font-weight: 600;">
                            <?= $e(number_format($detail['final_info']['final_display'], 2) . '%') ?>
                        </span>
                    <?php endif; ?>
                    <span class="chip chip-warn"><?= $e($spec) ?></span>
                    <?php if ($detail['status_note'] !== ''): ?>
                        <span class="muted"><?= $e($detail['status_note']) ?></span>
                    <?php endif; ?>
                </div>
            <?php elseif ($detail['all_periods_submitted'] && $detail['final_transmuted'] !== null): ?>
                <div class="actions-row">
                    <strong style="font-size: 20px;">
                        <?= $detail['final_info']['final_display'] !== null ? $e(number_format($detail['final_info']['final_display'], 2) . '%') : '—' ?>
                    </strong>
                    <span>Equivalent: <strong><?= $e($detail['final_transmuted']['equivalent']) ?></strong></span>
                    <span class="chip <?= $detail['final_transmuted']['is_passed'] ? 'chip-ok' : 'chip-bad' ?>">
                        <?= $e($detail['final_transmuted']['remarks']) ?>
                    </span>
                </div>
            <?php else: ?>
                <p class="muted" style="margin: 0;">Final grade available after all periods are submitted.</p>
            <?php endif; ?>
        </section>

        <?php foreach ($detail['periods'] as $pd): $p = $pd['period']; ?>
            <section class="card">
                <div class="actions-row" style="justify-content: space-between; margin-bottom: 10px;">
                    <h2 style="margin: 0;"><?= $e($p['name']) ?> (<?= $e(Grades::formatNumber((float)$p['weight_percent'])) ?>%)</h2>
                    <?php if ($pd['is_submitted']):
                        $pNum = $pd['computed']['period_display'] !== null ? number_format($pd['computed']['period_display'], 2) . '%' : '—';
                        ?>
                        <div class="actions-row">
                            <span class="chip chip-ok">Released</span>
                            <?php if ($hasSpecial): ?>
                                <span class="muted num"><?= $e($pNum) ?></span>
                                <span class="chip chip-warn"><?= $e($spec) ?></span>
                            <?php else: ?>
                                <strong><?= $e($pNum) ?> (<?= $e($pd['transmuted']['equivalent']) ?>)</strong>
                            <?php endif; ?>
                        </div>
                    <?php else: ?>
                        <span class="chip chip-muted">Not yet released</span>
                    <?php endif; ?>
                </div>

                <?php if (!$pd['is_submitted']): ?>
                    <p class="muted" style="margin: 0;">Scores for <?= $e($p['name']) ?> will appear here after your instructor submits grades.</p>
                <?php else: ?>
                    <?php foreach ($pd['components'] as $grp):
                        $comp = $grp['component'];
                        if ($grp['items'] === []) continue;
                        $compSummary = $grp['summary'];
                        ?>
                        <div style="margin-top: 12px;">
                            <div class="actions-row" style="justify-content: space-between; margin-bottom: 6px;">
                                <strong><?= $e($comp['name']) ?> (<?= $e(Grades::formatNumber((float)$comp['weight_percent'])) ?>%)</strong>
                                <span class="muted">
                                    Component %:
                                    <strong><?= ($compSummary && $compSummary['display'] !== null) ? $e(number_format($compSummary['display'], 2) . '%') : '—' ?></strong>
                                </span>
                            </div>

                            <div class="assess-card-list">
                                <?php foreach ($grp['items'] as $item): ?>
                                    <div class="assess-card-item">
                                        <div>
                                            <strong><?= $e($item['title']) ?></strong>
                                            <div class="muted" style="font-size: 12px;">
                                                <?= $item['assessment_date'] ? $e(Helpers::formatDate($item['assessment_date'])) : 'No date' ?>
                                            </div>
                                        </div>
                                        <div>
                                            <?php if ($item['status'] === 'excused'): ?>
                                                <span class="chip chip-info">Excused</span>
                                            <?php elseif ($item['status'] === 'missing' || $item['score'] === null): ?>
                                                <span class="chip chip-warn">No score</span>
                                            <?php else: ?>
                                                <strong><?= $e(Grades::formatNumber($item['score'])) ?> / <?= $e(Grades::formatNumber($item['max_score'])) ?></strong>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </section>
        <?php endforeach; ?>
        <?php
        Layout::renderFooter();
    }
}
