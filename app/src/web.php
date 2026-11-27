<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
session_name('pfv');
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => $isHttps]);
session_start();

/** URL of a file under public/assets with a version query, so browsers fetch it again after an update. */
function asset(string $path): string
{
    $file = __DIR__ . '/../public/assets/' . $path;
    $v = is_file($file) ? (string)filemtime($file) : '0';
    return 'assets/' . $path . '?v=' . $v;
}

function send_page_headers(): void
{
    header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; "
        . "img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
    header('Cache-Control: no-store');
}

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function is_logged_in(): bool
{
    return !empty($_SESSION['user']);
}

function require_login(bool $json = false): void
{
    if (is_logged_in()) {
        csrf_token(); // make sure the token is stored before pages close the session early
        return;
    }
    if ($json) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Not signed in']);
    } else {
        header('Location: login.php');
    }
    exit;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}

function csrf_check(): void
{
    if (!hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        exit('Invalid CSRF token. Go back and reload the page.');
    }
}

function flash(string $type, string $msg): void
{
    $_SESSION['flash'] = [$type, $msg];
}

function flash_take(): ?array
{
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}

/** Returns error text, or null on success. */
function attempt_login(string $user, string $pass): ?string
{
    $pdo = db();
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $st = $pdo->prepare('SELECT COUNT(*) FROM login_fail WHERE ip = ? AND ts > ?');
    $st->execute([$ip, time() - 600]);
    if ((int)$st->fetchColumn() >= 8) {
        return 'Too many failed attempts. Try again in a few minutes.';
    }

    $adminUser = getenv('ADMIN_USER') ?: 'admin';
    $hash = (string)getenv('ADMIN_PASSWORD_HASH');
    $plain = (string)getenv('ADMIN_PASSWORD');
    $okUser = hash_equals($adminUser, $user);
    $okPass = $hash !== '' ? password_verify($pass, $hash) : ($plain !== '' && hash_equals($plain, $pass));

    if ($okUser && $okPass) {
        session_regenerate_id(true);
        $_SESSION['user'] = $adminUser;
        return null;
    }
    $pdo->prepare('INSERT INTO login_fail (ip, ts) VALUES (?, ?)')->execute([$ip, time()]);
    usleep(700000);
    return 'Wrong username or password.';
}

/* ───────────── layout (same markup/classes as dashboard.html) ───────────── */

function layout_head(string $title): void
{
    send_page_headers();
    ?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= h($title) ?> — Postfix Log Viewer</title>
  <link rel="stylesheet" href="<?= h(asset('vendor/fonts.css')) ?>">
  <link rel="stylesheet" href="<?= h(asset('vendor/tabler-icons.min.css')) ?>">
  <link rel="stylesheet" href="<?= h(asset('admin.css')) ?>">
  <link rel="stylesheet" href="<?= h(asset('app.css')) ?>">
  <script src="<?= h(asset('theme-init.js')) ?>"></script>
</head>
<?php
}

function layout_start(string $title, string $active): void
{
    layout_head($title);
    $user = (string)($_SESSION['user'] ?? '');
    $initials = strtoupper(substr($user, 0, 2));
    $items = [
        'logs'     => ['index.php', 'ti-mail', 'Mail log'],
        'settings' => ['settings.php', 'ti-settings', 'Settings'],
    ];
    ?>
<body>
<div class="app">
  <nav class="sidebar" id="sidebar" role="navigation" aria-label="Main navigation">
    <div class="sidebar-logo">
      <div class="logo-mark"><i class="ti ti-mail-fast"></i></div>
      <span class="logo-text">Postfix Log</span>
    </div>
    <div class="sidebar-nav">
      <div class="nav-section">
        <div class="nav-label">Monitor</div>
        <?php foreach ($items as $key => [$href, $icon, $label]): ?>
        <a class="nav-item<?= $key === $active ? ' active' : '' ?>" href="<?= h($href) ?>">
          <i class="ti <?= h($icon) ?>" aria-hidden="true"></i>
          <span class="nav-item-text"><?= h($label) ?></span>
        </a>
        <?php endforeach; ?>
      </div>
    </div>
    <div class="sidebar-footer">
      <div class="app-version" title="Postfix Log Viewer <?= h(app_version()) ?> on <?= h(app_hostname()) ?>">
        <i class="ti ti-tag" aria-hidden="true"></i>
        <div class="app-version-text">
          <div class="app-version-num">Version <?= h(app_version()) ?></div>
          <div class="app-version-host"><?= h(app_hostname()) ?></div>
        </div>
      </div>
    </div>
  </nav>
  <div class="sidebar-overlay" data-action="close-sidebar" id="sidebarOverlay"></div>

  <div class="main" id="mainContent">
    <header class="topbar">
      <button class="topbar-toggle" data-action="sidebar" aria-label="Toggle sidebar">
        <i class="ti ti-menu-2"></i>
      </button>
      <div class="topbar-actions">
        <button class="theme-toggle" data-action="theme" aria-label="Toggle dark mode">
          <i class="ti ti-moon" id="themeIcon"></i>
        </button>
        <div class="user-menu" id="userMenu">
          <button class="user-btn" type="button" data-action="user-menu" aria-haspopup="true" aria-expanded="false" aria-controls="userDropdown">
            <span class="avatar"><?= h($initials) ?></span>
            <span class="user-btn-name"><?= h($user) ?></span>
            <i class="ti ti-chevron-down" aria-hidden="true"></i>
          </button>
          <div class="user-dropdown" id="userDropdown" role="menu" hidden>
            <div class="user-dropdown-head">
              <div class="user-dropdown-name"><?= h($user) ?></div>
              <div class="user-dropdown-sub">Administrator &middot; <?= h(app_hostname()) ?></div>
            </div>
            <a class="user-dropdown-item" role="menuitem" href="settings.php"><i class="ti ti-settings" aria-hidden="true"></i> Settings</a>
            <form method="post" action="logout.php">
              <?= csrf_field() ?>
              <button class="user-dropdown-item danger" role="menuitem" type="submit"><i class="ti ti-logout" aria-hidden="true"></i> Sign out</button>
            </form>
          </div>
        </div>
      </div>
    </header>
<?php
}

function layout_end(array $scripts = []): void
{
    ?>
  </div><!-- /main -->
</div><!-- /app -->
<script src="<?= h(asset('app.js')) ?>"></script>
<?php foreach ($scripts as $s): ?>
<script src="<?= h(asset($s)) ?>"></script>
<?php endforeach; ?>
</body>
</html>
<?php
}
