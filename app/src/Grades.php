<?php
declare(strict_types=1);

final class Grades
{
    /**
     * @return array<int, array{min_score: float, max_score: float, equivalent: string}>
     */
    public static function defaultScale(): array
    {
        return [
            ['min_score' => 97.00, 'max_score' => 100.00, 'equivalent' => '1.00'],
            ['min_score' => 94.00, 'max_score' => 96.99,  'equivalent' => '1.25'],
            ['min_score' => 91.00, 'max_score' => 93.99,  'equivalent' => '1.50'],
            ['min_score' => 88.00, 'max_score' => 90.99,  'equivalent' => '1.75'],
            ['min_score' => 85.00, 'max_score' => 87.99,  'equivalent' => '2.00'],
            ['min_score' => 82.00, 'max_score' => 84.99,  'equivalent' => '2.25'],
            ['min_score' => 79.00, 'max_score' => 81.99,  'equivalent' => '2.50'],
            ['min_score' => 76.00, 'max_score' => 78.99,  'equivalent' => '2.75'],
            ['min_score' => 75.00, 'max_score' => 75.99,  'equivalent' => '3.00'],
            ['min_score' => 0.00,  'max_score' => 74.99,  'equivalent' => '5.00'],
        ];
    }

    /**
     * Validates a single raw cell entry against an assessment's max score.
     *
     * @return array{valid: bool, type: string, score: ?float, error: ?string}
     */
    public static function parseScoreInput(mixed $raw, float $maxScore): array
    {
        if ($maxScore <= 0) {
            return ['valid' => false, 'type' => 'invalid', 'score' => null, 'error' => 'Max score must be greater than 0.'];
        }

        if ($raw === null) {
            return ['valid' => true, 'type' => 'blank', 'score' => null, 'error' => null];
        }

        $trimmed = trim((string)$raw);
        if ($trimmed === '') {
            return ['valid' => true, 'type' => 'blank', 'score' => null, 'error' => null];
        }

        if (strcasecmp($trimmed, 'EX') === 0) {
            return ['valid' => true, 'type' => 'excused', 'score' => null, 'error' => null];
        }

        if (!preg_match('/^-?\d+(\.\d+)?$/', $trimmed)) {
            return ['valid' => false, 'type' => 'invalid', 'score' => null, 'error' => 'Enter a number, EX, or leave blank.'];
        }

        if (str_starts_with($trimmed, '-')) {
            return ['valid' => false, 'type' => 'invalid', 'score' => null, 'error' => 'Score cannot be negative.'];
        }

        if (!preg_match('/^\d+(\.\d{1,2})?$/', $trimmed)) {
            return ['valid' => false, 'type' => 'invalid', 'score' => null, 'error' => 'Score may have at most 2 decimal places.'];
        }

        $value = round((float)$trimmed, 2);
        $maxRounded = round($maxScore, 2);
        if ($value > $maxRounded) {
            return [
                'valid' => false,
                'type' => 'invalid',
                'score' => null,
                'error' => sprintf('Score cannot exceed max score (%s).', self::formatNumber($maxRounded)),
            ];
        }

        return ['valid' => true, 'type' => 'scored', 'score' => $value, 'error' => null];
    }

