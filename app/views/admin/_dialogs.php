<?php
// Shared pop-ups for the client pages. Wording: docs/COPY.md section 8 (Confirmations).
// admin.js fills in the client name and the form action. Without JS the pages still work:
// Reset password links to the edit page, and the buttons post directly.
?>
<dialog class="dialog" id="confirm-dialog" aria-labelledby="confirm-title" aria-describedby="confirm-text">
  <h2 id="confirm-title"></h2>
  <p class="muted" id="confirm-text"></p>
  <div class="row dialog-actions">
    <button type="button" class="btn btn-danger" id="confirm-ok"></button>
    <button type="button" class="btn" data-close-dialog>Cancel</button>
  </div>
</dialog>

<dialog class="dialog" id="reset-dialog" aria-labelledby="reset-title" aria-describedby="reset-text">
  <form method="post" action="" id="reset-form" novalidate>
    <?= csrf_field() ?>
    <h2 id="reset-title"></h2>
    <p class="muted" id="reset-text">Choose a new password. Their old one will stop working straight away.</p>
    <div class="field">
      <label for="reset-password-input">New password</label>
      <input class="input" id="reset-password-input" name="password" type="text" minlength="8" maxlength="72" autocomplete="off" required>
      <span class="field-hint">At least 8 characters. Share it with your client safely.</span>
    </div>
    <div class="row dialog-actions">
      <button type="submit" class="btn btn-primary">Reset password</button>
      <button type="button" class="btn" data-close-dialog>Cancel</button>
    </div>
  </form>
</dialog>
