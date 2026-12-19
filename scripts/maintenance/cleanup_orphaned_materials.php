<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

$root = dirname(__DIR__, 2);
require_once $root . '/php/db_connect.php';
require_once $root . '/php/_lecture_materials_helpers.php';

$dryRun = in_array('--dry-run', $argv ?? [], true);

try {
    $pdo = get_pdo();
    $stmt = $pdo->query('SELECT material_id, course_id, stored_filename, original_filename FROM lecture_materials');
    $materials = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $orphaned = [];
    foreach ($materials as $material) {
        $filePath = dmportal_get_stored_file_path($pdo, (int)$material['course_id'], (string)$material['stored_filename']);
        if (!is_file($filePath)) {
            $orphaned[] = $material;
        }
    }

    echo "Total materials: " . count($materials) . ", Orphaned: " . count($orphaned) . "\n";
    if (empty($orphaned) || $dryRun) {
        exit(0);
    }

    $del = $pdo->prepare('DELETE FROM lecture_materials WHERE material_id = :id');
    foreach ($orphaned as $item) {
        $del->execute([':id' => (int)$item['material_id']]);
    }
    echo "Deleted " . count($orphaned) . " orphaned record(s).\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(1);
}
