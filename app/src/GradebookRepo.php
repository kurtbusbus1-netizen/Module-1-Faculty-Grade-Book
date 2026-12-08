<?php
declare(strict_types=1);

final class GradebookRepo
{
    public static function activeTerm(PDO $pdo): ?array
    {
        $stmt = $pdo->query('SELECT id, name, is_active FROM terms WHERE is_active = 1 LIMIT 1');
        return $stmt->fetch() ?: null;
    }

    public static function periodsForTerm(PDO $pdo, int $termId): array
    {
        $stmt = $pdo->prepare(
            'SELECT id, term_id, name, weight_percent, sort_order
             FROM grading_periods WHERE term_id = ? ORDER BY sort_order, id'
        );
        $stmt->execute([$termId]);
        return $stmt->fetchAll();
    }

    /**
     * @return array{scale: array, passing_mark: float}
     */
    public static function scaleAndPassingMark(PDO $pdo): array
    {
        $scale = $pdo->query('SELECT id, min_score, max_score, equivalent FROM grading_scale ORDER BY min_score DESC')->fetchAll();
        if ($scale === []) {
            $scale = Grades::defaultScale();
        }
        $stmt = $pdo->prepare('SELECT setting_value FROM grading_settings WHERE setting_key = ? LIMIT 1');
        $stmt->execute(['passing_mark']);
        $val = $stmt->fetchColumn();
        $passingMark = $val !== false ? (float)$val : 75.00;
        return ['scale' => $scale, 'passing_mark' => $passingMark];
    }

    public static function findClassSection(PDO $pdo, int $classId): ?array
    {
        $stmt = $pdo->prepare(
            'SELECT cs.*, t.name AS term_name, t.is_active AS term_is_active,
                    u.first_name AS faculty_first_name, u.last_name AS faculty_last_name, u.email AS faculty_email
             FROM class_sections cs
             INNER JOIN terms t ON t.id = cs.term_id
             INNER JOIN users u ON u.id = cs.faculty_id
             WHERE cs.id = ? LIMIT 1'
        );
        $stmt->execute([$classId]);
        return $stmt->fetch() ?: null;
    }

    public static function requireClassAccess(PDO $pdo, int $classId, array $user, bool $writeAccess = false): array
    {
        $class = self::findClassSection($pdo, $classId);
        if ($class === null) {
            self::deny(404, 'Class section not found.', $user);
        }

        if ($user['role'] === 'admin') {
            if ($writeAccess) {
                self::deny(403, 'Only the assigned faculty member can edit class scores.', $user);
            }
            return $class;
        }

        if ($user['role'] === 'faculty' && (int)$class['faculty_id'] === (int)$user['id']) {
            return $class;
        }

        self::deny(403, 'You do not have permission to access this class section.', $user);
    }

    public static function requireStudentEnrolled(PDO $pdo, int $classId, int $studentId, array $user): array
    {
        $class = self::findClassSection($pdo, $classId);
        if ($class === null) {
            self::deny(404, 'Class section not found.', $user);
        }
        $stmt = $pdo->prepare('SELECT 1 FROM class_enrollments WHERE class_section_id = ? AND student_id = ? LIMIT 1');
        $stmt->execute([$classId, $studentId]);
        if ($stmt->fetchColumn() === false) {
            self::deny(403, 'You are not enrolled in this class section.', $user);
        }
        return $class;
    }

    public static function deny(int $status, string $message, array $user): never
    {
        if (Helpers::isJsonRequest()) {
            Helpers::jsonResponse(['error' => $message], $status);
        }
        http_response_code($status);
        Layout::renderError($status === 404 ? 'Not Found' : 'Access Denied', $message, $user);
        exit;
    }

    public static function classComponents(PDO $pdo, int $classId): array
    {
        $stmt = $pdo->prepare(
            'SELECT id, class_section_id, name, weight_percent, sort_order
             FROM grading_components WHERE class_section_id = ? ORDER BY sort_order, id'
        );
        $stmt->execute([$classId]);
        return $stmt->fetchAll();
    }

    public static function classHasAnyScores(PDO $pdo, int $classId): bool
    {
        $stmt = $pdo->prepare(
            'SELECT 1 FROM student_scores ss
             INNER JOIN assessments a ON a.id = ss.assessment_id
             WHERE a.class_section_id = ? LIMIT 1'
        );
        $stmt->execute([$classId]);
        return $stmt->fetchColumn() !== false;
    }

