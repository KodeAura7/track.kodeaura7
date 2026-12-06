<?php
// Admin > Clients. Vars: $clients, $notice, $flash_error.
$title = 'Clients';
$tab = 'clients';
?>
<main class="container stack" id="main">
  <div class="row between">
    <h1>Admin</h1>
    <?php require __DIR__ . '/_tabs.php'; ?>
  </div>

  <section class="stack" aria-labelledby="clients-h">
    <div class="row between">
      <h2 id="clients-h">Clients</h2>
      <a class="btn btn-primary btn-sm" href="/admin/clients/new">Add client</a>
    </div>

    <?php if (!$clients): ?>
    <div class="empty">
      <h2>No clients yet</h2>
      <p class="muted">Add your first client to give them a login.</p>
      <a class="btn btn-primary" href="/admin/clients/new">Add client</a>
    </div>
    <?php else: ?>
    <div class="table-wrap">
      <table class="table admin-table">
        <thead>
          <tr><th scope="col">Client</th><th scope="col">Email</th><th scope="col">Status</th><th scope="col">Can create tasks</th><th scope="col"><span class="sr-only">Actions</span></th></tr>
        </thead>
        <tbody>
        <?php foreach ($clients as $c):
            $id = (int) $c['id'];
            $active = (int) $c['is_active'] === 1;
            $can = (int) $c['can_create_tasks'] === 1;
            $name = (string) $c['name'];
        ?>
          <tr>
            <td data-label="Client">
              <span class="cell-main"><strong class="wrap"><?= e($name) ?></strong>
              <?php if (($c['company'] ?? '') !== ''): ?><span class="muted small wrap"><?= e($c['company']) ?></span><?php endif; ?></span>
            </td>
            <td data-label="Email" class="wrap"><?= e($c['email']) ?></td>
            <td data-label="Status">
              <?php if ($active): ?><span class="badge badge-done">Active</span><?php else: ?><span class="badge badge-off">Deactivated</span><?php endif; ?>
            </td>
            <td data-label="Can create tasks">
              <form method="post" action="/admin/clients/<?= $id ?>/can-create" class="row switch-form">
                <?= csrf_field() ?>
                <input type="hidden" name="can_create_tasks" value="0">
                <label class="switch">
                  <input type="checkbox" role="switch" name="can_create_tasks" value="1" data-autosubmit<?= $can ? ' checked' : '' ?>
                         aria-label="<?= e($name) ?> can create tasks">
                  <span class="track"></span>
                </label>
                <noscript><button class="btn btn-sm" type="submit">Save</button></noscript>
              </form>
            </td>
            <td class="cell-actions">
              <a class="btn btn-sm" href="/admin/clients/<?= $id ?>/edit" aria-label="Edit <?= e($name) ?>">Edit</a>
              <a class="btn btn-sm" href="/admin/clients/<?= $id ?>/edit#reset-password" data-reset-password data-client-id="<?= $id ?>"
                 data-client-name="<?= e($name) ?>" aria-label="Reset password for <?= e($name) ?>">Reset password</a>
              <?php if ($active): ?>
              <form method="post" action="/admin/clients/<?= $id ?>/deactivate" data-confirm-title="Deactivate <?= e($name) ?>?"
                    data-confirm-text="They won't be able to sign in. Their projects and tasks are kept. You can switch them back on any time."
                    data-confirm-button="Deactivate">
                <?= csrf_field() ?>
                <button class="btn btn-sm btn-danger" type="submit" aria-label="Deactivate <?= e($name) ?>">Deactivate</button>
              </form>
              <?php else: ?>
              <form method="post" action="/admin/clients/<?= $id ?>/reactivate" data-confirm-title="Reactivate <?= e($name) ?>?"
                    data-confirm-text="They will be able to sign in again." data-confirm-button="Reactivate" data-confirm-kind="primary">
                <?= csrf_field() ?>
                <button class="btn btn-sm" type="submit" aria-label="Reactivate <?= e($name) ?>">Reactivate</button>
              </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <p class="muted small">"Can create tasks": when on, this client can add their own tasks.</p>
    <?php endif; ?>
  </section>
</main>
<?php require __DIR__ . '/_dialogs.php'; ?>
<script src="/assets/js/admin.js" defer></script>
