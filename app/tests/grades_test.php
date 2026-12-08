<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Grades.php';

$passed = 0;
$failed = 0;

function check(string $name, bool $condition, string $detail = ''): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "PASS: $name\n";
    } else {
        $failed++;
        echo "FAIL: $name" . ($detail !== '' ? " ($detail)" : '') . "\n";
    }
}

$scale = Grades::defaultScale();
$defaultComponents = [
    ['id' => 1, 'weight_percent' => 20],
    ['id' => 2, 'weight_percent' => 25],
    ['id' => 3, 'weight_percent' => 40],
    ['id' => 4, 'weight_percent' => 10],
    ['id' => 5, 'weight_percent' => 5],
];

// 1. Normal computation with all 5 components present
$assessments1 = [
    ['id' => 10, 'component_id' => 1, 'max_score' => 25], // 20/25 = 80%
    ['id' => 11, 'component_id' => 1, 'max_score' => 25], // 25/25 = 100% => comp1 = 45/50 = 90%
    ['id' => 12, 'component_id' => 2, 'max_score' => 50], // 45/50 = 90%
    ['id' => 13, 'component_id' => 3, 'max_score' => 100], // 85/100 = 85%
    ['id' => 14, 'component_id' => 4, 'max_score' => 10], // 10/10 = 100%
    ['id' => 15, 'component_id' => 5, 'max_score' => 10], // 8/10 = 80%
];
$scores1 = [
    10 => ['status' => 'scored', 'score' => 20],
    11 => ['status' => 'scored', 'score' => 25],
    12 => ['status' => 'scored', 'score' => 45],
    13 => ['status' => 'scored', 'score' => 85],
    14 => ['status' => 'scored', 'score' => 10],
    15 => ['status' => 'scored', 'score' => 8],
];
// Expected: 0.20*90 + 0.25*90 + 0.40*85 + 0.10*100 + 0.05*80 = 18 + 22.5 + 34 + 10 + 4 = 88.50
$res1 = Grades::computePeriodGrade($defaultComponents, $assessments1, $scores1);
check('Normal period grade', abs(($res1['period_display'] ?? 0) - 88.50) < 0.001 && $res1['weights_used'] === 100.0 && $res1['missing_count'] === 0);

// 2. All-EX component excluded and remaining weights scaled up
$scores2 = $scores1;
$scores2[14] = ['status' => 'excused', 'score' => null]; // Attendance (10%) is all-EX
// Remaining weights: 20 + 25 + 40 + 5 = 90. Weighted sum = 18 + 22.5 + 34 + 4 = 78.5. 78.5 / 90 * 100 = 87.2222...
$res2 = Grades::computePeriodGrade($defaultComponents, $assessments1, $scores2);
check(
    'All-EX component excluded and scaled',
    $res2['components']['4']['raw'] === null &&
    $res2['weights_used'] === 90.0 &&
    abs(($res2['period_display'] ?? 0) - 87.22) < 0.001
);

// 3. Blanks count as 0 and increment missing count
$scores3 = $scores1;
unset($scores3[15]); // Recitation blank (0/10 = 0%)
// Expected: 18 + 22.5 + 34 + 10 + 0 = 84.50
$res3 = Grades::computePeriodGrade($defaultComponents, $assessments1, $scores3);
check(
    'Blanks count as 0 and tracked in missing_count',
    $res3['missing_count'] === 1 &&
    $res3['components']['5']['display'] === 0.0 &&
    abs(($res3['period_display'] ?? 0) - 84.50) < 0.001
);

// 4. Missing component scaling (only Quizzes 20% and Major Exam 40% have assessments -> Weights used: 60 of 100)
$assessments4 = [
    ['id' => 20, 'component_id' => 1, 'max_score' => 20], // 18/20 = 90%
    ['id' => 21, 'component_id' => 3, 'max_score' => 100], // 75/100 = 75%
];
$scores4 = [
    20 => ['status' => 'scored', 'score' => 18],
    21 => ['status' => 'scored', 'score' => 75],
];
// (20*90 + 40*75) / 60 = (1800 + 3000) / 60 = 80.00
$res4 = Grades::computePeriodGrade($defaultComponents, $assessments4, $scores4);
check(
    'Missing component scaling (60 of 100)',
    $res4['weights_used'] === 60.0 &&
    abs(($res4['period_display'] ?? 0) - 80.00) < 0.001
);

// 5. Boundary values: 74.99, 75.00, 96.99, 97.00
$b7499 = Grades::transmute(74.99, $scale, 75.00);
$b7500 = Grades::transmute(75.00, $scale, 75.00);
$b9699 = Grades::transmute(96.99, $scale, 75.00);
$b9700 = Grades::transmute(97.00, $scale, 75.00);
check('Boundary 74.99 -> 5.00 Failed', $b7499['equivalent'] === '5.00' && $b7499['remarks'] === 'Failed');
check('Boundary 75.00 -> 3.00 Passed', $b7500['equivalent'] === '3.00' && $b7500['remarks'] === 'Passed');
check('Boundary 96.99 -> 1.25 Passed', $b9699['equivalent'] === '1.25' && $b9699['remarks'] === 'Passed');
check('Boundary 97.00 -> 1.00 Passed', $b9700['equivalent'] === '1.00' && $b9700['remarks'] === 'Passed');

