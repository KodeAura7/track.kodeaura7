<?php
// Admin > Create / edit project. Vars: $project (null when creating), $clients, $errors, $old.
$editing = $project !== null;
$title = $editing ? 'Edit project' : 'New project';
$tab = 'projects';
$val = static fn (string $k): string => (string) ($old[$k] ?? '');
$err = static fn (string $k): string => (string) ($errors[$k] ?? '');
$action = $editing ? '/admin/projects/' . (int) $project['id'] : '/admin/projects';
$statuses = ['active' => 'Active', 'on_hold' => 'On hold', 'completed' => 'Completed', 'archived' => 'Archived'];
$currentStatus = $val('status') !== '' ? $val('status') : 'active';
?>
<main class="container stack" id="main">
  <p class="breadcrumb flush"><a href="/admin/projects">Projects</a> / <?= $editing ? e($project['name']) : 'New project' ?></p>
  <h1><?= e($title) ?></h1>

  <section class="panel" aria-labelledby="project-h">
    <h2 class="panel-title" id="project-h">Project details</h2>
    <?php if (!$clients): ?>
    <div class="alert alert-error" role="alert">Add a client first, then you can link a project to them. <a href="/admin/clients/new">Add client</a></div>
    <?php endif; ?>
    <form class="stack" method="post" action="<?= e($action) ?>" novalidate data-loading="Saving...">
      <?= csrf_field() ?>
      <?php if ($err('_form') !== ''): ?><div class="alert alert-error" role="alert"><?= e($err('_form')) ?></div><?php endif; ?>
      <div class="form-grid">
        <div class="field<?= $err('name') !== '' ? ' has-error' : '' ?>">
          <label for="p-name">Project name</label>
          <input class="input" id="p-name" name="name" maxlength="190" required value="<?= e($val('name')) ?>"
                 <?= $err('name') !== '' ? 'aria-invalid="true" aria-describedby="p-name-err" autofocus' : '' ?>>
          <?php if ($err('name') !== ''): ?><span class="field-error" id="p-name-err"><?= e($err('name')) ?></span><?php endif; ?>
        </div>
        <div class="field<?= $err('client_id') !== '' ? ' has-error' : '' ?>">
          <label for="p-client">Client</label>
          <select id="p-client" name="client_id" required<?= $err('client_id') !== '' ? ' aria-invalid="true" aria-describedby="p-client-err"' : '' ?>>
            <option value="">Select a client...</option>
            <?php foreach ($clients as $c): ?>
            <option value="<?= (int) $c['id'] ?>"<?= (string) $c['id'] === $val('client_id') ? ' selected' : '' ?>>
              <?= e($c['name'] . (($c['company'] ?? '') !== '' ? ' (' . $c['company'] . ')' : '') . ((int) $c['is_active'] === 1 ? '' : ' - deactivated')) ?>
            </option>
            <?php endforeach; ?>
          </select>
          <?php if ($err('client_id') !== ''): ?><span class="field-error" id="p-client-err"><?= e($err('client_id')) ?></span><?php endif; ?>
        </div>
        <div class="field<?= $err('status') !== '' ? ' has-error' : '' ?>">
          <label for="p-status">Status</label>
          <select id="p-status" name="status"<?= $err('status') !== '' ? ' aria-invalid="true" aria-describedby="p-status-err"' : '' ?>>
            <?php foreach ($statuses as $key => $label): ?>
            <option value="<?= e($key) ?>"<?= $key === $currentStatus ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
          </select>
          <?php if ($err('status') !== ''): ?><span class="field-error" id="p-status-err"><?= e($err('status')) ?></span><?php endif; ?>
        </div>
      </div>
      <div class="field<?= $err('description') !== '' ? ' has-error' : '' ?>">
        <label for="p-desc">Description <span class="muted">(optional)</span></label>
        <textarea id="p-desc" name="description" rows="4" maxlength="5000"<?= $err('description') !== '' ? ' aria-invalid="true" aria-describedby="p-desc-err"' : '' ?>><?= e($val('description')) ?></textarea>
        <?php if ($err('description') !== ''): ?><span class="field-error" id="p-desc-err"><?= e($err('description')) ?></span><?php endif; ?>
      </div>
      <div class="row">
        <button class="btn btn-primary" type="submit"><?= $editing ? 'Save' : 'Create project' ?></button>
        <a class="btn" href="/admin/projects">Cancel</a>
      </div>
    </form>
  </section>
</main>
