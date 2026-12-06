<?php
// Project board + list view. Vars: user, board (project, columns, can_create_tasks), statuses, assignees, view.
// Both views are rendered; CSS shows one (data-view). assets/js/board.js adds drag and drop, the status
// drop-downs, the board/list switch memory and the New task dialog.
$project = $board['project'];
$title = $project['name'];
$canCreate = (bool) $board['can_create_tasks'];
$isOwner = $user['role'] === 'owner';
$today = date('Y-m-d');
$total = 0;
foreach ($board['columns'] as $col) {
    $total += count($col['tasks']);
}
$badgeClass = ['todo' => 'badge-todo', 'in_progress' => 'badge-prog', 'waiting_on_client' => 'badge-wait', 'done' => 'badge-done'];
$initials = static function (?string $name): string {
    $parts = preg_split('/\s+/', trim((string) $name)) ?: [];
    $out = '';
    foreach (array_slice(array_filter($parts), 0, 2) as $p) {
        $out .= mb_strtoupper(mb_substr($p, 0, 1));
    }
    return $out !== '' ? $out : '?';
};
$dueText = static fn (?string $d): string => $d ? date('j M', strtotime($d)) : '';
$isOverdue = static fn (array $t) => $t['due_date'] && $t['due_date'] < $today && $t['status'] !== 'done';
// Assignee: owner avatar (filled) unless the task is with the project's client.
$assigneeHtml = static function (array $t) use ($project, $initials): string {
    if ($t['assignee_user_id'] === null) {
        return '<span class="assignee muted"><span class="avatar unassigned" aria-hidden="true">–</span>Unassigned</span>';
    }
    $isClient = (int) $t['assignee_user_id'] === (int) $project['client_id'];
    return '<span class="assignee"><span class="avatar' . ($isClient ? '' : ' owner') . '" aria-hidden="true">'
        . e($initials($t['assignee_name'])) . '</span>' . e($t['assignee_name']) . '</span>';
};
$dueHtml = static function (array $t) use ($dueText, $isOverdue): string {
    if (!$t['due_date']) {
        return '<span class="due" data-due="">No date</span>';
    }
    $over = $isOverdue($t);
    return '<span class="due' . ($over ? ' overdue' : '') . '" data-due="' . e($t['due_date']) . '">'
        . e($dueText($t['due_date'])) . '<span class="overdue-label"> (overdue)</span></span>';
};
?>
<main class="container stack" id="main">
  <div class="breadcrumb"><a href="/projects">Projects</a> / <?= e($project['name']) ?></div>
  <div class="row between">
    <div>
      <h1><?= e($project['name']) ?></h1>
      <?php if ($isOwner): ?><span class="muted board-client"><?= e($project['client_name']) ?></span><?php endif; ?>
    </div>
    <div class="row">
      <?php if ($total > 0): ?>
      <nav class="seg" aria-label="View" id="view-switch">
        <a href="?view=board" data-view="board"<?= $view === 'board' ? ' aria-current="page"' : '' ?>>Board</a>
        <a href="?view=list" data-view="list"<?= $view === 'list' ? ' aria-current="page"' : '' ?>>List</a>
      </nav>
      <?php endif; ?>
      <?php if ($canCreate): ?>
      <button type="button" class="btn btn-primary" id="new-task-btn" aria-haspopup="dialog" hidden>+ New task</button>
      <?php endif; ?>
    </div>
  </div>

  <div id="board-alert" class="alert alert-error" role="alert" hidden></div>
  <div id="board-notice" class="alert alert-success" role="status" hidden></div>

  <?php if ($total === 0): ?>
  <div class="empty">
    <h2>No tasks yet</h2>
    <?php if ($canCreate): ?>
    <p class="muted"><?= $isOwner ? 'Add the first task for this project.' : 'Nothing here yet. You can add a task if you need something done.' ?></p>
    <?php else: ?>
    <p class="muted">Nothing here yet. We will add tasks as the work starts.</p>
    <?php endif; ?>
  </div>
  <?php else: ?>
  <div class="board-page" id="board-page" data-view="<?= e($view) ?>" data-project-id="<?= (int) $project['id'] ?>"
       data-today="<?= e($today) ?>" data-csrf="<?= e(csrf_token()) ?>" data-forced-view="<?= isset($_GET['view']) ? '1' : '0' ?>">
    <script src="/assets/js/view-pref.js"></script>

    <div class="board" id="board-view" aria-label="Task board">
      <?php foreach ($board['columns'] as $status => $col): $n = count($col['tasks']); ?>
      <section class="column" data-status="<?= e($status) ?>" aria-labelledby="col-<?= e($status) ?>">
        <div class="column-head"><h2 id="col-<?= e($status) ?>"><?= e($col['label']) ?></h2><span class="count" aria-label="<?= $n ?> tasks"><?= $n ?></span></div>
        <div class="cards">
          <?php foreach ($col['tasks'] as $t): $canMove = (bool) $t['can_move']; ?>
          <article class="card<?= $canMove ? ' is-movable' : '' ?>" data-task-id="<?= (int) $t['id'] ?>" data-status="<?= e($status) ?>" data-can-move="<?= $canMove ? '1' : '0' ?>">
            <a class="card-title" href="/tasks/<?= (int) $t['id'] ?>" draggable="false"><?= e($t['title']) ?></a>
            <div class="card-meta"><?= $assigneeHtml($t) ?><?= $dueHtml($t) ?></div>
            <?php if ($canMove): ?>
            <div class="card-move field">
              <label for="move-<?= (int) $t['id'] ?>">Status</label>
              <select id="move-<?= (int) $t['id'] ?>" data-move-select aria-label="Status of <?= e($t['title']) ?>">
                <?php foreach ($statuses as $key => $label): ?>
                <option value="<?= e($key) ?>"<?= $key === $status ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <?php endif; ?>
          </article>
          <?php endforeach; ?>
          <div class="column-empty"><span class="when-wide">Drop a task here</span><span class="when-narrow">No tasks</span></div>
        </div>
      </section>
      <?php endforeach; ?>
    </div>

    <div class="table-wrap" id="list-view">
      <table class="table">
        <caption class="sr-only">Tasks in <?= e($project['name']) ?></caption>
        <thead><tr><th scope="col">Task</th><th scope="col">Status</th><th scope="col">Assignee</th><th scope="col">Due</th></tr></thead>
        <tbody>
          <?php foreach ($board['columns'] as $status => $col): foreach ($col['tasks'] as $t): ?>
          <tr data-task-id="<?= (int) $t['id'] ?>" data-status="<?= e($status) ?>">
            <td data-label="Task"><a class="row-link" href="/tasks/<?= (int) $t['id'] ?>"><?= e($t['title']) ?></a></td>
            <td data-label="Status"><span class="badge <?= $badgeClass[$status] ?>" data-status-badge><?= e($col['label']) ?></span></td>
            <td data-label="Assignee"><?= $assigneeHtml($t) ?></td>
            <td data-label="Due"><?= $dueHtml($t) ?></td>
          </tr>
          <?php endforeach; endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
  <?php endif; ?>