    public static function classStudents(PDO $pdo, int $classId): array
    {
        $stmt = $pdo->prepare(
            'SELECT u.id, u.user_code, u.email, u.first_name, u.last_name, u.is_active
             FROM class_enrollments ce
             INNER JOIN users u ON u.id = ce.student_id
             WHERE ce.class_section_id = ?
             ORDER BY u.last_name, u.first_name, u.user_code'
        );
        $stmt->execute([$classId]);
        return $stmt->fetchAll();
    }

    public static function classSpecialStatuses(PDO $pdo, int $classId): array
    {
        $stmt = $pdo->prepare(
            'SELECT student_id, special_status, note, updated_at
             FROM student_class_statuses WHERE class_section_id = ?'
        );
        $stmt->execute([$classId]);
        $map = [];
        foreach ($stmt->fetchAll() as $row) {
            $map[(int)$row['student_id']] = $row;
        }
        return $map;
    }

    public static function periodSubmission(PDO $pdo, int $classId, int $periodId): array
    {
        $stmt = $pdo->prepare(
            'SELECT ps.*,
                    sub.first_name AS sub_first, sub.last_name AS sub_last,
                    unl.first_name AS unl_first, unl.last_name AS unl_last
             FROM period_submissions ps
             LEFT JOIN users sub ON sub.id = ps.submitted_by
             LEFT JOIN users unl ON unl.id = ps.unlocked_by
             WHERE ps.class_section_id = ? AND ps.period_id = ? LIMIT 1'
        );
        $stmt->execute([$classId, $periodId]);
        $row = $stmt->fetch();
        if (!$row) {
            return [
                'status' => 'open',
                'is_submitted' => false,
                'submitted_by_name' => null,
                'submitted_at' => null,
                'unlocked_by_name' => null,
                'unlocked_at' => null,
                'unlock_reason' => null,
            ];
        }
        return [
            'status' => $row['status'],
            'is_submitted' => $row['status'] === 'submitted',
            'submitted_by_name' => $row['sub_first'] ? trim($row['sub_first'] . ' ' . $row['sub_last']) : null,
            'submitted_at' => $row['submitted_at'],
            'unlocked_by_name' => $row['unl_first'] ? trim($row['unl_first'] . ' ' . $row['unl_last']) : null,
            'unlocked_at' => $row['unlocked_at'],
            'unlock_reason' => $row['unlock_reason'],
        ];
    }

    public static function periodAssessments(PDO $pdo, int $classId, int $periodId): array
    {
        $stmt = $pdo->prepare(
            'SELECT a.id, a.class_section_id, a.period_id, a.component_id, a.title, a.max_score, a.assessment_date,
                    gc.name AS component_name, gc.weight_percent AS component_weight, gc.sort_order AS component_order
             FROM assessments a
             INNER JOIN grading_components gc ON gc.id = a.component_id
             WHERE a.class_section_id = ? AND a.period_id = ?
             ORDER BY gc.sort_order, gc.id, a.assessment_date, a.id'
        );
        $stmt->execute([$classId, $periodId]);
        return $stmt->fetchAll();
    }