// 6. INC / DRP override
$inc = Grades::transmute(88.50, $scale, 75.00, 'INC');
$drp = Grades::transmute(62.00, $scale, 75.00, 'DRP');
check('INC override replaces equivalent and remarks', $inc['equivalent'] === 'INC' && $inc['remarks'] === 'INC');
check('DRP override replaces equivalent and remarks', $drp['equivalent'] === 'DRP' && $drp['remarks'] === 'DRP');

// 7. Unrounded intermediate precision vs final rounding
// Suppose component A (weight 50%) = 1/3 * 100 = 33.333333...%
// Component B (weight 50%) = 2/3 * 100 = 66.666666...%
// Unrounded average = 50.00%. (If rounded early: (33.33 + 66.67)/2 = 50, try 1/6=16.6666 and 1/6=16.6666 -> 16.67+16.67)/2=16.67 vs 16.6666->16.67; try 1/3*100=33.3333 (wt 30) + 1/3*100=33.3333 (wt 70)? Wait: 2/3*100 = 66.6666... at wt 50, 2/3*100 = 66.6666... at wt 50; try 74.994 -> 74.99 vs 74.996 -> 75.00!)
$assessments7 = [
    ['id' => 30, 'component_id' => 1, 'max_score' => 3], // 2/3 = 66.6666...% (wt 20)
    ['id' => 31, 'component_id' => 2, 'max_score' => 3], // 2/3 = 66.6666...% (wt 25)
    ['id' => 32, 'component_id' => 3, 'max_score' => 3], // 2/3 = 66.6666...% (wt 40)
    ['id' => 33, 'component_id' => 4, 'max_score' => 3], // 2/3 = 66.6666...% (wt 10)
    ['id' => 34, 'component_id' => 5, 'max_score' => 3], // 2/3 = 66.6666...% (wt 5)
];
$scores7 = [
    30 => ['status' => 'scored', 'score' => 2],
    31 => ['status' => 'scored', 'score' => 2],
    32 => ['status' => 'scored', 'score' => 2],
    33 => ['status' => 'scored', 'score' => 2],
    34 => ['status' => 'scored', 'score' => 2],
];
$res7 = Grades::computePeriodGrade($defaultComponents, $assessments7, $scores7);
// With unrounded intermediate: sum = 100 * 66.6666666... / 100 = 66.666666... -> displays 66.67
// Now test final grade across 3 periods using unrounded period_raw:
// Prelim (30%): 74.996 (raw) -> would round to 75.00 if rounded early, or 83.3333 * 0.3 + 83.3333 * 0.3 + 83.3333 * 0.4
$periods = [
    ['id' => 1, 'weight_percent' => 30, 'is_submitted' => true],
    ['id' => 2, 'weight_percent' => 30, 'is_submitted' => true],
    ['id' => 3, 'weight_percent' => 40, 'is_submitted' => false],
];
$finalPartial = Grades::computeFinalGrade($periods, [1 => 80.0, 2 => 90.0, 3 => 100.0]);
// Only Prelim + Midterm submitted (60 weight): (30*80 + 30*90)/60 = 85.00; Finals (40%) ignored!
check(
    'Final grade excludes unsubmitted periods and keeps rounding at final',
    abs(($res7['period_display'] ?? 0) - 66.67) < 0.001 &&
    $finalPartial['submitted_weight'] === 60.0 &&
    $finalPartial['all_submitted'] === false &&
    abs(($finalPartial['final_display'] ?? 0) - 85.00) < 0.001
);

// 8. Boundary rounding at transmutation (74.994 vs 74.996)
$rLow = Grades::transmute(74.994, $scale, 75.00);
$rHigh = Grades::transmute(74.996, $scale, 75.00);
check('Rounding 74.994 -> 74.99 (5.00)', $rLow['rounded_percent'] === 74.99 && $rLow['equivalent'] === '5.00');
check('Rounding 74.996 -> 75.00 (3.00)', $rHigh['rounded_percent'] === 75.00 && $rHigh['equivalent'] === '3.00');

// 9. Input validation & scale validation
$inValid = Grades::parseScoreInput('ex', 50);
$inOver = Grades::parseScoreInput('50.01', 50);
$inNeg = Grades::parseScoreInput('-1', 50);
$inDec = Grades::parseScoreInput('12.345', 50);
$inText = Grades::parseScoreInput('abc', 50);
check('Score input EX valid', $inValid['valid'] && $inValid['type'] === 'excused');
check('Score input > max rejected', !$inOver['valid']);
check('Score input negative rejected', !$inNeg['valid']);
check('Score input >2 decimals rejected', !$inDec['valid']);
check('Score input text rejected', !$inText['valid']);

$scaleValid = Grades::validateScale($scale);
$scaleGap = Grades::validateScale([
    ['min_score' => 76.00, 'max_score' => 100.00, 'equivalent' => '1.00'],
    ['min_score' => 0.00, 'max_score' => 74.99, 'equivalent' => '5.00'],
]);
check('Default scale passes validation', $scaleValid['valid']);
check('Scale with gap rejected', !$scaleGap['valid']);

echo "\nSummary: $passed passed, $failed failed.\n";
exit($failed > 0 ? 1 : 0);
