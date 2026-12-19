<?php

declare(strict_types=1);

require_once __DIR__ . '/php/bootstrap.php';
require_once __DIR__ . '/php/_portal_modal.php';

auth_require_login(false);
$u = auth_current_user();
$master = is_master();
$pdo = get_pdo();
$portals = auth_get_accessible_portals($pdo, $u, false);
$canManagePortals = platform_can_create_portal();
$displayPortals = $portals;
if ($canManagePortals) {
    $allRows = $pdo->query('SELECT portal_id, portal_code, portal_name, is_active FROM portals ORDER BY portal_id ASC')->fetchAll();
    if ($allRows) {
        $displayPortals = array_map(fn($r) => [
            'portal_id' => (int)$r['portal_id'],
            'portal_code' => (string)$r['portal_code'],
            'portal_name' => (string)$r['portal_name'],
            'is_active' => (int)$r['is_active'],
            'doctor_id' => null,
            'student_id' => null,
        ], $allRows);
    }
}

$errorMsg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $chosenId = (int)($_POST['portal_id'] ?? 0);
    $found = null;
    foreach ($portals as $p) {
        if ($p['portal_id'] === $chosenId) {
            $found = $p;
            break;
        }
    }
    if (!$found) {
        http_response_code(403);
        $errorMsg = 'You do not have access to the selected portal.';
    } else {
        $folder = PLATFORM_ROOT . '/' . $found['portal_code'] . '_portal';
        if (!is_dir($folder)) {
            http_response_code(404);
            $errorMsg = 'Portal folder not provisioned yet.';
        } else {
            session_regenerate_id(true);
            $_SESSION['selected_portal_id'] = $found['portal_id'];
            $_SESSION['selected_portal_code'] = $found['portal_code'];
            if ($found['doctor_id'] !== null) {
                $_SESSION['portal_user']['doctor_id'] = $found['doctor_id'];
            }
            if ($found['student_id'] !== null) {
                $_SESSION['portal_user']['student_id'] = $found['student_id'];
            }
            platform_security_log($pdo, 'portal_selected', (int)$u['user_id'], $found['portal_id'], $master, [
                'portal_code' => $found['portal_code'],
            ]);
            platform_record_activity_log(
                $pdo,
                'portal_enter',
                'auth',
                (int)$found['portal_id'],
                (int)$u['user_id'],
                (string)$u['username'],
                (string)$u['role'],
                'success',
                ['portal_code' => $found['portal_code'], 'is_master' => $master],
                'portal',
                (string)$found['portal_id'],
                (string)$found['portal_name']
            );

            $entry = 'index.php';
            $jsonPath = $folder . '/portal.json';
            if (is_file($jsonPath)) {
                $cfg = json_decode((string)file_get_contents($jsonPath), true);
                if (is_array($cfg) && !empty($cfg['entry'])) {
                    $entry = (string)$cfg['entry'];
                }
            }
            $roleHome = auth_nav_home_href();
            $target = $roleHome !== '' ? $roleHome : $entry;
            header('Location: ' . base_url($found['portal_code'] . '_portal/' . ltrim($target, '/')), true, 302);
            exit;
        }
    }
}

header('Content-Type: text/html; charset=utf-8');
?><!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>Select Portal — Academic Platform</title>
  <link rel="stylesheet" href="<?php echo h(base_url('css/style.css?v=20261219c')); ?>" />
  <?php render_platform_head_meta(); ?>
</head>
<body class="course-dashboard">
  <?php render_master_session_banner(); ?>
  <header class="navbar">
    <a class="brand" href="<?php echo h(base_url('select_portal.php')); ?>">Academic Platform</a>
    <div class="nav-actions" style="margin-left:auto;">
      <button id="themeToggle" class="btn btn-secondary btn-small" type="button">Theme</button>
      <form method="POST" action="<?php echo h(base_url('logout.php')); ?>" style="display:inline;">
        <input type="hidden" name="csrf_token" value="<?php echo h(platform_csrf_token()); ?>" />
        <button class="btn btn-secondary btn-small" type="submit">Logout</button>
      </form>
    </div>
  </header>

  <main class="container container-top" style="max-width:860px;">
    <header class="page-header" style="display:flex;align-items:flex-end;justify-content:space-between;flex-wrap:wrap;gap:12px;">
      <div>
        <h1>Select a Portal</h1>
        <p class="subtitle">Signed in as <strong><?php echo h($u['username']); ?></strong> (<?php echo h($u['role']); ?>). Choose a program portal to open.</p>
      </div>
      <?php render_create_portal_button(); ?>
    </header>

    <?php if ($errorMsg !== ''): ?>
      <div class="card" style="border-color:#f87171;margin-bottom:16px;"><p style="color:#fca5a5;margin:0;"><?php echo h($errorMsg); ?></p></div>
    <?php endif; ?>

    <section class="card">
      <?php if (empty($displayPortals)): ?>
        <p class="muted">No active portals are available for your account.</p>
      <?php else: ?>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:16px;">
          <?php foreach ($displayPortals as $p): ?>
            <?php $isPortalActive = ((int)$p['is_active'] === 1); ?>
            <div class="dashboard-card" style="display:flex;flex-direction:column;justify-content:space-between;gap:12px;">
              <div>
                <div class="dashboard-card-title"><?php echo h($p['portal_name']); ?></div>
                <div class="dashboard-card-subtitle muted">
                  Code: <code><?php echo h($p['portal_code']); ?></code>
                  <?php if ((int)$p['is_active'] !== 1): ?>
                    <span style="color:#fca5a5;">(Inactive)</span>
                  <?php endif; ?>
                </div>
              </div>
              <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                <?php if ($isPortalActive): ?>
                  <form method="POST" action="<?php echo h(base_url('select_portal.php')); ?>" style="margin:0;">
                    <input type="hidden" name="csrf_token" value="<?php echo h(platform_csrf_token()); ?>" />
                    <input type="hidden" name="portal_id" value="<?php echo (int)$p['portal_id']; ?>" />
                    <button class="btn" type="submit">Enter <?php echo h($p['portal_name']); ?></button>
                  </form>
                <?php else: ?>
                  <button class="btn btn-secondary" type="button" disabled title="Activate this portal in Edit to open it">Inactive</button>
                <?php endif; ?>
                <?php if ($canManagePortals): ?>
                  <button
                    class="btn btn-secondary btn-small js-edit-portal-btn"
                    type="button"
                    data-portal-id="<?php echo (int)$p['portal_id']; ?>"
                    data-portal-code="<?php echo h($p['portal_code']); ?>"
                    data-portal-name="<?php echo h($p['portal_name']); ?>"
                    data-portal-active="<?php echo (int)$p['is_active']; ?>"
                  >Edit</button>
                  <?php if (count($displayPortals) > 1): ?>
                    <button
                      class="btn btn-danger btn-small js-delete-portal-btn"
                      type="button"
                      data-portal-id="<?php echo (int)$p['portal_id']; ?>"
                      data-portal-code="<?php echo h($p['portal_code']); ?>"
                      data-portal-name="<?php echo h($p['portal_name']); ?>"
                    >Delete</button>
                  <?php endif; ?>
                <?php endif; ?>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>
  </main>

  <?php render_create_portal_modal(); ?>
  <?php render_edit_portal_modal(); ?>
  <?php render_delete_portal_modal(); ?>

  <script src="<?php echo h(base_url('js/core.js?v=20261219c')); ?>"></script>
  <script src="<?php echo h(base_url('js/create_portal_modal.js?v=20261219c')); ?>"></script>
</body>
</html>
