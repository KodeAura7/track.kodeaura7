<?php
// Task detail. Vars: user, task, status_label, statuses, comments, can_edit, can_change_status, can_assign,
// assign_options, can_comment. assets/js/task.js adds in-place saving, assigning and posting comments;
// every control is also a plain form, so the page works without JavaScript.
$title = $task['title'];
$isOwner = $user['role'] === 'owner';
$canModify = $can_edit || $can_change_status;
$today = date('Y-m-d');
$badgeClass = ['todo' => 'badge-todo', 'in_progress' => 'badge-prog', 'waiting_on_client' => 'badge-wait', 'done' => 'badge-done'];
$due = $task['due_date'];
$overdue = $due && $due < $today && $task['status'] !== 'done';
$assigneeId = $task['assignee_user_id'] === null ? null : (int) $task['assignee_user_id'];
$assigneeName = $assigneeId === null ? 'Unassigned'
    : $task['assignee_name'] . ($assigneeId === (int) $user['id'] ? ' (you)' : '');
$tid = (int) $task['id'];
$fmtTime = static fn (string $t): string => date('j M, H:i', strtotime($t));

// Assign buttons: owner -> client and -> me; client -> back to the owner. Never offer the current assignee.
$assignButtons = [];
if ($can_assign) {
    foreach ($assign_options as $o) {
        if ((int) $o['id'] === $assigneeId) {
            continue;
        }
        if ($isOwner) {
            if ($o['role'] === 'client') {
                $assignButtons[] = [(int) $o['id'], 'Assign to ' . $o['name']];
            } elseif ((int) $o['id'] === (int) $user['id']) {
                $assignButtons[] = [(int) $o['id'], 'Assign to me'];
            }
        } elseif ($o['role'] === 'owner') {
            $assignButtons[] = [(int) $o['id'], 'Hand back to KodeAura7'];
            break; // one owner login: one button
        }
    }
}
?>
<main class="container stack" id="main" data-task-page data-task-id="<?= $tid ?>" data-csrf="<?= e(csrf_token()) ?>"
      data-me="<?= (int) $user['id'] ?>" data-my-role="<?= e($user['role']) ?>">
  <div class="breadcrumb">
    <a href="/projects">Projects</a> / <a href="/projects/<?= (int) $task['project_id'] ?>"><?= e($task['project_name']) ?></a> / <?= e($task['title']) ?>
  </div>
  <p class="back-link"><a href="/projects/<?= (int) $task['project_id'] ?>">&larr; Back to <?= e($task['project_name']) ?></a></p>

  <div id="task-alert" class="alert alert-error" role="alert" hidden></div>
  <div id="task-notice" class="alert alert-success" role="status" hidden></div>

  <div class="task-layout">
    <div class="stack">
      <div class="panel stack">
        <div class="row between">
          <p class="muted flush">Project: <a href="/projects/<?= (int) $task['project_id'] ?>"><?= e($task['project_name']) ?></a></p>
        </div>
        <h1 id="task-title"><?= e($task['title']) ?></h1>
        <div><span class="badge <?= $badgeClass[$task['status']] ?>" id="task-badge"><?= e($status_label) ?></span></div>
        <?php if ($task['description'] !== null && trim($task['description']) !== ''): ?>
        <p class="wrap"><?= nl2br(e($task['description']), false) ?></p>
        <?php else: ?>
        <p class="muted flush">No description.</p>
        <?php endif; ?>

        <?php if ($can_edit || $can_change_status): ?>
        <details class="edit-box" id="edit-form-box">
          <summary class="btn btn-sm">Edit</summary>
          <form id="edit-form" class="stack" method="post" action="/tasks/<?= $tid ?>" novalidate>
            <?= csrf_field() ?>
            <div class="alert alert-error" role="alert" data-form-error hidden></div>
            <?php if ($can_edit): ?>
            <div class="field" data-field="title">
              <label for="et-title">Title</label>
              <input class="input" id="et-title" name="title" maxlength="150" required value="<?= e($task['title']) ?>">
              <span class="field-error" data-error hidden></span>
            </div>
            <div class="field" data-field="description">
              <label for="et-desc">Description</label>
              <textarea id="et-desc" name="description" rows="4" placeholder="Add any details that will help."><?= e($task['description']) ?></textarea>
              <span class="field-error" data-error hidden></span>
            </div>
            <div class="field" data-field="due_date">
              <label for="et-due">Due date <span class="muted">(optional)</span></label>
              <input class="input" type="date" id="et-due" name="due_date" value="<?= e($due) ?>">
              <span class="field-error" data-error hidden></span>
            </div>
            <?php endif; ?>
            <?php if ($can_change_status): ?>
            <div class="field" data-field="status">
              <label for="et-status">Status</label>
              <select id="et-status" name="status" data-current="<?= e($task['status']) ?>">
                <?php foreach ($statuses as $key => $label): ?>
                <option value="<?= e($key) ?>"<?= $key === $task['status'] ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
              </select>
              <span class="field-error" data-error hidden></span>
            </div>
            <?php endif; ?>
            <div class="row">
              <?php if ($can_edit): ?><button type="submit" class="btn btn-primary">Save</button><?php endif; ?>
              <button type="button" class="btn" id="edit-cancel">Cancel</button>
            </div>
          </form>
          <?php if (!$can_edit): ?>
          <noscript><p class="muted">Turn on JavaScript to change the status here.</p></noscript>
          <?php endif; ?>
        </details>
        <?php endif; ?>
      </div>

      <section class="panel" aria-labelledby="cm">
        <h2 class="panel-title" id="cm">Comments (<span id="comment-count"><?= count($comments) ?></span>)</h2>
        <div class="stack">
          <div id="comment-list" class="stack">
            <?php foreach ($comments as $c): ?>
            <div class="comment">
              <span class="avatar<?= $c['author_role'] === 'owner' ? ' owner' : '' ?>" aria-hidden="true"><?= e(initials($c['author_name'])) ?></span>
              <div class="comment-body">
                <div class="comment-head"><strong><?= e($c['author_name']) ?></strong><time datetime="<?= e(str_replace(' ', 'T', $c['created_at'])) ?>"><?= e($fmtTime($c['created_at'])) ?></time></div>
                <p><?= $c['body_html'] ?></p>
              </div>
            </div>
            <?php endforeach; ?>
          </div>
          <div class="empty-inline" id="no-comments"<?= $comments ? ' hidden' : '' ?>>
            <strong>No comments yet</strong>
            <p class="muted flush">Write the first comment below.</p>
          </div>
          <form id="comment-form" class="stack" method="post" action="/tasks/<?= $tid ?>/comments" novalidate>
            <?= csrf_field() ?>
            <div class="field" data-field="body">
              <label for="c-body">Add a comment</label>
              <textarea id="c-body" name="body" rows="3" maxlength="5000" placeholder="Write a comment..."></textarea>
              <span class="field-error" data-error hidden></span>
            </div>
            <div><button class="btn btn-primary" type="submit">Post comment</button></div>
          </form>
        </div>
      </section>
    </div>

    <aside class="panel side" aria-label="Task details">
      <dl>
        <div><dt>Status</dt><dd><span class="badge <?= $badgeClass[$task['status']] ?>"><?= e($status_label) ?></span></dd></div>
        <div><dt>Assigned to</dt><dd><?= e($assigneeName) ?></dd></div>
        <div><dt>Due date</dt><dd><?php if ($due): ?><span class="due<?= $overdue ? ' overdue' : '' ?>"><?= e(date('j M Y', strtotime($due))) ?><?= $overdue ? ' (overdue)' : '' ?></span><?php else: ?><span class="muted">Not set</span><?php endif; ?></dd></div>
        <?php if ($assignButtons): ?>
        <div class="stack" id="assign-box">
          <?php foreach ($assignButtons as [$id, $label]): ?>
          <form method="post" action="/tasks/<?= $tid ?>/assign" data-assign-form>
            <?= csrf_field() ?>
            <input type="hidden" name="assignee_user_id" value="<?= $id ?>">
            <button type="submit" class="btn btn-block"><?= e($label) ?></button>
          </form>
          <?php endforeach; ?>
          <span class="field-hint">The person it is assigned to gets an email.</span>
        </div>
        <?php endif; ?>
        <div class="muted small">Added by <?= e($task['creator_name'] ?? 'KodeAura7') ?></div>
      </dl>
    </aside>
  </div>
</main>
<script src="/assets/js/task.js" defer></script>
