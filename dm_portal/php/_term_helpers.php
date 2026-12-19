<?php

declare(strict_types=1);

require_once __DIR__ . '/_schema.php';

function dmportal_ensure_terms_table(PDO $pdo): void
{
    // Schema is managed via database/schema.sql (no runtime DDL).
}

function dmportal_get_active_term_id(PDO $pdo, int $semester = 0, int $academicYearId = 0): int
{
    $pid = (function_exists('portal_id') && portal_id() > 0) ? portal_id() : 1;

    if ($academicYearId <= 0) {
        $academicYearId = dmportal_get_active_academic_year_id($pdo);
    }

    $sql = "SELECT term_id FROM terms WHERE portal_id = :portal_id AND status = 'active' AND academic_year_id = :academic_year_id";
    $params = [':portal_id' => $pid, ':academic_year_id' => $academicYearId];
    if ($semester > 0) {
        $sql .= ' AND semester = :semester';
        $params[':semester'] = $semester;
    }
    $sql .= ' ORDER BY term_id DESC LIMIT 1';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $termId = (int)($stmt->fetchColumn() ?: 0);

    if ($termId > 0) {
        return $termId;
    }

    if ($semester > 0) {
        $stmt = $pdo->prepare(
            "SELECT term_id
             FROM terms
             WHERE portal_id = :portal_id AND status = 'active' AND semester = :semester
             ORDER BY term_id DESC
             LIMIT 1"
        );
        $stmt->execute([':portal_id' => $pid, ':semester' => $semester]);
        $termId = (int)($stmt->fetchColumn() ?: 0);
        if ($termId > 0) {
            return $termId;
        }

        $stmt = $pdo->prepare(
            "SELECT term_id
             FROM terms
             WHERE portal_id = :portal_id AND semester = :semester
             ORDER BY term_id DESC
             LIMIT 1"
        );
        $stmt->execute([':portal_id' => $pid, ':semester' => $semester]);
        $termId = (int)($stmt->fetchColumn() ?: 0);
        if ($termId > 0) {
            return $termId;
        }
    }

    $stFb = $pdo->prepare('SELECT term_id FROM terms WHERE portal_id = :portal_id ORDER BY term_id ASC LIMIT 1');
    $stFb->execute([':portal_id' => $pid]);
    $fallback = (int)$stFb->fetchColumn();
    return $fallback > 0 ? $fallback : 1;
}

function dmportal_get_term_id_for_week(PDO $pdo, int $weekId): int
{
    $pid = (function_exists('portal_id') && portal_id() > 0) ? portal_id() : 1;
    $stmt = $pdo->prepare('SELECT term_id FROM weeks WHERE week_id = :week_id AND portal_id = :portal_id LIMIT 1');
    $stmt->execute([':week_id' => $weekId, ':portal_id' => $pid]);
    $termId = (int)($stmt->fetchColumn() ?: 0);
    return $termId > 0 ? $termId : dmportal_get_active_term_id($pdo);
}

