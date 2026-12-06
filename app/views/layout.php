<?php
// Base layout. Views may set: $title (page title), $bare = true (no top bar, e.g. login), $nav ('projects'|'admin').
$bare = $bare ?? false;
$me = $bare ? null : current_user();
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$navActive = $nav ?? (str_starts_with($path, '/admin') ? 'admin' : 'projects');
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= e(isset($title) ? $title . ' - KodeAura7 Tracker' : 'KodeAura7 Tracker') ?></title>
  <link rel="icon" href="/assets/img/logo-placeholder.svg" type="image/svg+xml">
  <link rel="stylesheet" href="/assets/css/tokens.css">
  <link rel="stylesheet" href="/assets/css/app.css">
  <script src="/assets/js/app.js" defer></script>
</head>
<body>
<a class="skip-link" href="#main">Skip to content</a>
<?php if (!$bare): ?>
<header class="topbar">
  <div class="topbar-inner">
    <a class="brand" href="<?= $me ? '/projects' : '/login' ?>"><img src="/assets/img/logo-placeholder.svg" alt="KodeAura7 Tracker"></a>
    <?php if ($me): ?>
    <nav class="nav" aria-label="Main">
      <a href="/projects"<?= $navActive === 'projects' ? ' aria-current="page"' : '' ?>>Projects</a>
      <?php if ($me['role'] === 'owner'): ?>
      <a href="/admin/clients"<?= $navActive === 'admin' ? ' aria-current="page"' : '' ?>>Admin</a>
      <?php endif; ?>
    </nav>
    <div class="user">
      <span class="who muted" title="<?= e($me['email']) ?>"><?= e($me['name']) ?></span>
      <form method="post" action="/logout">
        <?= csrf_field() ?>
        <button class="btn btn-sm" type="submit">Log out</button>
      </form>
    </div>
    <?php endif; ?>
  </div>
</header>
<?php endif; ?>
<?php if (!$bare && (!empty($notice) || !empty($flash_error))): ?>
<div class="container flash">
  <?php if (!empty($notice)): ?><div class="alert alert-success" role="status"><?= e($notice) ?></div><?php endif; ?>
  <?php if (!empty($flash_error)): ?><div class="alert alert-error" role="alert"><?= e($flash_error) ?></div><?php endif; ?>
</div>
<?php endif; ?>
<?= $content ?>
</body>
</html>
