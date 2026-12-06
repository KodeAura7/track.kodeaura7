<?php
// Admin > Projects. Vars: $projects, $notice, $flash_error.
$title = 'Admin projects';
$tab = 'projects';
$statusLabels = ['active' => 'Active', 'on_hold' => 'On hold', 'completed' => 'Completed', 'archived' => 'Archived'];
?>
<main class="container stack" id="main">
  <div class="row between">
    <h1>Admin</h1>
    <?php require __DIR__ . '/_tabs.php'; ?>
  </div>

  <section class="stack" aria-labelledby="projects-h">
    <div class="row between">
      <h2 id="projects-h">Projects</h2>
      <a class="btn btn-primary btn-sm" href="/admin/projects/new">New project</a>
    </div>

    <?php if (!$projects): ?>
    <div class="empty">
      <h2>No projects yet</h2>
      <p class="muted">Create your first project to get started.</p>
      <a class="btn btn-primary" href="/admin/projects/new">New project</a>
    </div>
    <?php else: ?>
    <div class="table-wrap">
      <table class="table admin-table">
        <thead>
          <tr><th scope="col">Project</th><th scope="col">Client</th><th scope="col">Status</th><th scope="col">Tasks</th><th scope="col"><span class="sr-only">Actions</span></th></tr>
        </thead>
        <tbody>
        <?php foreach ($projects as $p): $id = (int) $p['id']; ?>
          <tr>
            <td data-label="Project"><a class="row-link wrap" href="/projects/<?= $id ?>"><?= e($p['name']) ?></a></td>
            <td data-label="Client" class="wrap"><?= e($p['client_name']) ?></td>
            <td data-label="Status"><span class="badge <?= $p['status'] === 'active' ? 'badge-prog' : 'badge-off' ?>"><?= e($statusLabels[$p['status']] ?? $p['status']) ?></span></td>
            <td data-label="Tasks"><?= (int) $p['task_count'] ?></td>
            <td class="cell-actions"><a class="btn btn-sm" href="/admin/projects/<?= $id ?>/edit" aria-label="Edit <?= e($p['name']) ?>">Edit</a></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
  </section>
</main>
