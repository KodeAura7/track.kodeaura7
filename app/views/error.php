<?php $title = $title ?? 'Error'; ?>
<main class="container" id="main">
  <div class="empty">
    <h1><?= e($title) ?></h1>
    <p class="muted"><?= e($message) ?></p>
    <p><a class="btn btn-primary" href="/projects">Back to projects</a></p>
  </div>
</main>
