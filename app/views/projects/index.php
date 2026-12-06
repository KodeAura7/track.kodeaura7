<?php
$title = 'Projects';
$isOwner = $user['role'] === 'owner';
$plural = static fn (int $n, string $word): string => $n . ' ' . $word . ($n === 1 ? '' : 's');
?>
<main class="container stack" id="main">
  <div class="row between">
    <h1>Projects</h1>
    <?php if ($isOwner): ?><a class="btn btn-primary" href="/admin/projects/new">New project</a><?php endif; ?>
  </div>

  <?php if (!$projects): ?>
  <div class="empty">
    <h2>No projects yet</h2>
    <?php if ($isOwner): ?>
    <p class="muted">Create your first project to get started.</p>
    <a class="btn btn-primary" href="/admin/projects/new">New project</a>
    <?php else: ?>
    <p class="muted">Your projects will show up here once we set them up.</p>
    <?php endif; ?>
  </div>
  <?php else: ?>
  <div class="project-grid">
    <?php foreach ($projects as $p):
        $total = (int) $p['task_count'];
        $done = (int) $p['done_count'];
        $waiting = (int) ($p['wait_count'] ?? 0);
        $client = (string) $p['client_name'] . (($p['client_company'] ?? '') !== '' && $p['client_company'] !== null ? ' · ' . $p['client_company'] : '');
        $summary = $total === 0 ? 'No tasks yet' : $done . ' of ' . $plural($total, 'task') . ' done';
    ?>
    <a class="project-card" href="/projects/<?= (int) $p['id'] ?>">
      <h2><?= e($p['name']) ?></h2>
      <?php if ($isOwner): ?><p class="muted project-client"><?= e($client) ?></p><?php endif; ?>
      <progress class="progress" max="<?= max($total, 1) ?>" value="<?= $done ?>" aria-label="<?= e($summary) ?>"><?= e($summary) ?></progress>
      <div class="row between project-meta">
        <span class="muted"><?= e($summary) ?></span>
        <?php if ($waiting > 0): ?><span class="badge badge-wait"><?= $waiting ?> waiting on client</span><?php endif; ?>
      </div>
    </a>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</main>