    /**
     * Computes one student's component percentages and period grade % from unrounded math.
     *
     * @param array<int, array{id: int|string, weight_percent: float|int|string}> $components
     * @param array<int, array{id: int|string, component_id: int|string, max_score: float|int|string}> $assessments
     * @param array<int|string, array{status: string, score?: float|int|string|null}> $scoresByAssessment
     * @return array{
     *   components: array<int|string, array{raw: ?float, display: ?float, missing_count: int, excused_count: int, assessment_count: int, total_score: float, total_max: float}>,
     *   weights_used: float,
     *   total_weights: float,
     *   missing_count: int,
     *   period_raw: ?float,
     *   period_display: ?float
     * }
     */
    public static function computePeriodGrade(array $components, array $assessments, array $scoresByAssessment): array
    {
        $assessmentsByComponent = [];
        foreach ($assessments as $assessment) {
            $compId = (string)$assessment['component_id'];
            $assessmentsByComponent[$compId][] = $assessment;
        }

        $componentResults = [];
        $weightsUsed = 0.0;
        $totalWeights = 0.0;
        $weightedSum = 0.0;
        $totalMissing = 0;

        foreach ($components as $component) {
            $compId = (string)$component['id'];
            $weight = (float)$component['weight_percent'];
            $totalWeights += $weight;

            $compAssessments = $assessmentsByComponent[$compId] ?? [];
            $sumScore = 0.0;
            $sumMax = 0.0;
            $missingCount = 0;
            $excusedCount = 0;

            foreach ($compAssessments as $assessment) {
                $assessId = (string)$assessment['id'];
                $maxScore = (float)$assessment['max_score'];
                $entry = $scoresByAssessment[$assessId] ?? null;

                if ($entry !== null && ($entry['status'] ?? '') === 'excused') {
                    $excusedCount++;
                    continue;
                }

                $sumMax += $maxScore;
                if ($entry === null || ($entry['status'] ?? '') === 'blank' || !isset($entry['score']) || $entry['score'] === '' || $entry['score'] === null) {
                    $missingCount++;
                    // Blank counts as 0 in the grade while keeping max_score in denominator.
                } else {
                    $sumScore += (float)$entry['score'];
                }
            }

            $totalMissing += $missingCount;

            if ($sumMax > 0.0) {
                $rawPct = ($sumScore / $sumMax) * 100.0;
                $weightsUsed += $weight;
                $weightedSum += $weight * $rawPct;
                $componentResults[$compId] = [
                    'raw' => $rawPct,
                    'display' => round($rawPct, 2),
                    'missing_count' => $missingCount,
                    'excused_count' => $excusedCount,
                    'assessment_count' => count($compAssessments),
                    'total_score' => $sumScore,
                    'total_max' => $sumMax,
                ];
            } else {
                $componentResults[$compId] = [
                    'raw' => null,
                    'display' => null,
                    'missing_count' => $missingCount,
                    'excused_count' => $excusedCount,
                    'assessment_count' => count($compAssessments),
                    'total_score' => 0.0,
                    'total_max' => 0.0,
                ];
            }
        }

        $periodRaw = $weightsUsed > 0.0 ? ($weightedSum / $weightsUsed) : null;
        $periodDisplay = $periodRaw !== null ? round($periodRaw, 2) : null;

        return [
            'components' => $componentResults,
            'weights_used' => round($weightsUsed, 2),
            'total_weights' => round($totalWeights, 2),
            'missing_count' => $totalMissing,
            'period_raw' => $periodRaw,
            'period_display' => $periodDisplay,
        ];
    }

    /**
     * Computes official final grade % across submitted periods only.
     *
     * @param array<int, array{id: int|string, weight_percent: float|int|string, is_submitted: bool}> $periods
     * @param array<int|string, ?float> $periodRawGrades Map of period_id => unrounded period_raw
     * @return array{final_raw: ?float, final_display: ?float, submitted_weight: float, total_weight: float, all_submitted: bool}
     */
    public static function computeFinalGrade(array $periods, array $periodRawGrades): array
    {
        $weightedSum = 0.0;
        $submittedWeight = 0.0;
        $totalWeight = 0.0;
        $allSubmitted = count($periods) > 0;

        foreach ($periods as $period) {
            $pid = (string)$period['id'];
            $weight = (float)$period['weight_percent'];
            $totalWeight += $weight;
            $isSubmitted = !empty($period['is_submitted']);
            if (!$isSubmitted) {
                $allSubmitted = false;
                continue;
            }
            $raw = $periodRawGrades[$pid] ?? null;
            if ($raw === null) {
                continue;
            }
            $submittedWeight += $weight;
            $weightedSum += $weight * $raw;
        }

        $finalRaw = $submittedWeight > 0.0 ? ($weightedSum / $submittedWeight) : null;
        $finalDisplay = $finalRaw !== null ? round($finalRaw, 2) : null;

        return [
            'final_raw' => $finalRaw,
            'final_display' => $finalDisplay,
            'submitted_weight' => round($submittedWeight, 2),
            'total_weight' => round($totalWeight, 2),
            'all_submitted' => $allSubmitted,
        ];
    }

