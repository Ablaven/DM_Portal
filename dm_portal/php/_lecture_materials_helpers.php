<?php

declare(strict_types=1);

function dmportal_ensure_lecture_materials_table(PDO $pdo): void
{
    // Schema is managed via database/schema.sql (no runtime DDL).
}

function dmportal_get_material_by_id(PDO $pdo, int $materialId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT lm.*, d.full_name AS uploader_name'
        . ' FROM lecture_materials lm'
        . ' JOIN doctors d ON d.doctor_id = lm.doctor_id AND d.portal_id = lm.portal_id'
        . ' WHERE lm.material_id = :material_id AND lm.portal_id = :portal_id'
        . ' LIMIT 1'
    );
    $stmt->execute([':material_id' => $materialId, ':portal_id' => portal_id()]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row !== false ? $row : null;
}

function dmportal_is_doctor_assigned_to_course(PDO $pdo, int $doctorId, int $courseId): bool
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

function dmportal_get_course_folder_name(PDO $pdo, int $courseId): string
{
    $stmt = $pdo->prepare('SELECT course_name FROM courses WHERE course_id = :course_id AND portal_id = :portal_id LIMIT 1');
    $stmt->execute([':course_id' => $courseId, ':portal_id' => portal_id()]);
    $courseName = $stmt->fetchColumn();
    
    if ($courseName === false || trim((string)$courseName) === '') {
        return (string)$courseId;
    }
    
    $sanitized = trim((string)$courseName);
    $sanitized = preg_replace('/[^\p{L}\p{N}\s\-_]/u', '', $sanitized);
    $sanitized = preg_replace('/\s+/', '_', $sanitized);
    $sanitized = preg_replace('/_+/', '_', $sanitized);
    $sanitized = trim($sanitized, '_');
    
    if ($sanitized === '') {
        return (string)$courseId;
    }
    
    if (mb_strlen($sanitized) > 100) {
        $sanitized = mb_substr($sanitized, 0, 100);
    }
    
    return $sanitized;
}

function dmportal_lectures_storage_root(): string
{
    $code = function_exists('portal_code') && portal_code() !== '' ? portal_code() : 'dm';
    $root = defined('STORAGE_ROOT') ? STORAGE_ROOT : (dirname(__DIR__, 2) . '/storage');
    $dir = rtrim($root, '/\\') . '/' . $code . '/Lectures';
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    return realpath($dir) ?: $dir;
}

function dmportal_get_upload_dir(PDO $pdo, int $courseId): string
{
    $folderName = dmportal_get_course_folder_name($pdo, $courseId);
    $baseDir = dmportal_lectures_storage_root();
    return rtrim($baseDir, '/\\') . '/' . $folderName . '/';
}

function dmportal_ensure_upload_dir(PDO $pdo, int $courseId): bool
{
    $lecturesRoot = rtrim(dmportal_lectures_storage_root(), '/\\') . '/';
    $folderName   = dmportal_get_course_folder_name($pdo, $courseId);
    $courseDir    = $lecturesRoot . $folderName . '/';

    if (!is_dir($lecturesRoot) && !@mkdir($lecturesRoot, 0750, true)) {
        return false;
    }
    if (!is_dir($courseDir) && !@mkdir($courseDir, 0750, true)) {
        return false;
    }
    return true;
}

function dmportal_get_stored_file_path(PDO $pdo, int $courseId, string $storedFilename): string
{
    $safeName = basename($storedFilename);
    $root = rtrim(dmportal_lectures_storage_root(), '/\\');
    $path = dmportal_get_upload_dir($pdo, $courseId) . $safeName;
    $realDir = realpath(dirname($path));
    if ($realDir !== false) {
        $realRoot = realpath($root) ?: $root;
        if (!str_starts_with(strtolower($realDir), strtolower($realRoot))) {
            throw new RuntimeException('Path traversal rejected.');
        }
    }
    return $path;
}