    /**
     * Full class record sheet data for a given class + period.
     */
    public static function computeClassPeriodData(PDO $pdo, array $class, int $periodId): array
    {
        $classId = (int)$class['id'];
        $components = self::classComponents($pdo, $classId);
        $students = self::classStudents($pdo, $classId);
        $assessments = self::periodAssessments($pdo, $classId, $periodId);
        $specialStatuses = self::classSpecialStatuses($pdo, $classId);
        $submission = self::periodSubmission($pdo, $classId, $periodId);
        $scaleCfg = self::scaleAndPassingMark($pdo);

        $scoresMap = []; // [student_id][assessment_id] => ['status' => ..., 'score' => ...]
        if ($assessments !== []) {
            $stmt = $pdo->prepare(
                'SELECT ss.assessment_id, ss.student_id, ss.status, ss.score
                 FROM student_scores ss
                 INNER JOIN assessments a ON a.id = ss.assessment_id
                 WHERE a.class_section_id = ? AND a.period_id = ?'
            );
            $stmt->execute([$classId, $periodId]);
            foreach ($stmt->fetchAll() as $row) {
                $scoresMap[(int)$row['student_id']][(int)$row['assessment_id']] = [
                    'status' => $row['status'],
                    'score' => $row['score'] !== null ? (float)$row['score'] : null,
                ];
            }
        }

        $rows = [];
        $totalMissing = 0;
        $incCount = 0;
        $drpCount = 0;
        $weightsUsedHeader = 0.0;
        $totalWeightsHeader = 0.0;

        // Track totals for footer averages
        $assessSums = [];
        $assessCounts = [];
        $assessHasScore = [];
        $compSums = [];
        $compCounts = [];
        $compHasEntry = [];
        $periodSum = 0.0;
        $periodCount = 0;
        $periodHasEntry = false;

        foreach ($components as $comp) {
            $totalWeightsHeader += (float)$comp['weight_percent'];
        }

        foreach ($students as $student) {
            $sid = (int)$student['id'];
            $studentScores = $scoresMap[$sid] ?? [];
            $hasAnyEntry = false;
            foreach ($studentScores as $entry) {
                $st = $entry['status'] ?? '';
                if ($st === 'excused' || ($st === 'scored' && $entry['score'] !== null)) {
                    $hasAnyEntry = true;
                    break;
                }
            }
            $computed = Grades::computePeriodGrade($components, $assessments, $studentScores);
            $spec = $specialStatuses[$sid] ?? null;
            $specialStatus = $spec ? $spec['special_status'] : 'NONE';
            $statusNote = $spec ? ($spec['note'] ?? '') : '';

            if ($specialStatus === 'INC') {
                $incCount++;
            } elseif ($specialStatus === 'DRP') {
                $drpCount++;
            }

            $transmuted = Grades::transmute(
                $computed['period_raw'],
                $scaleCfg['scale'],
                $scaleCfg['passing_mark'],
                $specialStatus !== 'NONE' ? $specialStatus : null
            );

            $totalMissing += $computed['missing_count'];
            if ($computed['weights_used'] > $weightsUsedHeader) {
                $weightsUsedHeader = $computed['weights_used'];
            }

            foreach ($assessments as $a) {
                $aid = (int)$a['id'];
                $entry = $studentScores[$aid] ?? null;
                if ($entry !== null && $entry['status'] === 'excused') {
                    continue;
                }
                if ($entry !== null && $entry['status'] === 'scored' && $entry['score'] !== null) {
                    $assessHasScore[$aid] = true;
                    $compHasEntry[(string)$a['component_id']] = true;
                    $periodHasEntry = true;
                }
                $assessSums[$aid] = ($assessSums[$aid] ?? 0.0) + ($entry !== null && $entry['score'] !== null ? (float)$entry['score'] : 0.0);
                $assessCounts[$aid] = ($assessCounts[$aid] ?? 0) + 1;
            }

            foreach ($components as $comp) {
                $cid = (string)$comp['id'];
                $cRes = $computed['components'][$cid] ?? null;
                if ($cRes !== null && $cRes['display'] !== null) {
                    if (!empty($cRes['excused_count'])) {
                        $compHasEntry[$cid] = true;
                        $periodHasEntry = true;
                    }
                    $compSums[$cid] = ($compSums[$cid] ?? 0.0) + $cRes['display'];
                    $compCounts[$cid] = ($compCounts[$cid] ?? 0) + 1;
                }
            }

            if ($computed['period_display'] !== null && $specialStatus === 'NONE') {
                $periodSum += $computed['period_display'];
                $periodCount++;
            }

            $rows[] = [
                'student' => $student,
                'scores' => $studentScores,
                'has_any_entry' => $hasAnyEntry,
                'computed' => $computed,
                'transmuted' => $transmuted,
                'special_status' => $specialStatus,
                'status_note' => $statusNote,
            ];
        }

        // If no students yet, determine weights_used from which components have assessments
        if ($students === []) {
            $compIdsWithAssess = [];
            foreach ($assessments as $a) {
                $compIdsWithAssess[(string)$a['component_id']] = true;
            }
            foreach ($components as $comp) {
                if (!empty($compIdsWithAssess[(string)$comp['id']])) {
                    $weightsUsedHeader += (float)$comp['weight_percent'];
                }
            }
        }

        $assessAvg = [];
        foreach ($assessments as $a) {
            $aid = (int)$a['id'];
            $assessAvg[$aid] = (!empty($assessCounts[$aid]) && !empty($assessHasScore[$aid]))
                ? round($assessSums[$aid] / $assessCounts[$aid], 2)
                : null;
        }
        $compAvg = [];
        foreach ($components as $comp) {
            $cid = (string)$comp['id'];
            $compAvg[$cid] = (!empty($compCounts[$cid]) && !empty($compHasEntry[$cid]))
                ? round($compSums[$cid] / $compCounts[$cid], 2)
                : null;
        }
        $periodAvg = ($periodCount > 0 && $periodHasEntry) ? round($periodSum / $periodCount, 2) : null;

        return [
            'components' => $components,
            'assessments' => $assessments,
            'rows' => $rows,
            'submission' => $submission,
            'scale' => $scaleCfg['scale'],
            'passing_mark' => $scaleCfg['passing_mark'],
            'weights_used' => round($weightsUsedHeader, 2),
            'total_weights' => round($totalWeightsHeader, 2),
            'total_missing' => $totalMissing,
            'inc_count' => $incCount,
            'drp_count' => $drpCount,
            'averages' => [
                'assessments' => $assessAvg,
                'components' => $compAvg,
                'period' => $periodAvg,
            ],
        ];
    }