    /**
     * Transmutes a numeric percentage (rounded to 2 decimals) or INC/DRP override.
     *
     * @param array<int, array{min_score: float|int|string, max_score: float|int|string, equivalent: string}> $scale
     * @return array{rounded_percent: ?float, equivalent: string, remarks: string, is_passed: ?bool}
     */
    public static function transmute(?float $rawPercent, array $scale, float $passingMark = 75.00, ?string $specialStatus = null): array
    {
        $status = strtoupper(trim((string)$specialStatus));
        if ($status === 'INC' || $status === 'DRP') {
            return [
                'rounded_percent' => $rawPercent !== null ? round($rawPercent, 2) : null,
                'equivalent' => $status,
                'remarks' => $status,
                'is_passed' => null,
            ];
        }

        if ($rawPercent === null) {
            return [
                'rounded_percent' => null,
                'equivalent' => '—',
                'remarks' => '—',
                'is_passed' => null,
            ];
        }

        $rounded = round($rawPercent, 2);
        $bp = (int)round($rounded * 100);
        $passingBp = (int)round($passingMark * 100);

        $equivalent = '5.00';
        foreach ($scale as $row) {
            $minBp = (int)round(((float)$row['min_score']) * 100);
            $maxBp = (int)round(((float)$row['max_score']) * 100);
            if ($bp >= $minBp && $bp <= $maxBp) {
                $equivalent = (string)$row['equivalent'];
                break;
            }
        }

        $isPassed = $bp >= $passingBp;

        return [
            'rounded_percent' => $rounded,
            'equivalent' => $equivalent,
            'remarks' => $isPassed ? 'Passed' : 'Failed',
            'is_passed' => $isPassed,
        ];
    }

    /**
     * Validates a transmutation scale covers 0.00..100.00 without gaps or overlaps.
     *
     * @param array<int, array{min_score: float|int|string, max_score: float|int|string, equivalent: string}> $rows
     * @return array{valid: bool, error: ?string, normalized: array<int, array{min_score: float, max_score: float, equivalent: string}>}
     */
    public static function validateScale(array $rows): array
    {
        if (count($rows) === 0) {
            return ['valid' => false, 'error' => 'At least one scale row is required.', 'normalized' => []];
        }

        $normalized = [];
        foreach ($rows as $idx => $row) {
            $min = round((float)($row['min_score'] ?? -1), 2);
            $max = round((float)($row['max_score'] ?? -1), 2);
            $eq = trim((string)($row['equivalent'] ?? ''));
            if ($eq === '') {
                return ['valid' => false, 'error' => 'Every row must have an equivalent grade.', 'normalized' => []];
            }
            if ($min < 0 || $max > 100 || $min > $max) {
                return ['valid' => false, 'error' => sprintf('Row %d has an invalid range (%.2f - %.2f).', $idx + 1, $min, $max), 'normalized' => []];
            }
            $normalized[] = [
                'min_bp' => (int)round($min * 100),
                'max_bp' => (int)round($max * 100),
                'min_score' => $min,
                'max_score' => $max,
                'equivalent' => $eq,
            ];
        }

        usort($normalized, fn($a, $b) => $a['min_bp'] <=> $b['min_bp']);

        if ($normalized[0]['min_bp'] !== 0) {
            return ['valid' => false, 'error' => 'Scale must start at 0.00.', 'normalized' => []];
        }

        $expectedNext = 0;
        foreach ($normalized as $item) {
            if ($item['min_bp'] < $expectedNext) {
                return ['valid' => false, 'error' => sprintf('Ranges overlap around %.2f.', $item['min_score']), 'normalized' => []];
            }
            if ($item['min_bp'] > $expectedNext) {
                return ['valid' => false, 'error' => sprintf('Gap in scale between %.2f and %.2f.', ($expectedNext - 1) / 100, $item['min_score']), 'normalized' => []];
            }
            $expectedNext = $item['max_bp'] + 1;
        }

        if ($expectedNext !== 10001) {
            return ['valid' => false, 'error' => 'Scale must end at 100.00.', 'normalized' => []];
        }

        // Return descending by min_score for clean display.
        usort($normalized, fn($a, $b) => $b['min_bp'] <=> $a['min_bp']);
        $clean = array_map(fn($r) => [
            'min_score' => $r['min_score'],
            'max_score' => $r['max_score'],
            'equivalent' => $r['equivalent'],
        ], $normalized);

        return ['valid' => true, 'error' => null, 'normalized' => $clean];
    }

    public static function formatNumber(float $value): string
    {
        $formatted = number_format($value, 2, '.', '');
        return rtrim(rtrim($formatted, '0'), '.');
    }
}
