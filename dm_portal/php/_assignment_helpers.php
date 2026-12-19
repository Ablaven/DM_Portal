<?php

declare(strict_types=1);

/**
 * Assignment system helper functions
 * Handles database tables, folder management, permissions, and validation
 */

// ─────────────────────────────────────────────────────────────────────────────
// TABLE CREATION
// ─────────────────────────────────────────────────────────────────────────────

function dmportal_ensure_assignments_table(PDO $pdo): void
{
    // Schema is managed via database/schema.sql (no runtime DDL).
}

function dmportal_ensure_assignment_submissions_table(PDO $pdo): void
{
    // Schema is managed via database/schema.sql (no runtime DDL).
}

// ─────────────────────────────────────────────────────────────────────────────
// QUERY HELPERS
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Get assignment by ID with course and doctor details
 */
function dmportal_get_assignment_by_id(PDO $pdo, int $assignmentId): ?array
{
    $pid = portal_id();
    $stmt = $pdo->prepare(
        'SELECT a.*, c.course_name, c.subject_code, d.full_name AS doctor_name'
        . ' FROM assignments a'
        . ' JOIN courses c ON c.course_id = a.course_id AND c.portal_id = a.portal_id'
        . ' JOIN doctors d ON d.doctor_id = a.doctor_id AND d.portal_id = a.portal_id'
        . ' WHERE a.assignment_id = :assignment_id AND a.portal_id = :portal_id'
        . ' LIMIT 1'
    );
    $stmt->execute([':assignment_id' => $assignmentId, ':portal_id' => $pid]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row !== false ? $row : null;
}

/**
 * Get submission by ID
 */
function dmportal_get_submission_by_id(PDO $pdo, int $submissionId): ?array
{
    $pid = portal_id();
    $stmt = $pdo->prepare(
        'SELECT sub.*, s.full_name AS student_name, a.assignment_id, a.course_id'
        . ' FROM assignment_submissions sub'
        . ' JOIN students s ON s.student_id = sub.student_id AND s.portal_id = sub.portal_id'
        . ' JOIN assignments a ON a.assignment_id = sub.assignment_id AND a.portal_id = sub.portal_id'
        . ' WHERE sub.submission_id = :submission_id AND sub.portal_id = :portal_id'
        . ' LIMIT 1'
    );
    $stmt->execute([':submission_id' => $submissionId, ':portal_id' => $pid]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row !== false ? $row : null;
}

/**
 * Check if a doctor is assigned to a course
 */
function dmportal_is_doctor_assigned_to_course_assignment(PDO $pdo, int $doctorId, int $courseId): bool
{
    $pid = portal_id();
    $stmt = $pdo->prepare(
        'SELECT 1 FROM course_doctors'
        . ' WHERE doctor_id = :doctor_id AND course_id = :course_id AND portal_id = :portal_id'
        . ' LIMIT 1'
    );
    $stmt->execute([':doctor_id' => $doctorId, ':course_id' => $courseId, ':portal_id' => $pid]);
    if ($stmt->fetchColumn() !== false) {
        return true;
    }

    $stmt2 = $pdo->prepare(
        'SELECT 1 FROM courses'
        . ' WHERE course_id = :course_id AND doctor_id = :doctor_id AND portal_id = :portal_id'
        . ' LIMIT 1'
    );
    $stmt2->execute([':course_id' => $courseId, ':doctor_id' => $doctorId, ':portal_id' => $pid]);
    return $stmt2->fetchColumn() !== false;
}

/**
 * Check if a student is enrolled in a course
 */
function dmportal_is_student_enrolled_in_course(PDO $pdo, int $studentId, int $courseId): bool
{
    $pid = portal_id();
    $stmt = $pdo->prepare(
        'SELECT s.program, s.year_level, s.semester'
        . ' FROM students s'
        . ' WHERE s.student_id = :student_id AND s.portal_id = :portal_id'
        . ' LIMIT 1'
    );
    $stmt->execute([':student_id' => $studentId, ':portal_id' => $pid]);
    $student = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$student) {
        return false;
    }

    $stmt2 = $pdo->prepare(
        'SELECT 1 FROM courses'
        . ' WHERE course_id = :course_id AND portal_id = :portal_id'
        . ' AND program = :program'
        . ' AND year_level = :year_level'
        . ' AND semester = :semester'
        . ' LIMIT 1'
    );
    $stmt2->execute([
        ':course_id' => $courseId,
        ':portal_id' => $pid,
        ':program' => $student['program'],
        ':year_level' => $student['year_level'],
        ':semester' => $student['semester'],
    ]);
    
    return $stmt2->fetchColumn() !== false;
}

/**
 * Check if assignment deadline has passed
 */
function dmportal_is_assignment_deadline_passed(PDO $pdo, int $assignmentId): bool
{
    $stmt = $pdo->prepare(
        'SELECT deadline FROM assignments WHERE assignment_id = :assignment_id AND portal_id = :portal_id LIMIT 1'
    );
    $stmt->execute([':assignment_id' => $assignmentId, ':portal_id' => portal_id()]);
    $deadline = $stmt->fetchColumn();
    
    if ($deadline === false) {
        return true; // Assignment not found, treat as expired
    }
    
    return strtotime($deadline) < time();
}

/**
 * Get student's existing submissions for an assignment
 */
function dmportal_get_student_submissions(PDO $pdo, int $assignmentId, int $studentId): array
{
    $stmt = $pdo->prepare(
        'SELECT * FROM assignment_submissions'
        . ' WHERE assignment_id = :assignment_id AND student_id = :student_id AND portal_id = :portal_id'
        . ' ORDER BY submitted_at DESC'
    );
    $stmt->execute([':assignment_id' => $assignmentId, ':student_id' => $studentId, ':portal_id' => portal_id()]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Count student submissions for an assignment
 */
function dmportal_count_student_submissions(PDO $pdo, int $assignmentId, int $studentId): int
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM assignment_submissions'
        . ' WHERE assignment_id = :assignment_id AND student_id = :student_id AND portal_id = :portal_id'
    );
    $stmt->execute([':assignment_id' => $assignmentId, ':student_id' => $studentId, ':portal_id' => portal_id()]);
    return (int)$stmt->fetchColumn();
}

// ─────────────────────────────────────────────────────────────────────────────
// FOLDER MANAGEMENT
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Get sanitized assignment folder name
 */
function dmportal_get_assignment_folder_name(PDO $pdo, int $assignmentId): string
{
    $stmt = $pdo->prepare('SELECT title FROM assignments WHERE assignment_id = :assignment_id AND portal_id = :portal_id LIMIT 1');
    $stmt->execute([':assignment_id' => $assignmentId, ':portal_id' => portal_id()]);
    $title = $stmt->fetchColumn();
    
    if ($title === false || trim((string)$title) === '') {
        return 'assignment_' . $assignmentId;
    }
    
    $sanitized = trim((string)$title);
    $sanitized = preg_replace('/[^\p{L}\p{N}\s\-_]/u', '', $sanitized);
    $sanitized = preg_replace('/\s+/', '_', $sanitized);
    $sanitized = preg_replace('/_+/', '_', $sanitized);
    $sanitized = trim($sanitized, '_');
    
    if ($sanitized === '') {
        return 'assignment_' . $assignmentId;
    }
    
    if (mb_strlen($sanitized) > 100) {
        $sanitized = mb_substr($sanitized, 0, 100);
    }
    
    return $sanitized . '_' . $assignmentId;
}

function dmportal_assignments_storage_root(): string
{
    $code = function_exists('portal_code') && portal_code() !== '' ? portal_code() : 'dm';
    $root = defined('STORAGE_ROOT') ? STORAGE_ROOT : (dirname(__DIR__, 2) . '/storage');
    $dir = rtrim($root, '/\\') . '/' . $code . '/Assignments';
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    return realpath($dir) ?: $dir;
}

/**
 * Get assignment upload directory path
 */
function dmportal_get_assignment_upload_dir(PDO $pdo, int $assignmentId): string
{
    $folderName = dmportal_get_assignment_folder_name($pdo, $assignmentId);
    $baseDir = dmportal_assignments_storage_root();
    return rtrim($baseDir, '/\\') . '/' . $folderName . '/';
}

/**
 * Ensure assignment upload directory exists
 */
function dmportal_ensure_assignment_upload_dir(PDO $pdo, int $assignmentId): bool
{
    $assignmentsRoot = rtrim(dmportal_assignments_storage_root(), '/\\') . '/';
    $folderName = dmportal_get_assignment_folder_name($pdo, $assignmentId);
    $assignmentDir = $assignmentsRoot . $folderName . '/';

    if (!is_dir($assignmentsRoot) && !@mkdir($assignmentsRoot, 0750, true)) {
        return false;
    }
    if (!is_dir($assignmentDir) && !@mkdir($assignmentDir, 0750, true)) {
        return false;
    }
    return true;
}

/**
 * Get stored file path for a submission
 */
function dmportal_get_assignment_stored_file_path(PDO $pdo, int $assignmentId, string $storedFilename): string
{
    $safeName = basename($storedFilename);
    $root = rtrim(dmportal_assignments_storage_root(), '/\\');
    $path = dmportal_get_assignment_upload_dir($pdo, $assignmentId) . $safeName;
    $realDir = realpath(dirname($path));
    if ($realDir !== false) {
        $realRoot = realpath($root) ?: $root;
        if (!str_starts_with(strtolower($realDir), strtolower($realRoot))) {
            throw new RuntimeException('Path traversal rejected.');
        }
    }
    return $path;
}

/**
 * Delete physical file for a submission
 */
function dmportal_delete_assignment_submission_file(PDO $pdo, array $submission): bool
{
    $assignmentId = (int)$submission['assignment_id'];
    $storedFilename = (string)$submission['stored_filename'];
    $filePath = dmportal_get_assignment_stored_file_path($pdo, $assignmentId, $storedFilename);
    
    if (file_exists($filePath)) {
        return @unlink($filePath);
    }
    
    return true; // File doesn't exist, consider it deleted
}