    /**
     * Full term summary across all periods for a class section.
     */
    public static function computeClassSummaryData(PDO $pdo, array $class): array
    {
        $classId = (int)$class['id'];
        $periods = self::periodsForTerm($pdo, (int)$class['term_id']);
        $components = self::classComponents($pdo, $classId);
        $students = self::classStudents($pdo, $classId);
        $specialStatuses = self::classSpecialStatuses($pdo, $classId);
        $scaleCfg = self::scaleAndPassingMark($pdo);

        // Fetch all assessments & scores for this class once
        $stmtA = $pdo->prepare(
            'SELECT id, period_id, component_id, title, max_score FROM assessments WHERE class_section_id = ?'
        );
        $stmtA->execute([$classId]);
        $assessmentsByPeriod = [];
        foreach ($stmtA->fetchAll() as $a) {
            $assessmentsByPeriod[(int)$a['period_id']][] = $a;
        }

        $stmtS = $pdo->prepare(
            'SELECT ss.assessment_id, ss.student_id, ss.status, ss.score, a.period_id
             FROM student_scores ss
             INNER JOIN assessments a ON a.id = ss.assessment_id
             WHERE a.class_section_id = ?'
        );
        $stmtS->execute([$classId]);
        $scoresByPeriodStudent = [];
        foreach ($stmtS->fetchAll() as $row) {
            $scoresByPeriodStudent[(int)$row['period_id']][(int)$row['student_id']][(int)$row['assessment_id']] = [
                'status' => $row['status'],
                'score' => $row['score'] !== null ? (float)$row['score'] : null,
            ];
        }

        $periodInputs = [];
        $periodSubmissions = [];
        foreach ($periods as $p) {
            $pid = (int)$p['id'];
            $sub = self::periodSubmission($pdo, $classId, $pid);
            $periodSubmissions[$pid] = $sub;
            $periodInputs[] = [
                'id' => $pid,
                'name' => $p['name'],
                'weight_percent' => (float)$p['weight_percent'],
                'is_submitted' => $sub['is_submitted'],
            ];
        }

        $distribution = [];
        foreach ($scaleCfg['scale'] as $sRow) {
            $distribution[(string)$sRow['equivalent']] = 0;
        }

        $rows = [];
        $stats = [
            'total_students' => count($students),
            'average_final' => null,
            'passed' => 0,
            'failed' => 0,
            'inc' => 0,
            'drp' => 0,
            'pending' => 0,
        ];
        $finalSum = 0.0;
        $finalCount = 0;

        foreach ($students as $student) {
            $sid = (int)$student['id'];
            $periodRawGrades = [];
            $periodDisplays = [];

            foreach ($periods as $p) {
                $pid = (int)$p['id'];
                $pAssess = $assessmentsByPeriod[$pid] ?? [];
                $pScores = $scoresByPeriodStudent[$pid][$sid] ?? [];
                if ($pAssess === []) {
                    $periodRawGrades[$pid] = null;
                    $periodDisplays[$pid] = null;
                } else {
                    $hasAnyEntry = false;
                    foreach ($pScores as $entry) {
                        $st = $entry['status'] ?? '';
                        if ($st === 'excused' || ($st === 'scored' && $entry['score'] !== null)) {
                            $hasAnyEntry = true;
                            break;
                        }
                    }
                    $comp = Grades::computePeriodGrade($components, $pAssess, $pScores);
                    $periodRawGrades[$pid] = $comp['period_raw'];
                    $isPeriodSubmitted = !empty($periodSubmissions[$pid]['is_submitted']);
                    $periodDisplays[$pid] = (!$isPeriodSubmitted && !$hasAnyEntry) ? null : $comp['period_display'];
                }
            }

            $finalInfo = Grades::computeFinalGrade($periodInputs, $periodRawGrades);
            $spec = $specialStatuses[$sid] ?? null;
            $specialStatus = $spec ? $spec['special_status'] : 'NONE';
            $statusNote = $spec ? ($spec['note'] ?? '') : '';

            $transmuted = Grades::transmute(
                $finalInfo['final_raw'],
                $scaleCfg['scale'],
                $scaleCfg['passing_mark'],
                $specialStatus !== 'NONE' ? $specialStatus : null
            );

            if ($specialStatus === 'INC') {
                $stats['inc']++;
            } elseif ($specialStatus === 'DRP') {
                $stats['drp']++;
            } elseif ($transmuted['is_passed'] === true) {
                $stats['passed']++;
            } elseif ($transmuted['is_passed'] === false) {
                $stats['failed']++;
            } else {
                $stats['pending']++;
            }

            if ($finalInfo['final_display'] !== null && $specialStatus === 'NONE') {
                $finalSum += $finalInfo['final_display'];
                $finalCount++;
                $eq = $transmuted['equivalent'];
                if (array_key_exists($eq, $distribution)) {
                    $distribution[$eq]++;
                }
            }

            $rows[] = [
                'student' => $student,
                'periods' => $periodDisplays,
                'final' => $finalInfo,
                'transmuted' => $transmuted,
                'special_status' => $specialStatus,
                'status_note' => $statusNote,
            ];
        }

        $stats['average_final'] = $finalCount > 0 ? round($finalSum / $finalCount, 2) : null;
        $allPeriodsSubmitted = count($periodInputs) > 0;
        $submittedWeightTotal = 0.0;
        $totalWeightSum = 0.0;
        foreach ($periodInputs as $pi) {
            $totalWeightSum += (float)$pi['weight_percent'];
            if (!empty($pi['is_submitted'])) {
                $submittedWeightTotal += (float)$pi['weight_percent'];
            } else {
                $allPeriodsSubmitted = false;
            }
        }

        return [
            'periods' => $periodInputs,
            'submissions' => $periodSubmissions,
            'rows' => $rows,
            'stats' => $stats,
            'distribution' => $distribution,
            'scale' => $scaleCfg['scale'],
            'passing_mark' => $scaleCfg['passing_mark'],
            'all_periods_submitted' => $allPeriodsSubmitted,
            'submitted_weight' => round($submittedWeightTotal, 2),
            'total_weight' => round($totalWeightSum, 2),
        ];
    }

