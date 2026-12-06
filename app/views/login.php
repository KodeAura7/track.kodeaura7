<?php $title = 'Sign in'; $bare = true; ?>
<main class="auth" id="main">
  <div class="auth-box">
    <div class="brand"><img src="/assets/img/logo-placeholder.svg" alt="KodeAura7 Tracker"></div>
    <h1>Sign in</h1>
    <p class="muted auth-sub">Welcome back. Sign in to see your projects.</p>
    <form class="panel stack" method="post" action="/login" novalidate data-loading="Signing in...">
      <?= csrf_field() ?>
      <?php if (!empty($notice)): ?><div class="alert alert-success" role="status"><?= e($notice) ?></div><?php endif; ?>
      <?php if (!empty($error)): ?><div class="alert alert-error" role="alert"><?= e($error) ?></div><?php endif; ?>
      <div class="field">
        <label for="email">Email</label>
        <input class="input" id="email" name="email" type="email" maxlength="190" autocomplete="username" placeholder="you@example.com" value="<?= e($email) ?>" required<?= empty($error) ? ' autofocus' : '' ?>>
      </div>
      <div class="field">
        <label for="password">Password</label>
        <div class="input-group">
          <input class="input" id="password" name="password" type="password" autocomplete="current-password" required<?= !empty($error) ? ' autofocus' : '' ?>>
          <button class="btn btn-sm pw-toggle" type="button" data-toggle-password="password" aria-controls="password" hidden>Show</button>
        </div>
      </div>
      <button class="btn btn-primary btn-block" type="submit">Sign in</button>
    </form>
    <p class="muted auth-help">No account yet, or forgot your password? Please contact KodeAura7 and we will set it up for you.</p>
  </div>
</main>