</main>

<?php if ($canCreate): ?>
<dialog class="dialog" id="new-task-dialog" aria-labelledby="new-task-title">
  <form method="post" action="/projects/<?= (int) $project['id'] ?>/tasks" id="new-task-form" novalidate>
    <?= csrf_field() ?>
    <h2 id="new-task-title">New task</h2>
    <div class="alert alert-error" role="alert" data-form-error hidden></div>
    <div class="field" data-field="title">
      <label for="nt-title">Title</label>
      <input class="input" id="nt-title" name="title" maxlength="150" required>
      <span class="field-error" data-error hidden></span>
    </div>
    <div class="field" data-field="description">
      <label for="nt-desc">Description <span class="muted">(optional)</span></label>
      <textarea id="nt-desc" name="description" rows="3"></textarea>
      <span class="field-error" data-error hidden></span>
    </div>
    <div class="form-grid">
      <div class="field" data-field="due_date">
        <label for="nt-due">Due date <span class="muted">(optional)</span></label>
        <input class="input" type="date" id="nt-due" name="due_date">
        <span class="field-error" data-error hidden></span>
      </div>
      <div class="field" data-field="assignee_user_id">
        <label for="nt-assignee">Assign to</label>
        <select id="nt-assignee" name="assignee_user_id">
          <option value="">Nobody yet</option>
          <?php foreach ($assignees as $a): ?>
          <option value="<?= (int) $a['id'] ?>"><?= e($a['role'] === 'owner' ? 'KodeAura7' : $a['name']) ?></option>
          <?php endforeach; ?>
        </select>
        <span class="field-error" data-error hidden></span>
      </div>
      <div class="field" data-field="status">
        <label for="nt-status">Status</label>
        <select id="nt-status" name="status">
          <?php foreach ($statuses as $key => $label): ?>
          <option value="<?= e($key) ?>"><?= e($label) ?></option>
          <?php endforeach; ?>
        </select>
        <span class="field-error" data-error hidden></span>
      </div>
    </div>
    <div class="row dialog-actions">
      <button type="submit" class="btn btn-primary">Add task</button>
      <button type="button" class="btn" data-close-dialog>Cancel</button>
    </div>
  </form>
</dialog>
<?php endif; ?>
<script src="/assets/js/board.js" defer></script>
