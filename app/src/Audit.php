<?php
declare(strict_types=1);

final class Audit
{
    public static function log(PDO $pdo, array $actor, string $actionType, array $details = []): void
    {
        $stmt = $pdo->prepare(
            'INSERT INTO audit_log
             (actor_id, actor_name, actor_role, action_type, class_section_id, period_id, student_id, assessment_id, student_label, assessment_label, old_value, new_value, reason)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            isset($actor['id']) ? (int)$actor['id'] : null,
            trim(($actor['first_name'] ?? '') . ' ' . ($actor['last_name'] ?? '')) ?: 'System',
            (string)($actor['role'] ?? 'system'),
            $actionType,
            $details['class_section_id'] ?? null,
            $details['period_id'] ?? null,
            $details['student_id'] ?? null,
            $details['assessment_id'] ?? null,
            $details['student_label'] ?? null,
            $details['assessment_label'] ?? null,
            $details['old_value'] ?? null,
            $details['new_value'] ?? null,
            $details['reason'] ?? null,
        ]);
    }
}
