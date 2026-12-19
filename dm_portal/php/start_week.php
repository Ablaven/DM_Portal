<?php

declare(strict_types=1);

header('Content-Type: application/json');
require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/_auth.php';
require_once __DIR__ . '/_week_schema_helpers.php';
require_once __DIR__ . '/_term_helpers.php';

auth_require_roles(['admin','management'], true);

function bad_request(string $m): void { http_response_code(400); echo json_encode(['success'=>false,'error'=>$m]); exit; }

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success'=>false,'error'=>'Method not allowed.']);
    exit;
}

$startDate = trim((string)($_POST['start_date'] ?? ''));
if ($startDate === '') bad_request('start_date is required (YYYY-MM-DD).');

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) bad_request('Invalid start_date format.');

$weekType = strtoupper(trim((string)($_POST['week_type'] ?? 'ACTIVE')));
if (!in_array($weekType, ['ACTIVE', 'PREP', 'RAMADAN'], true)) {
    bad_request('week_type must be ACTIVE, PREP, or RAMADAN.');
}
$isPrep = $weekType === 'PREP' ? 1 : 0;
$isRamadan = $weekType === 'RAMADAN' ? 1 : 0;

try {
    $pdo = get_pdo();
    $portalId = portal_id();
    
    // Run schema helpers
    dmportal_ensure_weeks_prep_column($pdo);
    dmportal_ensure_weeks_ramadan_column($pdo);
    
    // Get term ID
    $termId = dmportal_get_term_id_from_request($pdo, $_POST);

    if ($isPrep === 0) {
        // ACTIVE or RAMADAN creation: close any currently active week in this portal + term.
        $stmt = $pdo->prepare("UPDATE weeks SET status='closed', end_date = COALESCE(end_date, CURDATE()) WHERE portal_id = :pid AND status='active' AND term_id = :term_id");
        $stmt->execute([':pid' => $portalId, ':term_id' => $termId]);
    }
    // PREP weeks: Allow multiple prep weeks simultaneously (no constraint)

    // Compute next label per term using the existing label numbers
    $stmt = $pdo->prepare("SELECT label FROM weeks WHERE portal_id = :pid AND term_id = :term_id ORDER BY week_id DESC");
    $stmt->execute([':pid' => $portalId, ':term_id' => $termId]);
    $labels = $stmt->fetchAll(PDO::FETCH_COLUMN);
    $next = 1;
    foreach ($labels as $existingLabel) {
        if (preg_match('/(\d+)/', (string)$existingLabel, $m)) {
            $num = (int)$m[1];
            if ($num >= $next) {
                $next = $num + 1;
            }
        }
    }
    // Keep canonical labels as "Week N". Type/status are represented by flags,
    // not by embedding words like "Prep"/"Ramadan" in the label itself.
    $label = 'Week ' . $next;

    $status = $isPrep === 1 ? 'closed' : 'active';

    $stmt = $pdo->prepare("INSERT INTO weeks (portal_id, term_id, label, start_date, status, is_prep, is_ramadan) VALUES (:pid, :term_id, :label, :start_date, :status, :is_prep, :is_ramadan)");
    $stmt->execute([
        ':pid' => $portalId,
        ':term_id' => $termId,
        ':label' => $label,
        ':start_date' => $startDate,
        ':status' => $status,
        ':is_prep' => $isPrep,
        ':is_ramadan' => $isRamadan,
    ]);
    $newWeekId = (int)$pdo->lastInsertId();

    if ($isRamadan === 1) {
        $stmt = $pdo->prepare('UPDATE weeks SET is_ramadan = 0 WHERE portal_id = :pid AND term_id = :term_id AND week_id <> :week_id');
        $stmt->execute([':pid' => $portalId, ':term_id' => $termId, ':week_id' => $newWeekId]);
    } else {
        // Creating a normal active/prep week should not leave stale Ramadan flags.
        $stmt = $pdo->prepare('UPDATE weeks SET is_ramadan = 0 WHERE portal_id = :pid AND term_id = :term_id AND week_id = :week_id');
        $stmt->execute([':pid' => $portalId, ':term_id' => $termId, ':week_id' => $newWeekId]);
    }

    http_response_code(200);
    
    $response = [
        'success' => true,
        'data' => [
            'week_id' => $newWeekId,
            'label' => $label,
            'status' => $status,
            'is_prep' => $isPrep,
            'is_ramadan' => $isRamadan,
        ],
    ];
    
    echo json_encode($response);
    exit;
} catch (Throwable $e) {
    http_response_code(500);
    error_log("start_week.php error: " . $e->getMessage());
    echo json_encode(['success'=>false,'error'=>'Failed to start week.']);
}