    /**
     * Student-only view: returns enrolled classes and ONLY submitted periods for each class.
     */
    public static function studentGradesOverview(PDO $pdo, int $studentId, int $termId): array
    {
        $periods = self::periodsForTerm($pdo, $termId);
        $scaleCfg = self::scaleAndPassingMark($pdo);

        $stmt = $pdo->prepare(
            'SELECT cs.*, u.first_name AS faculty_first, u.last_name AS faculty_last
             FROM class_enrollments ce
             INNER JOIN class_sections cs ON cs.id = ce.class_section_id
             INNER JOIN users u ON u.id = cs.faculty_id
             WHERE ce.student_id = ? AND cs.term_id = ?
             ORDER BY cs.subject_code, cs.section'
        );
        $stmt->execute([$studentId, $termId]);
        $classes = $stmt->fetchAll();

        $cards = [];
        foreach ($classes as $class) {
            $classId = (int)$class['id'];
            $components = self::classComponents($pdo, $classId);
            $specStmt = $pdo->prepare('SELECT special_status, note FROM student_class_statuses WHERE class_section_id = ? AND student_id = ? LIMIT 1');
            $specStmt->execute([$classId, $studentId]);
            $specRow = $specStmt->fetch();
            $specialStatus = $specRow ? $specRow['special_status'] : 'NONE';
            $statusNote = $specRow ? ($specRow['note'] ?? '') : '';

            $periodCards = [];
            $periodInputs = [];
            $periodRawGrades = [];
            $allPeriodsSubmitted = ($periods !== []);

            foreach ($periods as $p) {
                $pid = (int)$p['id'];
                $sub = self::periodSubmission($pdo, $classId, $pid);
                $isSubmitted = $sub['is_submitted'];

                if (!$isSubmitted) {
                    $allPeriodsSubmitted = false;
                }

                $periodInputs[] = [
                    'id' => $pid,
                    'weight_percent' => (float)$p['weight_percent'],
                    'is_submitted' => $isSubmitted,
                ];

                if (!$isSubmitted) {
                    $periodCards[] = [
                        'id' => $pid,
                        'name' => $p['name'],
                        'weight_percent' => (float)$p['weight_percent'],
                        'is_submitted' => false,
                        'percent' => null,
                        'equivalent' => null,
                        'remarks' => null,
                    ];
                    $periodRawGrades[$pid] = null;
                    continue;
                }

                $assessments = self::periodAssessments($pdo, $classId, $pid);
                $scoreStmt = $pdo->prepare(
                    'SELECT ss.assessment_id, ss.status, ss.score
                     FROM student_scores ss
                     INNER JOIN assessments a ON a.id = ss.assessment_id
                     WHERE a.class_section_id = ? AND a.period_id = ? AND ss.student_id = ?'
                );
                $scoreStmt->execute([$classId, $pid, $studentId]);
                $studentScores = [];
                foreach ($scoreStmt->fetchAll() as $s) {
                    $studentScores[(int)$s['assessment_id']] = [
                        'status' => $s['status'],
                        'score' => $s['score'] !== null ? (float)$s['score'] : null,
                    ];
                }

                $comp = Grades::computePeriodGrade($components, $assessments, $studentScores);
                $trans = Grades::transmute(
                    $comp['period_raw'],
                    $scaleCfg['scale'],
                    $scaleCfg['passing_mark'],
                    $specialStatus !== 'NONE' ? $specialStatus : null
                );
                $periodRawGrades[$pid] = $comp['period_raw'];

                $periodCards[] = [
                    'id' => $pid,
                    'name' => $p['name'],
                    'weight_percent' => (float)$p['weight_percent'],
                    'is_submitted' => true,
                    'percent' => $comp['period_display'],
                    'equivalent' => $trans['equivalent'],
                    'remarks' => $trans['remarks'],
                ];
            }

            $finalInfo = Grades::computeFinalGrade($periodInputs, $periodRawGrades);
            // Student view shows official final grade & remark only when ALL periods are submitted, or INC/DRP if set.
            $finalTrans = $allPeriodsSubmitted
                ? Grades::transmute($finalInfo['final_raw'], $scaleCfg['scale'], $scaleCfg['passing_mark'], $specialStatus !== 'NONE' ? $specialStatus : null)
                : ($specialStatus !== 'NONE'
                    ? Grades::transmute(null, $scaleCfg['scale'], $scaleCfg['passing_mark'], $specialStatus)
                    : null);

            $cards[] = [
                'class' => $class,
                'periods' => $periodCards,
                'all_periods_submitted' => $allPeriodsSubmitted,
                'final_info' => $finalInfo,
                'final_transmuted' => $finalTrans,
                'special_status' => $specialStatus,
                'status_note' => $statusNote,
            ];
        }

        return $cards;
    }

