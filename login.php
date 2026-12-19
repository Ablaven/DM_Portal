<?php

declare(strict_types=1);

require_once __DIR__ . '/php/bootstrap.php';

header('Content-Type: text/html; charset=utf-8');

$u = auth_current_user();
if ($u) {
    $next = auth_sanitize_next((string)($_GET['next'] ?? ''), '');
    if ($next !== '' && !empty($_SESSION['selected_portal_id'])) {
        header('Location: ' . $next, true, 302);
        exit;
    }
    header('Location: ' . base_url('index.php'), true, 302);
    exit;
}

$next = auth_sanitize_next((string)($_GET['next'] ?? ''), '');
$nonce = h(platform_csp_nonce());
?><!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>Sign In — Academic Platform</title>
  <link rel="stylesheet" href="<?php echo h(base_url('css/style.css?v=20261219c')); ?>" />
  <?php render_platform_head_meta(); ?>
</head>
<body class="course-dashboard">
  <header class="navbar">
    <a class="brand" href="<?php echo h(base_url('index.php')); ?>">Academic Platform</a>
    <div class="nav-actions" style="margin-left:auto;">
      <button id="themeToggle" class="btn btn-secondary btn-small" type="button" aria-label="Toggle theme">Theme</button>
    </div>
  </header>

  <main>
    <div class="auth-wrap">
      <div class="auth-card">
        <h1>Welcome back</h1>
        <p class="subtitle">Sign in with your platform account to access your portal.</p>

        <form id="loginForm" class="form" method="POST" autocomplete="off">
          <div class="field">
            <label for="username">Username</label>
            <input id="username" name="username" type="text" required />
          </div>
          <div class="field">
            <label for="password">Password</label>
            <input id="password" name="password" type="password" required autocomplete="current-password" />
          </div>

          <input type="hidden" id="next" value="<?php echo h($next); ?>" />

          <div class="actions">
            <button class="btn" type="submit">Login</button>
          </div>

          <div id="loginStatus" class="status" role="status" aria-live="polite"></div>
        </form>
      </div>
    </div>
  </main>

  <script src="<?php echo h(base_url('js/core.js?v=20261219c')); ?>"></script>
  <script nonce="<?php echo $nonce; ?>">
    (function() {
      const form = document.getElementById('loginForm');
      const status = document.getElementById('loginStatus');
      const next = document.getElementById('next').value || '';

      function setStatus(msg, ok) {
        status.textContent = msg || '';
        status.style.color = ok ? '#b4ffcc' : '#ffb4b4';
      }

      form.addEventListener('submit', async (e) => {
        e.preventDefault();
        setStatus('Logging in...', true);
        const fd = new FormData(form);
        try {
          const resp = await fetch(<?php echo json_encode(base_url('php/auth_login.php')); ?>, {
            method: 'POST',
            body: fd,
            credentials: 'same-origin'
          });
          const payload = await resp.json().catch(() => null);
          if (!resp.ok || !payload || !payload.success) {
            setStatus((payload && (payload.error || payload.message)) ? (payload.error || payload.message) : 'Login failed.', false);
            return;
          }
          const landing = String(payload?.data?.landing || '');
          const needsSelection = Boolean(payload?.data?.needs_portal_selection);
          if (!needsSelection && next) {
            window.location.href = next;
            return;
          }
          window.location.href = landing || <?php echo json_encode(base_url('select_portal.php')); ?>;
        } catch (err) {
          setStatus('Login failed.', false);
        }
      });
    })();
  </script>
</body>
</html>
