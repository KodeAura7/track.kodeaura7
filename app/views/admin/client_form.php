<?php
// Admin > Add / edit client. Vars: $client (null when adding), $errors, $old, $notice, $flash_error.
$editing = $client !== null;
$title = $editing ? 'Edit client' : 'Add client';
$tab = 'clients';
$val = static fn (string $k): string => (string) ($old[$k] ?? '');
$err = static fn (string $k): string => (string) ($errors[$k] ?? '');
$action = $editing ? '/admin/clients/' . (int) $client['id'] : '/admin/clients';
?>
<main class="container stack" id="main">
  <p class="breadcrumb flush"><a href="/admin/clients">Clients</a> / <?= $editing ? e($client['name']) : 'Add client' ?></p>
  <h1><?= e($title) ?></h1>

  <section class="panel" aria-labelledby="details-h">
    <h2 class="panel-title" id="details-h"><?= $editing ? 'Details' : 'New client' ?></h2>
    <form class="stack" method="post" action="<?= e($action) ?>" novalidate data-loading="Saving...">
      <?= csrf_field() ?>
      <?php if ($err('_form') !== ''): ?><div class="alert alert-error" role="alert"><?= e($err('_form')) ?></div><?php endif; ?>
      <div class="form-grid">
        <div class="field<?= $err('name') !== '' ? ' has-error' : '' ?>">
          <label for="c-name">Name</label>
          <input class="input" id="c-name" name="name" maxlength="150" required value="<?= e($val('name')) ?>"
                 <?= $err('name') !== '' ? 'aria-invalid="true" aria-describedby="c-name-err" autofocus' : '' ?>>
          <?php if ($err('name') !== ''): ?><span class="field-error" id="c-name-err"><?= e($err('name')) ?></span><?php endif; ?>
        </div>
        <div class="field<?= $err('company') !== '' ? ' has-error' : '' ?>">
          <label for="c-company">Company <span class="muted">(optional)</span></label>
          <input class="input" id="c-company" name="company" maxlength="150" value="<?= e($val('company')) ?>"
                 <?= $err('company') !== '' ? 'aria-invalid="true" aria-describedby="c-company-err"' : '' ?>>
          <?php if ($err('company') !== ''): ?><span class="field-error" id="c-company-err"><?= e($err('company')) ?></span><?php endif; ?>
        </div>
        <div class="field<?= $err('email') !== '' ? ' has-error' : '' ?>">
          <label for="c-email">Email</label>
          <input class="input" id="c-email" name="email" type="email" maxlength="190" required autocomplete="off" value="<?= e($val('email')) ?>"
                 <?= $err('email') !== '' ? 'aria-invalid="true" aria-describedby="c-email-err"' : '' ?>>
          <?php if ($err('email') !== ''): ?><span class="field-error" id="c-email-err"><?= e($err('email')) ?></span><?php endif; ?>
        </div>
        <?php if (!$editing): ?>
        <div class="field<?= $err('password') !== '' ? ' has-error' : '' ?>">
          <label for="c-password">Password</label>
          <input class="input" id="c-password" name="password" type="text" minlength="8" maxlength="72" required autocomplete="off"
                 aria-describedby="c-password-hint<?= $err('password') !== '' ? ' c-password-err' : '' ?>"<?= $err('password') !== '' ? ' aria-invalid="true"' : '' ?>>
          <span class="field-hint" id="c-password-hint">At least 8 characters. Share it with your client safely.</span>
          <?php if ($err('password') !== ''): ?><span class="field-error" id="c-password-err"><?= e($err('password')) ?></span><?php endif; ?>
        </div>
        <?php endif; ?>
      </div>
      <div class="row">
        <button class="btn btn-primary" type="submit"><?= $editing ? 'Save' : 'Add client' ?></button>
        <a class="btn" href="/admin/clients">Cancel</a>
      </div>
    </form>
  </section>

  <?php if ($editing): ?>
  <section class="panel" id="reset-password" aria-labelledby="reset-h">
    <h2 class="panel-title" id="reset-h">Reset password for <?= e($client['name']) ?></h2>
    <form class="stack" method="post" action="/admin/clients/<?= (int) $client['id'] ?>/password" data-loading="Saving..."
          data-confirm-title="Reset password for <?= e($client['name']) ?>?"
          data-confirm-text="Their old password will stop working straight away." data-confirm-button="Reset password" data-confirm-kind="primary">
      <?= csrf_field() ?>
      <p class="muted flush">Choose a new password. Their old one will stop working straight away.</p>
      <div class="field">
        <label for="r-password">New password</label>
        <input class="input" id="r-password" name="password" type="text" minlength="8" maxlength="72" required autocomplete="off" aria-describedby="r-password-hint">
        <span class="field-hint" id="r-password-hint">At least 8 characters. Share it with your client safely.</span>
      </div>
      <div><button class="btn btn-primary" type="submit">Reset password</button></div>
    </form>
  </section>
  <?php endif; ?>
</main>
<?php if ($editing): ?>
<?php require __DIR__ . '/_dialogs.php'; ?>
<script src="/assets/js/admin.js" defer></script>
<?php endif; ?>