function dmportal_set_active_term(PDO $pdo, int $termId): void
{
    $pid = (function_exists('portal_id') && portal_id() > 0) ? portal_id() : 1;
    $ownTransaction = !$pdo->inTransaction();
    if ($ownTransaction) {
        $pdo->beginTransaction();
    }
    try {
        $stmt = $pdo->prepare("UPDATE terms SET status='closed' WHERE portal_id = :portal_id AND status='active'");
        $stmt->execute([':portal_id' => $pid]);
        
        $stmt = $pdo->prepare("UPDATE terms SET status='active' WHERE term_id = :term_id AND portal_id = :portal_id");
        $stmt->execute([':term_id' => $termId, ':portal_id' => $pid]);
        
        if ($ownTransaction) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($ownTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function dmportal_get_term_id_from_request(PDO $pdo, array $source): int
{
    $termId = isset($source['term_id']) ? (int)$source['term_id'] : 0;
    if ($termId > 0) {
        $pid = function_exists('portal_id') ? (int)portal_id() : 0;
        $chk = $pdo->prepare('SELECT term_id FROM terms WHERE term_id = :tid AND (:pid = 0 OR portal_id = :pid2) LIMIT 1');
        $chk->execute([':tid' => $termId, ':pid' => $pid, ':pid2' => $pid]);
        if (!$chk->fetchColumn()) {
            if (PHP_SAPI !== 'cli' && function_exists('platform_json_error')) {
                platform_json_error(422, 'VALIDATION_FAILED', 'Invalid or unknown term_id for this portal.');
            }
            throw new InvalidArgumentException('Invalid or unknown term_id.');
        }
        return $termId;
    }
    $semester = isset($source['semester']) ? (int)$source['semester'] : 0;
    $yearId = isset($source['academic_year_id']) ? (int)$source['academic_year_id'] : 0;
    return dmportal_get_active_term_id($pdo, $semester, $yearId);
}

function dmportal_get_terms(PDO $pdo): array
{
    $pid = (function_exists('portal_id') && portal_id() > 0) ? portal_id() : 1;
    $stmt = $pdo->prepare(
        'SELECT t.term_id, t.academic_year_id, t.label, t.semester, t.status, t.start_date, t.end_date, t.created_at, ay.label AS academic_year_label'
        . ' FROM terms t'
        . ' JOIN academic_years ay ON ay.academic_year_id = t.academic_year_id AND ay.portal_id = t.portal_id'
        . ' WHERE t.portal_id = :portal_id'
        . ' ORDER BY t.term_id DESC'
    );
    $stmt->execute([':portal_id' => $pid]);
    return $stmt->fetchAll() ?: [];
}

function dmportal_create_term(PDO $pdo, string $label, int $semester, ?string $startDate, ?string $endDate): int
{
    $pid = (function_exists('portal_id') && portal_id() > 0) ? portal_id() : 1;

    if (!in_array($semester, [1, 2], true)) {
        throw new InvalidArgumentException('Semester must be 1 or 2.');
    }

    $stmt = $pdo->prepare('INSERT INTO terms (portal_id, academic_year_id, label, semester, status, start_date, end_date) VALUES (:portal_id, :academic_year_id, :label, :semester, :status, :start_date, :end_date)');
    $stmt->execute([
        ':portal_id' => $pid,
        ':academic_year_id' => dmportal_get_active_academic_year_id($pdo),
        ':label' => $label,
        ':semester' => $semester,
        ':status' => 'closed',
        ':start_date' => $startDate ?: null,
        ':end_date' => $endDate ?: null,
    ]);
    return (int)$pdo->lastInsertId();
}

function dmportal_reset_weeks_for_term(PDO $pdo, int $termId, ?string $startDate, bool $useTransaction = true): int
{
    $pid = (function_exists('portal_id') && portal_id() > 0) ? portal_id() : 1;
    if ($useTransaction) {
        $pdo->beginTransaction();
    }

    $pdo->prepare("UPDATE weeks SET status='closed', end_date = COALESCE(end_date, CURDATE()) WHERE portal_id = :portal_id AND term_id = :term_id AND status='active'")
        ->execute([':portal_id' => $pid, ':term_id' => $termId]);

    $label = 'Week 1';

    $stmt = $pdo->prepare('INSERT INTO weeks (portal_id, term_id, label, start_date, status, is_prep) VALUES (:portal_id, :term_id, :label, :start_date, :status, :is_prep)');
    $stmt->execute([
        ':portal_id' => $pid,
        ':term_id' => $termId,
        ':label' => $label,
        ':start_date' => $startDate ?: date('Y-m-d'),
        ':status' => 'active',
        ':is_prep' => 0,
    ]);

    if ($useTransaction) {
        $pdo->commit();
    }

    return (int)$pdo->lastInsertId();
}

function dmportal_get_active_academic_year_id(PDO $pdo): int
{
    $pid = (function_exists('portal_id') && portal_id() > 0) ? portal_id() : 1;
    $stmt = $pdo->prepare("SELECT academic_year_id FROM academic_years WHERE portal_id = :portal_id AND status = 'active' ORDER BY academic_year_id DESC LIMIT 1");
    $stmt->execute([':portal_id' => $pid]);
    $yearId = (int)($stmt->fetchColumn() ?: 0);
    if ($yearId > 0) {
        return $yearId;
    }
    $fb = $pdo->prepare('SELECT academic_year_id FROM academic_years WHERE portal_id = :portal_id ORDER BY academic_year_id ASC LIMIT 1');
    $fb->execute([':portal_id' => $pid]);
    return (int)($fb->fetchColumn() ?: 1);
}

function dmportal_get_or_create_term(PDO $pdo, int $academicYearId, int $semester, string $label, bool $activateIfMissing = true): int
{
    $pid = (function_exists('portal_id') && portal_id() > 0) ? portal_id() : 1;
    $stmt = $pdo->prepare('SELECT term_id FROM terms WHERE portal_id = :portal_id AND academic_year_id = :year_id AND semester = :semester LIMIT 1');
    $stmt->execute([':portal_id' => $pid, ':year_id' => $academicYearId, ':semester' => $semester]);
    $termId = (int)($stmt->fetchColumn() ?: 0);
    if ($termId > 0) {
        return $termId;
    }

    $stmt = $pdo->prepare(
        'INSERT INTO terms (portal_id, academic_year_id, label, semester, status) VALUES (:portal_id, :year_id, :label, :semester, :status)'
    );
    $stmt->execute([
        ':portal_id' => $pid,
        ':year_id' => $academicYearId,
        ':label' => $label,
        ':semester' => $semester,
        ':status' => $activateIfMissing ? 'active' : 'closed',
    ]);
    return (int)$pdo->lastInsertId();
}

function dmportal_close_academic_year(PDO $pdo, int $academicYearId): void
{
    $pid = (function_exists('portal_id') && portal_id() > 0) ? portal_id() : 1;
    $stmt = $pdo->prepare("UPDATE academic_years SET status='closed', end_date = COALESCE(end_date, CURDATE()) WHERE academic_year_id = :id AND portal_id = :portal_id");
    $stmt->execute([':id' => $academicYearId, ':portal_id' => $pid]);
}

function dmportal_create_next_academic_year(PDO $pdo, int $currentYearId): int
{
    $pid = (function_exists('portal_id') && portal_id() > 0) ? portal_id() : 1;
    $stmt = $pdo->prepare('SELECT label FROM academic_years WHERE academic_year_id = :id AND portal_id = :portal_id');
    $stmt->execute([':id' => $currentYearId, ':portal_id' => $pid]);
    $label = (string)($stmt->fetchColumn() ?: '');
    $nextLabel = dmportal_increment_academic_year_label($label);

    $stmt = $pdo->prepare('INSERT INTO academic_years (portal_id, label, status, start_date) VALUES (:portal_id, :label, :status, :start_date)');
    $stmt->execute([
        ':portal_id' => $pid,
        ':label' => $nextLabel,
        ':status' => 'active',
        ':start_date' => gmdate('Y-m-d'),
    ]);
    return (int)$pdo->lastInsertId();
}

function dmportal_increment_academic_year_label(string $label): string
{
    if (preg_match('/(\d{4})\s*[-\/]\s*(\d{4})/', $label, $m)) {
        $start = (int)$m[1] + 1;
        $end = (int)$m[2] + 1;
        return sprintf('%d-%d', $start, $end);
    }

    if (preg_match('/(\d{4})/', $label, $m)) {
        $start = (int)$m[1];
        return sprintf('%d-%d', $start + 1, $start + 2);
    }

    return 'Academic Year ' . gmdate('Y') . '-' . (gmdate('Y') + 1);
}

function dmportal_auto_advance_students(PDO $pdo): void
{
    $pid = (function_exists('portal_id') && portal_id() > 0) ? portal_id() : 1;
    $stmt = $pdo->prepare('SELECT MAX(year_level) FROM students WHERE portal_id = :portal_id');
    $stmt->execute([':portal_id' => $pid]);
    $maxYear = (int)($stmt->fetchColumn() ?: 3);

    $graduate = $pdo->prepare('UPDATE students SET year_level = 0, semester = 0 WHERE portal_id = :portal_id AND year_level >= :max_year');
    $graduate->execute([':portal_id' => $pid, ':max_year' => $maxYear]);

    $advance = $pdo->prepare('UPDATE students SET year_level = year_level + 1, semester = 1 WHERE portal_id = :portal_id AND year_level > 0 AND year_level < :max_year');
    $advance->execute([':portal_id' => $pid, ':max_year' => $maxYear]);
}

function dmportal_apply_student_actions(PDO $pdo, array $actions): void
{
    $pid = (function_exists('portal_id') && portal_id() > 0) ? portal_id() : 1;
    $advance = $actions['advance'] ?? [];
    $repeat = $actions['repeat'] ?? [];
    $graduate = $actions['graduate'] ?? [];

    foreach ($advance as $row) {
        $studentId = (int)($row['student_id'] ?? 0);
        $newLevel = (int)($row['year_level'] ?? 0);
        if ($studentId > 0 && $newLevel > 0) {
            $stmt = $pdo->prepare('UPDATE students SET year_level = :year_level, semester = 1 WHERE student_id = :student_id AND portal_id = :portal_id');
            $stmt->execute([':year_level' => $newLevel, ':student_id' => $studentId, ':portal_id' => $pid]);
        }
    }

    // "repeat" students stay at their current year_level - no DB change needed

    foreach ($graduate as $studentId) {
        $studentId = (int)$studentId;
        if ($studentId > 0) {
            $stmt = $pdo->prepare('UPDATE students SET year_level = 0, semester = 0 WHERE student_id = :student_id AND portal_id = :portal_id');
            $stmt->execute([':student_id' => $studentId, ':portal_id' => $pid]);
        }
    }
}

function dmportal_format_date_mdy(?string $isoDate): string
{
    $dt = dmportal_parse_iso_date_ymd($isoDate);
    if ($dt instanceof DateTimeImmutable) {
        return $dt->format('n/j/Y');
    }
    $s = trim((string)$isoDate);
    return $s;
}

function dmportal_parse_iso_date_ymd(?string $date): ?DateTimeImmutable
{
    $s = trim((string)$date);
    if ($s === '') {
        return null;
    }

    // Keep only YYYY-MM-DD part and parse strictly so malformed/non-ISO dates
    // do not get auto-reinterpreted into unexpected values.
    $ymd = substr($s, 0, 10);
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $ymd);
    if (!$dt) {
        return null;
    }
    if ($dt->format('Y-m-d') !== $ymd) {
        return null;
    }
    return $dt;
}

/**
 * Builds a display label like:
 *   Week 6 (3/12/2026 ~ 3/17/2026)
 * If end_date is missing, assumes a 7-day week starting at start_date.
 *
 * @param array<string, mixed>|null $wk
 */
function dmportal_week_label_with_range(?array $wk, int $fallbackWeekId = 0): string
{
    $label = $wk ? trim((string)($wk['label'] ?? '')) : '';
    if ($label === '' && $fallbackWeekId > 0) {
        $label = 'Week ' . $fallbackWeekId;
    }

    $startIso = $wk ? (string)($wk['start_date'] ?? '') : '';
    $endIso = $wk ? (string)($wk['end_date'] ?? '') : '';

    $startDt = dmportal_parse_iso_date_ymd($startIso);
    $endDt = dmportal_parse_iso_date_ymd($endIso);

    // If end date is missing/invalid/reversed, normalize to a 7-day range.
    if ($startDt instanceof DateTimeImmutable) {
        if (!$endDt || $endDt < $startDt) {
            $endDt = $startDt->modify('+6 days');
        }
    }

    $start = $startDt ? $startDt->format('n/j/Y') : dmportal_format_date_mdy($startIso);
    $end = $endDt ? $endDt->format('n/j/Y') : dmportal_format_date_mdy($endIso);

    if ($start !== '' && $end !== '') {
        return trim($label . ' (' . $start . ' ~ ' . $end . ')');
    }
    if ($start !== '') {
        return trim($label . ' (' . $start . ')');
    }
    return $label;
}

