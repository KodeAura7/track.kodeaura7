// Owner admin pages: confirm pop-ups, reset-password pop-up, and instant save for the toggles.
// Without this file the pages still work (links and plain form posts).
(function () {
  'use strict';

  var confirmDialog = document.getElementById('confirm-dialog');
  var resetDialog = document.getElementById('reset-dialog');
  var canDialog = confirmDialog && typeof confirmDialog.showModal === 'function';

  // Toggle "Can create tasks": saves as soon as it is switched. Disabled while saving.
  document.querySelectorAll('input[data-autosubmit]').forEach(function (box) {
    box.addEventListener('change', function () {
      var form = box.form;
      var hidden = document.createElement('input');
      hidden.type = 'hidden'; hidden.name = box.name; hidden.value = box.checked ? '1' : '0';
      form.appendChild(hidden);
      box.disabled = true; // blocks a second click while saving; the hidden field carries the value
      form.submit();
    });
  });

  if (!canDialog) return;

  document.querySelectorAll('[data-close-dialog]').forEach(function (b) {
    b.addEventListener('click', function () { b.closest('dialog').close(); });
  });
  [confirmDialog, resetDialog].forEach(function (d) {
    if (!d) return;
    d.addEventListener('click', function (e) { if (e.target === d) d.close(); }); // backdrop click
  });

  // Confirm before an action: any form with data-confirm-title.
  var pendingForm = null, opener = null;
  var okBtn = document.getElementById('confirm-ok');
  document.querySelectorAll('form[data-confirm-title]').forEach(function (form) {
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      pendingForm = form;
      opener = document.activeElement;
      document.getElementById('confirm-title').textContent = form.getAttribute('data-confirm-title');
      document.getElementById('confirm-text').textContent = form.getAttribute('data-confirm-text') || '';
      okBtn.textContent = form.getAttribute('data-confirm-button') || 'Confirm';
      okBtn.className = 'btn ' + (form.getAttribute('data-confirm-kind') === 'primary' ? 'btn-primary' : 'btn-danger');
      confirmDialog.showModal();
      okBtn.focus();
    });
  });
  okBtn.addEventListener('click', function () {
    var form = pendingForm;
    okBtn.disabled = true; okBtn.classList.add('is-loading');
    if (form) form.submit(); // form.submit() skips the submit event, so no second pop-up
  });
  confirmDialog.addEventListener('close', function () {
    okBtn.disabled = false; okBtn.classList.remove('is-loading');
    pendingForm = null;
    if (opener && document.body.contains(opener)) opener.focus();
  });

  // Reset password pop-up from the clients table.
  if (resetDialog) {
    var resetForm = document.getElementById('reset-form');
    var resetOpener = null;
    document.querySelectorAll('[data-reset-password]').forEach(function (link) {
      link.addEventListener('click', function (e) {
        e.preventDefault();
        resetOpener = link;
        resetForm.action = '/admin/clients/' + encodeURIComponent(link.getAttribute('data-client-id')) + '/password';
        document.getElementById('reset-title').textContent = 'Reset password for ' + link.getAttribute('data-client-name') + '?';
        var input = document.getElementById('reset-password-input');
        input.value = '';
        resetDialog.showModal();
        input.focus();
      });
    });
    resetDialog.addEventListener('close', function () { if (resetOpener) resetOpener.focus(); });
  }
})();
