<?php

declare(strict_types=1);

if (!defined('PLATFORM_ENTRY')) {
    http_response_code(403);
    exit('Forbidden');
}

function platform_normalize_portal_code(string $raw): string
{
    $code = strtolower(trim($raw));
    $code = preg_replace('/[^a-z0-9_]+/', '_', $code) ?? '';
    $code = trim($code, '_');
    if (str_ends_with($code, '_portal')) {
        $code = substr($code, 0, -7);
        $code = trim($code, '_');
    }
    return $code;
}

function platform_copy_dir_recursive(string $src, string $dst): void
{
    if (!is_dir($dst) && !mkdir($dst, 0750, true) && !is_dir($dst)) {
        throw new RuntimeException("Failed to create directory: {$dst}");
    }
    $items = scandir($src);
    if ($items === false) {
        throw new RuntimeException("Failed to read directory: {$src}");
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..' || $item === '.git') {
            continue;
        }
        $srcPath = $src . DIRECTORY_SEPARATOR . $item;
        $dstPath = $dst . DIRECTORY_SEPARATOR . $item;
        if (is_dir($srcPath)) {
            platform_copy_dir_recursive($srcPath, $dstPath);
        } elseif (!copy($srcPath, $dstPath)) {
            throw new RuntimeException("Failed to copy {$srcPath} to {$dstPath}");
        }
    }
}