    /**
     * Student subject detail: own scores for submitted periods only.
     */
    public static function studentSubjectDetail(PDO $pdo, int $studentId, array $class): array
    {
        $classId = (int)$class['id'];
        $periods = self::periodsForTerm($pdo, (int)$class['term_id']);
        $components = self::classComponents($pdo, $classId);
        $scaleCfg = self::scaleAndPassingMark($pdo);

        $specStmt = $pdo->prepare('SELECT special_status, note FROM student_class_statuses WHERE class_section_id = ? AND student_id = ? LIMIT 1');
        $specStmt->execute([$classId, $studentId]);
        $specRow = $specStmt->fetch();
        $specialStatus = $specRow ? $specRow['special_status'] : 'NONE';
        $statusNote = $specRow ? ($specRow['note'] ?? '') : '';

        $periodDetails = [];
        $periodInputs = [];
        $periodRawGrades = [];
        $allPeriodsSubmitted = ($periods !== []);

        foreach ($periods as $p) {
            $pid = (int)$p['id'];
            $sub = self::periodSubmission($pdo, $classId, $pid);
            $isSubmitted = $sub['is_submitted'];
            if (!$isSubmitted) {
                $allPeriodsSubmitted = false;
            }

            $periodInputs[] = [
                'id' => $pid,
                'weight_percent' => (float)$p['weight_percent'],
                'is_submitted' => $isSubmitted,
            ];

            if (!$isSubmitted) {
                $periodDetails[] = [
                    'period' => $p,
                    'is_submitted' => false,
                    'components' => [],
                    'computed' => null,
                    'transmuted' => null,
                ];
                $periodRawGrades[$pid] = null;
                continue;
            }

            $assessments = self::periodAssessments($pdo, $classId, $pid);
            $scoreStmt = $pdo->prepare(
                'SELECT ss.assessment_id, ss.status, ss.score
                 FROM student_scores ss
                 INNER JOIN assessments a ON a.id = ss.assessment_id
                 WHERE a.class_section_id = ? AND a.period_id = ? AND ss.student_id = ?'
            );
            $scoreStmt->execute([$classId, $pid, $studentId]);
            $studentScores = [];
            foreach ($scoreStmt->fetchAll() as $s) {
                $studentScores[(int)$s['assessment_id']] = [
                    'status' => $s['status'],
                    'score' => $s['score'] !== null ? (float)$s['score'] : null,
                ];
            }

            $computed = Grades::computePeriodGrade($components, $assessments, $studentScores);
            $transmuted = Grades::transmute(
                $computed['period_raw'],
                $scaleCfg['scale'],
                $scaleCfg['passing_mark'],
                $specialStatus !== 'NONE' ? $specialStatus : null
            );
            $periodRawGrades[$pid] = $computed['period_raw'];

            $grouped = [];
            foreach ($components as $comp) {
                $cid = (int)$comp['id'];
                $compAssess = array_values(array_filter($assessments, fn($a) => (int)$a['component_id'] === $cid));
                $items = [];
                foreach ($compAssess as $a) {
                    $aid = (int)$a['id'];
                    $entry = $studentScores[$aid] ?? null;
                    $items[] = [
                        'title' => $a['title'],
                        'max_score' => (float)$a['max_score'],
                        'assessment_date' => $a['assessment_date'],
                        'status' => $entry ? $entry['status'] : 'missing',
                        'score' => $entry && $entry['score'] !== null ? (float)$entry['score'] : null,
                    ];
                }
                $grouped[] = [
                    'component' => $comp,
                    'summary' => $computed['components'][(string)$cid] ?? null,
                    'items' => $items,
                ];
            }

            $periodDetails[] = [
                'period' => $p,
                'is_submitted' => true,
                'submitted_at' => $sub['submitted_at'],
                'components' => $grouped,
                'computed' => $computed,
                'transmuted' => $transmuted,
            ];
        }

        $finalInfo = Grades::computeFinalGrade($periodInputs, $periodRawGrades);
        $finalTrans = $allPeriodsSubmitted
            ? Grades::transmute($finalInfo['final_raw'], $scaleCfg['scale'], $scaleCfg['passing_mark'], $specialStatus !== 'NONE' ? $specialStatus : null)
            : ($specialStatus !== 'NONE'
                ? Grades::transmute(null, $scaleCfg['scale'], $scaleCfg['passing_mark'], $specialStatus)
                : null);

        return [
            'periods' => $periodDetails,
            'all_periods_submitted' => $allPeriodsSubmitted,
            'final_info' => $finalInfo,
            'final_transmuted' => $finalTrans,
            'special_status' => $specialStatus,
            'status_note' => $statusNote,
        ];
    }
}
