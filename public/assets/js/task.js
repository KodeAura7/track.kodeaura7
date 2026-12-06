// Task detail page: save edits, change status, assign / hand back, post comments - all without a reload.
// The server page works without this file (plain forms); this only makes it smoother.
(function () {
  'use strict';

  var page = document.querySelector('[data-task-page]');
  if (!page) return;
  var taskId = page.getAttribute('data-task-id');
  var csrf = page.getAttribute('data-csrf');
  var alertBox = document.getElementById('task-alert');
  var noticeBox = document.getElementById('task-notice');
  var MSG_SAVE_FAILED = "We couldn't save your changes. Please try again.";
  var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  var STATUS_LABELS = { todo: 'To Do', in_progress: 'In Progress', waiting_on_client: 'Waiting on Client', done: 'Done' };

  function show(box, text) { box.textContent = text; box.hidden = false; box.scrollIntoView({ block: 'nearest' }); }
  function hideMessages() { alertBox.hidden = true; noticeBox.hidden = true; }

  // A notice that must survive the reload that follows a change.
  try {
    var pending = sessionStorage.getItem('ka7.notice');
    if (pending) { sessionStorage.removeItem('ka7.notice'); show(noticeBox, pending); }
  } catch (e) { /* ignore */ }
  function reloadWith(text) {
    try { sessionStorage.setItem('ka7.notice', text); } catch (e) { /* ignore */ }
    window.location.reload();
  }

  function post(url, body) {
    return fetch(url, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': csrf },
      body: JSON.stringify(body)
    }).then(function (res) {
      return res.json().catch(function () { return {}; }).then(function (data) {
        if (res.status === 401) { window.location.href = '/login'; }
        data.ok = res.ok && data.ok !== false;
        return data;
      });
    });
  }

  function busy(btn, on) {
    if (!btn) return;
    btn.disabled = on;
    btn.classList.toggle('is-loading', on);
  }

  // ---- form error helpers ----------------------------------------------------------------------
  function clearErrors(form) {
    form.querySelectorAll('.field.has-error').forEach(function (f) { f.classList.remove('has-error'); });
    form.querySelectorAll('[data-error]').forEach(function (s) { s.hidden = true; s.textContent = ''; });
    var fe = form.querySelector('[data-form-error]');
    if (fe) fe.hidden = true;
  }
  function showErrors(form, res, fallback) {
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
    if (first) { first.focus(); return; }
    var fe = form.querySelector('[data-form-error]');
    if (fe) { fe.textContent = res.error || fallback; fe.hidden = false; }
    else show(alertBox, res.error || fallback);
  }

  // ---- Edit form (fields, then status) -----------------------------------------------------------
  var editForm = document.getElementById('edit-form');
  var editBox = document.getElementById('edit-form-box');
  if (editForm) {
    var cancel = document.getElementById('edit-cancel');
    if (cancel) cancel.addEventListener('click', function () {
      editForm.reset(); clearErrors(editForm); editBox.open = false;
    });

    editForm.addEventListener('submit', function (e) {
      e.preventDefault();
      hideMessages(); clearErrors(editForm);
      var btn = editForm.querySelector('button[type="submit"]');
      var title = editForm.elements.title;
      var fields = {};
      ['title', 'description', 'due_date'].forEach(function (k) { if (editForm.elements[k]) fields[k] = editForm.elements[k].value; });
      var statusSel = editForm.elements.status;
      var newStatus = statusSel && statusSel.value !== statusSel.getAttribute('data-current') ? statusSel.value : null;
      busy(btn, true);

      var step = Object.keys(fields).length ? post('/api/tasks/' + taskId, fields) : Promise.resolve({ ok: true });
      step.then(function (res) {
        if (!res.ok) { busy(btn, false); showErrors(editForm, res, MSG_SAVE_FAILED); return null; }
        if (newStatus === null) { reloadWith('Changes saved.'); return null; }
        return post('/api/tasks/' + taskId + '/status', { status: newStatus }).then(function (r2) {
          if (!r2.ok) { busy(btn, false); showErrors(editForm, r2, MSG_SAVE_FAILED); return; }
          reloadWith(Object.keys(fields).length ? 'Changes saved. Moved to ' + STATUS_LABELS[newStatus] + '.' : 'Moved to ' + STATUS_LABELS[newStatus] + '.');
        });
      }).catch(function () {
        busy(btn, false);
        showErrors(editForm, {}, MSG_SAVE_FAILED);
      });
    });
  }

  // ---- Assign buttons ----------------------------------------------------------------------------
  document.querySelectorAll('[data-assign-form]').forEach(function (form) {
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      hideMessages();
      var btn = form.querySelector('button');
      busy(btn, true);
      var isClient = page.getAttribute('data-my-role') === 'client';
      post('/api/tasks/' + taskId + '/assign', { assignee_user_id: form.elements.assignee_user_id.value }).then(function (res) {
        if (!res.ok) { busy(btn, false); show(alertBox, res.error || MSG_SAVE_FAILED); return; }
        var name = res.task && res.task.assignee_name;
        reloadWith(isClient ? "Handed back to KodeAura7. We've let them know by email."
          : 'Assigned to ' + name + ". We've let them know by email.");
      }).catch(function () { busy(btn, false); show(alertBox, MSG_SAVE_FAILED); });
    });
  });

  // ---- Comments ----------------------------------------------------------------------------------
  var cForm = document.getElementById('comment-form');
  var list = document.getElementById('comment-list');
  var emptyBox = document.getElementById('no-comments');
  var countEl = document.getElementById('comment-count');

  function initials(name) {
    var parts = String(name).trim().split(/\s+/).filter(Boolean).slice(0, 2);
    return parts.map(function (p) { return p.charAt(0).toUpperCase(); }).join('') || '?';
  }
  function fmt(createdAt) {
    var m = /^(\d+)-(\d+)-(\d+)[ T](\d+):(\d+)/.exec(createdAt || '');
    return m ? parseInt(m[3], 10) + ' ' + MONTHS[parseInt(m[2], 10) - 1] + ', ' + m[4] + ':' + m[5] : '';
  }
  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text !== undefined) n.textContent = text;
    return n;
  }
  function addComment(c) {
    var wrap = el('div', 'comment');
    wrap.appendChild(el('span', 'avatar' + (c.author_role === 'owner' ? ' owner' : ''), initials(c.author_name))).setAttribute('aria-hidden', 'true');
    var body = el('div', 'comment-body');
    var head = el('div', 'comment-head');
    head.appendChild(el('strong', '', c.author_name));
    var t = el('time', '', c.time_label || fmt(c.created_at));
    t.setAttribute('datetime', String(c.created_at).replace(' ', 'T') + 'Z');
    head.appendChild(t);
    var p = el('p');
    p.innerHTML = c.body_html; // server-escaped, newlines already <br>
    body.appendChild(head); body.appendChild(p);
    wrap.appendChild(body);
    list.appendChild(wrap);
    countEl.textContent = list.children.length;
    emptyBox.hidden = true;
  }

  if (cForm) {
    cForm.addEventListener('submit', function (e) {
      e.preventDefault();
      hideMessages(); clearErrors(cForm);
      var btn = cForm.querySelector('button[type="submit"]');
      var ta = cForm.elements.body;
      if (!ta.value.trim()) { showErrors(cForm, { errors: { body: 'Please write something before posting.' } }); return; }
      busy(btn, true);
      post('/api/tasks/' + taskId + '/comments', { body: ta.value }).then(function (res) {
        busy(btn, false);
        if (!res.ok) { showErrors(cForm, res, MSG_SAVE_FAILED); return; }
        addComment(res.comment);
        ta.value = '';
        show(noticeBox, 'Comment posted.');
      }).catch(function () { busy(btn, false); showErrors(cForm, {}, MSG_SAVE_FAILED); });
    });
  }
})();