function platform_remove_dir_recursive(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = scandir($dir);
    if ($items === false) {
        return;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path) && !is_link($path)) {
            platform_remove_dir_recursive($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

function platform_validate_portal_code(string $rawCode): string
{
    $code = platform_normalize_portal_code($rawCode);
    if ($code === '' || !preg_match('/^[a-z][a-z0-9_]{1,30}$/', $code)) {
        throw new InvalidArgumentException('Portal code must start with a letter and contain 2-31 lowercase letters, numbers, or underscores.');
    }

    $reserved = ['core', 'admin', 'php', 'js', 'css', 'config', 'database', 'scripts', 'storage', 'docs', 'tests', 'root'];
    if (in_array($code, $reserved, true)) {
        throw new InvalidArgumentException("Portal code '{$code}' is reserved.");
    }

    return $code;
}

/**
 * Provisions a new portal row, academic year, terms, evaluation categories,
 * portal folder (cloned from template portal), portal.json, and storage folders.
 *
 * @return array{portal_id:int,portal_code:string,portal_name:string,folder:string,entry:string,academic_year:string,url:string}
 */
function platform_provision_portal(
    PDO $pdo,
    string $rawCode,
    string $rawName,
    string $rawYearLabel = '2026-2027',
    string $fromRel = 'dm_portal'
): array {
    $code = platform_validate_portal_code($rawCode);
    $name = trim($rawName);
    $yearLabel = trim($rawYearLabel);

    if ($name === '' || mb_strlen($name) > 120) {
        throw new InvalidArgumentException('Portal name is required (max 120 characters).');
    }

    if ($yearLabel === '' || strlen($yearLabel) > 50) {
        throw new InvalidArgumentException('Academic year label is required (max 50 characters).');
    }

    $fromClean = trim(str_replace('\\', '/', $fromRel), '/');
    if ($fromClean === '' || str_contains($fromClean, '..') || str_contains($fromClean, '/')) {
        throw new InvalidArgumentException('Invalid template portal folder.');
    }

    $fromDir = PLATFORM_ROOT . '/' . $fromClean;
    if ((!is_dir($fromDir) || !is_file($fromDir . '/portal.json')) && $fromClean === 'dm_portal') {
        $wasPausedLookup = $pdo instanceof PortalPDO;
        if ($wasPausedLookup) {
            $pdo->setGuardPaused(true);
        }
        try {
            $firstCode = (string)($pdo->query('SELECT portal_code FROM portals ORDER BY portal_id ASC LIMIT 1')->fetchColumn() ?: '');
            if ($firstCode !== '' && is_file(PLATFORM_ROOT . '/' . $firstCode . '_portal/portal.json')) {
                $fromClean = $firstCode . '_portal';
                $fromDir = PLATFORM_ROOT . '/' . $fromClean;
            }
        } finally {
            if ($wasPausedLookup) {
                $pdo->setGuardPaused(false);
            }
        }
    }
    if (!is_dir($fromDir) || !is_file($fromDir . '/portal.json')) {
        throw new RuntimeException("Template portal folder '{$fromClean}' not found or missing portal.json.");
    }

    $targetFolderName = $code . '_portal';
    $targetDir = PLATFORM_ROOT . '/' . $targetFolderName;
    if (file_exists($targetDir)) {
        throw new OverflowException("Portal folder '{$targetFolderName}/' already exists.");
    }

    $wasPaused = false;
    if ($pdo instanceof PortalPDO) {
        $pdo->setGuardPaused(true);
        $wasPaused = true;
    }

    $createdDir = false;
    $createdStorage = false;
    $ownTx = !$pdo->inTransaction();

    try {
        $chk = $pdo->prepare('SELECT portal_id FROM portals WHERE portal_code = :code LIMIT 1');
        $chk->execute([':code' => $code]);
        if ($chk->fetchColumn()) {
            throw new OverflowException("Portal code '{$code}' already exists.");
        }

        if ($ownTx) {
            $pdo->beginTransaction();
        }

        $insPortal = $pdo->prepare('INSERT INTO portals (portal_code, portal_name, is_active) VALUES (:code, :name, 1)');
        $insPortal->execute([':code' => $code, ':name' => $name]);
        $newPortalId = (int)$pdo->lastInsertId();

        $insYear = $pdo->prepare("INSERT INTO academic_years (portal_id, label, status) VALUES (:pid, :label, 'active')");
        $insYear->execute([':pid' => $newPortalId, ':label' => $yearLabel]);
        $newYearId = (int)$pdo->lastInsertId();

        $insTerm = $pdo->prepare(
            'INSERT INTO terms (portal_id, academic_year_id, label, semester, status) VALUES (:pid, :ay, :label, :sem, :status)'
        );
        $insTerm->execute([':pid' => $newPortalId, ':ay' => $newYearId, ':label' => 'Semester 1', ':sem' => 1, ':status' => 'closed']);
        $insTerm->execute([':pid' => $newPortalId, ':ay' => $newYearId, ':label' => 'Semester 2', ':sem' => 2, ':status' => 'active']);

        $insCat = $pdo->prepare(
            'INSERT INTO evaluation_categories (category_key, portal_id, label, sort_order)
             SELECT category_key, :new_pid, label, sort_order FROM evaluation_categories WHERE portal_id = 1'
        );
        $insCat->execute([':new_pid' => $newPortalId]);

        platform_copy_dir_recursive($fromDir, $targetDir);
        $createdDir = true;

        $srcMeta = json_decode((string)file_get_contents($fromDir . '/portal.json'), true);
        $entry = (is_array($srcMeta) && !empty($srcMeta['entry'])) ? (string)$srcMeta['entry'] : 'index.php';
        $portalMeta = [
            'portal_id' => $newPortalId,
            'code' => $code,
            'name' => $name,
            'entry' => $entry,
        ];
        if (
            file_put_contents(
                $targetDir . '/portal.json',
                json_encode($portalMeta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"
            ) === false
        ) {
            throw new RuntimeException('Failed to write portal.json.');
        }

        $storageRoot = STORAGE_ROOT . '/' . $code;
        foreach (['Assignments', 'Lectures'] as $sub) {
            $storageSub = $storageRoot . '/' . $sub;
            if (!is_dir($storageSub) && !mkdir($storageSub, 0750, true) && !is_dir($storageSub)) {
                throw new RuntimeException("Failed to create storage directory: {$storageSub}");
            }
            $createdStorage = true;
        }

        if ($ownTx && $pdo->inTransaction()) {
            $pdo->commit();
        }

        $portalRelUrl = $targetFolderName . '/' . ltrim($entry, '/');
        return [
            'portal_id' => $newPortalId,
            'portal_code' => $code,
            'portal_name' => $name,
            'folder' => $targetFolderName,
            'entry' => $entry,
            'academic_year' => $yearLabel,
            'url' => function_exists('base_url') ? base_url($portalRelUrl) : $portalRelUrl,
        ];
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($createdDir) {
            platform_remove_dir_recursive($targetDir);
        }
        if ($createdStorage) {
            platform_remove_dir_recursive(STORAGE_ROOT . '/' . $code);
        }
        throw $e;
    } finally {
        if ($wasPaused && $pdo instanceof PortalPDO) {
            $pdo->setGuardPaused(false);
        }
    }
}

/**
 * Updates an existing portal's name, code (renaming <code >_portal/ and storage/<code >/),
 * portal.json, and active flag transactionally with filesystem rollback on error.
 *
 * @return array{portal_id:int,portal_code:string,portal_name:string,is_active:int,folder:string,entry:string,old_code:string,renamed:bool}
 */
function platform_update_portal(
    PDO $pdo,
    int $portalId,
    string $rawCode,
    string $rawName,
    int $isActive = 1
): array {
    if ($portalId <= 0) {
        throw new InvalidArgumentException('portal_id is required.');
    }
    $newCode = platform_validate_portal_code($rawCode);
    $newName = trim($rawName);
    if ($newName === '' || mb_strlen($newName) > 120) {
        throw new InvalidArgumentException('Portal name is required (max 120 characters).');
    }
    $activeFlag = $isActive ? 1 : 0;

    $wasPaused = false;
    if ($pdo instanceof PortalPDO) {
        $pdo->setGuardPaused(true);
        $wasPaused = true;
    }

    $ownTx = !$pdo->inTransaction();
    $oldDir = '';
    $newDir = '';
    $oldStorage = '';
    $newStorage = '';
    $renamedDir = false;
    $renamedStorage = false;
    $origPortalJson = null;
    $portalJsonPath = '';

    try {
        $st = $pdo->prepare('SELECT portal_id, portal_code, portal_name, is_active FROM portals WHERE portal_id = :id LIMIT 1');
        $st->execute([':id' => $portalId]);
        $existing = $st->fetch();
        if (!$existing) {
            throw new DomainException('Portal not found.');
        }

        $oldCode = (string)$existing['portal_code'];
        if ($activeFlag === 0) {
            $stAct = $pdo->prepare('SELECT COUNT(*) FROM portals WHERE is_active = 1 AND portal_id <> :id');
            $stAct->execute([':id' => $portalId]);
            if ((int)$stAct->fetchColumn() <= 0) {
                throw new InvalidArgumentException('Cannot deactivate the last remaining active portal.');
            }
        }

        $stDup = $pdo->prepare('SELECT portal_id FROM portals WHERE portal_code = :c AND portal_id <> :id LIMIT 1');
        $stDup->execute([':c' => $newCode, ':id' => $portalId]);
        if ($stDup->fetchColumn()) {
            throw new OverflowException("Portal code '{$newCode}' is already used by another portal.");
        }

        $oldDir = PLATFORM_ROOT . '/' . $oldCode . '_portal';
        $newDir = PLATFORM_ROOT . '/' . $newCode . '_portal';
        $oldStorage = STORAGE_ROOT . '/' . $oldCode;
        $newStorage = STORAGE_ROOT . '/' . $newCode;

        if ($oldCode !== $newCode) {
            if (file_exists($newDir)) {
                throw new OverflowException("Target folder '{$newCode}_portal/' already exists.");
            }
            if (is_dir($oldStorage) && file_exists($newStorage)) {
                throw new OverflowException("Target storage folder 'storage/{$newCode}/' already exists.");
            }
        }

        if ($ownTx) {
            $pdo->beginTransaction();
        }

        $upd = $pdo->prepare('UPDATE portals SET portal_code = :c, portal_name = :n, is_active = :a WHERE portal_id = :id');
        $upd->execute([':c' => $newCode, ':n' => $newName, ':a' => $activeFlag, ':id' => $portalId]);

        $targetDir = $oldCode !== $newCode ? $newDir : $oldDir;
        if ($oldCode !== $newCode && is_dir($oldDir)) {
            if (!@rename($oldDir, $newDir)) {
                throw new RuntimeException("Failed to rename folder '{$oldCode}_portal/' to '{$newCode}_portal/'. Close any open handles and retry.");
            }
            $renamedDir = true;
        }
        if ($oldCode !== $newCode && is_dir($oldStorage)) {
            if (!@rename($oldStorage, $newStorage)) {
                throw new RuntimeException("Failed to rename storage/{$oldCode}/ to storage/{$newCode}/.");
            }
            $renamedStorage = true;
        }

        $entry = 'index.php';
        if (is_dir($targetDir)) {
            $portalJsonPath = $targetDir . '/portal.json';
            if (is_file($portalJsonPath)) {
                $origPortalJson = file_get_contents($portalJsonPath);
                $decoded = json_decode((string)$origPortalJson, true);
                if (is_array($decoded) && !empty($decoded['entry'])) {
                    $entry = (string)$decoded['entry'];
                }
            }
            $meta = [
                'portal_id' => $portalId,
                'code' => $newCode,
                'name' => $newName,
                'entry' => $entry,
            ];
            if (
                file_put_contents(
                    $portalJsonPath,
                    json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"
                ) === false
            ) {
                throw new RuntimeException('Failed to update portal.json.');
            }
        }

        if ($ownTx && $pdo->inTransaction()) {
            $pdo->commit();
        }

        return [
            'portal_id' => $portalId,
            'portal_code' => $newCode,
            'portal_name' => $newName,
            'is_active' => $activeFlag,
            'folder' => $newCode . '_portal',
            'entry' => $entry,
            'old_code' => $oldCode,
            'renamed' => ($oldCode !== $newCode),
        ];
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($origPortalJson !== null && $portalJsonPath !== '' && is_file($portalJsonPath)) {
            @file_put_contents($portalJsonPath, $origPortalJson);
        }
        if ($renamedStorage && is_dir($newStorage) && !file_exists($oldStorage)) {
            @rename($newStorage, $oldStorage);
        }
        if ($renamedDir && is_dir($newDir) && !file_exists($oldDir)) {
            @rename($newDir, $oldDir);
        }
        throw $e;
    } finally {
        if ($wasPaused && $pdo instanceof PortalPDO) {
            $pdo->setGuardPaused(false);
        }
    }
}

/**
 * Deletes an existing portal, all its scoped database records (child-to-parent),
 * single-portal user accounts belonging only to it, its <code >_portal/ folder, and storage/<code>/.
 * Refuses to delete the last remaining or last active portal and requires exact portal_code confirmation.
 *
 * @return array{portal_id:int,portal_code:string,portal_name:string,deleted:bool}
 */
function platform_delete_portal(PDO $pdo, int $portalId, string $confirmCode): array
{
    if ($portalId <= 0) {
        throw new InvalidArgumentException('portal_id is required.');
    }

    $wasPaused = false;
    if ($pdo instanceof PortalPDO) {
        $pdo->setGuardPaused(true);
        $wasPaused = true;
    }

    $ownTx = !$pdo->inTransaction();
    $portalDir = '';
    $storageDir = '';
    $trashPortalDir = '';
    $trashStorageDir = '';
    $movedPortal = false;
    $movedStorage = false;

    try {
        $st = $pdo->prepare('SELECT portal_id, portal_code, portal_name, is_active FROM portals WHERE portal_id = :id LIMIT 1');
        $st->execute([':id' => $portalId]);
        $existing = $st->fetch();
        if (!$existing) {
            throw new DomainException('Portal not found.');
        }

        $code = (string)$existing['portal_code'];
        $name = (string)$existing['portal_name'];

        if (trim($confirmCode) !== $code) {
            throw new InvalidArgumentException("Confirmation code does not match '{$code}'.");
        }

        $stTotal = $pdo->prepare('SELECT COUNT(*) FROM portals WHERE portal_id <> :id');
        $stTotal->execute([':id' => $portalId]);
        if ((int)$stTotal->fetchColumn() <= 0) {
            throw new InvalidArgumentException('Cannot delete the last remaining portal.');
        }

        $stActive = $pdo->prepare('SELECT COUNT(*) FROM portals WHERE is_active = 1 AND portal_id <> :id');
        $stActive->execute([':id' => $portalId]);
        if ((int)$stActive->fetchColumn() <= 0) {
            throw new InvalidArgumentException('Cannot delete the last remaining active portal. Activate another portal first.');
        }

        $portalDir = PLATFORM_ROOT . '/' . $code . '_portal';
        $storageDir = STORAGE_ROOT . '/' . $code;
        $suffix = bin2hex(random_bytes(4));
        $trashPortalDir = STORAGE_ROOT . '/.trash_portal_' . $code . '_' . $suffix;
        $trashStorageDir = STORAGE_ROOT . '/.trash_storage_' . $code . '_' . $suffix;

        if (!is_dir(STORAGE_ROOT)) {
            @mkdir(STORAGE_ROOT, 0750, true);
        }

        if (is_dir($portalDir)) {
            if (!@rename($portalDir, $trashPortalDir)) {
                throw new RuntimeException("Failed to remove folder '{$code}_portal/'. Close any open files/editors and retry.");
            }
            $movedPortal = true;
        }
        if (is_dir($storageDir)) {
            if (!@rename($storageDir, $trashStorageDir)) {
                throw new RuntimeException("Failed to remove storage folder 'storage/{$code}/'. Close any open files and retry.");
            }
            $movedStorage = true;
        }

        if ($ownTx) {
            $pdo->beginTransaction();
        }

        // Delete child-to-parent across all portal-scoped tables
        $orderedTablesBeforeUsers = [
            'activity_logs',
            'audit_log',
            'events',
            'evaluation_grade_items',
            'evaluation_grades',
            'evaluation_config_items',
            'evaluation_configs',
            'evaluation_categories',
            'assignment_submissions',
            'assignments',
            'lecture_materials',
            'attendance_qr_sessions',
            'attendance_records',
            'attendance_sessions',
            'student_schedules',
            'cancelled_doctor_schedules',
            'doctor_schedules',
            'doctor_slot_cancellations',
            'doctor_week_cancellations',
            'doctor_availability',
            'doctor_unavailability',
            'unavailability',
            'doctor_year_colors',
            'course_doctor_hours',
            'course_doctors',
            'courses',
            'portal_user_access',
        ];
        foreach ($orderedTablesBeforeUsers as $tbl) {
            $del = $pdo->prepare("DELETE FROM `{$tbl}` WHERE portal_id = :pid");
            $del->execute([':pid' => $portalId]);
        }

        // Reassign multi-portal / admin users or delete single-portal users tied exclusively to this portal
        $uStmt = $pdo->prepare('SELECT user_id, role FROM portal_users WHERE portal_id = :pid');
        $uStmt->execute([':pid' => $portalId]);
        foreach ($uStmt->fetchAll() as $uRow) {
            $uid = (int)$uRow['user_id'];
            if ((string)$uRow['role'] === 'admin') {
                $pdo->prepare('UPDATE portal_users SET portal_id = NULL, doctor_id = NULL, student_id = NULL WHERE user_id = :uid')
                    ->execute([':uid' => $uid]);
                continue;
            }
            $altStmt = $pdo->prepare(
                'SELECT portal_id, doctor_id, student_id FROM portal_user_access WHERE user_id = :uid AND portal_id <> :pid ORDER BY portal_id ASC LIMIT 1'
            );
            $altStmt->execute([':uid' => $uid, ':pid' => $portalId]);
            $alt = $altStmt->fetch();
            if ($alt) {
                $pdo->prepare('UPDATE portal_users SET portal_id = :npid, doctor_id = :ndid, student_id = :nsid WHERE user_id = :uid')
                    ->execute([
                        ':npid' => (int)$alt['portal_id'],
                        ':ndid' => $alt['doctor_id'],
                        ':nsid' => $alt['student_id'],
                        ':uid' => $uid,
                    ]);
            } else {
                $refStmt = $pdo->prepare('SELECT COUNT(*) FROM lecture_materials WHERE uploaded_by_user_id = :uid');
                $refStmt->execute([':uid' => $uid]);
                if ((int)$refStmt->fetchColumn() > 0) {
                    $pdo->prepare('UPDATE portal_users SET portal_id = NULL, doctor_id = NULL, student_id = NULL, is_active = 0 WHERE user_id = :uid')
                        ->execute([':uid' => $uid]);
                } else {
                    $pdo->prepare('DELETE FROM portal_users WHERE user_id = :uid')->execute([':uid' => $uid]);
                }
            }
        }

        foreach (['students', 'doctors', 'weeks', 'terms', 'academic_years', 'rooms', 'floors', 'system_settings'] as $tbl) {
            $del = $pdo->prepare("DELETE FROM `{$tbl}` WHERE portal_id = :pid");
            $del->execute([':pid' => $portalId]);
        }

        $pdo->prepare('DELETE FROM portals WHERE portal_id = :pid')->execute([':pid' => $portalId]);

        if ($ownTx && $pdo->inTransaction()) {
            $pdo->commit();
        }

        if ($movedPortal) {
            platform_remove_dir_recursive($trashPortalDir);
        }
        if ($movedStorage) {
            platform_remove_dir_recursive($trashStorageDir);
        }

        return [
            'portal_id' => $portalId,
            'portal_code' => $code,
            'portal_name' => $name,
            'deleted' => true,
        ];
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($movedStorage && is_dir($trashStorageDir) && !file_exists($storageDir)) {
            @rename($trashStorageDir, $storageDir);
        }
        if ($movedPortal && is_dir($trashPortalDir) && !file_exists($portalDir)) {
            @rename($trashPortalDir, $portalDir);
        }
        throw $e;
    } finally {
        if ($wasPaused && $pdo instanceof PortalPDO) {
            $pdo->setGuardPaused(false);
        }
    }
}
