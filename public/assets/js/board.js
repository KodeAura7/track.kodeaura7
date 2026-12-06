// Project board: view switch, drag and drop, status drop-downs, New task dialog.
// Server pages work without this file; it only adds the interactive parts.
(function () {
  'use strict';

  var page = document.getElementById('board-page');
  var alertBox = document.getElementById('board-alert');
  var noticeBox = document.getElementById('board-notice');
  var MSG_MOVE_FAILED = "We couldn't move that task. It has been put back. Please try again.";
  var BADGE = { todo: 'badge-todo', in_progress: 'badge-prog', waiting_on_client: 'badge-wait', done: 'badge-done' };

  function show(box, text) {
    if (!box) return;
    box.textContent = text;
    box.hidden = false;
  }
  function hide(box) { if (box) box.hidden = true; }

  // A notice that must survive a page reload (e.g. after adding a task).
  try {
    var pending = sessionStorage.getItem('ka7.notice');
    if (pending) { sessionStorage.removeItem('ka7.notice'); show(noticeBox, pending); }
  } catch (e) { /* ignore */ }

  // ---- shared fetch helper -------------------------------------------------------------------
  function post(url, body) {
    var csrf = (page && page.getAttribute('data-csrf')) ||
      (document.querySelector('#new-task-form [name="_csrf"]') || {}).value || '';
    return fetch(url, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': csrf },
      body: JSON.stringify(body)
    }).then(function (res) {
      return res.json().catch(function () { return {}; }).then(function (data) {
        if (res.status === 401) { window.location.href = '/login'; }
        data.httpStatus = res.status;
        data.ok = res.ok && data.ok !== false;
        return data;
      });
    });
  }

  // ---- New task dialog (works on the empty-project page too) ---------------------------------
  var dialog = document.getElementById('new-task-dialog');
  var newBtn = document.getElementById('new-task-btn');
  if (dialog && newBtn && typeof dialog.showModal === 'function') {
    var form = document.getElementById('new-task-form');
    newBtn.hidden = false;
    newBtn.addEventListener('click', function () {
      clearErrors();
      dialog.showModal();
      document.getElementById('nt-title').focus();
    });
    dialog.querySelectorAll('[data-close-dialog]').forEach(function (b) {
      b.addEventListener('click', function () { dialog.close(); });
    });
    dialog.addEventListener('click', function (e) { if (e.target === dialog) dialog.close(); }); // backdrop click
    dialog.addEventListener('close', function () { newBtn.focus(); });

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      clearErrors();
      var btn = form.querySelector('button[type="submit"]');
      btn.disabled = true; btn.classList.add('is-loading');
      var body = {};
      new FormData(form).forEach(function (v, k) { if (k !== '_csrf') body[k] = v; });
      var projectId = (page && page.getAttribute('data-project-id')) || form.getAttribute('action').match(/\d+/)[0];
      post('/api/projects/' + projectId + '/tasks', body).then(function (res) {
        if (res.ok) {
          try { sessionStorage.setItem('ka7.notice', 'Task added.'); } catch (err) { /* ignore */ }
          window.location.reload();
          return;
        }
        btn.disabled = false; btn.classList.remove('is-loading');
        showFormErrors(res);
      }).catch(function () {
        btn.disabled = false; btn.classList.remove('is-loading');
        showFormErrors({ error: "We couldn't add the task. Please try again." });
      });
    });

    function clearErrors() {
      form.querySelectorAll('.field.has-error').forEach(function (f) { f.classList.remove('has-error'); });
      form.querySelectorAll('[data-error]').forEach(function (s) { s.hidden = true; s.textContent = ''; });
      hide(form.querySelector('[data-form-error]'));
    }
    function showFormErrors(res) {
      var errors = res.errors || {};
      var first = null;
      Object.keys(errors).forEach(function (k) {
        var f = form.querySelector('[data-field="' + k + '"]');
        if (!f) return;
        f.classList.add('has-error');
        var s = f.querySelector('[data-error]');
        s.textContent = errors[k]; s.hidden = false;
        first = first || f.querySelector('input,select,textarea');
      });
      if (first) first.focus();
      else show(form.querySelector('[data-form-error]'), res.error || "We couldn't add the task. Please try again.");
    }
  }

  if (!page) return;

  // ---- Board / List switch --------------------------------------------------------------------
  var switcher = document.getElementById('view-switch');
  function setView(v, save) {
    page.setAttribute('data-view', v);
    if (switcher) {
      switcher.querySelectorAll('a').forEach(function (a) {
        if (a.getAttribute('data-view') === v) a.setAttribute('aria-current', 'page');
        else a.removeAttribute('aria-current');
      });
    }
    if (save) { try { localStorage.setItem('ka7.boardView', v); } catch (e) { /* ignore */ } }
  }
  setView(page.getAttribute('data-view') || 'board', false);
  if (switcher) {
    switcher.addEventListener('click', function (e) {
      var a = e.target.closest('a[data-view]');
      if (!a) return;
      e.preventDefault();
      setView(a.getAttribute('data-view'), true);
    });
  }

  // ---- Moving a task --------------------------------------------------------------------------
  var today = page.getAttribute('data-today');
  var columns = {};
  page.querySelectorAll('.column').forEach(function (c) { columns[c.getAttribute('data-status')] = c; });
  var columnLabels = {};
  Object.keys(columns).forEach(function (k) { columnLabels[k] = columns[k].querySelector('h2').textContent; });

  function listRow(id) { return page.querySelector('#list-view tr[data-task-id="' + id + '"]'); }

  function refreshCounts() {
    Object.keys(columns).forEach(function (k) {
      var n = columns[k].querySelectorAll('.card').length;
      var c = columns[k].querySelector('.count');
      c.textContent = n;
      c.setAttribute('aria-label', n + (n === 1 ? ' task' : ' tasks'));
    });
  }

  // Overdue = has a due date before today and the task is not Done.
  function refreshOverdue(container, status) {
    container.querySelectorAll('.due[data-due]').forEach(function (d) {
      var due = d.getAttribute('data-due');
      d.classList.toggle('overdue', !!due && due < today && status !== 'done');
    });
  }

  // Reflect a status in every place it is shown (card, select, list row).
  function applyStatus(card, status) {
    card.setAttribute('data-status', status);
    var sel = card.querySelector('[data-move-select]');
    if (sel) sel.value = status;
    refreshOverdue(card, status);
    var row = listRow(card.getAttribute('data-task-id'));
    if (row) {
      row.setAttribute('data-status', status);
      var badge = row.querySelector('[data-status-badge]');
      badge.className = 'badge ' + BADGE[status];
      badge.textContent = columnLabels[status];
      refreshOverdue(row, status);
    }
  }

  // Index among the cards of a column (the moved card excluded), used as the server-side position.
  function indexIn(cardsEl, card) {
    var list = Array.prototype.filter.call(cardsEl.querySelectorAll('.card'), function (c) { return c !== card; });
    var before = Array.prototype.filter.call(cardsEl.querySelectorAll('.card'), function (c) {
      return c === card ? false : (c.compareDocumentPosition(card) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0;
    });
    return Math.min(before.length, list.length);
  }

  // Optimistic move. `place` puts the card in its new spot; the old spot is remembered for rollback.
  function move(card, newStatus, place) {
    var oldStatus = card.getAttribute('data-status');
    var oldParent = card.parentNode;
    var oldNext = card.nextSibling;
    var id = card.getAttribute('data-task-id');
    hide(alertBox); hide(noticeBox);

    place();
    applyStatus(card, newStatus);
    refreshCounts();
    card.classList.add('is-saving');
    card.setAttribute('aria-busy', 'true');
    var position = indexIn(card.parentNode, card);

    function rollback(msg) {
      oldParent.insertBefore(card, oldNext);
      applyStatus(card, oldStatus);
      refreshCounts();
      show(alertBox, msg || MSG_MOVE_FAILED);
      alertBox.scrollIntoView({ block: 'nearest' });
    }

    return post('/api/tasks/' + id + '/status', { status: newStatus, position: position }).then(function (res) {
      card.classList.remove('is-saving'); card.removeAttribute('aria-busy');
      if (!res.ok) { rollback(MSG_MOVE_FAILED); return; }
      show(noticeBox, 'Moved to ' + columnLabels[newStatus] + '.');
    }).catch(function () {
      card.classList.remove('is-saving'); card.removeAttribute('aria-busy');
      rollback(MSG_MOVE_FAILED);
    });
  }

  // Drop-down (phones, keyboard, and anyone who prefers it).
  page.addEventListener('change', function (e) {
    var sel = e.target.closest('[data-move-select]');
    if (!sel) return;
    var card = sel.closest('.card');
    var to = sel.value;
    if (to === card.getAttribute('data-status')) return;
    move(card, to, function () { columns[to].querySelector('.cards').appendChild(card); });
    // applyStatus() set the select; if the move was rolled back it is reset there too.
  });

  // Drag and drop (HTML5). Only cards the user may move are draggable.
  var dragged = null;
  page.querySelectorAll('.card[data-can-move="1"]').forEach(function (c) { c.setAttribute('draggable', 'true'); });

  page.addEventListener('dragstart', function (e) {
    var card = e.target.closest && e.target.closest('.card[data-can-move="1"]');
    if (!card) { return; }
    dragged = card;
    card.classList.add('dragging');
    e.dataTransfer.effectAllowed = 'move';
    e.dataTransfer.setData('text/plain', card.getAttribute('data-task-id')); // Firefox needs data to start a drag
  });
  page.addEventListener('dragend', function () {
    if (dragged) dragged.classList.remove('dragging');
    dragged = null;
    clearTargets();
  });

  function clearTargets() {
    page.querySelectorAll('.column.drop-target').forEach(function (c) { c.classList.remove('drop-target'); });
  }
  // The card the dragged one should be placed before (null = end of column), from the pointer's Y.
  function cardAfterPoint(cardsEl, y) {
    var others = Array.prototype.filter.call(cardsEl.querySelectorAll('.card'), function (c) { return c !== dragged; });
    for (var i = 0; i < others.length; i++) {
      var r = others[i].getBoundingClientRect();
      if (y < r.top + r.height / 2) return others[i];
    }
    return null;
  }

  page.addEventListener('dragover', function (e) {
    var col = e.target.closest && e.target.closest('.column');
    if (!dragged || !col) return;
    e.preventDefault();
    e.dataTransfer.dropEffect = 'move';
    if (!col.classList.contains('drop-target')) { clearTargets(); col.classList.add('drop-target'); }
  });
  page.addEventListener('dragleave', function (e) {
    var col = e.target.closest && e.target.closest('.column');
    if (col && !col.contains(e.relatedTarget)) col.classList.remove('drop-target');
  });
  page.addEventListener('drop', function (e) {
    var col = e.target.closest && e.target.closest('.column');
    if (!dragged || !col) return;
    e.preventDefault();
    var card = dragged;
    var cardsEl = col.querySelector('.cards');
    var status = col.getAttribute('data-status');
    var ref = cardAfterPoint(cardsEl, e.clientY);
    clearTargets();
    card.classList.remove('dragging');
    dragged = null;
    // Dropped back exactly where it was: nothing to do.
    if (status === card.getAttribute('data-status') && (ref === card.nextElementSibling || (ref === null && !isFollowedByCard(card)))) return;
    move(card, status, function () {
      if (ref) cardsEl.insertBefore(card, ref); else cardsEl.appendChild(card);
    });
  });
  function isFollowedByCard(card) {
    var n = card.nextElementSibling;
    return !!n && n.classList.contains('card');
  }
})();
